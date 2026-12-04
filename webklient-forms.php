<?php
/**
 * Plugin Name:       Webklient formuláře a SMTP
 * Description:       Formuláře pro WordPress jako plnohodnotná náhrada komerčních formulářových pluginů. Builder s podmíněnou logikou, vícekrokovými formuláři a ceníkovými volbami, záznamy odeslání s exportem do CSV a XLSX, grafická HTML notifikace a automatická odpověď, texty formuláře v češtině, slovenštině, angličtině a němčině, vlastní SMTP odesílání s logem pošty, ochrana Turnstile, kontrolní otázkou a honeypotem, našeptávání adres s ověřením v RÚIAN, doplnění firmy z ARESu, webhook do CRM a import z WPForms včetně odeslaných záznamů.
 * Version:           2.8.1
 * Plugin URI:        https://github.com/mediatoring/webklient-forms
 * Author:            Webklient.cz
 * Author URI:        https://www.webklient.cz
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Update URI:        false
 * Text Domain:       webklient-forms
 * Requires PHP:      7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Pojistka proti dvojí kopii pluginu. Archiv z GitHubu („Download ZIP“) má
 * složku webklient-forms-main, která se nainstaluje jako samostatný plugin
 * vedle původní složky webklient-forms. Druhé načtení téže třídy PHP shodí
 * („Cannot redeclare class“) a WordPress ohlásí jen závažnou chybu. Druhá
 * kopie se proto raději ohlásí hláškou a skončí. Rozlišuje se podle konstanty,
 * ne podle třídy – třídu si PHP při kompilaci souboru zaregistruje ještě před
 * vykonáním těchto řádků, takže class_exists() by hlásil i první kopii.
 */
if ( defined( 'WKF_VERSION' ) ) {
	if ( ! function_exists( 'wkf_duplicate_copy_notice' ) ) {
		function wkf_duplicate_copy_notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p><strong>Webklient Forms:</strong> na webu jsou dvě kopie pluginu ve dvou složkách – typicky složka rozbalená z GitHubu (<code>webklient-forms-main</code>) vedle původní instalace. Běží jen jedna, druhá nic nedělá. V přehledu Pluginy tu navíc deaktivujte a smažte – správná složka se jmenuje <code>webklient-forms</code>.</p></div>';
		}
	}
	add_action( 'admin_notices', 'wkf_duplicate_copy_notice' );
	return;
}

// Verze je jen v hlavičce výše; konstanta se z ní čte, aby se čísla nemohla rozejít.
$wkf_header_version = get_file_data( __FILE__, array( 'version' => 'Version' ) );
define( 'WKF_VERSION', $wkf_header_version['version'] ? $wkf_header_version['version'] : '0.0.0' );
unset( $wkf_header_version );
define( 'WKF_PLUGIN_FILE', __FILE__ );
define( 'WKF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WKF_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Zdroj automatických aktualizací – veřejný repozitář pluginu, není nastavitelný.
define( 'WKF_UPDATE_REPO', 'mediatoring/webklient-forms' );

require_once WKF_PLUGIN_DIR . 'i18n.php';

final class Webklient_Forms {

	const OPTION_KEY   = 'wkf_settings';
	const CPT_ENTRY    = 'wkf_entry';
	const CPT_FORM     = 'wkf_form';
	const NONCE_ACTION = 'wkf_submit_form';

	/** Příznak, že právě odesílá e-mail tento plugin (pro režim SMTP „jen formuláře"). */
	private $sending_form_mail = false;

	/** Důvod posledního selhání wp_mail (z hooku wp_mail_failed). */
	private $last_mail_error = '';

	/** S čím PHPMailer skutečně odesílal – pro diagnostiku testovacího e-mailu. */
	private $last_mail_debug = '';

	/** Argumenty právě odesílaného wp_mail (pro zápis do logu pošty). */
	private $current_mail = array();

	/** Přenos a odesílatel právě odesílané zprávy, získané z PHPMaileru. */
	private $current_mail_transport = '';
	private $current_mail_from      = '';

	/** Soubory nahrané v právě zpracovávaném odeslání (pro přílohy notifikace). */
	private $current_uploads = array();

	/** Cesta návštěvníka v právě zpracovávaném odeslání (notifikace, webhook). */
	private $current_journey = array();

	/** Povolené přípony a MIME typy nahrávaných souborů (životopisy). */
	const ALLOWED_MIMES = array(
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'odt'  => 'application/vnd.oasis.opendocument.text',
		'pdf'  => 'application/pdf',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
	);

	const MAX_FILE_SIZE = 10485760; // 10 MB

	private static $instance = null;

	/** Plain-text alternativa pro právě odesílaný HTML e-mail. */
	private $alt_body = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_entry_cpt' ) );
		add_action( 'init', array( $this, 'register_custom_form_cpt' ) );
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'init', array( $this, 'register_legacy_shortcode' ), 99 );

		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_journey' ), 5 );

		add_action( 'wp_ajax_wkf_submit', array( $this, 'handle_submit' ) );
		add_action( 'wp_ajax_nopriv_wkf_submit', array( $this, 'handle_submit' ) );
		add_action( 'wp_ajax_wkf_suggest', array( $this, 'handle_suggest' ) );
		add_action( 'wp_ajax_nopriv_wkf_suggest', array( $this, 'handle_suggest' ) );

		// Administrace.
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'auto_update_plugin', array( $this, 'enable_auto_update' ), 10, 2 );
		add_filter( 'manage_' . self::CPT_ENTRY . '_posts_columns', array( $this, 'entry_columns' ) );
		add_action( 'manage_' . self::CPT_ENTRY . '_posts_custom_column', array( $this, 'entry_column_content' ), 10, 2 );
		add_action( 'add_meta_boxes', array( $this, 'entry_meta_box' ) );
		add_action( 'add_meta_boxes', array( $this, 'custom_form_meta_boxes' ) );
		add_action( 'save_post_' . self::CPT_FORM, array( $this, 'save_custom_form' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'seed_buttons_notice' ) );
		add_action( 'admin_post_wkf_seed', array( $this, 'handle_seed' ) );
		add_filter( 'manage_' . self::CPT_FORM . '_posts_columns', array( $this, 'form_columns' ) );
		add_action( 'manage_' . self::CPT_FORM . '_posts_custom_column', array( $this, 'form_column_content' ), 10, 2 );
		add_action( 'wp_ajax_wkf_preview_form', array( $this, 'preview_custom_form' ) );
		add_action( 'wp_ajax_wkf_cond_options', array( $this, 'cond_options_ajax' ) );
		add_action( 'phpmailer_init', array( $this, 'setup_smtp' ), 20 );
		// Záměrně úplně poslední v řadě: zaznamená i to, co po nás přepsal jiný plugin.
		add_action( 'phpmailer_init', array( $this, 'capture_mail_debug' ), PHP_INT_MAX );
		add_action( 'wp_mail_failed', array( $this, 'capture_mail_error' ) );
		add_filter( 'wp_mail', array( $this, 'mail_log_capture_args' ) );
		add_action( 'wp_mail_succeeded', array( $this, 'mail_log_success' ) );
		add_action( 'init', array( $this, 'maybe_create_mail_log_table' ) );
		add_action( 'admin_post_wkf_mail_log_clear', array( $this, 'mail_log_clear' ) );
		add_action( 'admin_post_wkf_toggle_box', array( $this, 'toggle_admin_box' ) );
		add_action( 'wkf_webhook_retry', array( $this, 'webhook_dispatch' ) );
		add_action( 'wkf_raynet_send', array( $this, 'raynet_dispatch' ) );
		add_action( 'admin_post_wkf_raynet_catalog', array( $this, 'raynet_refresh_catalog' ) );
		add_action( 'admin_post_wkf_raynet_test', array( $this, 'raynet_test_lead' ) );
		add_action( 'admin_post_wkf_raynet_resend', array( $this, 'raynet_resend' ) );
		add_action( 'wkf_daily_retention', array( $this, 'run_retention' ) );
		add_action( 'init', array( $this, 'schedule_retention' ) );
		add_action( 'admin_post_wkf_webhook_resend', array( $this, 'webhook_resend' ) );
		add_action( 'admin_post_wkf_smtp_test', array( $this, 'smtp_test' ) );
		add_action( 'admin_post_wkf_export_form', array( $this, 'export_form_json' ) );
		add_action( 'admin_post_wkf_export_entries', array( $this, 'export_entries' ) );
		add_action( 'restrict_manage_posts', array( $this, 'entries_filter_dropdown' ) );
		add_filter( 'bulk_actions-edit-' . self::CPT_ENTRY, array( $this, 'entries_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . self::CPT_ENTRY, array( $this, 'handle_entries_bulk_export' ), 10, 3 );
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
		add_action( 'save_post', array( $this, 'flush_usage_cache' ), 5 );
		add_action( 'pre_get_posts', array( $this, 'entries_filter_query' ) );
		add_action( 'admin_post_wkf_import_form', array( $this, 'import_form_json' ) );
		add_action( 'admin_post_wkf_import_wpforms', array( $this, 'import_wpforms' ) );
		add_action( 'wp_ajax_wkf_migrate_batch', array( $this, 'migrate_entries_batch' ) );
		// Automatické aktualizace z GitHubu.
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_update' ) );
		add_filter( 'plugins_api', array( $this, 'update_plugin_info' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_update_folder' ), 10, 4 );
		add_action( 'admin_post_wkf_check_update', array( $this, 'force_update_check' ) );
		add_action( 'admin_notices', array( $this, 'research_notice' ) );
		add_action( 'wp_ajax_wkf_dismiss_research', array( $this, 'dismiss_research_notice' ) );
		add_filter( 'post_row_actions', array( $this, 'form_row_actions' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'restrict_manage_posts', array( $this, 'entry_filter_dropdown' ) );
		add_filter( 'pre_get_posts', array( $this, 'entry_filter_query' ) );
	}

	/* =========================================================
	 * Definice formulářů (presety)
	 * =======================================================
	 *
	 * Typy polí: text | email | tel | textarea | select_dynamic |
	 *            checkbox_dynamic | checkbox_static | file
	 *
	 * Klíč pole slouží zároveň jako zástupná značka {klic}
	 * v automatické odpovědi.
	 */

	public function form_schemas() {
		$schemas = $this->build_base_schemas();

		// Aplikace matice viditelnosti a povinnosti z nastavení.
		foreach ( $schemas as $type => $schema ) {
			$fields = array();
			foreach ( $schema['fields'] as $field ) {
				$state = $this->field_state( $type, $field );
				if ( ! $state['enabled'] ) {
					continue;
				}
				$field['required'] = $state['required'];
				$fields[]          = $field;
			}
			$schemas[ $type ]['fields'] = $fields;
		}

		// Vlastní formuláře z builderu (matice presetů se na ně nevztahuje).
		$schemas = array_merge( $schemas, $this->custom_form_schemas() );

		/**
		 * Umožňuje webu upravit či doplnit definice formulářů
		 * (např. v site-specific pluginu nebo child theme).
		 */
		return apply_filters( 'wkf_form_schemas', $schemas );
	}

	/**
	 * Výsledný stav pole (zobrazit/povinné): přepis z matice v nastavení,
	 * jinak výchozí hodnota presetu. E-mail je vždy zobrazený a povinný,
	 * protože na něm stojí notifikace, Reply-To i automatická odpověď.
	 */
	private function field_state( $type, $field ) {
		$s   = $this->get_settings();
		$key = $field['key'];

		if ( 'email' === $key ) {
			return array( 'enabled' => true, 'required' => true );
		}

		$default_enabled  = true;
		$default_required = ! empty( $field['required'] );
		if ( 'sluzby' === $type && 'adresa' === $key ) {
			$default_enabled  = (bool) $s['sluzby_adresa_enabled'];
			$default_required = (bool) $s['sluzby_adresa_required'];
		}

		if ( isset( $s['field_overrides'][ $type ][ $key ] ) ) {
			$override = $s['field_overrides'][ $type ][ $key ];
			return array(
				'enabled'  => ! empty( $override['enabled'] ),
				'required' => ! empty( $override['required'] ),
			);
		}

		return array( 'enabled' => $default_enabled, 'required' => $default_required );
	}

	/** Základní presety (před aplikací matice viditelnosti/povinnosti). */
	private function build_base_schemas() {
		$s = $this->get_settings();

		$schemas = array(
			'kontakt'  => array(
				'name'   => 'Kontaktní formulář',
				'button' => 'Odeslat',
				'fields' => array(
					array( 'key' => 'jmeno',   'type' => 'text',     'label' => 'Vaše jméno',   'required' => true ),
					array( 'key' => 'email',   'type' => 'email',    'label' => 'E-mail',       'required' => true, 'half' => true ),
					array( 'key' => 'telefon', 'type' => 'tel',      'label' => 'Telefon',      'required' => false, 'half' => true ),
					array( 'key' => 'sluzba',  'type' => 'select_dynamic', 'label' => 'Typ služby', 'required' => false,
						'placeholder' => '– typ služby –',
						'source' => 'taxonomy', 'source_slug' => $s['kontakt_taxonomy'] ),
					array( 'key' => 'zprava',  'type' => 'textarea', 'label' => 'Vaše zpráva',  'required' => true, 'rows' => 6 ),
				),
			),
			'sluzby'   => array(
				'name'   => 'Poptávka služeb',
				'button' => 'Odeslat nezávaznou poptávku',
				'fields' => array(
					array( 'key' => 'jmeno',   'type' => 'text',  'label' => 'Vaše jméno / firma', 'required' => true ),
					array( 'key' => 'email',   'type' => 'email', 'label' => 'E-mail',  'required' => true, 'half' => true ),
					array( 'key' => 'telefon', 'type' => 'tel',   'label' => 'Telefon', 'required' => true, 'half' => true ),
					array( 'key' => 'sluzba',  'type' => 'select_dynamic', 'label' => 'Mám zájem o službu', 'required' => true,
						'placeholder' => '– vyberte si, o jakou službu máte zájem –',
						'source' => $s['sluzby_source'], 'source_slug' => $s['sluzby_slug'] ),
					array( 'key' => 'adresa',  'type' => 'textarea', 'label' => 'Přesná adresa realizace', 'required' => (bool) $s['sluzby_adresa_required'], 'rows' => 3, 'suggest' => 'address' ),
					array( 'key' => 'zprava',  'type' => 'textarea', 'label' => 'Podrobnosti poptávky (rozměry, termín, představa o rozpočtu atd.)', 'required' => true, 'rows' => 6 ),
				),
			),
			'kariera'  => array(
				'name'   => 'Kariéra',
				'button' => 'Odeslat',
				'fields' => array(
					array( 'key' => 'jmeno',   'type' => 'text',  'label' => 'Vaše jméno', 'required' => true ),
					array( 'key' => 'email',   'type' => 'email', 'label' => 'Emailová adresa', 'required' => true, 'half' => true ),
					array( 'key' => 'telefon', 'type' => 'tel',   'label' => 'Telefon', 'required' => false, 'half' => true ),
					array( 'key' => 'pozice',  'type' => 'checkbox_dynamic', 'label' => 'Pozice, o kterou máte zájem', 'required' => true,
						'source' => 'post_type', 'source_slug' => $s['kariera_post_type'],
						'empty_text' => 'Aktuálně nejsou vypsány žádné volné pozice.' ),
					array( 'key' => 'soubor',  'type' => 'file', 'label' => 'Životopis, motivační dopis…', 'required' => true,
						'hint' => 'Nahrajte Váš životopis, max. 10 MB (podporováno: .doc, .docx, .odt, .pdf, .jpg, .png a .jpeg)' ),
					array( 'key' => 'zprava',  'type' => 'textarea', 'label' => 'Proč u nás chcete pracovat?', 'required' => false, 'rows' => 6 ),
				),
			),
			'poptavka' => array(
				'name'   => 'Poptávka',
				'button' => 'Odeslat',
				'fields' => array(
					array( 'key' => 'jmeno',   'type' => 'text',  'label' => 'Vaše jméno/firma/organizace', 'required' => false ),
					array( 'key' => 'email',   'type' => 'email', 'label' => 'E-mail',  'required' => true, 'half' => true ),
					array( 'key' => 'telefon', 'type' => 'tel',   'label' => 'Telefon', 'required' => false, 'half' => true ),
					array( 'key' => 'zprava',  'type' => 'textarea', 'label' => 'Váš vzkaz, dotaz', 'required' => false, 'rows' => 6 ),
					array( 'key' => 'zajem',   'type' => 'checkbox_static', 'label' => 'Zajímám se o', 'required' => false, 'inline' => true,
						'options' => $this->interests_options() ),
				),
			),
		);

		// Volitelné pole IČO s našeptáváním z ARES – vkládá se za telefon do všech formulářů.
		if ( $s['ico_enabled'] ) {
			$ico_field = array(
				'key'      => 'ico',
				'type'     => 'text',
				'label'    => 'IČO',
				'required' => false,
				'suggest'  => 'ares',
				'hint'     => 'Začněte psát IČO nebo název firmy – údaje doplníme z registru ARES.',
			);
			foreach ( $schemas as $type => $schema ) {
				$position = count( $schema['fields'] );
				foreach ( $schema['fields'] as $index => $field ) {
					if ( 'telefon' === $field['key'] ) {
						$position = $index + 1;
						break;
					}
				}
				array_splice( $schemas[ $type ]['fields'], $position, 0, array( $ico_field ) );
			}
		}

		return $schemas;
	}

	/** Volby „Zajímám se o" ze settings (jedna volba na řádek). */
	private function interests_options() {
		$s     = $this->get_settings();
		$lines = array_filter( array_map( 'trim', explode( "\n", (string) $s['poptavka_interests'] ) ) );
		return array_values( $lines );
	}

	/* =========================================================
	 * Nastavení
	 * ======================================================= */

	public function get_settings() {
		$defaults = array(
			// Ochrana proti spamu.
			'turnstile_site_key'   => '',
			'turnstile_secret_key' => '',
			'antispam_enabled'     => 0,
			'antispam_question'    => 'Prosíme napište první tři písmena abecedy malými písmeny. Děkujeme.',
			'antispam_answer'      => 'abc',
			// Zdroje dat presetů.
			'kontakt_taxonomy'     => '',
			'sluzby_source'        => 'taxonomy',
			'sluzby_slug'          => 'category',
			'kariera_post_type'    => 'job',
			'poptavka_interests'   => "Bezplatné předvedení\nNový stroj\nRepasovaný (bazar)\nPronájem\nServis nebo náhradní díly\nZápůjčka",
			'exclude_default_cat'  => 1,
			// Adresa realizace v poptávce služeb.
			'sluzby_adresa_enabled'  => 1,
			'sluzby_adresa_required' => 0,
			// Per-pole přepisy viditelnosti a povinnosti (matice v nastavení).
			'field_overrides'      => array(),
			// Volitelné pole IČO s našeptáváním z ARES.
			'ico_enabled'          => 0,
			// Našeptávání adres (Mapy.cz Suggest API, klíč z developer.mapy.com).
			'mapy_api_key'         => '',
			// Instalovat nová vydání bez čekání na kliknutí.
			'auto_update'       => 1,
			// Nenápadný podpis pod formulářem (odkaz na tvůrce webu).
			'credit'            => 0,
			// Sledování cesty návštěvníka k poptávce (vstupní stránka, zdroj, kroky).

			'journey_steps'     => 30,
			'journey_consent'   => '',
			// Limit celkové velikosti příloh notifikace (MB); nad ním jdou jen odkazy.
			'attach_limit_mb' => 15,
			// RAYNET CRM: nativní zakládání leadů.
			'raynet_region'    => 'cz',
			'raynet_api_url'   => '',
			'raynet_instance'  => '',
			'raynet_user'      => '',
			'raynet_key'       => '',
			'raynet_subject'   => '{formular} – {firma} – {jmeno}',
			'raynet_priority'  => 'DEFAULT',
			'raynet_owner'     => 0,
			'raynet_category'  => 0,
			'raynet_source'    => 0,
			'raynet_tags'      => '',
			'raynet_notify'    => '',
			'raynet_path'      => 0,
			'raynet_fields'    => array(),
			// Lead API / webhook: každé odeslání se pošle jako JSON POST.
			'webhook_url'    => '',
			'webhook_header' => 'X-Lead-Key',
			'webhook_key'    => '',
			// Vlastní SMTP odesílání ('' = vypnuto, 'forms' = jen e-maily formulářů, 'all' = celý web).
			'smtp_mode'            => '',
			'smtp_host'            => '',
			'smtp_port'            => 587,
			'smtp_secure'          => 'tls',
			'smtp_user'            => '',
			'smtp_pass'            => '',
			// Log odeslané pošty (náhrada samostatného SMTP loggeru).
			'mail_log_enabled'     => 1,
			'mail_log_days'        => 30,
			// Ověřování odeslaných adres v RÚIAN (ruian.fnx.io, klíč zdarma e-mailem).
			'fnx_api_key'          => '',
			// Odesílatel.
			'from_name'            => get_bloginfo( 'name' ),
			'from_email'           => get_option( 'admin_email' ),
			// Tlačítko.
			'btn_bg'               => '#960000',
			'btn_bg_hover'         => '#650303',
			'btn_color'            => '#ffffff',
			// Jazyk formulářů a notifikací ('auto' = podle jazyka webu).
			'language'             => 'auto',
			// Notifikace správci jako grafický HTML e-mail (0 = prostý text).
			'mail_html'            => 1,
			// Kompatibilita se shortcody WPForms ([wpforms id="..."]).
			'legacy_map'           => '',
		);

		// Per-form volby.
		foreach ( array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ) as $type ) {
			$defaults[ 'recipient_' . $type ] = get_option( 'admin_email' );
			$defaults[ 'thankyou_' . $type ]  = 0;
			$defaults[ 'autoreply_' . $type . '_enabled' ] = 0;
			$defaults[ 'autoreply_' . $type . '_subject' ] = 'Potvrzení – vaše zpráva byla odeslána | ' . get_bloginfo( 'name' );
			$defaults[ 'autoreply_' . $type . '_body' ]    = "Dobrý den,\nvaše zpráva byla úspěšně odeslána. Co nejdříve se vám ozveme.\nS pozdravem\n" . get_bloginfo( 'name' );
		}

		$saved = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	public function register_settings() {
		register_setting(
			'wkf_settings_group',
			self::OPTION_KEY,
			array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) )
		);
	}

	public function sanitize_settings( $input ) {
		$out = $this->get_settings();
		if ( ! is_array( $input ) ) {
			return $out;
		}

		$out['turnstile_site_key']   = isset( $input['turnstile_site_key'] ) ? sanitize_text_field( $input['turnstile_site_key'] ) : '';
		$out['turnstile_secret_key'] = isset( $input['turnstile_secret_key'] ) ? sanitize_text_field( $input['turnstile_secret_key'] ) : '';
		$out['antispam_enabled']     = empty( $input['antispam_enabled'] ) ? 0 : 1;
		$out['antispam_question']    = isset( $input['antispam_question'] ) ? sanitize_text_field( $input['antispam_question'] ) : '';
		$out['antispam_answer']      = isset( $input['antispam_answer'] ) ? sanitize_text_field( $input['antispam_answer'] ) : '';

		$out['kontakt_taxonomy']     = isset( $input['kontakt_taxonomy'] ) ? sanitize_key( $input['kontakt_taxonomy'] ) : '';
		$out['sluzby_source']        = ( isset( $input['sluzby_source'] ) && 'post_type' === $input['sluzby_source'] ) ? 'post_type' : 'taxonomy';
		$out['sluzby_slug']          = isset( $input['sluzby_slug'] ) ? sanitize_key( $input['sluzby_slug'] ) : 'category';
		$out['kariera_post_type']    = isset( $input['kariera_post_type'] ) ? sanitize_key( $input['kariera_post_type'] ) : 'job';
		$out['poptavka_interests']   = isset( $input['poptavka_interests'] ) ? sanitize_textarea_field( $input['poptavka_interests'] ) : '';
		$out['exclude_default_cat']  = empty( $input['exclude_default_cat'] ) ? 0 : 1;
		$out['sluzby_adresa_enabled']  = empty( $input['sluzby_adresa_enabled'] ) ? 0 : 1;
		$out['sluzby_adresa_required'] = empty( $input['sluzby_adresa_required'] ) ? 0 : 1;

		// Matice polí: viditelnost a povinnost per formulář a pole.
		$overrides = array();
		if ( isset( $input['field_overrides'] ) && is_array( $input['field_overrides'] ) ) {
			foreach ( $input['field_overrides'] as $type => $fields ) {
				$type = sanitize_key( $type );
				if ( ! is_array( $fields ) ) {
					continue;
				}
				foreach ( $fields as $key => $flags ) {
					$key = sanitize_key( $key );
					$overrides[ $type ][ $key ] = array(
						'enabled'  => empty( $flags['enabled'] ) ? 0 : 1,
						'required' => empty( $flags['required'] ) ? 0 : 1,
					);
				}
			}
		}
		$out['field_overrides'] = $overrides;
		$out['ico_enabled']          = empty( $input['ico_enabled'] ) ? 0 : 1;
		$out['mapy_api_key']         = isset( $input['mapy_api_key'] ) ? sanitize_text_field( $input['mapy_api_key'] ) : '';
		$out['fnx_api_key']          = isset( $input['fnx_api_key'] ) ? sanitize_text_field( $input['fnx_api_key'] ) : '';
		$out['auto_update']     = empty( $input['auto_update'] ) ? 0 : 1;
		$out['credit']          = empty( $input['credit'] ) ? 0 : 1;
		$out['journey_steps']   = isset( $input['journey_steps'] ) ? max( 5, min( 100, absint( $input['journey_steps'] ) ) ) : 30;
		$out['journey_consent'] = isset( $input['journey_consent'] ) ? sanitize_text_field( $input['journey_consent'] ) : '';
		$out['attach_limit_mb'] = isset( $input['attach_limit_mb'] ) ? max( 1, min( 50, absint( $input['attach_limit_mb'] ) ) ) : 15;
		$out['raynet_region']   = isset( $input['raynet_region'] ) && in_array( $input['raynet_region'], array( 'cz', 'sk', 'com', 'eu', 'custom' ), true ) ? $input['raynet_region'] : 'cz';
		$out['raynet_api_url']  = isset( $input['raynet_api_url'] ) ? esc_url_raw( trim( (string) $input['raynet_api_url'] ) ) : '';
		$out['raynet_instance'] = isset( $input['raynet_instance'] ) ? sanitize_text_field( $input['raynet_instance'] ) : '';
		$out['raynet_user']     = isset( $input['raynet_user'] ) ? sanitize_email( $input['raynet_user'] ) : '';
		$out['raynet_subject']  = isset( $input['raynet_subject'] ) ? sanitize_text_field( $input['raynet_subject'] ) : '';
		$out['raynet_priority'] = isset( $input['raynet_priority'] ) && in_array( $input['raynet_priority'], array( 'MINOR', 'DEFAULT', 'CRITICAL' ), true ) ? $input['raynet_priority'] : 'DEFAULT';
		$out['raynet_owner']    = isset( $input['raynet_owner'] ) ? absint( $input['raynet_owner'] ) : 0;
		$out['raynet_category'] = isset( $input['raynet_category'] ) ? absint( $input['raynet_category'] ) : 0;
		$out['raynet_source']   = isset( $input['raynet_source'] ) ? absint( $input['raynet_source'] ) : 0;
		$out['raynet_tags']     = isset( $input['raynet_tags'] ) ? sanitize_text_field( $input['raynet_tags'] ) : '';
		$out['raynet_notify']   = isset( $input['raynet_notify'] ) ? sanitize_text_field( $input['raynet_notify'] ) : '';
		$out['raynet_path']     = empty( $input['raynet_path'] ) ? 0 : 1;
		$out['raynet_fields']   = array();
		if ( isset( $input['raynet_fields'] ) && is_array( $input['raynet_fields'] ) ) {
			foreach ( $input['raynet_fields'] as $token => $field_name ) {
				$field_name = sanitize_text_field( (string) $field_name );
				if ( '' !== $field_name && isset( $this->raynet_field_tokens()[ sanitize_key( $token ) ] ) ) {
					$out['raynet_fields'][ sanitize_key( $token ) ] = $field_name;
				}
			}
		}
		// Klíč: prázdné pole = ponechat uložený, vyplněné se šifruje jako ostatní tajemství.
		if ( isset( $input['raynet_key'] ) && '' !== $input['raynet_key'] ) {
			$out['raynet_key'] = $this->encrypt_secret( sanitize_text_field( $input['raynet_key'] ) );
		} else {
			$existing_rn       = get_option( self::OPTION_KEY, array() );
			$out['raynet_key'] = isset( $existing_rn['raynet_key'] ) ? $existing_rn['raynet_key'] : '';
		}

		$out['webhook_url']    = isset( $input['webhook_url'] ) ? esc_url_raw( trim( (string) $input['webhook_url'] ) ) : '';
		$out['webhook_header'] = isset( $input['webhook_header'] ) && preg_match( '/^[A-Za-z0-9\-]{1,64}$/', (string) $input['webhook_header'] ) ? $input['webhook_header'] : 'X-Lead-Key';
		if ( isset( $input['webhook_key'] ) && '' !== $input['webhook_key'] ) {
			$out['webhook_key'] = $this->encrypt_secret( sanitize_text_field( $input['webhook_key'] ) );
		} else {
			$existing_wh        = get_option( self::OPTION_KEY, array() );
			$out['webhook_key'] = isset( $existing_wh['webhook_key'] ) ? $existing_wh['webhook_key'] : '';
		}
		$out['smtp_mode']   = isset( $input['smtp_mode'] ) && in_array( $input['smtp_mode'], array( 'forms', 'all' ), true ) ? $input['smtp_mode'] : '';
		$out['smtp_host']   = isset( $input['smtp_host'] ) ? sanitize_text_field( $input['smtp_host'] ) : '';
		$out['smtp_port']   = isset( $input['smtp_port'] ) ? absint( $input['smtp_port'] ) : 587;
		$out['smtp_secure'] = isset( $input['smtp_secure'] ) && in_array( $input['smtp_secure'], array( '', 'tls', 'ssl' ), true ) ? $input['smtp_secure'] : 'tls';
		$out['smtp_user']   = isset( $input['smtp_user'] ) ? sanitize_text_field( $input['smtp_user'] ) : '';
		// Heslo: prázdné pole = ponechat uložené; vyplněné se šifruje.
		$existing = get_option( self::OPTION_KEY, array() );
		if ( isset( $input['smtp_pass'] ) && '' !== $input['smtp_pass'] ) {
			$out['smtp_pass'] = $this->encrypt_secret( $input['smtp_pass'] );
		} else {
			$out['smtp_pass'] = isset( $existing['smtp_pass'] ) ? $existing['smtp_pass'] : '';
		}
		$out['mail_log_enabled'] = empty( $input['mail_log_enabled'] ) ? 0 : 1;
		$out['mail_log_days']    = isset( $input['mail_log_days'] ) ? max( 1, min( 365, absint( $input['mail_log_days'] ) ) ) : 30;

		$out['from_name']            = isset( $input['from_name'] ) ? sanitize_text_field( $input['from_name'] ) : '';
		$out['from_email']           = isset( $input['from_email'] ) ? sanitize_email( $input['from_email'] ) : '';

		$out['btn_bg']               = isset( $input['btn_bg'] ) ? $this->sanitize_hex( $input['btn_bg'], '#960000' ) : '#960000';
		$out['btn_bg_hover']         = isset( $input['btn_bg_hover'] ) ? $this->sanitize_hex( $input['btn_bg_hover'], '#650303' ) : '#650303';
		$out['btn_color']            = isset( $input['btn_color'] ) ? $this->sanitize_hex( $input['btn_color'], '#ffffff' ) : '#ffffff';
		$out['language']             = ( isset( $input['language'] ) && array_key_exists( $input['language'], wkf_languages() ) ) ? $input['language'] : 'auto';
		$out['mail_html']            = empty( $input['mail_html'] ) ? 0 : 1;
		$out['legacy_map']           = isset( $input['legacy_map'] ) ? sanitize_textarea_field( $input['legacy_map'] ) : '';

		foreach ( array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ) as $type ) {
			$out[ 'recipient_' . $type ] = isset( $input[ 'recipient_' . $type ] ) ? $this->sanitize_email_list( $input[ 'recipient_' . $type ] ) : '';
			$out[ 'thankyou_' . $type ]  = isset( $input[ 'thankyou_' . $type ] ) ? absint( $input[ 'thankyou_' . $type ] ) : 0;
			$out[ 'autoreply_' . $type . '_enabled' ] = empty( $input[ 'autoreply_' . $type . '_enabled' ] ) ? 0 : 1;
			$out[ 'autoreply_' . $type . '_subject' ] = isset( $input[ 'autoreply_' . $type . '_subject' ] ) ? sanitize_text_field( $input[ 'autoreply_' . $type . '_subject' ] ) : '';
			$out[ 'autoreply_' . $type . '_body' ]    = isset( $input[ 'autoreply_' . $type . '_body' ] ) ? wp_kses_post( $input[ 'autoreply_' . $type . '_body' ] ) : '';
		}

		return $out;
	}

	/** Validace hex barvy s výchozí hodnotou. */
	private function sanitize_hex( $value, $default ) {
		$value = trim( (string) $value );
		return preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ? strtolower( $value ) : $default;
	}

	/** Umožní více příjemců oddělených čárkou. */
	private function sanitize_email_list( $value ) {
		// Oddělovačem může být čárka, středník i nový řádek (lidé píšou různě).
		$parts  = preg_split( '/[,;\r\n]+/', (string) $value );
		$emails = array_filter( array_map( 'sanitize_email', array_map( 'trim', (array) $parts ) ) );
		return implode( ', ', array_unique( $emails ) );
	}

	/** Seznam adres jako pole – wp_mail je tak předá všem příjemcům. */
	private function email_list_to_array( $value ) {
		$parts = preg_split( '/[,;\r\n]+/', (string) $value );
		return array_values( array_filter( array_map( 'trim', (array) $parts ), 'is_email' ) );
	}

	/* =========================================================
	 * CPT pro záznamy odeslání
	 * ======================================================= */

	/* =========================================================
	 * Vlastní formuláře (builder)
	 * ======================================================= */

	public function register_custom_form_cpt() {
		register_post_type(
			self::CPT_FORM,
			array(
				'labels'          => array(
					'name'          => 'Formuláře',
					'singular_name' => 'Formulář',
					'add_new'       => 'Přidat formulář',
					'add_new_item'  => 'Nový formulář',
					'edit_item'     => 'Upravit formulář',
					'search_items'  => 'Hledat formuláře',
					'not_found'     => 'Žádné formuláře.',
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);
	}

	/** Typy polí dostupné v builderu. */
	private function builder_field_types() {
		return array(
			'heading'  => 'Nadpis sekce',
			'text'     => 'Text',
			'email'    => 'E-mail',
			'tel'      => 'Telefon',
			'textarea' => 'Víceřádkový text',
			'adresa'   => 'Adresa',
			'ico'      => 'IČO',
			'select'   => 'Rozbalovací nabídka',
			'checkbox' => 'Zaškrtávací pole',
			'number'   => 'Číslo',
			'date'     => 'Datum',
			'url'      => 'Webová adresa (URL)',
			'hidden'   => 'Skryté pole',
			'content'  => 'Obsahový blok (HTML, obrázek)',
			'pagebreak' => 'Zlom kroku (vícekrokový formulář)',
			'file'     => 'Nahrání souboru',
			'vop'      => 'Souhlas s podmínkami (VOP)',
		);
	}

	/** Přípony povolené pro pole souboru (jpg zahrnuje i jpeg). */
	private function builder_file_types() {
		return array( 'doc', 'docx', 'odt', 'pdf', 'jpg', 'png' );
	}

	/**
	 * Volby s cenou: řádek „Text | 1500" se rozdělí na popisek a cenu.
	 * Vrací options (čisté popisky) a prices (mapa popisek => cena).
	 */
	private function parse_priced_options( $options ) {
		$out = array( 'options' => array(), 'prices' => array() );
		foreach ( $options as $line ) {
			if ( false !== strpos( $line, '|' ) ) {
				list( $label, $price ) = array_map( 'trim', explode( '|', $line, 2 ) );
				$price = str_replace( array( ' ', "\xc2\xa0" ), '', $price );
				$price = (float) str_replace( ',', '.', $price );
				if ( '' !== $label ) {
					$out['options'][]          = $label;
					if ( $price > 0 ) {
						$out['prices'][ $label ] = $price;
					}
				}
			} elseif ( '' !== $line ) {
				$out['options'][] = $line;
			}
		}
		return $out;
	}

	/**
	 * Ceny z meta pole příspěvků daného post typu (mapa titulek => cena).
	 * Umožňuje „košík" nad vlastními post typy – např. knihy s meta polem cena.
	 */
	private function dynamic_prices( $post_type, $meta_key ) {
		$prices = array();
		$posts  = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$raw = get_post_meta( $post->ID, $meta_key, true );
			if ( '' === $raw || null === $raw ) {
				continue;
			}
			$price = (float) str_replace( ',', '.', preg_replace( '/[^\d,.]/', '', (string) $raw ) );
			if ( $price > 0 ) {
				$prices[ $post->post_title ] = $price;
			}
		}
		return $prices;
	}

	/** Formát ceny: 12 500 Kč (celé), 1 250,50 Kč (desetinné). */
	private function format_price( $amount ) {
		$decimals = fmod( $amount, 1 ) > 0.004 ? 2 : 0;
		return number_format( $amount, $decimals, ',', ' ' ) . ' Kč';
	}

	/** Rozparsuje dynamický zdroj z voleb („taxonomy:category" / „post_type:job"). */
	private function parse_dynamic_source( $options_text ) {
		$first = trim( strtok( (string) $options_text, "\n" ) );
		if ( preg_match( '/^(taxonomy|post_type)\s*:\s*([a-z0-9_-]+)$/i', $first, $m ) ) {
			return array( 'source' => strtolower( $m[1] ), 'source_slug' => sanitize_key( $m[2] ) );
		}
		return array( 'source' => 'taxonomy', 'source_slug' => '' );
	}

	/** Šablony pro tlačítka „Nový …" – předvyplní vlastní formulář poli presetu. */
	private function seed_definitions() {
		return array(
			'kontaktni' => array(
				'title'  => 'Kontaktní formulář',
				'slug'   => 'kontakt',
				'button' => 'Odeslat',
				'rows'   => array(
					array( 'type' => 'text', 'label' => 'Vaše jméno', 'required' => 1 ),
					array( 'type' => 'email', 'label' => 'E-mail', 'required' => 1, 'half' => 1 ),
					array( 'type' => 'tel', 'label' => 'Telefon', 'half' => 1 ),
					array( 'type' => 'textarea', 'label' => 'Vaše zpráva', 'required' => 1 ),
				),
			),
			'poptavka-sluzeb' => array(
				'title'  => 'Poptávka služeb',
				'slug'   => 'sluzby',
				'button' => 'Odeslat nezávaznou poptávku',
				'rows'   => array(
					array( 'type' => 'text', 'label' => 'Vaše jméno / firma', 'required' => 1 ),
					array( 'type' => 'email', 'label' => 'E-mail', 'required' => 1, 'half' => 1 ),
					array( 'type' => 'tel', 'label' => 'Telefon', 'required' => 1, 'half' => 1 ),
					array( 'type' => 'ico', 'label' => 'IČO' ),
					array( 'type' => 'select', 'label' => 'Mám zájem o službu', 'required' => 1, 'mode' => 'taxonomy', 'slug' => 'category' ),
					array( 'type' => 'adresa', 'label' => 'Přesná adresa realizace' ),
					array( 'type' => 'textarea', 'label' => 'Podrobnosti poptávky (rozměry, termín, představa o rozpočtu atd.)', 'required' => 1 ),
				),
			),
			'karierni' => array(
				'title'  => 'Kariéra',
				'slug'   => 'kariera',
				'button' => 'Odeslat',
				'rows'   => array(
					array( 'type' => 'text', 'label' => 'Vaše jméno', 'required' => 1 ),
					array( 'type' => 'email', 'label' => 'Emailová adresa', 'required' => 1, 'half' => 1 ),
					array( 'type' => 'tel', 'label' => 'Telefon', 'half' => 1 ),
					array( 'type' => 'checkbox', 'label' => 'Pozice, o kterou máte zájem', 'required' => 1, 'mode' => 'post_type', 'slug' => 'job' ),
					array( 'type' => 'file', 'label' => 'Životopis, motivační dopis…', 'required' => 1 ),
					array( 'type' => 'textarea', 'label' => 'Proč u nás chcete pracovat?' ),
				),
			),
			'poptavka-obecna' => array(
				'title'  => 'Poptávka',
				'slug'   => 'poptavka',
				'button' => 'Odeslat',
				'rows'   => array(
					array( 'type' => 'text', 'label' => 'Vaše jméno/firma/organizace' ),
					array( 'type' => 'email', 'label' => 'E-mail', 'required' => 1, 'half' => 1 ),
					array( 'type' => 'tel', 'label' => 'Telefon', 'half' => 1 ),
					array( 'type' => 'textarea', 'label' => 'Váš vzkaz, dotaz' ),
					array( 'type' => 'checkbox', 'label' => 'Zajímám se o', 'options' => "Bezplatné předvedení\nNový stroj\nRepasovaný (bazar)\nPronájem\nServis nebo náhradní díly\nZápůjčka" ),
				),
			),
		);
	}

	/** Tlačítka „Nový kontaktní / poptávkový / …" nad výpisem vlastních formulářů. */
	public function seed_buttons_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// Výpis záznamů: export se nabízí ve filtrační liště a v hromadných akcích,
		// tady zbývá jen nabídka migrace z WPForms.
		if ( 'edit-' . self::CPT_ENTRY === $screen->id ) {
			if ( current_user_can( 'manage_options' ) && $this->wpforms_entries_table_exists() ) {
				$this->render_migration_box();
			}
			return;
		}

		if ( 'edit-' . self::CPT_FORM !== $screen->id ) {
			return;
		}
		// Preset nasazený na webu se automaticky převede na editovatelný
		// formulář se stejným slugem – v adminu tak neexistuje nic, co by
		// nešlo upravit. Nenasazené presety zůstávají jen neviditelným
		// fallbackem a předlohami níže.
		$schemas_over = $this->form_schemas();
		$converted    = array();
		foreach ( array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ) as $preset_slug ) {
			if ( isset( $schemas_over[ $preset_slug ]['_custom'] ) ) {
				continue;
			}
			if ( $this->find_form_usage( $preset_slug ) ) {
				$new_id = $this->materialize_preset( $preset_slug );
				if ( $new_id ) {
					$converted[] = '<a href="' . esc_url( get_edit_post_link( $new_id, 'raw' ) ) . '">' . esc_html( get_the_title( $new_id ) ) . '</a>';
				}
			}
		}
		if ( $converted ) {
			echo '<div class="notice notice-success" style="padding:12px;"><strong>Formuláře běžící na webu byly převedeny na editovatelné:</strong> ' . implode( ', ', $converted ) . '. Pole i nastavení odpovídají dosavadní podobě – nic se na webu nezměnilo, jen to teď můžete upravovat.</div>';
		}

		// Report z importu WPForms (po přesměrování).
		$report = get_transient( 'wkf_wpforms_report_' . get_current_user_id() );
		if ( $report ) {
			delete_transient( 'wkf_wpforms_report_' . get_current_user_id() );
			echo '<div class="notice notice-info" style="padding:12px;"><strong>Import z WPForms</strong>';
			foreach ( $report as $item ) {
				echo '<p style="margin:8px 0 2px;"><strong>' . esc_html( $item['title'] ) . '</strong> – ' . (int) $item['fields'] . ' polí převedeno' . ( $item['post_id'] ? ', <a href="' . esc_url( get_edit_post_link( $item['post_id'], 'raw' ) ) . '">otevřít koncept →</a>' : '' ) . '</p>';
				if ( empty( $item['notes'] ) ) {
					echo '<p class="description" style="margin:0 0 4px;">Bez rozdílů – převedeno beze zbytku.</p>';
				} else {
					echo '<ul style="margin:0 0 4px 18px;list-style:disc;">';
					foreach ( $item['notes'] as $note ) {
						echo '<li>' . esc_html( $note ) . '</li>';
					}
					echo '</ul>';
				}
			}
			echo '</div>';
		}

		// Import z WPForms: z databáze webu (i při deaktivovaném WPForms) nebo ze souboru
		// exportu. Kdo už migraci má za sebou, blok si schová a nemusí ho vidět napořád.
		if ( ! get_option( 'wkf_hide_wpforms_import' ) ) :
		$wpf_posts = get_posts( array( 'post_type' => 'wpforms', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => 100, 'orderby' => 'title', 'order' => 'ASC' ) );
		$hide_url  = wp_nonce_url( admin_url( 'admin-post.php?action=wkf_toggle_box&wkf_box=import&wkf_show=0' ), 'wkf_toggle_box' );
		echo '<div class="notice" style="padding:12px;border-left-color:#960000;position:relative;">';
		echo '<a href="' . esc_url( $hide_url ) . '" style="position:absolute;right:10px;top:10px;text-decoration:none;color:#787c82;" title="Skrýt blok importu – vrátíte ho v nastavení">Skrýt ✕</a>';
		echo '<strong>Import z WPForms:</strong> ';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
		echo '<input type="hidden" name="action" value="wkf_import_wpforms">';
		wp_nonce_field( 'wkf_import_wpforms' );
		if ( $wpf_posts ) {
			echo '<span style="margin-right:8px;">formuláře nalezené v databázi webu:</span>';
			foreach ( $wpf_posts as $wp_form ) {
				echo '<label style="margin-right:10px;"><input type="checkbox" name="wpf_ids[]" value="' . (int) $wp_form->ID . '"> ' . esc_html( $wp_form->post_title ) . ' <span class="description">(ID ' . (int) $wp_form->ID . ')</span></label>';
			}
		} else {
			echo '<span class="description" style="margin-right:8px;">v databázi nejsou žádné formuláře WPForms;</span>';
		}
		echo ' &nbsp;nebo soubor exportu: <input type="file" name="wpf_file" accept=".json,application/json"> ';
		echo '<button type="submit" class="button">Převést vybrané / soubor</button>';
		echo '<span class="description" style="margin-left:8px;">Vytvoří koncepty s mapováním původního ID (shortcode <code>[wpforms id]</code> začne vykreslovat nový formulář po deaktivaci WPForms). Data WPForms se nemění.</span>';
		echo '</form></div>';
		endif;

		if ( ! get_option( 'wkf_hide_seed_box' ) ) :
		echo '<div class="notice" style="padding:12px;border-left-color:#960000;position:relative;">';
		echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_toggle_box&wkf_box=seed&wkf_show=0' ), 'wkf_toggle_box' ) ) . '" style="position:absolute;right:10px;top:10px;text-decoration:none;color:#787c82;" title="Skrýt blok předloh – vrátíte ho v nastavení">Skrýt ✕</a>';
		echo '<strong>Založit z předlohy:</strong> ';
		foreach ( $this->seed_definitions() as $seed_key => $seed ) {
			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=wkf_seed&preset=' . $seed_key ),
				'wkf_seed_' . $seed_key
			);
			echo '<a href="' . esc_url( $url ) . '" class="button" style="margin-right:6px;">Nový – ' . esc_html( $seed['title'] ) . '</a>';
		}
		echo '<span class="description" style="margin-left:6px;">Předloha vytvoří koncept s předvyplněnými poli, který si upravíte a publikujete. Shortcode formuláře najdete po publikování ve výpisu níže.</span>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-left:18px;border-left:1px solid #dcdcde;padding-left:18px;">';
		echo '<input type="hidden" name="action" value="wkf_import_form">';
		wp_nonce_field( 'wkf_import_form' );
		echo '<input type="file" name="wkf_import" accept=".json,application/json" required> ';
		echo '<button type="submit" class="button">Importovat JSON</button>';
		echo '</form></div>';
		endif;
	}

	/** Vytvoření konceptu vlastního formuláře z předlohy. */
	public function handle_seed() {
		$seed_key = isset( $_GET['preset'] ) ? sanitize_key( $_GET['preset'] ) : '';
		$seeds    = $this->seed_definitions();
		if ( ! current_user_can( 'edit_posts' ) || ! isset( $seeds[ $seed_key ] ) ) {
			wp_die( 'Neplatná předloha.' );
		}
		check_admin_referer( 'wkf_seed_' . $seed_key );

		$seed = $seeds[ $seed_key ];
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::CPT_FORM,
				'post_status' => 'draft',
				'post_title'  => $seed['title'],
				'post_name'   => isset( $seed['slug'] ) ? $seed['slug'] : '',
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			wp_die( 'Formulář se nepodařilo vytvořit.' );
		}

		// Řádky předlohy doplněné o vygenerované klíče (stejná logika jako při uložení).
		$rows      = array();
		$used_keys = array();
		$auto_keys = array( 'email' => 'email', 'tel' => 'telefon', 'text' => 'jmeno', 'adresa' => 'adresa', 'ico' => 'ico' );
		foreach ( $seed['rows'] as $row ) {
			$type = $row['type'];
			if ( isset( $auto_keys[ $type ] ) && ! isset( $used_keys[ $auto_keys[ $type ] ] ) ) {
				$key = $auto_keys[ $type ];
			} else {
				$key  = str_replace( '-', '_', sanitize_key( remove_accents( $row['label'] ) ) );
				$key  = $key ? $key : 'pole';
				$base = $key;
				$n    = 2;
				while ( isset( $used_keys[ $key ] ) ) {
					$key = $base . '_' . $n;
					$n++;
				}
			}
			$used_keys[ $key ] = true;

			$rows[] = array(
				'type'      => $type,
				'key'       => $key,
				'label'     => $row['label'],
				'options'   => isset( $row['options'] ) ? $row['options'] : '',
				'required'  => empty( $row['required'] ) ? 0 : 1,
				'half'      => empty( $row['half'] ) ? 0 : 1,
				'mode'      => isset( $row['mode'] ) ? $row['mode'] : 'manual',
				'slug'      => isset( $row['slug'] ) ? $row['slug'] : '',
				'filetypes' => implode( ',', $this->builder_file_types() ),
				'maxmb'     => 10,
				'opt1'      => 1,
				'opt2'      => 1,
			);
		}

		update_post_meta( $post_id, '_wkf_fields_def', $rows );
		update_post_meta( $post_id, '_wkf_button', $seed['button'] );
		update_post_meta( $post_id, '_wkf_recipient', get_option( 'admin_email' ) );

		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	public function custom_form_meta_boxes() {
		add_meta_box( 'wkf_form_fields', 'Pole formuláře', array( $this, 'render_fields_meta_box' ), self::CPT_FORM, 'normal', 'high' );
		add_meta_box( 'wkf_form_preview', 'Náhled formuláře', array( $this, 'render_preview_meta_box' ), self::CPT_FORM, 'normal', 'default' );
		add_meta_box( 'wkf_form_config', 'Nastavení formuláře', array( $this, 'render_config_meta_box' ), self::CPT_FORM, 'normal', 'default' );
	}

	public function render_fields_meta_box( $post ) {
		wp_nonce_field( 'wkf_save_form', 'wkf_form_nonce' );
		$rows      = get_post_meta( $post->ID, '_wkf_fields_def', true );
		$rows      = is_array( $rows ) ? $rows : array();
		$types     = $this->builder_field_types();
		$ftypes    = $this->builder_file_types();
		$wp_max_mb = max( 1, (int) floor( wp_max_upload_size() / MB_IN_BYTES ) );
		$settings_url = admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings' );

		if ( 'publish' === $post->post_status ) {
			echo '<p>Shortcode formuláře: <code>[wk_form type="' . esc_html( $post->post_name ) . '"]</code>';
			if ( in_array( $post->post_name, array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ), true ) ) {
				echo ' <em>– tento formulář nahrazuje stejnojmenný vestavěný preset.</em>';
			}
			echo '</p>';
		}

		// Prázdný formulář dostane jeden výchozí řádek – slouží i jako šablona pro klonování.
		if ( empty( $rows ) ) {
			$rows = array( array( 'type' => 'text', 'label' => '', 'options' => '', 'required' => 0, 'half' => 0 ) );
		}
		?>
		<style>
			/* Řádek pole: ikona v levém sloupci, obsah odsazený za ní. */
			#wkf-builder .wkf-def-row { position:relative; border:1px solid #e3e3e5; border-radius:10px; background:#fff; padding:16px 18px 16px 74px; margin-bottom:14px; box-shadow:0 1px 2px rgba(0,0,0,.04); transition:border-color .15s, box-shadow .15s; }
			#wkf-builder .wkf-def-row:hover { border-color:#c8c8cc; box-shadow:0 2px 8px rgba(0,0,0,.07); }
			#wkf-builder .wkf-def-row:focus-within { border-color:#960000; box-shadow:0 2px 10px rgba(150,0,0,.10); }
			#wkf-builder .wkf-def-head { display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; }
			#wkf-builder .wkf-def-head select { min-width:200px; border-radius:6px; }
			#wkf-builder .wkf-def-head label { color:#50575e; }
			#wkf-builder .wkf-def-label { font-size:15px; padding:8px 12px; border-radius:6px; }
			#wkf-builder .wkf-def-label::placeholder { color:#a7aaad; font-weight:400; }
			#wkf-builder .wkf-def-actions { margin-left:auto; display:flex; gap:4px; opacity:.45; transition:opacity .15s; }
			#wkf-builder .wkf-def-row:hover .wkf-def-actions,
			#wkf-builder .wkf-def-row:focus-within .wkf-def-actions { opacity:1; }
			#wkf-builder .wkf-def-actions .button { padding:0 8px; line-height:26px; height:28px; border-radius:6px; }
			#wkf-builder .wkf-def-extra { margin-top:10px; padding:10px 12px; background:#fafafa; border:1px solid #f0f0f1; border-radius:8px; display:flex; align-items:center; gap:16px; flex-wrap:wrap; }
			#wkf-builder .wkf-def-extra[hidden], #wkf-builder [data-x][hidden] { display:none; }
			#wkf-builder .wkf-def-options { margin-top:8px; }
			#wkf-builder .wkf-def-options[hidden] { display:none; }
			#wkf-builder .wkf-def-slug { width:180px; }
			#wkf-builder .wkf-def-maxmb { width:70px; }
			#wkf-builder .wkf-def-is-break { border-left:5px solid #960000; background:#fff8f8; margin-top:24px; }
			#wkf-builder .wkf-def-is-break::before { content:attr(data-step-label); display:block; font-weight:700; color:#960000; margin-bottom:6px; }
			#wkf-builder .wkf-def-pagebreak-opts { margin-top:8px; color:#50575e; }
			#wkf-builder .wkf-def-pagebreak-opts[hidden] { display:none; }
			#wkf-builder .wkf-def-req-wrap[hidden], #wkf-builder .wkf-def-half-wrap[hidden] { display:none; }
			#wkf-builder .wkf-def-icon { position:absolute; left:16px; top:16px; display:inline-flex; width:42px; height:42px; align-items:center; justify-content:center; border-radius:10px; background:rgba(150,0,0,.07); color:#960000; }
			#wkf-builder .wkf-def-icon svg { width:24px; height:24px; display:block; }
			#wkf-builder .wkf-def-adv { margin-top:8px; border-top:1px solid #f0f0f1; padding-top:4px; }
			#wkf-builder .wkf-def-adv[hidden] { display:none; }
			#wkf-builder .wkf-def-adv > summary { cursor:pointer; color:#50575e; font-size:12px; padding:3px 0; list-style:none; display:inline-flex; align-items:center; gap:6px; }
			#wkf-builder .wkf-def-adv > summary::-webkit-details-marker { display:none; }
			#wkf-builder .wkf-def-adv > summary::before { content:'\25B8'; }
			#wkf-builder .wkf-def-adv[open] > summary::before { content:'\25BE'; }
			#wkf-builder .wkf-def-props { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:10px 18px; margin-top:6px; color:#50575e; }
			#wkf-builder .wkf-def-props > [hidden] { display:none; }
			#wkf-builder .wkf-def-props > span { display:flex; flex-direction:column; gap:3px; min-width:0; }
			#wkf-builder .wkf-def-props > span > input,
			#wkf-builder .wkf-def-props > span > select { width:100%; max-width:100%; }
			#wkf-builder .wkf-prop-title { font-size:12px; font-weight:600; color:#1d2327; }
			#wkf-builder .wkf-prop-note { font-size:11px; color:#787c82; }
			#wkf-builder .wkf-def-nums { display:flex; gap:6px; }
			#wkf-builder .wkf-def-nums input { width:100%; min-width:0; }
			@media screen and (max-width:1100px) {
				#wkf-builder .wkf-def-props { grid-template-columns:1fr; }
			}
			#wkf-builder .wkf-def-key { width:150px; font-family:monospace; }
			#wkf-builder .wkf-def-hint, #wkf-builder .wkf-def-placeholder, #wkf-builder .wkf-def-default { width:220px; }
			#wkf-builder .wkf-def-num { width:70px; }
			#wkf-builder .wkf-def-content { margin-top:8px; }
			#wkf-builder .wkf-def-content[hidden] { display:none; }
			#wkf-builder .wkf-def-content textarea { font-family:monospace; font-size:12px; }
			#wkf-builder .wkf-cond-groups { width:100%; margin-top:6px; }
			#wkf-builder .wkf-cond-groups[hidden] { display:none; }
			#wkf-builder .wkf-cond-group { border-left:3px solid #c3c4c7; padding:4px 10px; margin-bottom:6px; }
			#wkf-builder .wkf-cond-or { font-weight:600; color:#960000; margin:2px 0 4px; }
			#wkf-builder .wkf-cond-rule { display:flex; gap:6px; align-items:center; margin-bottom:4px; flex-wrap:wrap; }
			#wkf-builder .wkf-cond-and { min-width:34px; color:#787c82; }
			#wkf-builder .wkf-rule-value { width:170px; }
			#wkf-builder .wkf-rule-value[hidden] { display:none; }
			#wkf-builder .wkf-rule-del { color:#d63638; text-decoration:none; }
			#wkf-builder .wkf-def-cond { margin-top:8px; color:#50575e; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
			#wkf-builder .wkf-def-cond [hidden] { display:none; }
			#wkf-builder .wkf-def-cond-value { width:150px; }
			#wkf-builder .wkf-def-optlist { margin-top:8px; }
			#wkf-builder .wkf-def-optlist[hidden] { display:none; }
			#wkf-builder .wkf-opt { display:flex; align-items:center; gap:8px; margin-bottom:6px; }
			#wkf-builder .wkf-opt-label { flex:1; }
			#wkf-builder .wkf-opt-price { width:110px; }
			#wkf-builder .wkf-opt-price-wrap[hidden] { display:none; }
			#wkf-builder .wkf-def-qty-wrap[hidden] { display:none; }
			#wkf-builder .wkf-def-pricemeta { width:210px; }
			#wkf-builder .wkf-def-pricemeta[hidden] { display:none; }
		</style>
		<div id="wkf-builder"
			data-wpmax="<?php echo esc_attr( $wp_max_mb ); ?>"
			data-settings-url="<?php echo esc_url( $settings_url ); ?>">
			<div id="wkf-builder-rows">
			<?php foreach ( $rows as $row ) :
				$row = wp_parse_args( $row, array( 'mode' => 'manual', 'slug' => '', 'filetypes' => implode( ',', $ftypes ), 'maxmb' => 10, 'opt1' => 1, 'opt2' => 1 ) );
				// Starší dynamické typy převedeme na sjednocené s režimem.
				if ( 'select_zdroj' === $row['type'] || 'checkbox_zdroj' === $row['type'] ) {
					$parsed        = $this->parse_dynamic_source( $row['options'] );
					$row['type']   = 'select_zdroj' === $row['type'] ? 'select' : 'checkbox';
					$row['mode']   = $parsed['source'];
					$row['slug']   = $parsed['source_slug'];
					$row['options'] = '';
				}
				$row_ftypes = array_map( 'trim', explode( ',', $row['filetypes'] ) );
			?>
				<div class="wkf-def-row">
					<div class="wkf-def-head">
						<span class="wkf-def-icon" aria-hidden="true"></span>
						<select name="wkf_def_type[]" class="wkf-def-type">
							<?php foreach ( $types as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $row['type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<label class="wkf-def-req-wrap"><input type="checkbox" name="wkf_def_required[]" value="0" class="wkf-req-cb" <?php checked( ! empty( $row['required'] ) ); ?>> Povinné</label>
						<label class="wkf-def-half-wrap"><input type="checkbox" name="wkf_def_half[]" value="0" class="wkf-half-cb" <?php checked( ! empty( $row['half'] ) ); ?>> Poloviční šířka</label>
						<span class="wkf-def-actions">
							<button type="button" class="button wkf-up" title="Posunout nahoru">↑</button>
							<button type="button" class="button wkf-down" title="Posunout dolů">↓</button>
							<button type="button" class="button wkf-remove" title="Odebrat">✕</button>
						</span>
					</div>
					<input type="text" class="widefat wkf-def-label" name="wkf_def_label[]" placeholder="Popisek pole" value="<?php echo esc_attr( $row['label'] ); ?>">

					<details class="wkf-def-adv">
						<summary>Podrobné nastavení pole</summary>
						<div class="wkf-def-props">
						<span data-x="role">
							<span class="wkf-prop-title">Role pole</span>
							<select name="wkf_def_role[]" class="wkf-def-role">
								<?php foreach ( $this->field_roles() as $role_key => $role_label ) : ?>
									<option value="<?php echo esc_attr( $role_key ); ?>" <?php selected( isset( $row['role'] ) ? $row['role'] : '', $role_key ); ?>><?php echo esc_html( $role_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<span class="wkf-prop-note">Určuje chování: adresa našeptává a ověří v RÚIAN, IČO doplní z ARESu.</span>
						</span>
						<span data-x="key">
							<span class="wkf-prop-title">Klíč pole</span>
							<input type="text" class="wkf-def-key" name="wkf_def_key[]" value="<?php echo esc_attr( isset( $row['key'] ) ? $row['key'] : '' ); ?>" placeholder="doplní se z popisku" pattern="[a-z0-9_]*" title="malá písmena, číslice a podtržítko">
							<span class="wkf-prop-note">Doplňuje se z popisku. Používá se v záznamech, v podmínkách a jako značka <code class="wkf-def-key-tag">{<?php echo esc_html( isset( $row['key'] ) ? $row['key'] : '…' ); ?>}</code> do předmětu a těla e-mailu. Už odeslaným formulářům ho neměňte.</span>
						</span>
						<span data-x="placeholder">
							<span class="wkf-prop-title">Placeholder</span>
							<input type="text" class="wkf-def-placeholder" name="wkf_def_placeholder[]" placeholder="šedý text uvnitř pole" value="<?php echo esc_attr( isset( $row['placeholder'] ) ? $row['placeholder'] : '' ); ?>">
						</span>
						<span data-x="hint">
							<span class="wkf-prop-title">Nápověda pod polem</span>
							<input type="text" class="wkf-def-hint" name="wkf_def_hint[]" placeholder="vysvětlující text pod pole" value="<?php echo esc_attr( isset( $row['hint'] ) ? $row['hint'] : '' ); ?>">
						</span>
						<span data-x="default">
							<span class="wkf-prop-title">Výchozí hodnota</span>
							<input type="text" class="wkf-def-default" name="wkf_def_default[]" placeholder="předvyplněná hodnota" value="<?php echo esc_attr( isset( $row['default'] ) ? $row['default'] : '' ); ?>">
						</span>
						<span data-x="number">
							<span class="wkf-prop-title">Rozsah čísla</span>
							<span class="wkf-def-nums">
								<input type="text" class="wkf-def-num" name="wkf_def_min[]" placeholder="min" value="<?php echo esc_attr( isset( $row['min'] ) ? $row['min'] : '' ); ?>">
								<input type="text" class="wkf-def-num" name="wkf_def_max[]" placeholder="max" value="<?php echo esc_attr( isset( $row['max'] ) ? $row['max'] : '' ); ?>">
								<input type="text" class="wkf-def-num" name="wkf_def_step[]" placeholder="krok" value="<?php echo esc_attr( isset( $row['step'] ) ? $row['step'] : '' ); ?>">
							</span>
						</span>
						</div>
					</details>

					<div data-x="pagebreak" class="wkf-def-pagebreak-opts">
						Tlačítko vpřed (do tohoto kroku): <input type="text" name="wkf_def_btn_next[]" value="<?php echo esc_attr( isset( $row['btn_next'] ) ? $row['btn_next'] : '' ); ?>" placeholder="Pokračovat">
						&nbsp;Tlačítko zpět: <input type="text" name="wkf_def_btn_prev[]" value="<?php echo esc_attr( isset( $row['btn_prev'] ) ? $row['btn_prev'] : '' ); ?>" placeholder="Zpět">
						<label><input type="checkbox" name="wkf_def_hide_prev[]" value="0" class="wkf-hideprev-cb" <?php checked( ! empty( $row['hide_prev'] ) ); ?>> skrýt tlačítko zpět</label>
						<input type="hidden" name="wkf_def_wpf_id[]" value="<?php echo esc_attr( isset( $row['wpf_id'] ) ? $row['wpf_id'] : '' ); ?>">
					</div>
					<div data-x="content" class="wkf-def-content">
						<textarea class="widefat wkf-def-content-html" name="wkf_def_content[]" rows="4" placeholder="HTML obsah bloku – text, obrázek s kótami, odkaz…"><?php echo esc_textarea( isset( $row['content'] ) ? $row['content'] : '' ); ?></textarea>
						<button type="button" class="button wkf-content-media">Vložit obrázek z knihovny médií</button>
					</div>

					<div class="wkf-def-extra">
						<span data-x="source">
							Volby:
							<select name="wkf_def_mode[]" class="wkf-def-mode">
								<option value="manual" <?php selected( $row['mode'], 'manual' ); ?>>ručně zadané</option>
								<option value="taxonomy" <?php selected( $row['mode'], 'taxonomy' ); ?>>dynamicky z taxonomie</option>
								<option value="post_type" <?php selected( $row['mode'], 'post_type' ); ?>>dynamicky z typu příspěvku</option>
							</select>
							<input type="text" class="wkf-def-slug" name="wkf_def_slug[]" placeholder="slug (např. category)" value="<?php echo esc_attr( $row['slug'] ); ?>">
							<?php
							if ( in_array( $row['type'], array( 'select', 'checkbox' ), true ) && 'manual' !== $row['mode'] ) {
								if ( '' === $row['slug'] ) {
									echo '<span style="color:#d63638;font-weight:600;">Zdroj nemá slug – pole se na webu nevykreslí.</span>';
								} else {
									$src_count = count( $this->dynamic_options( array( 'source' => $row['mode'], 'source_slug' => $row['slug'] ) ) );
									echo $src_count
										? '<span style="color:#008a20;">zdroj vrací ' . (int) $src_count . ' položek</span>'
										: '<span style="color:#d63638;font-weight:600;">zdroj „' . esc_html( $row['slug'] ) . '" nevrací žádné položky – pole se na webu nevykreslí.</span>';
								}
							}
							?>
							<label class="wkf-def-priced-wrap"><input type="checkbox" class="wkf-priced-cb" <?php checked( false !== strpos( (string) $row['options'], '|' ) || ! empty( $row['pricemeta'] ) ); ?>> S cenou</label>
							<input type="text" class="wkf-def-pricemeta" name="wkf_def_pricemeta[]" placeholder="meta klíč ceny (např. cena, _price)" value="<?php echo esc_attr( isset( $row['pricemeta'] ) ? $row['pricemeta'] : '' ); ?>" hidden>
							<label class="wkf-def-qty-wrap" <?php echo false === strpos( (string) $row['options'], '|' ) ? 'hidden' : ''; ?>><input type="checkbox" name="wkf_def_qty[]" value="0" class="wkf-qty-cb" <?php checked( ! empty( $row['qty'] ) ); ?>> S počtem kusů</label>
						</span>
						<span data-x="adresa">
							<label><input type="checkbox" name="wkf_def_opt1[]" value="0" class="wkf-opt1-cb" <?php checked( ! empty( $row['opt1'] ) ); ?>> Našeptávat adresy (Mapy.cz)</label>
							<label><input type="checkbox" name="wkf_def_opt2[]" value="0" class="wkf-opt2-cb" <?php checked( ! empty( $row['opt2'] ) ); ?>> Ověřovat v RÚIAN</label>
							<a href="<?php echo esc_url( $settings_url ); ?>" target="_blank">Nastavení API klíčů →</a>
						</span>
						<span data-x="ico">
							<label><input type="checkbox" name="wkf_def_opt1[]" value="0" class="wkf-opt1-cb" <?php checked( ! empty( $row['opt1'] ) ); ?>> Našeptávat a doplňovat z ARES</label>
						</span>
						<span data-x="prefill">
							Předvyplnit:
							<select name="wkf_def_prefill[]" class="wkf-def-prefill">
								<option value="" <?php selected( empty( $row['prefill'] ) ); ?>>– nepředvyplňovat –</option>
								<option value="query" <?php selected( isset( $row['prefill'] ) ? $row['prefill'] : '', 'query' ); ?>>z query parametru URL</option>
								<option value="title" <?php selected( isset( $row['prefill'] ) ? $row['prefill'] : '', 'title' ); ?>>titulkem stránky</option>
							</select>
							<input type="text" class="wkf-def-prefill-param" name="wkf_def_prefill_param[]" placeholder="název parametru (např. from)" value="<?php echo esc_attr( isset( $row['prefill_param'] ) ? $row['prefill_param'] : '' ); ?>" <?php echo isset( $row['prefill'] ) && 'query' === $row['prefill'] ? '' : 'hidden'; ?>>
						</span>
						<span data-x="choice">
							Výběr:
							<select name="wkf_def_choice[]" class="wkf-def-choice">
								<option value="multi" <?php selected( isset( $row['choice'] ) ? $row['choice'] : 'multi', 'multi' ); ?>>více možností (zaškrtávací)</option>
								<option value="single" <?php selected( isset( $row['choice'] ) ? $row['choice'] : '', 'single' ); ?>>jedna možnost (přepínač)</option>
							</select>
							Zobrazení:
							<select name="wkf_def_layout[]" class="wkf-def-layout">
								<option value="vertical" <?php selected( isset( $row['layout'] ) ? $row['layout'] : 'vertical', 'vertical' ); ?>>svisle</option>
								<option value="horizontal" <?php selected( isset( $row['layout'] ) ? $row['layout'] : '', 'horizontal' ); ?>>vodorovně</option>
							</select>
						</span>
						<span data-x="vop">
							Stránka s podmínkami:
							<select name="wkf_def_voppage[]" class="wkf-def-voppage">
								<option value="0">– vyberte stránku –</option>
								<?php foreach ( get_pages( array( 'post_status' => 'publish' ) ) as $vop_page ) : ?>
									<option value="<?php echo (int) $vop_page->ID; ?>" <?php selected( isset( $row['voppage'] ) ? (int) $row['voppage'] : 0, $vop_page->ID ); ?>><?php echo esc_html( $vop_page->post_title ); ?></option>
								<?php endforeach; ?>
							</select>
						</span>
						<span data-x="file">
							Povolené typy:
							<?php foreach ( $ftypes as $ext ) : ?>
								<label><input type="checkbox" class="wkf-ftype-cb" value="<?php echo esc_attr( $ext ); ?>" <?php checked( in_array( $ext, $row_ftypes, true ) ); ?>> .<?php echo esc_html( $ext ); ?></label>
							<?php endforeach; ?>
							<input type="hidden" name="wkf_def_filetypes[]" class="wkf-def-filetypes" value="<?php echo esc_attr( $row['filetypes'] ); ?>">
							&nbsp;Max. <input type="number" class="wkf-def-maxmb" name="wkf_def_maxmb[]" min="1" max="<?php echo esc_attr( $wp_max_mb ); ?>" value="<?php echo esc_attr( min( (int) $row['maxmb'], $wp_max_mb ) ); ?>"> MB
							<span class="description">(limit serveru <?php echo esc_html( $wp_max_mb ); ?> MB)</span>
							&nbsp;Počet souborů: <input type="number" class="wkf-def-maxmb" name="wkf_def_maxfiles[]" min="1" max="10" value="<?php echo esc_attr( isset( $row['maxfiles'] ) ? max( 1, (int) $row['maxfiles'] ) : 1 ); ?>">
						</span>
					</div>

					<textarea class="widefat wkf-def-options" rows="2" name="wkf_def_options[]" placeholder="Volby – jedna na řádek"><?php echo esc_textarea( isset( $row['options'] ) ? $row['options'] : '' ); ?></textarea>

					<div class="wkf-def-optlist" hidden>
						<div class="wkf-optlist-rows"></div>
						<button type="button" class="button wkf-opt-add">+ přidat volbu</button>
					</div>

					<?php
					$row_rules = isset( $row['cond_rules'] ) && is_array( $row['cond_rules'] ) ? $row['cond_rules'] : array();
					if ( ! $row_rules && ! empty( $row['cond_field'] ) ) {
						$row_rules = array( array( array( 'field' => $row['cond_field'], 'op' => isset( $row['cond_op'] ) && 'not_empty' === $row['cond_op'] ? 'not_empty' : 'eq', 'value' => isset( $row['cond_value'] ) ? $row['cond_value'] : '' ) ) );
					}
					$row_mode = $row_rules ? ( isset( $row['cond_mode'] ) && 'hide' === $row['cond_mode'] ? 'hide' : 'show' ) : '';
					?>
					<div class="wkf-def-cond">
						<select name="wkf_def_cond_mode[]" class="wkf-def-cond-mode">
							<option value="" <?php selected( $row_mode, '' ); ?>>Zobrazit vždy</option>
							<option value="show" <?php selected( $row_mode, 'show' ); ?>>Zobrazit, když…</option>
							<option value="hide" <?php selected( $row_mode, 'hide' ); ?>>Skrýt, když…</option>
						</select>
						<textarea class="wkf-def-cond-rules" name="wkf_def_cond_rules[]" hidden><?php echo esc_textarea( wp_json_encode( $row_rules, JSON_UNESCAPED_UNICODE ) ); ?></textarea>
						<div class="wkf-cond-groups" <?php echo $row_mode ? '' : 'hidden'; ?>></div>
						<datalist class="wkf-cond-datalist"></datalist>
					</div>
				</div>
			<?php endforeach; ?>
			</div>
			<p><button type="button" class="button button-secondary" id="wkf-add-row">+ Přidat pole</button></p>
			<p class="description">První pole typu E-mail, Telefon, Text, Adresa a IČO dostane automatický klíč (email, telefon, jmeno, adresa, ico) pro notifikace, doplňování a zástupné značky v automatické odpovědi. U voleb lze zaškrtnout „S cenou" – ručně zadané volby pak mají popisek a cenu, u dynamických z typu příspěvku se cena načítá z meta pole (např. <code>cena</code> nebo <code>_price</code> u WooCommerce). Formulář ceny zobrazí, s volbou „S počtem kusů" nabídne množství, sečte orientační celkovou cenu a uvede ji v notifikaci i záznamu.</p>
		</div>

		<script>
		(function () {
			var builder = document.getElementById('wkf-builder');
			var container = document.getElementById('wkf-builder-rows');
			var rowHtml = null;

			function optRowHtml(label, price) {
				return '<div class="wkf-opt">'
					+ '<input type="text" class="wkf-opt-label" placeholder="Popisek volby" value="' + (label || '').replace(/"/g, '&quot;') + '">'
					+ '<span class="wkf-opt-price-wrap"><input type="number" class="wkf-opt-price" placeholder="Cena" min="0" step="0.01" value="' + (price || '') + '"> Kč</span> '
					+ '<button type="button" class="button wkf-opt-del">✕</button>'
					+ '</div>';
			}

			// Ceníkové řádky <-> interní zápis „Popisek | cena" v textarei.
			function buildOptList(row) {
				var textarea = row.querySelector('.wkf-def-options');
				var holder = row.querySelector('.wkf-optlist-rows');
				holder.innerHTML = '';
				textarea.value.split('\n').forEach(function (line) {
					line = line.trim();
					if (!line) { return; }
					var parts = line.split('|');
					holder.insertAdjacentHTML('beforeend', optRowHtml(parts[0].trim(), (parts[1] || '').trim().replace(',', '.').replace(/\s/g, '')));
				});
				if (!holder.children.length) {
					holder.insertAdjacentHTML('beforeend', optRowHtml('', ''));
				}
			}

			function syncOptions(row) {
				var priced = row.querySelector('.wkf-priced-cb').checked;
				var lines = [];
				row.querySelectorAll('.wkf-opt').forEach(function (opt) {
					var label = opt.querySelector('.wkf-opt-label').value.trim();
					var price = opt.querySelector('.wkf-opt-price').value.trim();
					if (label) {
						lines.push(priced && price ? label + ' | ' + price : label);
					}
				});
				row.querySelector('.wkf-def-options').value = lines.join('\n');
			}

			// Ikony typu pole. Jeden tvar na typ, at je rádek poznat na první pohled.
			var ICON_PATHS = {
				text:      '<path d="M4 7h16M4 12h10"/>',
				email:     '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
				tel:       '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a1 1 0 0 1-1 1A16 16 0 0 1 4 5a1 1 0 0 1 1-1z"/>',
				textarea:  '<path d="M4 6h16M4 11h16M4 16h10"/>',
				adresa:    '<path d="M12 21s7-6 7-11a7 7 0 1 0-14 0c0 5 7 11 7 11z"/><circle cx="12" cy="10" r="2.5"/>',
				ico:       '<path d="M4 20V7l7-3 7 3v13"/><path d="M9 20v-5h6v5"/><path d="M4 20h16"/>',
				number:    '<path d="M6 4v16M14 4v16M3 9h18M3 15h18"/>',
				date:      '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
				url:       '<path d="M10 13a4 4 0 0 0 6 .5l2-2a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 11a4 4 0 0 0-6-.5l-2 2A4 4 0 0 0 11.7 18l1-1"/>',
				select:    '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="m8 11 3 3 3-3"/>',
				checkbox:  '<rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="13" width="8" height="8" rx="2"/><path d="m5 7 1.5 1.5L9 5"/>',
				file:      '<path d="M14 3v5h5"/><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>',
				hidden:    '<path d="M3 3l18 18"/><path d="M10.6 6.2A9 9 0 0 1 21 12a15 15 0 0 1-3.1 3.9M6.6 6.7A15 15 0 0 0 3 12a9 9 0 0 0 11.5 5.3"/>',
				vop:       '<path d="M9 12l2 2 4-4"/><path d="M5 4h14v16H5z"/>',
				heading:   '<path d="M6 4v16M18 4v16M6 12h12"/>',
				content:   '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m4 19 5-5 4 4 3-3 4 4"/>',
				pagebreak: '<path d="M4 8V5h16v3M4 16v3h16v-3"/><path d="M2 12h20" stroke-dasharray="3 3"/>'
			};

			function fieldIcon(type) {
				var inner = ICON_PATHS[type] || ICON_PATHS.text;
				return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' + inner + '</svg>';
			}

			// Klíč z popisku: bez diakritiky, malými písmeny, podtržítka místo mezer.
			function keyFromLabel(label) {
				return label
					.normalize('NFD').replace(/[\u0300-\u036f]/g, '')
					.toLowerCase()
					.replace(/[^a-z0-9]+/g, '_')
					.replace(/^_+|_+$/g, '')
					.slice(0, 32);
			}

			function refreshRow(row) {
				var type = row.querySelector('.wkf-def-type').value;
				var extra = row.querySelector('.wkf-def-extra');
				var options = row.querySelector('.wkf-def-options');
				var mode = row.querySelector('.wkf-def-mode').value;
				var pricedCb = row.querySelector('.wkf-priced-cb');
				var optlist = row.querySelector('.wkf-def-optlist');

				var inputTypes = ['text', 'email', 'tel', 'textarea', 'adresa', 'ico', 'number', 'date', 'url', 'select', 'checkbox', 'file', 'hidden', 'vop'];
				var textLike = ['text', 'email', 'tel', 'textarea', 'adresa', 'ico', 'number', 'url'];
				row.querySelectorAll('[data-x]').forEach(function (block) {
					var x = block.getAttribute('data-x');
					block.hidden = !(
						(x === 'source' && (type === 'select' || type === 'checkbox')) ||
						(x === 'choice' && type === 'checkbox') ||
						(x === 'prefill' && type === 'text') ||
						(x === 'adresa' && type === 'adresa') ||
						(x === 'ico' && type === 'ico') ||
						(x === 'vop' && type === 'vop') ||
						(x === 'file' && type === 'file') ||
						(x === 'key' && inputTypes.indexOf(type) !== -1) ||
						(x === 'role' && ['text', 'email', 'tel', 'textarea', 'adresa', 'ico'].indexOf(type) !== -1) ||
						(x === 'hint' && inputTypes.indexOf(type) !== -1 && type !== 'hidden') ||
						(x === 'placeholder' && textLike.indexOf(type) !== -1) ||
						(x === 'default' && (textLike.indexOf(type) !== -1 || ['select', 'checkbox', 'hidden', 'date'].indexOf(type) !== -1)) ||
						(x === 'number' && type === 'number') ||
						(x === 'content' && type === 'content') ||
						(x === 'pagebreak' && type === 'pagebreak')
					);
				});
				row.classList.toggle('wkf-def-is-break', type === 'pagebreak');
				// Zlom kroku nemá povinnost ani šířku – volby se skryjí a odškrtnou.
				var isBreak = type === 'pagebreak';
				['.wkf-def-req-wrap', '.wkf-def-half-wrap'].forEach(function (sel) {
					var wrap = row.querySelector(sel);
					if (wrap) {
						wrap.hidden = isBreak;
						if (isBreak) {
							wrap.querySelector('input').checked = false;
						}
					}
				});
				var icon = row.querySelector('.wkf-def-icon');
				if (icon) { icon.innerHTML = fieldIcon(type); }
				var adv = row.querySelector('.wkf-def-adv');
				if (adv) { adv.hidden = !row.querySelector('.wkf-def-props > [data-x]:not([hidden])'); }
				extra.hidden = !row.querySelector('.wkf-def-extra [data-x]:not([hidden])');
				row.querySelector('.wkf-def-label').placeholder = type === 'content' ? 'Interní název bloku (nezobrazuje se)' : (type === 'pagebreak' ? 'Nadpis nového kroku (nepovinný)' : 'Popisek pole');
				row.querySelector('.wkf-def-default').placeholder = (type === 'select' || type === 'checkbox') ? 'předvybraná volba (více oddělte čárkou)' : 'výchozí hodnota';

				var choiceField = type === 'select' || type === 'checkbox';
				var manualChoices = choiceField && mode === 'manual';
				var dynamicPosts = choiceField && mode === 'post_type';
				row.querySelector('.wkf-def-slug').hidden = !(choiceField && mode !== 'manual');
				row.querySelector('.wkf-def-priced-wrap').hidden = !(manualChoices || dynamicPosts);

				// Volby se zadávají vždy po řádcích; textarea je jen interní úložiště.
				options.hidden = true;
				optlist.hidden = !manualChoices;
				if (manualChoices && !row.querySelector('.wkf-opt')) {
					buildOptList(row);
				}
				var priced = (manualChoices || dynamicPosts) && pricedCb.checked;
				row.querySelectorAll('.wkf-opt-price-wrap').forEach(function (wrap) {
					wrap.hidden = !(manualChoices && priced);
				});
				row.querySelector('.wkf-def-pricemeta').hidden = !(dynamicPosts && priced);
				row.querySelector('.wkf-def-qty-wrap').hidden = !priced;

				// Synchronizace zaškrtnutých typů souborů do skrytého pole.
				var hiddenTypes = row.querySelector('.wkf-def-filetypes');
				var checked = [];
				row.querySelectorAll('.wkf-ftype-cb:checked').forEach(function (cb) { checked.push(cb.value); });
				hiddenTypes.value = checked.join(',');
			}

			// Checkboxy nesou index svého řádku, aby se po odeslání správně spárovaly.
			function reindex() {
				Array.prototype.forEach.call(container.querySelectorAll('.wkf-def-row'), function (row, i) {
					['wkf-req-cb', 'wkf-half-cb', 'wkf-opt1-cb', 'wkf-opt2-cb', 'wkf-qty-cb', 'wkf-hideprev-cb'].forEach(function (cls) {
						row.querySelectorAll('.' + cls).forEach(function (cb) { cb.value = i; });
					});
					refreshRow(row);
				});
				// Číslování kroků u zlomů, ať je v dlouhém formuláři vidět struktura.
				var stepNo = 1;
				container.querySelectorAll('.wkf-def-row').forEach(function (row) {
					if (row.classList.contains('wkf-def-is-break')) {
						stepNo++;
						row.setAttribute('data-step-label', 'Krok ' + stepNo + ' začíná zde');
					}
				});
				if (window.wkfSchedulePreview) {
					window.wkfSchedulePreview();
				}
			}

			document.getElementById('wkf-add-row').addEventListener('click', function () {
				if (rowHtml === null) {
					return;
				}
				var wrapper = document.createElement('div');
				wrapper.innerHTML = rowHtml;
				var row = wrapper.firstElementChild;
				row.querySelectorAll('input[type="text"], textarea').forEach(function (el) { el.value = ''; });
				row.querySelectorAll('input[type="checkbox"]').forEach(function (cb) { cb.checked = cb.classList.contains('wkf-opt1-cb') || cb.classList.contains('wkf-opt2-cb') || cb.classList.contains('wkf-ftype-cb'); });
				row.querySelector('.wkf-optlist-rows').innerHTML = '';
				var newKey = row.querySelector('.wkf-def-key');
				newKey.value = '';
				delete newKey.dataset.manual;
				row.querySelector('.wkf-def-key-tag').textContent = '{…}';
				row.querySelector('.wkf-def-content-html').value = '';
				row.querySelector('.wkf-def-cond-rules').value = '[]';
				row.querySelector('.wkf-def-cond-mode').value = '';
				row.querySelector('.wkf-cond-groups').innerHTML = '';
				row.querySelector('.wkf-cond-groups').hidden = true;
				row.querySelector('.wkf-def-type').value = 'text';
				row.querySelector('.wkf-def-mode').value = 'manual';
				row.querySelector('.wkf-def-maxmb').value = '10';
				container.appendChild(row);
				reindex();
			});

			builder.addEventListener('click', function (e) {
				var row = e.target.closest('.wkf-def-row');
				if (!row) { return; }
				if (e.target.classList.contains('wkf-opt-add')) {
					row.querySelector('.wkf-optlist-rows').insertAdjacentHTML('beforeend', optRowHtml('', ''));
					return;
				}
				if (e.target.classList.contains('wkf-opt-del')) {
					e.target.closest('.wkf-opt').remove();
					syncOptions(row);
					reindex();
					return;
				}
				if (e.target.classList.contains('wkf-remove')) {
					row.remove();
				} else if (e.target.classList.contains('wkf-up') && row.previousElementSibling) {
					container.insertBefore(row, row.previousElementSibling);
				} else if (e.target.classList.contains('wkf-down') && row.nextElementSibling) {
					container.insertBefore(row.nextElementSibling, row);
				} else {
					return;
				}
				reindex();
			});

			builder.addEventListener('change', function (e) {
				var row = e.target.closest('.wkf-def-row');
				if (row && e.target.classList.contains('wkf-priced-cb')) {
					syncOptions(row); // ceny se do úložiště zapisují jen v režimu S cenou
				}
				if (row) {
					var condMode = row.querySelector('.wkf-def-cond-mode');
					if (condMode && e.target === condMode) {
						var groupsBox = row.querySelector('.wkf-cond-groups');
						groupsBox.hidden = condMode.value === '';
						if (condMode.value === '') {
							row.querySelector('.wkf-def-cond-rules').value = '[]';
							groupsBox.innerHTML = '';
						} else if (!groupsBox.querySelector('.wkf-cond-rule')) {
							setRules(row, [[{ field: '', op: 'eq', value: '' }]]);
						}
					}
					if (e.target.closest('.wkf-cond-groups')) {
						serializeRules(row);
						if (e.target.classList.contains('wkf-rule-field') || e.target.classList.contains('wkf-rule-op')) {
							renderRules(row, getRules(row));
						}
					}
					var prefillSel = row.querySelector('.wkf-def-prefill');
					if (prefillSel) {
						row.querySelector('.wkf-def-prefill-param').hidden = prefillSel.value !== 'query';
					}
				}
				reindex();
			});
			builder.addEventListener('input', function (e) {
				var opt = e.target.closest('.wkf-opt');
				if (opt) {
					syncOptions(e.target.closest('.wkf-def-row'));
				}
				if (window.wkfSchedulePreview) {
					window.wkfSchedulePreview();
				}
			});

			// Našeptávání hodnot podmínky: volby řídicího pole do datalistu.
			var condNonce = '<?php echo esc_js( wp_create_nonce( 'wkf_preview' ) ); ?>';

			var condOps = <?php echo wp_json_encode( $this->cond_operators(), JSON_UNESCAPED_UNICODE ); ?>;
			var noValueOps = ['empty', 'not_empty'];

			function findRowByKey(key) {
				var found = null;
				container.querySelectorAll('.wkf-def-row').forEach(function (row) {
					if (!found && row.querySelector('.wkf-def-key').value.trim() === key) {
						found = row;
					}
				});
				return found;
			}

			// Seznam polí, na která lze podmínku navázat (vše kromě aktuálního, nadpisů, obsahu a souborů).
			function controllerOptions(currentRow) {
				var list = [];
				container.querySelectorAll('.wkf-def-row').forEach(function (row) {
					var key = row.querySelector('.wkf-def-key').value.trim();
					var type = row.querySelector('.wkf-def-type').value;
					if (row === currentRow || !key || ['heading', 'content', 'file', 'vop'].indexOf(type) !== -1) {
						return;
					}
					list.push({ key: key, label: row.querySelector('.wkf-def-label').value.trim() || key });
				});
				return list;
			}

			function getRules(row) {
				try {
					var parsed = JSON.parse(row.querySelector('.wkf-def-cond-rules').value || '[]');
					return Array.isArray(parsed) ? parsed : [];
				} catch (err) {
					return [];
				}
			}

			function setRules(row, groups) {
				row.querySelector('.wkf-def-cond-rules').value = JSON.stringify(groups);
				renderRules(row, groups);
			}

			function serializeRules(row) {
				var groups = [];
				row.querySelectorAll('.wkf-cond-group').forEach(function (g) {
					var rules = [];
					g.querySelectorAll('.wkf-cond-rule').forEach(function (r) {
						rules.push({
							field: r.querySelector('.wkf-rule-field').value,
							op: r.querySelector('.wkf-rule-op').value,
							value: r.querySelector('.wkf-rule-value').value
						});
					});
					if (rules.length) {
						groups.push(rules);
					}
				});
				row.querySelector('.wkf-def-cond-rules').value = JSON.stringify(groups);
			}

			function renderRules(row, groups) {
				var box = row.querySelector('.wkf-cond-groups');
				var controllers = controllerOptions(row);
				var html = '';
				groups.forEach(function (group, gi) {
					html += '<div class="wkf-cond-group">' + (gi > 0 ? '<div class="wkf-cond-or">NEBO</div>' : '');
					group.forEach(function (rule, ri) {
						html += '<div class="wkf-cond-rule">' + (ri > 0 ? '<span class="wkf-cond-and">a</span>' : '<span class="wkf-cond-and">když</span>');
						html += '<select class="wkf-rule-field"><option value="">– pole –</option>';
						controllers.forEach(function (c) {
							html += '<option value="' + c.key + '"' + (c.key === rule.field ? ' selected' : '') + '>' + c.label.replace(/</g, '&lt;') + '</option>';
						});
						html += '</select><select class="wkf-rule-op">';
						Object.keys(condOps).forEach(function (op) {
							html += '<option value="' + op + '"' + (op === rule.op ? ' selected' : '') + '>' + condOps[op] + '</option>';
						});
						html += '</select>';
						html += '<input type="text" class="wkf-rule-value" placeholder="hodnota" value="' + String(rule.value || '').replace(/"/g, '&quot;') + '"' + (noValueOps.indexOf(rule.op) !== -1 ? ' hidden' : '') + '>';
						html += '<button type="button" class="button-link wkf-rule-del" title="Odebrat pravidlo">✕</button>';
						html += '</div>';
					});
					html += '<button type="button" class="button button-small wkf-rule-add">+ a další pravidlo</button></div>';
				});
				html += '<button type="button" class="button button-small wkf-group-add">+ NEBO skupina</button>';
				box.innerHTML = html;
			}

			// Našeptávání hodnot podle voleb řídicího pole (ruční z builderu, dynamické ze serveru).
			var condNonce = '<?php echo esc_js( wp_create_nonce( 'wkf_preview' ) ); ?>';
			function updateRuleDatalist(row, ruleEl) {
				var fieldKey = ruleEl.querySelector('.wkf-rule-field').value;
				var valueInput = ruleEl.querySelector('.wkf-rule-value');
				var datalist = row.querySelector('.wkf-cond-datalist');
				var listId = 'wkf-cond-dl-' + Array.prototype.indexOf.call(container.children, row);
				datalist.id = listId;
				valueInput.setAttribute('list', listId);
				datalist.innerHTML = '';
				var controller = findRowByKey(fieldKey);
				if (!controller) { return; }
				var type = controller.querySelector('.wkf-def-type').value;
				var mode = controller.querySelector('.wkf-def-mode').value;
				if (type !== 'select' && type !== 'checkbox') { return; }
				if (mode === 'manual') {
					var html = '';
					controller.querySelector('.wkf-def-options').value.split('\n').forEach(function (line) {
						var label = line.split('|')[0].trim();
						if (label) { html += '<option value="' + label.replace(/"/g, '&quot;') + '"></option>'; }
					});
					datalist.innerHTML = html;
					return;
				}
				var data = new FormData();
				data.append('action', 'wkf_cond_options');
				data.append('nonce', condNonce);
				data.append('source', mode);
				data.append('slug', controller.querySelector('.wkf-def-slug').value);
				fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: data })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data) {
							datalist.innerHTML = json.data.items.map(function (item) {
								return '<option value="' + item.replace(/"/g, '&quot;') + '"></option>';
							}).join('');
						}
					})
					.catch(function () {});
			}

			builder.addEventListener('click', function (e) {
				var row = e.target.closest('.wkf-def-row');
				if (!row) { return; }
				if (e.target.classList.contains('wkf-rule-add') || e.target.classList.contains('wkf-group-add') || e.target.classList.contains('wkf-rule-del')) {
					serializeRules(row);
					var groups = getRules(row);
					if (e.target.classList.contains('wkf-group-add')) {
						groups.push([{ field: '', op: 'eq', value: '' }]);
					} else if (e.target.classList.contains('wkf-rule-add')) {
						var gi = Array.prototype.indexOf.call(row.querySelectorAll('.wkf-cond-group'), e.target.closest('.wkf-cond-group'));
						groups[gi].push({ field: '', op: 'eq', value: '' });
					} else {
						var ruleEl = e.target.closest('.wkf-cond-rule');
						var gIdx = Array.prototype.indexOf.call(row.querySelectorAll('.wkf-cond-group'), ruleEl.closest('.wkf-cond-group'));
						var rIdx = Array.prototype.indexOf.call(ruleEl.closest('.wkf-cond-group').querySelectorAll('.wkf-cond-rule'), ruleEl);
						groups[gIdx].splice(rIdx, 1);
						groups = groups.filter(function (g) { return g.length; });
					}
					setRules(row, groups);
					if (window.wkfSchedulePreview) { window.wkfSchedulePreview(); }
					return;
				}
				if (e.target.classList.contains('wkf-content-media') && window.wp && wp.media) {
					var frame = wp.media({ title: 'Vybrat obrázek', multiple: false, library: { type: 'image' } });
					frame.on('select', function () {
						var att = frame.state().get('selection').first().toJSON();
						var ta = row.querySelector('.wkf-def-content-html');
						ta.value += (ta.value ? '\n' : '') + '<img src="' + att.url + '" alt="' + (att.alt || '').replace(/"/g, '&quot;') + '" style="max-width:100%;height:auto;">';
						if (window.wkfSchedulePreview) { window.wkfSchedulePreview(); }
					});
					frame.open();
				}
			});
			builder.addEventListener('focusin', function (e) {
				if (e.target.classList.contains('wkf-rule-value')) {
					updateRuleDatalist(e.target.closest('.wkf-def-row'), e.target.closest('.wkf-cond-rule'));
				}
			});
			// Kontrola kolize klíčů při ruční úpravě.
			// Popisek doplňuje klíč, dokud ho někdo nepřepíše ručně.
			builder.addEventListener('input', function (e) {
				if (!e.target.classList.contains('wkf-def-label')) { return; }
				var row = e.target.closest('.wkf-def-row');
				var keyInput = row.querySelector('.wkf-def-key');
				if (!keyInput || keyInput.dataset.manual === '1') { return; }
				keyInput.value = keyFromLabel(e.target.value);
				var tag = row.querySelector('.wkf-def-key-tag');
				if (tag) { tag.textContent = '{' + (keyInput.value || '…') + '}'; }
			});

			builder.addEventListener('input', function (e) {
				if (!e.target.classList.contains('wkf-def-key')) { return; }
				e.target.dataset.manual = '1';
				var val = e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_');
				e.target.value = val;
				var dup = 0;
				container.querySelectorAll('.wkf-def-key').forEach(function (k) { if (k.value === val && val) { dup++; } });
				e.target.style.borderColor = dup > 1 ? '#d63638' : '';
				e.target.title = dup > 1 ? 'Tento klíč už jiné pole používá' : '';
				var tag = e.target.closest('.wkf-def-row').querySelector('.wkf-def-key-tag');
				if (tag) { tag.textContent = '{' + (val || '…') + '}'; }
			});

			// Šablona nového řádku = kopie prvního řádku (server ho vykreslí vždy).
			var firstRow = container.querySelector('.wkf-def-row');
			if (firstRow) {
				rowHtml = firstRow.outerHTML;
			}
			// Už uložený klíč se z popisku nepřepisuje – vážou se na něj záznamy,
			// podmínky i značky v e-mailech.
			container.querySelectorAll('.wkf-def-key').forEach(function (k) {
				if (k.value) { k.dataset.manual = '1'; }
			});
			container.querySelectorAll('.wkf-def-row').forEach(function (row) {
				var type = row.querySelector('.wkf-def-type').value;
				var mode = row.querySelector('.wkf-def-mode').value;
				if ((type === 'select' || type === 'checkbox') && mode === 'manual') {
					buildOptList(row);
				}
				var rules = getRules(row);
				if (rules.length) {
					renderRules(row, rules);
				}
			});
			reindex();
		})();
		</script>
		<?php
	}

	/** Živý náhled formuláře (AJAX). */
	public function render_preview_meta_box( $post ) {
		?>
		<div id="wkf-preview-box"><p class="description">Náhled se načte po úpravě polí…</p></div>
		<script>
		(function () {
			var timer = null;

			window.wkfSchedulePreview = function () {
				if (timer) { clearTimeout(timer); }
				timer = setTimeout(loadPreview, 500);
			};

			function loadPreview() {
				var box = document.getElementById('wkf-preview-box');
				var data = new FormData();
				data.append('action', 'wkf_preview_form');
				data.append('nonce', '<?php echo esc_js( wp_create_nonce( 'wkf_preview' ) ); ?>');

				var builder = document.getElementById('wkf-builder');
				if (!builder) { return; }
				var columns = <?php echo wp_json_encode( $this->builder_row_columns() ); ?>;
				builder.querySelectorAll('.wkf-def-row').forEach(function (row) {
					columns.forEach(function (col) {
						var el = row.querySelector('[name="wkf_def_' + col + '[]"]');
						data.append('wkf_def_' + col + '[]', el ? el.value : '');
					});
					['required', 'half', 'qty', 'opt1', 'opt2'].forEach(function (flag) {
						row.querySelectorAll('[name="wkf_def_' + flag + '[]"]:checked').forEach(function (cb) {
							data.append('wkf_def_' + flag + '[]', cb.value);
						});
					});
				});
				var buttonField = document.querySelector('[name="wkf_f_button"]');
				data.append('wkf_button', buttonField ? buttonField.value : '');

				fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: data })
					.then(function (r) { return r.json(); })
					.then(function (json) {
						if (json && json.success && json.data) {
							box.innerHTML = json.data.html;
						}
					})
					.catch(function () {});
			}

			window.wkfSchedulePreview();
		})();
		</script>
		<style>
			#wkf-preview-box { background:#f6f7f7; border:1px dashed #c3c4c7; border-radius:6px; padding:20px; }
			#wkf-preview-box .wkf-form { pointer-events:none; max-width:680px; }
			#wkf-preview-box .wkf-form input[type="text"],
			#wkf-preview-box .wkf-form input[type="email"],
			#wkf-preview-box .wkf-form input[type="tel"],
			#wkf-preview-box .wkf-form select,
			#wkf-preview-box .wkf-form textarea { width:100% !important; max-width:100% !important; box-sizing:border-box; }
			#wkf-preview-box .wkf-form .wkf-field { margin-bottom:14px; }
		</style>
		<?php
	}

	public function render_config_meta_box( $post ) {
		$pages     = get_pages( array( 'post_status' => 'publish' ) );
		$recipient = get_post_meta( $post->ID, '_wkf_recipient', true );
		$thankyou  = (int) get_post_meta( $post->ID, '_wkf_thankyou', true );
		$button    = get_post_meta( $post->ID, '_wkf_button', true );
		$ar_on     = (int) get_post_meta( $post->ID, '_wkf_ar_enabled', true );
		$ar_subj   = get_post_meta( $post->ID, '_wkf_ar_subject', true );
		$ar_body   = get_post_meta( $post->ID, '_wkf_ar_body', true );
		$legacy_wpf = get_post_meta( $post->ID, '_wkf_legacy_wpforms', true );
		$legacy_cf7 = get_post_meta( $post->ID, '_wkf_legacy_cf7', true );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="wkf_f_legacy_wpf">Převzít shortcody WPForms</label></th>
				<td><input type="text" id="wkf_f_legacy_wpf" class="regular-text" name="wkf_f_legacy_wpf" value="<?php echo esc_attr( $legacy_wpf ); ?>" placeholder="např. 20469, 21608">
				<p class="description">ID starých WPForms formulářů oddělená čárkou. Shortcody <code>[wpforms id="..."]</code> s těmito ID pak vykreslí tento formulář – obsah stránek není třeba upravovat. Aktivuje se po deaktivaci pluginu WPForms.</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_legacy_cf7">Převzít shortcody Contact Form 7</label></th>
				<td><input type="text" id="wkf_f_legacy_cf7" class="regular-text" name="wkf_f_legacy_cf7" value="<?php echo esc_attr( $legacy_cf7 ); ?>" placeholder="např. 123 nebo a4b8c2f">
				<p class="description">ID formulářů CF7 oddělená čárkou (novější CF7 používá i písmenné hashe – zkopírujte hodnotu <code>id</code> ze shortcodu). Aktivuje se po deaktivaci pluginu Contact Form 7.</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_recipient">Příjemce notifikace</label></th>
				<td><input type="text" id="wkf_f_recipient" class="regular-text" name="wkf_f_recipient" value="<?php echo esc_attr( $recipient ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
				<p class="description">Více adres oddělte čárkou. Prázdné = e-mail správce webu.</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_button">Text tlačítka</label></th>
				<td><input type="text" id="wkf_f_button" class="regular-text" name="wkf_f_button" value="<?php echo esc_attr( $button ); ?>" placeholder="Odeslat"></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_subject">Předmět notifikace</label></th>
				<td><input type="text" id="wkf_f_subject" class="large-text" name="wkf_f_subject" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_subject', true ) ); ?>" placeholder="<?php echo esc_attr( $post->post_title . ' - formulář | {page_title}' ); ?>">
				<p class="description">Značky: <code>{form_name}</code>, <code>{page_title}</code>, <code>{page_url}</code> a klíče polí, např. <code>{jmeno}</code>. Prázdné = výchozí tvar.</p></td>
			</tr>
			<tr>
				<th scope="row">Odesílatel notifikace</th>
				<td><input type="text" name="wkf_f_from_name" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_from_name', true ) ); ?>" placeholder="jméno (prázdné = globální)">
				&nbsp;<input type="email" name="wkf_f_from_email" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_from_email', true ) ); ?>" placeholder="e-mail (prázdné = globální)">
				&nbsp;Reply-To z pole: <select name="wkf_f_replyto">
					<option value="">– role E-mail odesílatele –</option>
					<?php
					$def_rows = get_post_meta( $post->ID, '_wkf_fields_def', true );
					$replyto  = get_post_meta( $post->ID, '_wkf_replyto', true );
					foreach ( is_array( $def_rows ) ? $def_rows : array() as $r ) {
						if ( ! empty( $r['key'] ) && in_array( $r['type'], array( 'email', 'text' ), true ) ) {
							echo '<option value="' . esc_attr( $r['key'] ) . '" ' . selected( $replyto, $r['key'], false ) . '>' . esc_html( $r['label'] ) . '</option>';
						}
					}
					?>
				</select></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_confirm">Potvrzovací hláška</label></th>
				<td><textarea id="wkf_f_confirm" class="large-text" rows="3" name="wkf_f_confirm" placeholder="Děkujeme, formulář byl úspěšně odeslán."><?php echo esc_textarea( get_post_meta( $post->ID, '_wkf_confirm', true ) ); ?></textarea>
				<p class="description">Zobrazí se po odeslání (pokud není nastavena děkovací stránka). Jednoduché HTML a značky polí jsou povoleny.</p></td>
			</tr>
			<tr>
				<th scope="row">Ukazatel postupu</th>
				<td><select name="wkf_f_progress">
					<?php $prog = get_post_meta( $post->ID, '_wkf_progress', true ); ?>
					<option value="none" <?php selected( $prog, 'none' ); ?>>žádný</option>
					<option value="text" <?php selected( $prog, 'text' ); ?>>textový („Krok 2 z 4")</option>
					<option value="bar" <?php selected( $prog, 'bar' ); ?>>vizuální kroky</option>
				</select>
				&nbsp;<input type="text" name="wkf_f_progress_text" class="regular-text" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_progress_text', true ) ); ?>" placeholder="Krok {n} z {total}">
				<p class="description">Platí jen pro vícekrokové formuláře (pole „Zlom kroku"). Barva ukazatele se řídí barvou tlačítka v Nastavení.</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_retention">Uchování záznamů</label></th>
				<td><input type="number" id="wkf_f_retention" style="width:90px;" min="0" name="wkf_f_retention" value="<?php echo esc_attr( (int) get_post_meta( $post->ID, '_wkf_retention', true ) ); ?>"> dní
				<p class="description">Starší záznamy včetně nahraných souborů se automaticky smažou (denní úloha). 0 = uchovávat bez omezení.</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_thankyou">Děkovací stránka</label></th>
				<td><select id="wkf_f_thankyou" name="wkf_f_thankyou">
					<option value="0">— nepřesměrovávat, zobrazit hlášku —</option>
					<?php foreach ( $pages as $p ) : ?>
						<option value="<?php echo (int) $p->ID; ?>" <?php selected( $thankyou, $p->ID ); ?>><?php echo esc_html( $p->post_title ); ?></option>
					<?php endforeach; ?>
				</select></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_q_mode">Kontrolní otázka</label></th>
				<td>
					<?php $q_mode = get_post_meta( $post->ID, '_wkf_q_mode', true ); ?>
					<select id="wkf_f_q_mode" name="wkf_f_q_mode">
						<option value="" <?php selected( $q_mode, '' ); ?>>podle globálního nastavení</option>
						<option value="custom" <?php selected( $q_mode, 'custom' ); ?>>vlastní otázka</option>
						<option value="off" <?php selected( $q_mode, 'off' ); ?>>vypnout u tohoto formuláře</option>
					</select>
					<span id="wkf-q-custom" <?php echo 'custom' === $q_mode ? '' : 'hidden'; ?>>
						<input type="text" class="regular-text" name="wkf_f_q_question" placeholder="Otázka" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_q_question', true ) ); ?>">
						<input type="text" name="wkf_f_q_answer" placeholder="Správná odpověď" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_q_answer', true ) ); ?>">
					</span>
					<script>
					document.getElementById('wkf_f_q_mode').addEventListener('change', function () {
						document.getElementById('wkf-q-custom').hidden = this.value !== 'custom';
					});
					</script>
				</td>
			</tr>
			<tr>
				<th scope="row">Lead API / webhook</th>
				<td><label><input type="checkbox" name="wkf_f_webhook" value="1" <?php checked( '0' !== get_post_meta( $post->ID, '_wkf_webhook', true ) ); ?>> Posílat záznamy na webhook (nastavený globálně v Nastavení)</label></td>
			</tr>
			<?php
			$rn_catalog = $this->raynet_catalog();
			$rn_select  = function ( $name, $meta_key, $items ) use ( $post ) {
				$current = (int) get_post_meta( $post->ID, $meta_key, true );
				echo '<select name="' . esc_attr( $name ) . '"><option value="">– podle výchozího nastavení –</option>';
				foreach ( $items as $item_id => $item_label ) {
					echo '<option value="' . (int) $item_id . '" ' . selected( $current, (int) $item_id, false ) . '>' . esc_html( $item_label ) . '</option>';
				}
				echo '</select>';
			};
			?>
			<tr>
				<th scope="row">RAYNET CRM</th>
				<td><label><input type="checkbox" name="wkf_f_raynet" value="1" <?php checked( '1' === get_post_meta( $post->ID, '_wkf_raynet', true ) ); ?>> Zakládat z tohoto formuláře lead v Raynetu</label>
				<?php if ( ! $this->raynet_is_configured() ) : ?>
					<p class="description">Napojení na Raynet zatím není vyplněné – doplnit ho lze v <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings#wkf-sec-raynet' ) ); ?>">Nastavení</a>.</p>
				<?php endif; ?>
				<p class="description">Prázdná políčka níže přebírají výchozí hodnoty z nastavení.</p>
				<p>Předmět: <input type="text" class="large-text" name="wkf_f_raynet_subject" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_raynet_subject', true ) ); ?>" placeholder="např. {formular} – {firma} – {jmeno}"></p>
				<p>Vlastník: <?php $rn_select( 'wkf_f_raynet_owner', '_wkf_raynet_owner', $rn_catalog['owners'] ); ?>
				&nbsp;Kategorie: <?php $rn_select( 'wkf_f_raynet_category', '_wkf_raynet_category', $rn_catalog['categories'] ); ?>
				&nbsp;Zdroj kontaktu: <?php $rn_select( 'wkf_f_raynet_source', '_wkf_raynet_source', $rn_catalog['sources'] ); ?></p>
				<p>Štítky: <input type="text" class="regular-text" name="wkf_f_raynet_tags" value="<?php echo esc_attr( get_post_meta( $post->ID, '_wkf_raynet_tags', true ) ); ?>" placeholder="oddělené čárkou"></p></td>
			</tr>
			<tr>
				<th scope="row">Automatická odpověď</th>
				<td><label><input type="checkbox" name="wkf_f_ar_enabled" value="1" <?php checked( $ar_on ); ?>> Posílat potvrzení na zadaný e-mail</label>
				<p class="description">Zástupné značky podle popisků polí nejsou k dispozici; použít lze <code>{email}</code> a značky odpovídající klíčům polí (zobrazí se po uložení v tabulce výše).</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wkf_f_ar_subject">Předmět potvrzení</label></th>
				<td><input type="text" id="wkf_f_ar_subject" class="large-text" name="wkf_f_ar_subject" value="<?php echo esc_attr( $ar_subj ); ?>"></td>
			</tr>
			<tr>
				<th scope="row">Text potvrzení</th>
				<td><?php
				wp_editor(
					$ar_body,
					'wkf_f_ar_body',
					array(
						'textarea_name' => 'wkf_f_ar_body',
						'textarea_rows' => 6,
						'media_buttons' => false,
						'teeny'         => true,
						'quicktags'     => true,
					)
				);
				?></td>
			</tr>
		</table>
		<?php
	}

	public function save_custom_form( $post_id, $post ) {
		if ( ! isset( $_POST['wkf_form_nonce'] ) || ! wp_verify_nonce( $_POST['wkf_form_nonce'], 'wkf_save_form' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		update_post_meta( $post_id, '_wkf_fields_def', $this->parse_builder_rows_from_post() );

		update_post_meta( $post_id, '_wkf_recipient', isset( $_POST['wkf_f_recipient'] ) ? $this->sanitize_email_list( wp_unslash( $_POST['wkf_f_recipient'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_thankyou', isset( $_POST['wkf_f_thankyou'] ) ? absint( $_POST['wkf_f_thankyou'] ) : 0 );
		update_post_meta( $post_id, '_wkf_button', isset( $_POST['wkf_f_button'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_button'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_ar_enabled', empty( $_POST['wkf_f_ar_enabled'] ) ? 0 : 1 );
		update_post_meta( $post_id, '_wkf_webhook', empty( $_POST['wkf_f_webhook'] ) ? '0' : '1' );
		update_post_meta( $post_id, '_wkf_raynet', empty( $_POST['wkf_f_raynet'] ) ? '0' : '1' );
		update_post_meta( $post_id, '_wkf_raynet_subject', isset( $_POST['wkf_f_raynet_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_raynet_subject'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_raynet_tags', isset( $_POST['wkf_f_raynet_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_raynet_tags'] ) ) : '' );
		foreach ( array( 'owner', 'category', 'source' ) as $raynet_key ) {
			update_post_meta( $post_id, '_wkf_raynet_' . $raynet_key, isset( $_POST[ 'wkf_f_raynet_' . $raynet_key ] ) ? absint( $_POST[ 'wkf_f_raynet_' . $raynet_key ] ) : 0 );
		}
		update_post_meta( $post_id, '_wkf_subject', isset( $_POST['wkf_f_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_subject'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_from_name', isset( $_POST['wkf_f_from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_from_name'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_from_email', isset( $_POST['wkf_f_from_email'] ) ? sanitize_email( wp_unslash( $_POST['wkf_f_from_email'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_replyto', isset( $_POST['wkf_f_replyto'] ) ? sanitize_key( $_POST['wkf_f_replyto'] ) : '' );
		update_post_meta( $post_id, '_wkf_confirm', isset( $_POST['wkf_f_confirm'] ) ? wp_kses_post( wp_unslash( $_POST['wkf_f_confirm'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_retention', isset( $_POST['wkf_f_retention'] ) ? absint( $_POST['wkf_f_retention'] ) : 0 );
		update_post_meta( $post_id, '_wkf_progress', isset( $_POST['wkf_f_progress'] ) && in_array( $_POST['wkf_f_progress'], array( 'text', 'bar' ), true ) ? $_POST['wkf_f_progress'] : 'none' );
		update_post_meta( $post_id, '_wkf_progress_text', isset( $_POST['wkf_f_progress_text'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_progress_text'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_ar_subject', isset( $_POST['wkf_f_ar_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_ar_subject'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_ar_body', isset( $_POST['wkf_f_ar_body'] ) ? wp_kses_post( wp_unslash( $_POST['wkf_f_ar_body'] ) ) : '' );

		$q_mode = isset( $_POST['wkf_f_q_mode'] ) && in_array( $_POST['wkf_f_q_mode'], array( 'custom', 'off' ), true ) ? $_POST['wkf_f_q_mode'] : '';
		update_post_meta( $post_id, '_wkf_q_mode', $q_mode );
		update_post_meta( $post_id, '_wkf_q_question', isset( $_POST['wkf_f_q_question'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_q_question'] ) ) : '' );
		update_post_meta( $post_id, '_wkf_q_answer', isset( $_POST['wkf_f_q_answer'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_f_q_answer'] ) ) : '' );

		// Mapování starých shortcodů: povolené jen alfanumerické ID oddělené čárkou.
		foreach ( array( 'wkf_f_legacy_wpf' => '_wkf_legacy_wpforms', 'wkf_f_legacy_cf7' => '_wkf_legacy_cf7' ) as $post_key => $meta_key ) {
			$raw = isset( $_POST[ $post_key ] ) ? wp_unslash( $_POST[ $post_key ] ) : '';
			$ids = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
			$ids = array_filter( $ids, static function ( $id ) {
				return (bool) preg_match( '/^[a-zA-Z0-9_-]+$/', $id );
			} );
			update_post_meta( $post_id, $meta_key, implode( ', ', $ids ) );
		}
	}

	/** Sestaví definici polí z odeslaného builderu (sdíleno uložením a náhledem). */
	/** Seznam builder sloupců (POST pole wkf_def_<název>[]), které tvoří jeden řádek. */
	private function builder_row_columns() {
		return array( 'key', 'type', 'label', 'options', 'mode', 'slug', 'filetypes', 'maxmb', 'maxfiles', 'pricemeta', 'voppage', 'choice', 'layout', 'prefill', 'prefill_param', 'role', 'hint', 'placeholder', 'default', 'min', 'max', 'step', 'content', 'btn_next', 'btn_prev', 'wpf_id', 'cond_mode', 'cond_rules', 'cond_field', 'cond_op', 'cond_value' );
	}

	/** Role pole – určuje význam pro notifikace, Reply-To, našeptávání a značky. */
	private function field_roles() {
		return array(
			''        => '– bez role –',
			'jmeno'   => 'Jméno odesílatele',
			'email'   => 'E-mail odesílatele (Reply-To, autoreply)',
			'telefon' => 'Telefon odesílatele',
			'firma'   => 'Název firmy',
			'ico'     => 'IČO (ARES)',
			'adresa'  => 'Adresa realizace (RÚIAN)',
			'zprava'  => 'Hlavní zpráva',
		);
	}

	/** Operátory podmíněné logiky. */
	private function cond_operators() {
		return array(
			'eq'           => 'je rovno',
			'neq'          => 'není rovno',
			'empty'        => 'je prázdné',
			'not_empty'    => 'není prázdné',
			'contains'     => 'obsahuje',
			'not_contains' => 'neobsahuje',
			'starts'       => 'začíná na',
			'ends'         => 'končí na',
			'gt'           => 'větší než',
			'lt'           => 'menší než',
		);
	}

	/**
	 * Sanitizace jednoho builder řádku z libovolného zdroje (POST, JSON import,
	 * WPForms importér). Klíč pole se zde jen čistí – přiděluje ho volající.
	 */
	private function normalize_row( $raw ) {
		$wp_max_mb = max( 1, (int) floor( wp_max_upload_size() / MB_IN_BYTES ) );
		$ftypes    = isset( $raw['filetypes'] ) ? array_values( array_intersect( array_map( 'trim', explode( ',', (string) $raw['filetypes'] ) ), $this->builder_file_types() ) ) : array();
		$maxmb     = isset( $raw['maxmb'] ) ? absint( $raw['maxmb'] ) : 10;

		// Podmínky: nový formát (skupiny pravidel) má přednost, starý se převede.
		$rules = array();
		if ( ! empty( $raw['cond_rules'] ) ) {
			$decoded = is_array( $raw['cond_rules'] ) ? $raw['cond_rules'] : json_decode( (string) $raw['cond_rules'], true );
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $group ) {
					$clean_group = array();
					foreach ( (array) $group as $rule ) {
						$field = isset( $rule['field'] ) ? str_replace( '-', '_', sanitize_key( $rule['field'] ) ) : '';
						$op    = isset( $rule['op'] ) && isset( $this->cond_operators()[ $rule['op'] ] ) ? $rule['op'] : 'eq';
						if ( '' !== $field ) {
							$clean_group[] = array( 'field' => $field, 'op' => $op, 'value' => isset( $rule['value'] ) ? sanitize_text_field( $rule['value'] ) : '' );
						}
					}
					if ( $clean_group ) {
						$rules[] = $clean_group;
					}
				}
			}
		} elseif ( ! empty( $raw['cond_field'] ) ) {
			$legacy_op = isset( $raw['cond_op'] ) && 'not_empty' === $raw['cond_op'] ? 'not_empty' : 'eq';
			$rules[]   = array( array( 'field' => str_replace( '-', '_', sanitize_key( $raw['cond_field'] ) ), 'op' => $legacy_op, 'value' => isset( $raw['cond_value'] ) ? sanitize_text_field( $raw['cond_value'] ) : '' ) );
		}

		$type = isset( $raw['type'] ) ? sanitize_key( $raw['type'] ) : 'text';
		$content = isset( $raw['content'] ) ? wp_kses_post( (string) $raw['content'] ) : '';

		return array(
			'type'          => $type,
			'key'           => isset( $raw['key'] ) ? str_replace( '-', '_', sanitize_key( $raw['key'] ) ) : '',
			'label'         => isset( $raw['label'] ) ? sanitize_text_field( $raw['label'] ) : '',
			'options'       => isset( $raw['options'] ) ? sanitize_textarea_field( $raw['options'] ) : '',
			'required'      => empty( $raw['required'] ) ? 0 : 1,
			'half'          => empty( $raw['half'] ) ? 0 : 1,
			'mode'          => isset( $raw['mode'] ) && in_array( $raw['mode'], array( 'manual', 'taxonomy', 'post_type' ), true ) ? $raw['mode'] : 'manual',
			'slug'          => isset( $raw['slug'] ) ? sanitize_key( $raw['slug'] ) : '',
			'filetypes'     => $ftypes ? implode( ',', $ftypes ) : implode( ',', $this->builder_file_types() ),
			'maxmb'         => min( max( 1, $maxmb ? $maxmb : 10 ), $wp_max_mb ),
			'maxfiles'      => isset( $raw['maxfiles'] ) ? min( max( 1, absint( $raw['maxfiles'] ) ), 10 ) : 1,
			'qty'           => empty( $raw['qty'] ) ? 0 : 1,
			'pricemeta'     => isset( $raw['pricemeta'] ) ? sanitize_key( $raw['pricemeta'] ) : '',
			'voppage'       => isset( $raw['voppage'] ) ? absint( $raw['voppage'] ) : 0,
			'choice'        => isset( $raw['choice'] ) && 'single' === $raw['choice'] ? 'single' : 'multi',
			'layout'        => isset( $raw['layout'] ) && 'horizontal' === $raw['layout'] ? 'horizontal' : 'vertical',
			'prefill'       => isset( $raw['prefill'] ) && in_array( $raw['prefill'], array( 'query', 'title' ), true ) ? $raw['prefill'] : '',
			'prefill_param' => isset( $raw['prefill_param'] ) ? sanitize_key( $raw['prefill_param'] ) : '',
			'opt1'          => isset( $raw['opt1'] ) ? ( empty( $raw['opt1'] ) ? 0 : 1 ) : 1,
			'opt2'          => isset( $raw['opt2'] ) ? ( empty( $raw['opt2'] ) ? 0 : 1 ) : 1,
			'role'          => isset( $raw['role'] ) && isset( $this->field_roles()[ $raw['role'] ] ) ? $raw['role'] : '',
			'hint'          => isset( $raw['hint'] ) ? sanitize_text_field( $raw['hint'] ) : '',
			'placeholder'   => isset( $raw['placeholder'] ) ? sanitize_text_field( $raw['placeholder'] ) : '',
			'default'       => isset( $raw['default'] ) ? sanitize_textarea_field( $raw['default'] ) : '',
			'min'           => isset( $raw['min'] ) && '' !== $raw['min'] ? (string) (float) str_replace( ',', '.', $raw['min'] ) : '',
			'max'           => isset( $raw['max'] ) && '' !== $raw['max'] ? (string) (float) str_replace( ',', '.', $raw['max'] ) : '',
			'step'          => isset( $raw['step'] ) && '' !== $raw['step'] ? (string) abs( (float) str_replace( ',', '.', $raw['step'] ) ) : '',
			'content'       => $content,
			'btn_next'      => isset( $raw['btn_next'] ) ? sanitize_text_field( $raw['btn_next'] ) : '',
			'btn_prev'      => isset( $raw['btn_prev'] ) ? sanitize_text_field( $raw['btn_prev'] ) : '',
			'hide_prev'     => empty( $raw['hide_prev'] ) ? 0 : 1,
			'wpf_id'        => isset( $raw['wpf_id'] ) ? sanitize_text_field( $raw['wpf_id'] ) : '',
			'cond_mode'     => isset( $raw['cond_mode'] ) && 'hide' === $raw['cond_mode'] ? 'hide' : 'show',
			'cond_rules'    => $rules,
		);
	}

	/**
	 * Načte řádky builderu z POST. Klíč pole je stabilní: uložený nebo ručně
	 * zadaný klíč se zachová; nový se odvodí z role, jinak z popisku.
	 */
	private function parse_builder_rows_from_post( $for_preview = false ) {
		$columns = $this->builder_row_columns();
		$post    = array();
		foreach ( $columns as $col ) {
			$post[ $col ] = isset( $_POST[ 'wkf_def_' . $col ] ) ? (array) wp_unslash( $_POST[ 'wkf_def_' . $col ] ) : array();
		}
		$flags = array();
		foreach ( array( 'required', 'half', 'qty', 'opt1', 'opt2', 'hide_prev' ) as $flag ) {
			$flags[ $flag ] = isset( $_POST[ 'wkf_def_' . $flag ] ) ? array_map( 'intval', (array) $_POST[ 'wkf_def_' . $flag ] ) : array();
		}

		$allowed_types = array_keys( $this->builder_field_types() );
		$reserved_keys = array( 'page_title', 'page_url', 'query_string', 'website_hp', 'antispam', 'form_type', 'nonce', 'action', 'key' );
		$used_keys     = array();
		$rows          = array();

		foreach ( $post['type'] as $index => $type ) {
			$raw = array();
			foreach ( $columns as $col ) {
				$raw[ $col ] = isset( $post[ $col ][ $index ] ) ? $post[ $col ][ $index ] : '';
			}
			foreach ( $flags as $flag => $set ) {
				$raw[ $flag ] = in_array( $index, $set, true ) ? 1 : 0;
			}
			$row = $this->normalize_row( $raw );
			if ( ! in_array( $row['type'], $allowed_types, true ) ) {
				continue;
			}
			if ( '' === $row['label'] && ! in_array( $row['type'], array( 'content', 'pagebreak' ), true ) ) {
				if ( ! $for_preview ) {
					continue;
				}
				$row['label'] = '(bez popisku)';
			}

			// Role: výslovná, nebo nabídnutá podle typu/popisku u nového pole;
			// u starších polí s klíčem rovným roli (jmeno, email…) se role odvodí z klíče.
			if ( '' === $row['role'] && '' === $row['key'] ) {
				$row['role'] = $this->suggest_role( $row['type'], $row['label'] );
			} elseif ( '' === $row['role'] && isset( $this->field_roles()[ $row['key'] ] ) ) {
				$row['role'] = $row['key'];
			}

			// Klíč: existující → role (je-li volná) → z popisku, vždy unikátní.
			$key = $row['key'];
			if ( '' === $key || isset( $used_keys[ $key ] ) || in_array( $key, $reserved_keys, true ) ) {
				if ( '' !== $row['role'] && ! isset( $used_keys[ $row['role'] ] ) ) {
					$key = $row['role'];
				} else {
					$key = str_replace( '-', '_', sanitize_key( remove_accents( $row['label'] ) ) );
					$key = $key ? $key : ( 'content' === $row['type'] ? 'obsah' : ( 'pagebreak' === $row['type'] ? 'krok' : 'pole' ) );
					if ( in_array( $key, $reserved_keys, true ) ) {
						$key = 'f_' . $key;
					}
					$base = $key;
					$n    = 2;
					while ( isset( $used_keys[ $key ] ) ) {
						$key = $base . '_' . $n;
						$n++;
					}
				}
			}
			$used_keys[ $key ] = true;
			$row['key']        = $key;
			$rows[]            = $row;
		}

		return $rows;
	}

	/** Nabídne roli podle typu a popisku nového pole. */
	private function suggest_role( $type, $label ) {
		$l = mb_strtolower( remove_accents( $label ) );
		if ( 'email' === $type ) {
			return 'email';
		}
		if ( 'tel' === $type ) {
			return 'telefon';
		}
		if ( 'adresa' === $type ) {
			return 'adresa';
		}
		if ( 'ico' === $type ) {
			return 'ico';
		}
		if ( 'text' === $type && ( false !== strpos( $l, 'jmeno' ) || false !== strpos( $l, 'jméno' ) ) ) {
			return 'jmeno';
		}
		if ( 'text' === $type && false !== strpos( $l, 'firma' ) ) {
			return 'firma';
		}
		if ( 'textarea' === $type && ( false !== strpos( $l, 'zprav' ) || false !== strpos( $l, 'popis' ) || false !== strpos( $l, 'poznam' ) || false !== strpos( $l, 'vzkaz' ) ) ) {
			return 'zprava';
		}
		return '';
	}

	/** Převod uložené builder definice na schéma enginu. */
	private function custom_form_schemas() {
		$posts   = get_posts( array( 'post_type' => self::CPT_FORM, 'post_status' => 'publish', 'posts_per_page' => -1 ) );
		$schemas = array();

		foreach ( $posts as $post ) {
			$slug = $post->post_name;
			if ( ! $slug ) {
				continue;
			}
			// Slug shodný s vestavěným presetem (kontakt, sluzby, kariera,
			// poptavka) preset vědomě nahrazuje – array_merge ve form_schemas
			// dá vlastnímu formuláři přednost.
			$rows   = get_post_meta( $post->ID, '_wkf_fields_def', true );
			$fields = $this->rows_to_fields( is_array( $rows ) ? $rows : array() );
			if ( $fields ) {
				$button           = get_post_meta( $post->ID, '_wkf_button', true );
				$progress         = get_post_meta( $post->ID, '_wkf_progress', true );
				$schemas[ $slug ] = array(
					'name'          => $post->post_title,
					'button'        => $button ? $button : 'Odeslat',
					'fields'        => $fields,
					'_custom'       => $post->ID,
					'progress'      => in_array( $progress, array( 'text', 'bar' ), true ) ? $progress : 'none',
					'progress_text' => (string) get_post_meta( $post->ID, '_wkf_progress_text', true ),
				);
			}
		}
		return $schemas;
	}

	/** Převod řádků builderu na pole enginu (sdíleno schématy a náhledem). */
	private function rows_to_fields( $rows ) {
		$fields = array();
		foreach ( $rows as $row ) {
			$options = array_values( array_filter( array_map( 'trim', explode( "\n", (string) $row['options'] ) ) ) );
			$mode    = isset( $row['mode'] ) ? $row['mode'] : 'manual';
			$slug    = isset( $row['slug'] ) ? $row['slug'] : '';
			$field   = array(
				'key'         => $row['key'],
				'label'       => $row['label'],
				'required'    => ! empty( $row['required'] ),
				'half'        => ! empty( $row['half'] ),
				'role'        => isset( $row['role'] ) ? $row['role'] : '',
				'hint'        => isset( $row['hint'] ) ? $row['hint'] : '',
				'placeholder' => isset( $row['placeholder'] ) ? $row['placeholder'] : '',
				'default'     => isset( $row['default'] ) ? $row['default'] : '',
			);
			// Podmínky: nový formát (skupiny pravidel) nebo převod staré jednoduché podmínky.
			$groups = array();
			if ( ! empty( $row['cond_rules'] ) && is_array( $row['cond_rules'] ) ) {
				$groups = $row['cond_rules'];
			} elseif ( ! empty( $row['cond_field'] ) ) {
				$groups = array( array( array( 'field' => $row['cond_field'], 'op' => isset( $row['cond_op'] ) && 'not_empty' === $row['cond_op'] ? 'not_empty' : 'eq', 'value' => isset( $row['cond_value'] ) ? $row['cond_value'] : '' ) ) );
			}
			if ( $groups ) {
				$field['cond'] = array(
					'mode'   => isset( $row['cond_mode'] ) && 'hide' === $row['cond_mode'] ? 'hide' : 'show',
					'groups' => $groups,
				);
			}
			switch ( $row['type'] ) {
				case 'heading':
					$field['type'] = 'heading';
					break;
				case 'content':
					$field['type']    = 'content';
					$field['content'] = isset( $row['content'] ) ? $row['content'] : '';
					break;
				case 'pagebreak':
					$field['type']      = 'pagebreak';
					$field['btn_next']  = isset( $row['btn_next'] ) ? $row['btn_next'] : '';
					$field['btn_prev']  = isset( $row['btn_prev'] ) ? $row['btn_prev'] : '';
					$field['hide_prev'] = ! empty( $row['hide_prev'] );
					break;
				case 'number':
					$field['type'] = 'number';
					$field['min']  = isset( $row['min'] ) ? $row['min'] : '';
					$field['max']  = isset( $row['max'] ) ? $row['max'] : '';
					$field['step'] = isset( $row['step'] ) ? $row['step'] : '';
					break;
				case 'date':
					$field['type'] = 'date';
					break;
				case 'url':
					$field['type'] = 'url';
					break;
				case 'hidden':
					$field['type'] = 'hidden';
					break;
				case 'textarea':
					$field['type'] = 'textarea';
					$field['rows'] = 5;
					break;
				case 'adresa':
					$field['type'] = 'textarea';
					$field['rows'] = 3;
					// Výchozí zapnuto i pro starší uložené řádky bez voleb.
					if ( ! isset( $row['opt1'] ) || ! empty( $row['opt1'] ) ) {
						$field['suggest'] = 'address';
					}
					if ( ! isset( $row['opt2'] ) || ! empty( $row['opt2'] ) ) {
						$field['ruian'] = true;
					}
					break;
				case 'ico':
					$field['type'] = 'text';
					if ( ! isset( $row['opt1'] ) || ! empty( $row['opt1'] ) ) {
						$field['suggest'] = 'ares';
						$field['hint']    = 'Začněte psát IČO nebo název firmy – údaje doplníme z registru ARES.';
					}
					break;
				case 'select':
					if ( 'manual' === $mode ) {
						$parsed               = $this->parse_priced_options( $options );
						$field['type']        = 'select_static';
						$field['options']     = $parsed['options'];
						$field['prices']      = $parsed['prices'];
						$field['qty_enabled'] = ! empty( $row['qty'] ) && $parsed['prices'];
						$field['placeholder'] = '– vyberte –';
					} else {
						$field['type']        = 'select_dynamic';
						$field['source']      = $mode;
						$field['source_slug'] = $slug;
						$field['placeholder'] = '– vyberte –';
						if ( 'post_type' === $mode && ! empty( $row['pricemeta'] ) ) {
							$field['prices']      = $this->dynamic_prices( $slug, $row['pricemeta'] );
							$field['qty_enabled'] = ! empty( $row['qty'] ) && $field['prices'];
						}
					}
					break;
				case 'select_zdroj': // starší uložené řádky
					$field                = array_merge( $field, $this->parse_dynamic_source( $row['options'] ) );
					$field['type']        = 'select_dynamic';
					$field['placeholder'] = '– vyberte –';
					break;
				case 'checkbox':
					$field['single'] = isset( $row['choice'] ) && 'single' === $row['choice'];
					$field['inline'] = isset( $row['layout'] ) && 'horizontal' === $row['layout'];
					if ( 'manual' === $mode ) {
						$parsed               = $this->parse_priced_options( $options );
						$field['type']        = 'checkbox_static';
						$field['options']     = $parsed['options'];
						$field['prices']      = $parsed['prices'];
						$field['qty_enabled'] = ! empty( $row['qty'] ) && $parsed['prices'];
					} else {
						$field['type']        = 'checkbox_dynamic';
						$field['source']      = $mode;
						$field['source_slug'] = $slug;
						if ( 'post_type' === $mode && ! empty( $row['pricemeta'] ) ) {
							$field['prices']      = $this->dynamic_prices( $slug, $row['pricemeta'] );
							$field['qty_enabled'] = ! empty( $row['qty'] ) && $field['prices'];
						}
					}
					break;
				case 'checkbox_zdroj': // starší uložené řádky
					$field         = array_merge( $field, $this->parse_dynamic_source( $row['options'] ) );
					$field['type'] = 'checkbox_dynamic';
					break;
				case 'vop':
					$field['type']     = 'vop';
					$field['required'] = true;
					$field['page_id']  = isset( $row['voppage'] ) ? (int) $row['voppage'] : 0;
					break;
				case 'file':
					$field['type']      = 'file';
					$field['max_files'] = isset( $row['maxfiles'] ) ? max( 1, (int) $row['maxfiles'] ) : 1;
					$ext           = isset( $row['filetypes'] ) && $row['filetypes']
						? array_values( array_intersect( explode( ',', $row['filetypes'] ), $this->builder_file_types() ) )
						: $this->builder_file_types();
					$maxmb         = isset( $row['maxmb'] ) ? max( 1, (int) $row['maxmb'] ) : 10;
					$field['allowed_ext'] = $ext;
					$field['max_mb']      = $maxmb;
					$field['hint']        = sprintf( 'Max. %d MB (podporováno: .%s)', $maxmb, implode( ', .', $ext ) );
					break;
				default: // text, email, tel
					$field['type'] = $row['type'];
					if ( 'text' === $row['type'] && ! empty( $row['prefill'] ) ) {
						$field['prefill']       = $row['prefill'];
						$field['prefill_param'] = isset( $row['prefill_param'] ) ? $row['prefill_param'] : '';
					}
					break;
			}

			// Role určuje, k čemu pole slouží, a tím i jeho chování. Bez tohohle
			// by záleželo ještě na typu pole a dávalo by se dohromady dvakrát totéž:
			// kdo vybere roli „Adresa realizace (RÚIAN)“, dostane našeptávání
			// i ověření, ať už nechá typ Text, nebo Víceřádkový text.
			switch ( $field['role'] ) {
				case 'adresa':
					if ( in_array( $field['type'], array( 'text', 'textarea' ), true ) ) {
						if ( empty( $field['suggest'] ) ) {
							$field['suggest'] = 'address';
						}
						$field['ruian'] = true;
					}
					break;
				case 'ico':
					if ( 'text' === $field['type'] ) {
						if ( empty( $field['suggest'] ) ) {
							$field['suggest'] = 'ares';
						}
						if ( empty( $field['hint'] ) ) {
							$field['hint'] = 'Začněte psát IČO nebo název firmy – údaje doplníme z registru ARES.';
						}
					}
					break;
				case 'email':
					if ( 'text' === $field['type'] ) {
						$field['type'] = 'email';
					}
					break;
				case 'telefon':
					if ( 'text' === $field['type'] ) {
						$field['type'] = 'tel';
					}
					break;
			}

			$fields[] = $field;
		}

		// Vícekrokové formuláře: zlom jako první řádek netvoří prázdný krok,
		// zlom jako poslední se ignoruje; podmínka zlomu se dědí na pole kroku
		// (server tak pole přeskočeného kroku nesbírá – stejně jako prohlížeč).
		$cleaned   = array();
		$step_cond = null;
		foreach ( $fields as $idx => $field ) {
			if ( 'pagebreak' === $field['type'] ) {
				if ( empty( $cleaned ) || $idx === count( $fields ) - 1 ) {
					continue;
				}
				$step_cond = ! empty( $field['cond'] ) ? $field['cond'] : null;
				$cleaned[] = $field;
				continue;
			}
			if ( $step_cond ) {
				$field['step_cond'] = $step_cond;
			}
			$cleaned[] = $field;
		}
		return $cleaned;
	}

	/** AJAX náhled formuláře v editoru (jen pro přihlášené editory). */
	public function preview_custom_form() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error();
		}
		check_ajax_referer( 'wkf_preview', 'nonce' );

		$rows   = $this->parse_builder_rows_from_post( true );
		$fields = $this->rows_to_fields( $rows );
		if ( ! $fields ) {
			wp_send_json_success( array( 'html' => '<p class="description">Přidejte pole – náhled se zobrazí zde.</p>' ) );
		}

		$button = isset( $_POST['wkf_button'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_button'] ) ) : '';
		$schema = array( 'name' => 'Náhled', 'button' => $button ? $button : 'Odeslat', 'fields' => $fields );

		// Styly jsou součástí odpovědi, aby náhled nezávisel na admin stylech ani cache.
		$s   = $this->get_settings();
		$css = '<style>'
			. '#wkf-preview-box .wkf-form{max-width:680px;pointer-events:none;}'
			. '#wkf-preview-box .wkf-field{margin:0 0 1.1rem;}'
			. '#wkf-preview-box .wkf-label{display:block;font-weight:600;margin-bottom:.35rem;}'
			. '#wkf-preview-box .wkf-req{color:#d63638;}'
			. '#wkf-preview-box .wkf-form input[type="text"],#wkf-preview-box .wkf-form input[type="email"],#wkf-preview-box .wkf-form input[type="tel"],#wkf-preview-box .wkf-form select,#wkf-preview-box .wkf-form textarea{width:100% !important;max-width:100% !important;box-sizing:border-box;padding:.5rem .7rem;border:1px solid #c8c8c8;border-radius:4px;background:#fff;font:inherit;}'
			. '#wkf-preview-box .wkf-form textarea{min-height:90px;}'
			. '#wkf-preview-box .wkf-row{display:flex;gap:1.1rem;}'
			. '#wkf-preview-box .wkf-row .wkf-col{flex:1 1 0;min-width:0;}'
			. '#wkf-preview-box .wkf-section-title{margin:1.4rem 0 .7rem;font-size:1.1em;}'
			. '#wkf-preview-box .wkf-checkboxes{border:0;padding:0;margin:0;}'
			. '#wkf-preview-box .wkf-checkboxes label{display:block;margin:0 0 .35rem;font-weight:400;}'
			. '#wkf-preview-box .wkf-dropzone{border:2px dashed #c3c4c7;border-radius:6px;padding:14px;background:#fff;}'
			. '#wkf-preview-box .wkf-hint{color:#666;font-size:.9em;margin:.3rem 0 0;}'
			. '#wkf-preview-box .wkf-total{margin:.8rem 0;padding:.6rem .8rem;background:#fff;border:1px solid #dcdcde;border-radius:6px;}'
			. '#wkf-preview-box .wkf-cond{display:block !important;border-left:3px solid #c3c4c7;padding-left:10px;}'
			. '#wkf-preview-box .wkf-cond[hidden]{display:block !important;}'
			. '#wkf-preview-box .wkf-price{color:#666;font-size:.92em;}'
			. '#wkf-preview-box .wkf-qty{width:64px;}'
			. '#wkf-preview-box .wkf-qty-wrap[hidden]{display:none;}'
			. sprintf(
				'#wkf-preview-box .wkf-submit{padding:10px 20px;border-radius:8px;background:%1$s;color:%3$s;border:none;font-size:18px;font-weight:800;cursor:default;}#wkf-preview-box .wkf-submit:hover{background:%2$s;}',
				esc_attr( $s['btn_bg'] ),
				esc_attr( $s['btn_bg_hover'] ),
				esc_attr( $s['btn_color'] )
			)
			. '</style>';

		$html = $this->render_schema( 'nahled', $schema, $schema['button'], true );

		// Náhled žije uvnitř admin formuláře editace příspěvku: atributy
		// required by blokovaly uložení (HTML5 validace celého formuláře)
		// a atributy name by se odesílaly s uložením. Obojí se odstraní –
		// náhled je jen obrázek, vizuálně se nemění.
		$html = preg_replace( '/\srequired(?=[\s>])/', '', $html );
		$html = preg_replace( '/\sname="wkf_[^"]*"/', '', $html );

		wp_send_json_success( array( 'html' => $css . $html ) );
	}

	/** Hodnoty dynamického zdroje pro našeptávání podmínek v builderu. */
	public function cond_options_ajax() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error();
		}
		check_ajax_referer( 'wkf_preview', 'nonce' );

		$source = isset( $_POST['source'] ) && 'post_type' === $_POST['source'] ? 'post_type' : 'taxonomy';
		$slug   = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		$items  = $slug ? $this->dynamic_options( array( 'source' => $source, 'source_slug' => $slug ) ) : array();

		wp_send_json_success( array( 'items' => array_slice( $items, 0, 100 ) ) );
	}

	/** CSS formulářů na editační obrazovce vlastního formuláře (pro náhled). */
	public function admin_assets( $hook ) {
		$screen_now = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen_now && self::CPT_FORM === $screen_now->post_type ) {
			wp_enqueue_media();
		}
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || self::CPT_FORM !== $screen->post_type ) {
			return;
		}
		$s = $this->get_settings();
		wp_enqueue_style( 'wkf-forms', WKF_PLUGIN_URL . 'assets/forms.css', array(), WKF_VERSION );
		wp_add_inline_style(
			'wkf-forms',
			sprintf(
				'.wkf-form{--wkf-brand:%1$s;}.wkf-submit{padding:10px 20px;border-radius:8px;background:%1$s;color:%3$s;border:none;font-size:18px;font-weight:800;}.wkf-submit:hover{background:%2$s;color:%3$s;}',
				esc_attr( $s['btn_bg'] ),
				esc_attr( $s['btn_bg_hover'] ),
				esc_attr( $s['btn_color'] )
			)
		);
	}

	/**
	 * Provozní konfigurace formuláře (příjemce, děkovačka, autoreply):
	 * presety čtou z nastavení pluginu, vlastní formuláře z post meta.
	 */
	private function form_config( $type ) {
		$s = $this->get_settings();

		// Vlastní formulář má přednost – i když slugem nahrazuje preset.
		$schemas = $this->form_schemas();
		$post_id = isset( $schemas[ $type ]['_custom'] ) ? (int) $schemas[ $type ]['_custom'] : 0;

		if ( ! $post_id && in_array( $type, array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ), true ) ) {
			return array(
				'recipient'  => $s[ 'recipient_' . $type ],
				'thankyou'   => (int) $s[ 'thankyou_' . $type ],
				'ar_enabled' => ! empty( $s[ 'autoreply_' . $type . '_enabled' ] ),
				'ar_subject' => $s[ 'autoreply_' . $type . '_subject' ],
				'ar_body'    => $s[ 'autoreply_' . $type . '_body' ],
				'subject'    => '',
				'from_name'  => '',
				'from_email' => '',
				'replyto'    => '',
				'confirm'    => '',
				'retention'  => 0,
			);
		}
		$recipient = $post_id ? get_post_meta( $post_id, '_wkf_recipient', true ) : '';

		return array(
			'recipient'  => $recipient ? $recipient : get_option( 'admin_email' ),
			'thankyou'   => $post_id ? (int) get_post_meta( $post_id, '_wkf_thankyou', true ) : 0,
			'ar_enabled' => $post_id ? (bool) get_post_meta( $post_id, '_wkf_ar_enabled', true ) : false,
			'ar_subject' => $post_id ? (string) get_post_meta( $post_id, '_wkf_ar_subject', true ) : '',
			'ar_body'    => $post_id ? (string) get_post_meta( $post_id, '_wkf_ar_body', true ) : '',
			'subject'    => $post_id ? (string) get_post_meta( $post_id, '_wkf_subject', true ) : '',
			'from_name'  => $post_id ? (string) get_post_meta( $post_id, '_wkf_from_name', true ) : '',
			'from_email' => $post_id ? (string) get_post_meta( $post_id, '_wkf_from_email', true ) : '',
			'replyto'    => $post_id ? (string) get_post_meta( $post_id, '_wkf_replyto', true ) : '',
			'confirm'    => $post_id ? (string) get_post_meta( $post_id, '_wkf_confirm', true ) : '',
			'retention'  => $post_id ? (int) get_post_meta( $post_id, '_wkf_retention', true ) : 0,
		);
	}

	/** Nahradí zástupné značky {klíč}, {form_name}, {page_title}, {page_url} v textu. */
	private function fill_placeholders( $text, $values, $schema, $page_title, $page_url ) {
		$map = array(
			'{form_name}'  => isset( $schema['name'] ) ? $schema['name'] : '',
			'{page_title}' => $page_title,
			'{page_url}'   => $page_url,
			'{admin_email}' => get_option( 'admin_email' ),
		);
		foreach ( $values as $key => $value ) {
			$map[ '{' . $key . '}' ] = str_replace( "\n", ', ', (string) $value );
		}
		return trim( strtr( (string) $text, $map ) );
	}

	/** Sloupec se shortcodem ve výpisu vlastních formulářů. */
	public function form_columns( $columns ) {
		$columns['wkf_usage'] = 'Umístění na webu';
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['wkf_shortcode'] = 'Shortcode';
			}
		}
		return $new;
	}

	public function form_column_content( $column, $post_id ) {
		if ( 'wkf_usage' === $column ) {
			$post = get_post( $post_id );
			if ( $post && 'publish' === $post->post_status && $post->post_name ) {
				echo $this->usage_links_html( $this->find_form_usage( $post->post_name ) );
			} else {
				echo '<span class="description">–</span>';
			}
			return;
		}
		if ( 'wkf_shortcode' !== $column ) {
			return;
		}
		$post = get_post( $post_id );
		if ( $post && 'publish' === $post->post_status && $post->post_name ) {
			echo '<code style="user-select:all;cursor:copy;">[wk_form type="' . esc_html( $post->post_name ) . '"]</code>';
			if ( in_array( $post->post_name, array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ), true ) ) {
				echo '<br><span class="description" style="color:#996800;">nahrazuje vestavěný preset „' . esc_html( $post->post_name ) . '"</span>';
			}
		} else {
			echo '<span class="description">po publikování</span>';
		}
	}

	/**
	 * Převede runtime schéma presetu (po aplikaci matice a zdrojů z nastavení)
	 * na builder řádky, aby vznikl identický editovatelný formulář.
	 */
	private function schema_to_rows( $schema ) {
		$rows = array();
		foreach ( $schema['fields'] as $field ) {
			if ( ! empty( $field['enabled_check'] ) && empty( $field['enabled'] ) ) {
				continue;
			}
			$row = array(
				'key'        => isset( $field['key'] ) ? $field['key'] : '',
				'label'      => isset( $field['label'] ) ? $field['label'] : '',
				'required'   => empty( $field['required'] ) ? 0 : 1,
				'half'       => empty( $field['half'] ) ? 0 : 1,
				'mode'       => 'manual',
				'slug'       => '',
				'options'    => '',
				'filetypes'  => implode( ',', $this->builder_file_types() ),
				'maxmb'      => 10,
				'opt1'       => 1,
				'opt2'       => 1,
				'qty'        => 0,
				'pricemeta'  => '',
				'voppage'    => 0,
				'choice'     => 'multi',
				'layout'     => empty( $field['inline'] ) ? 'vertical' : 'horizontal',
				'role'       => in_array( $field['key'], array( 'jmeno', 'email', 'telefon', 'adresa', 'ico', 'zprava' ), true ) ? $field['key'] : '',
				'hint'       => isset( $field['hint'] ) ? $field['hint'] : '',
				'placeholder' => '',
				'default'    => '',
				'min'        => '',
				'max'        => '',
				'step'       => '',
				'content'    => '',
				'maxfiles'   => 1,
				'cond_mode'  => 'show',
				'cond_rules' => array(),
			);

			switch ( $field['type'] ) {
				case 'heading':
					$row['type'] = 'heading';
					break;
				case 'email':
					$row['type'] = 'email';
					break;
				case 'tel':
					$row['type'] = 'tel';
					break;
				case 'textarea':
					$row['type'] = 'adresa' === $field['key'] ? 'adresa' : 'textarea';
					break;
				case 'select_static':
					$row['type']    = 'select';
					$row['options'] = implode( "\n", isset( $field['options'] ) ? $field['options'] : array() );
					break;
				case 'select_dynamic':
					$row['type'] = 'select';
					$row['mode'] = isset( $field['source'] ) ? $field['source'] : 'taxonomy';
					$row['slug'] = isset( $field['source_slug'] ) ? $field['source_slug'] : '';
					break;
				case 'checkbox_static':
					$row['type']    = 'checkbox';
					$row['options'] = implode( "\n", isset( $field['options'] ) ? $field['options'] : array() );
					break;
				case 'checkbox_dynamic':
					$row['type'] = 'checkbox';
					$row['mode'] = isset( $field['source'] ) ? $field['source'] : 'post_type';
					$row['slug'] = isset( $field['source_slug'] ) ? $field['source_slug'] : '';
					break;
				case 'file':
					$row['type'] = 'file';
					if ( ! empty( $field['allowed_ext'] ) ) {
						$row['filetypes'] = implode( ',', array_intersect( (array) $field['allowed_ext'], $this->builder_file_types() ) );
					}
					if ( ! empty( $field['max_mb'] ) ) {
						$row['maxmb'] = min( max( 1, (int) $field['max_mb'] ), 50 );
					}
					break;
				default: // text a ostatní
					$row['type'] = 'text';
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Vytvoří z běžícího presetu publikovaný editovatelný formulář
	 * se stejným slugem (preset tím okamžitě nahradí) a konfigurací.
	 */
	private function materialize_preset( $slug ) {
		$schemas = $this->form_schemas();
		if ( ! isset( $schemas[ $slug ] ) || isset( $schemas[ $slug ]['_custom'] ) ) {
			return 0;
		}
		$schema = $schemas[ $slug ];
		$config = $this->form_config( $slug );

		$post_id = wp_insert_post(
			array(
				'post_type'   => self::CPT_FORM,
				'post_status' => 'publish',
				'post_title'  => $schema['name'],
				'post_name'   => $slug,
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return 0;
		}

		update_post_meta( $post_id, '_wkf_fields_def', $this->schema_to_rows( $schema ) );
		update_post_meta( $post_id, '_wkf_button', $schema['button'] );
		update_post_meta( $post_id, '_wkf_recipient', $config['recipient'] ? $config['recipient'] : get_option( 'admin_email' ) );
		update_post_meta( $post_id, '_wkf_thankyou', (int) $config['thankyou'] );
		update_post_meta( $post_id, '_wkf_ar_enabled', empty( $config['ar_enabled'] ) ? 0 : 1 );
		update_post_meta( $post_id, '_wkf_ar_subject', (string) $config['ar_subject'] );
		update_post_meta( $post_id, '_wkf_ar_body', (string) $config['ar_body'] );

		$this->flush_usage_cache( $post_id );
		return (int) $post_id;
	}

	/** Smaže cache umístění formulářů po každém uložení obsahu. */
	public function flush_usage_cache( $post_id ) {
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		foreach ( array_keys( $this->form_schemas() ) as $slug ) {
			delete_transient( 'wkf_usage_' . $slug );
		}
	}

	/**
	 * Najde publikované stránky/příspěvky, kde formulář běží. Hledá shortcode
	 * [wk_form type="slug"] v post_content i v post metech (Bricks a Elementor
	 * ukládají obsah do meta, Elementor s JSON-escapovanými uvozovkami)
	 * a mapované staré shortcody ([wpforms id], [contact-form-7 id]).
	 * Výsledek se cachuje na 5 minut.
	 */
	private function find_form_usage( $slug ) {
		$cache_key = 'wkf_usage_' . $slug;
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$needles = array(
			'[wk_form type="' . $slug . '"',
			'[wk_form type=\\"' . $slug . '\\"', // Elementor JSON
		);
		// Šablona bez atributu = kontakt.
		if ( 'kontakt' === $slug ) {
			$needles[] = '[wk_form]';
		}
		// Mapovaná stará ID mířící na tento slug.
		foreach ( array( 'wpforms', 'cf7' ) as $system ) {
			foreach ( $this->legacy_map( $system ) as $old_id => $mapped ) {
				if ( $mapped !== $slug ) {
					continue;
				}
				$tag       = 'wpforms' === $system ? 'wpforms' : 'contact-form-7';
				$needles[] = '[' . $tag . ' id="' . $old_id . '"';
				$needles[] = '[' . $tag . ' id=\\"' . $old_id . '\\"';
			}
		}

		$where_content = array();
		$where_meta    = array();
		$params_c      = array();
		$params_m      = array();
		foreach ( $needles as $needle ) {
			$like            = '%' . $wpdb->esc_like( $needle ) . '%';
			$where_content[] = 'post_content LIKE %s';
			$params_c[]      = $like;
			$where_meta[]    = 'meta_value LIKE %s';
			$params_m[]      = $like;
		}

		$ids_content = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision','attachment','wkf_form','wkf_entry') AND (" . implode( ' OR ', $where_content ) . ') LIMIT 20',
			$params_c
		) );
		$ids_meta = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_status = 'publish' AND p.post_type NOT IN ('revision','attachment','wkf_form','wkf_entry') AND (" . implode( ' OR ', $where_meta ) . ') LIMIT 20',
			$params_m
		) );

		$pages = array();
		foreach ( array_unique( array_merge( $ids_content, $ids_meta ) ) as $page_id ) {
			$pages[ (int) $page_id ] = get_the_title( $page_id );
		}
		set_transient( $cache_key, $pages, 5 * MINUTE_IN_SECONDS );
		return $pages;
	}

	/** Vypíše odkazy na stránky, kde formulář běží (max 3 + počet). */
	private function usage_links_html( $pages ) {
		if ( empty( $pages ) ) {
			return '<span class="description">nenalezeno v obsahu</span>';
		}
		$links = array();
		$i     = 0;
		foreach ( $pages as $page_id => $title ) {
			if ( $i++ >= 3 ) {
				$links[] = '… (+' . ( count( $pages ) - 3 ) . ')';
				break;
			}
			$links[] = '<a href="' . esc_url( get_permalink( $page_id ) ) . '" target="_blank" rel="noopener">' . esc_html( $title ? $title : ( '#' . $page_id ) ) . '</a>';
		}
		return implode( ', ', $links );
	}

	/** Řádkové akce: export formulářů, opakované odeslání záznamů do Lead API. */
	public function form_row_actions( $actions, $post ) {
		if ( self::CPT_ENTRY === $post->post_type && current_user_can( 'manage_options' )
			&& get_post_meta( $post->ID, '_wkf_webhook_payload', true ) ) {
			$resend_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=wkf_webhook_resend&entry=' . $post->ID ),
				'wkf_webhook_resend_' . $post->ID
			);
			$actions['wkf_resend'] = '<a href="' . esc_url( $resend_url ) . '">Lead API – odeslat znovu</a>';
		}
		if ( self::CPT_ENTRY === $post->post_type && current_user_can( 'manage_options' )
			&& get_post_meta( $post->ID, '_wkf_raynet_lead', true ) ) {
			$raynet_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=wkf_raynet_resend&entry=' . $post->ID ),
				'wkf_raynet_resend_' . $post->ID
			);
			$actions['wkf_raynet_resend'] = '<a href="' . esc_url( $raynet_url ) . '">Raynet – odeslat znovu</a>';
		}
		if ( self::CPT_FORM === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=wkf_export_form&form=' . $post->ID ),
				'wkf_export_' . $post->ID
			);
			$actions['wkf_export'] = '<a href="' . esc_url( $url ) . '">Exportovat (JSON)</a>';
		}
		return $actions;
	}

	/** Export definice vlastního formuláře do přenositelného JSON. */
	public function export_form_json() {
		$post_id = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_export_' . $post_id );

		$post = get_post( $post_id );
		if ( ! $post || self::CPT_FORM !== $post->post_type ) {
			wp_die( 'Formulář nenalezen.' );
		}

		// Vynechávají se hodnoty vázané na konkrétní web (děkovací stránka,
		// stránka VOP, mapování starých shortcodů) – doplní se po importu.
		$rows = get_post_meta( $post_id, '_wkf_fields_def', true );
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $rows as $i => $row ) {
			unset( $rows[ $i ]['voppage'] );
		}

		$export = array(
			'wkf_form_export' => 1,
			'plugin_version'  => WKF_VERSION,
			'exported'        => gmdate( 'c' ),
			'title'           => $post->post_title,
			'fields'          => array_values( $rows ),
			'config'          => array(
				'button'     => (string) get_post_meta( $post_id, '_wkf_button', true ),
				'recipient'  => (string) get_post_meta( $post_id, '_wkf_recipient', true ),
				'ar_enabled' => (int) get_post_meta( $post_id, '_wkf_ar_enabled', true ),
				'ar_subject' => (string) get_post_meta( $post_id, '_wkf_ar_subject', true ),
				'ar_body'    => (string) get_post_meta( $post_id, '_wkf_ar_body', true ),
				'q_mode'     => (string) get_post_meta( $post_id, '_wkf_q_mode', true ),
				'q_question' => (string) get_post_meta( $post_id, '_wkf_q_question', true ),
				'q_answer'   => (string) get_post_meta( $post_id, '_wkf_q_answer', true ),
				'subject'    => (string) get_post_meta( $post_id, '_wkf_subject', true ),
				'from_name'  => (string) get_post_meta( $post_id, '_wkf_from_name', true ),
				'from_email' => (string) get_post_meta( $post_id, '_wkf_from_email', true ),
				'replyto'    => (string) get_post_meta( $post_id, '_wkf_replyto', true ),
				'confirm'    => (string) get_post_meta( $post_id, '_wkf_confirm', true ),
				'retention'  => (int) get_post_meta( $post_id, '_wkf_retention', true ),
				'progress'   => (string) get_post_meta( $post_id, '_wkf_progress', true ),
				'progress_text' => (string) get_post_meta( $post_id, '_wkf_progress_text', true ),
			),
		);

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wkf-form-' . sanitize_file_name( $post->post_name ? $post->post_name : $post_id ) . '.json"' );
		echo wp_json_encode( $export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/* =========================================================
	 * Import z WPForms
	 * ======================================================= */

	public function import_wpforms() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_import_wpforms' );

		$sources = array();
		if ( ! empty( $_POST['wpf_ids'] ) ) {
			foreach ( array_map( 'absint', (array) $_POST['wpf_ids'] ) as $wp_id ) {
				$post = get_post( $wp_id );
				if ( $post && 'wpforms' === $post->post_type ) {
					$decoded = json_decode( $post->post_content, true );
					if ( is_array( $decoded ) ) {
						$decoded['id'] = $wp_id;
						if ( empty( $decoded['settings']['form_title'] ) ) {
							$decoded['settings']['form_title'] = $post->post_title;
						}
						$sources[] = $decoded;
					}
				}
			}
		}
		if ( ! empty( $_FILES['wpf_file']['tmp_name'] ) ) {
			$decoded = json_decode( (string) file_get_contents( $_FILES['wpf_file']['tmp_name'] ), true );
			if ( is_array( $decoded ) ) {
				// Export WPForms je pole formulářů; jeden formulář má klíč "fields".
				$list = isset( $decoded['fields'] ) ? array( $decoded ) : $decoded;
				foreach ( $list as $one ) {
					if ( is_array( $one ) && isset( $one['fields'] ) ) {
						$sources[] = $one;
					}
				}
			}
		}
		if ( ! $sources ) {
			wp_die( 'Nebyl vybrán žádný formulář ani platný soubor exportu WPForms.' );
		}

		$report = array();
		foreach ( $sources as $form_data ) {
			$result  = $this->wpforms_convert( $form_data );
			$post_id = wp_insert_post(
				array(
					'post_type'   => self::CPT_FORM,
					'post_status' => 'draft',
					'post_title'  => $result['title'],
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				$result['notes'][] = 'Koncept se nepodařilo vytvořit.';
				$post_id           = 0;
			} else {
				update_post_meta( $post_id, '_wkf_fields_def', $result['rows'] );
				update_post_meta( $post_id, '_wkf_button', $result['config']['button'] );
				update_post_meta( $post_id, '_wkf_recipient', $result['config']['recipient'] );
				update_post_meta( $post_id, '_wkf_thankyou', (int) $result['config']['thankyou'] );
				update_post_meta( $post_id, '_wkf_legacy_wpforms', $result['legacy_id'] ? (string) $result['legacy_id'] : '' );
				update_post_meta( $post_id, '_wkf_webhook', '1' );
				$this->save_form_config_meta( $post_id, $result['config'] );
			}
			$report[] = array( 'title' => $result['title'], 'fields' => count( $result['rows'] ), 'post_id' => $post_id, 'notes' => $result['notes'] );
		}
		set_transient( 'wkf_wpforms_report_' . get_current_user_id(), $report, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . self::CPT_FORM ) );
		exit;
	}

	/** Převod jedné definice WPForms na řádky builderu, konfiguraci a report rozdílů. */
	private function wpforms_convert( $data ) {
		$notes    = array();
		$fields   = isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array();
		$settings = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		$title    = ! empty( $settings['form_title'] ) ? sanitize_text_field( $settings['form_title'] ) : 'Importovaný formulář';

		// Pořadí: tak, jak je WPForms ukládá (nikdy nepřerovnávat podle číselných klíčů).
		// Pole uvnitř rozložení se zařadí na místo rozložení, v pořadí sloupců.
		$in_layout = array();
		foreach ( $fields as $f ) {
			if ( isset( $f['type'] ) && 'layout' === $f['type'] && ! empty( $f['columns'] ) ) {
				foreach ( (array) $f['columns'] as $col ) {
					foreach ( isset( $col['fields'] ) ? (array) $col['fields'] : array() as $fid ) {
						$in_layout[ (string) $fid ] = true;
					}
				}
			}
		}
		$by_id = array();
		foreach ( $fields as $f ) {
			if ( isset( $f['id'] ) ) {
				$by_id[ (string) $f['id'] ] = $f;
			}
		}
		$ordered = array(); // seznam [field, half]
		foreach ( $fields as $f ) {
			if ( ! isset( $f['type'] ) ) {
				continue;
			}
			if ( 'layout' === $f['type'] ) {
				$cols = ! empty( $f['columns'] ) ? array_values( (array) $f['columns'] ) : array();
				$two  = 2 === count( $cols );
				foreach ( $cols as $col ) {
					$half = $two || ( isset( $col['width'] ) && (int) $col['width'] <= 50 );
					foreach ( isset( $col['fields'] ) ? (array) $col['fields'] : array() as $fid ) {
						if ( isset( $by_id[ (string) $fid ] ) ) {
							$child = $by_id[ (string) $fid ];
							// Podmínka na rozložení se dědí na pole uvnitř (pokud vlastní nemají).
							if ( ! empty( $f['conditional_logic'] ) && ! empty( $f['conditionals'] ) ) {
								if ( empty( $child['conditional_logic'] ) ) {
									$child['conditional_logic'] = '1';
									$child['conditional_type'] = isset( $f['conditional_type'] ) ? $f['conditional_type'] : 'show';
									$child['conditionals']     = $f['conditionals'];
								} else {
									$notes[] = 'Pole „' . ( isset( $child['label'] ) ? $child['label'] : $fid ) . '" má vlastní podmínku i podmínku na rozložení; použita vlastní.';
								}
							}
							$ordered[] = array( $child, $half );
						}
					}
				}
				continue;
			}
			if ( isset( $in_layout[ (string) $f['id'] ] ) ) {
				continue;
			}
			$css  = isset( $f['css'] ) ? (string) $f['css'] : '';
			$half = (bool) preg_match( '/wpforms-one-(half|third|fourth)/', $css );
			$ordered[] = array( $f, $half );
		}

		// 1. průchod: řádky + mapa ID -> klíč.
		$progress_setting = 'none';
		$rows      = array();
		$id_to_key = array();
		$used_keys = array();
		$choice_labels = array(); // id => [choiceKey => label]
		$ops_map   = array( '==' => 'eq', '!=' => 'neq', 'e' => 'empty', '!e' => 'not_empty', 'c' => 'contains', '!c' => 'not_contains', '^' => 'starts', '~' => 'ends', '>' => 'gt', '<' => 'lt' );

		foreach ( $ordered as $pair ) {
			list( $f, $half ) = $pair;
			$type  = $f['type'];
			$label = isset( $f['label'] ) ? sanitize_text_field( $f['label'] ) : '';
			$raw   = array(
				'label'       => $label,
				'required'    => ! empty( $f['required'] ) ? 1 : 0,
				'half'        => $half ? 1 : 0,
				'hint'        => isset( $f['description'] ) ? wp_strip_all_tags( $f['description'] ) : '',
				'placeholder' => isset( $f['placeholder'] ) ? $f['placeholder'] : '',
				'default'     => isset( $f['default_value'] ) ? $f['default_value'] : '',
			);
			$choices = isset( $f['choices'] ) && is_array( $f['choices'] ) ? $f['choices'] : array();
			$labels_for_id = array();
			$defaults = array();
			$opt_lines = array();
			foreach ( $choices as $ckey => $choice ) {
				$cl = isset( $choice['label'] ) ? sanitize_text_field( $choice['label'] ) : '';
				if ( '' === $cl ) {
					continue;
				}
				$labels_for_id[ (string) $ckey ] = $cl;
				$opt_lines[] = $cl;
				if ( ! empty( $choice['default'] ) ) {
					$defaults[] = $cl;
				}
			}
			$inline = isset( $f['input_columns'] ) && '' !== (string) $f['input_columns'] && 'inline' !== $f['input_columns'] ? (int) $f['input_columns'] > 1 : ( isset( $f['input_columns'] ) && 'inline' === $f['input_columns'] );

			switch ( $type ) {
				case 'text':
				case 'textarea':
				case 'email':
				case 'url':
				case 'hidden':
					$raw['type'] = $type;
					break;
				case 'phone':
					$raw['type'] = 'tel';
					break;
				case 'name':
					$raw['type'] = 'text';
					if ( isset( $f['format'] ) && 'simple' !== $f['format'] ) {
						$notes[] = 'Pole „' . $label . '" (jméno ve formátu ' . $f['format'] . ') převedeno na jedno textové pole.';
					}
					break;
				case 'number':
				case 'number-slider':
					$raw['type'] = 'number';
					$raw['min']  = isset( $f['min'] ) ? $f['min'] : '';
					$raw['max']  = isset( $f['max'] ) ? $f['max'] : '';
					$raw['step'] = isset( $f['step'] ) ? $f['step'] : '';
					break;
				case 'select':
					$raw['type']    = 'select';
					$raw['options'] = implode( "\n", $opt_lines );
					$raw['default'] = implode( ', ', $defaults );
					if ( ! empty( $f['multiple'] ) ) {
						$raw['type']   = 'checkbox';
						$raw['choice'] = 'multi';
						$notes[]       = 'Pole „' . $label . '" (vícenásobný výběr) převedeno na zaškrtávací pole.';
					}
					break;
				case 'radio':
					$raw['type']    = 'checkbox';
					$raw['choice']  = 'single';
					$raw['options'] = implode( "\n", $opt_lines );
					$raw['default'] = implode( ', ', $defaults );
					$raw['layout']  = $inline ? 'horizontal' : 'vertical';
					break;
				case 'checkbox':
					$raw['type']    = 'checkbox';
					$raw['choice']  = 'multi';
					$raw['options'] = implode( "\n", $opt_lines );
					$raw['default'] = implode( ', ', $defaults );
					$raw['layout']  = $inline ? 'horizontal' : 'vertical';
					break;
				case 'file-upload':
					$raw['type']      = 'file';
					$exts             = isset( $f['extensions'] ) ? array_map( 'trim', explode( ',', strtolower( $f['extensions'] ) ) ) : array();
					$raw['filetypes'] = $exts ? implode( ',', array_intersect( $exts, $this->builder_file_types() ) ) : '';
					$dropped          = array_diff( $exts, $this->builder_file_types() );
					if ( $dropped ) {
						$notes[] = 'Pole „' . $label . '": přípony ' . implode( ', ', $dropped ) . ' nejsou v pluginu povolené a byly vynechány.';
					}
					$raw['maxmb']    = ! empty( $f['max_size'] ) ? (int) $f['max_size'] : 10;
					$raw['maxfiles'] = ! empty( $f['max_file_number'] ) ? (int) $f['max_file_number'] : 1;
					break;
				case 'html':
				case 'content':
					$raw['type']    = 'content';
					$raw['content'] = isset( $f['code'] ) ? $f['code'] : ( isset( $f['content'] ) ? $f['content'] : '' );
					$raw['label']   = $label ? $label : 'Obsahový blok';
					break;
				case 'divider':
					$raw['type'] = 'heading';
					break;
				case 'date-time':
					$raw['type'] = 'date';
					if ( isset( $f['format'] ) && 'date' !== $f['format'] ) {
						$notes[] = 'Pole „' . $label . '" (formát ' . $f['format'] . ') převedeno na pouhé datum bez času.';
					}
					break;
				case 'gdpr-checkbox':
					$raw['type']     = 'checkbox';
					$raw['choice']   = 'multi';
					$raw['required'] = 1;
					$raw['options']  = isset( $f['choices'][1]['label'] ) ? sanitize_text_field( $f['choices'][1]['label'] ) : 'Souhlasím se zpracováním osobních údajů';
					break;
				case 'pagebreak':
					$position = isset( $f['position'] ) ? $f['position'] : '';
					if ( 'top' === $position ) {
						$indicator = isset( $f['indicator'] ) ? $f['indicator'] : 'none';
						$progress_setting = 'none' === $indicator ? 'none' : ( 'progress' === $indicator ? 'text' : 'bar' );
						continue 2; // horní zlom jen nese nastavení ukazatele
					}
					if ( 'bottom' === $position ) {
						continue 2;
					}
					$raw['type']     = 'pagebreak';
					$raw['label']    = isset( $f['title'] ) ? sanitize_text_field( $f['title'] ) : '';
					$raw['btn_next'] = isset( $f['next'] ) ? sanitize_text_field( $f['next'] ) : '';
					$raw['btn_prev'] = isset( $f['prev'] ) ? sanitize_text_field( $f['prev'] ) : '';
					$raw['hide_prev'] = empty( $f['prev_toggle'] ) ? 1 : 0;
					break;
				default:
					$notes[] = 'Pole „' . $label . '" typu ' . $type . ' není podporováno a bylo vynecháno.';
					continue 2;
			}

			$raw['wpf_id'] = (string) $f['id']; // původní ID pole (migrace záznamů)
			$row = $this->normalize_row( $raw );
			if ( '' === $row['role'] ) {
				$row['role'] = $this->suggest_role( $row['type'], $row['label'] );
			}
			$key = $row['role'] && ! isset( $used_keys[ $row['role'] ] ) ? $row['role'] : str_replace( '-', '_', sanitize_key( remove_accents( $row['label'] ) ) );
			$key = $key ? $key : ( 'pagebreak' === $row['type'] ? 'krok' : 'pole' );
			$base = $key;
			$n    = 2;
			while ( isset( $used_keys[ $key ] ) ) {
				$key = $base . '_' . $n;
				$n++;
			}
			$used_keys[ $key ] = true;
			$row['key']        = $key;
			$id_to_key[ (string) $f['id'] ] = $key;
			$choice_labels[ (string) $f['id'] ] = $labels_for_id;
			$row['_wpf'] = $f; // dočasně pro 2. průchod
			$rows[]      = $row;
		}

		// 2. průchod: podmínky (skupiny a pravidla, režim zobrazit/skrýt).
		foreach ( $rows as $i => $row ) {
			$f = $row['_wpf'];
			unset( $rows[ $i ]['_wpf'] );
			if ( empty( $f['conditional_logic'] ) || empty( $f['conditionals'] ) ) {
				continue;
			}
			$groups = array();
			foreach ( (array) $f['conditionals'] as $group ) {
				$clean = array();
				foreach ( (array) $group as $rule ) {
					$rid = isset( $rule['field'] ) ? (string) $rule['field'] : '';
					$op  = isset( $rule['operator'] ) ? (string) $rule['operator'] : '==';
					if ( '' === $rid || ! isset( $id_to_key[ $rid ] ) ) {
						$notes[] = 'Podmínka u pole „' . $row['label'] . '" odkazuje na neexistující nebo nepřevedené pole a byla vynechána.';
						continue;
					}
					if ( ! isset( $ops_map[ $op ] ) ) {
						$notes[] = 'Podmínka u pole „' . $row['label'] . '": operátor ' . $op . ' není podporován, pravidlo vynecháno.';
						continue;
					}
					$value = isset( $rule['value'] ) ? (string) $rule['value'] : '';
					if ( isset( $choice_labels[ $rid ][ $value ] ) ) {
						$value = $choice_labels[ $rid ][ $value ]; // klíč volby -> popisek
					}
					$clean[] = array( 'field' => $id_to_key[ $rid ], 'op' => $ops_map[ $op ], 'value' => $value );
				}
				if ( $clean ) {
					$groups[] = $clean;
				}
			}
			$rows[ $i ]['cond_mode']  = isset( $f['conditional_type'] ) && 'hide' === $f['conditional_type'] ? 'hide' : 'show';
			$rows[ $i ]['cond_rules'] = $groups;
		}
		$rows = array_values( $rows );

		// Nastavení formuláře z první aktivní notifikace a potvrzení.
		$replace_tags = function ( $text ) use ( $id_to_key, &$notes ) {
			$text = (string) $text;
			$text = preg_replace_callback( '/\{field_id="(\d+)"\}/', function ( $m ) use ( $id_to_key ) {
				return isset( $id_to_key[ $m[1] ] ) ? '{' . $id_to_key[ $m[1] ] . '}' : '';
			}, $text );
			$text = str_replace( array( '{admin_email}', '{site_name}', '{all_fields}', '{entry_id}' ), array( get_option( 'admin_email' ), get_bloginfo( 'name' ), '', '' ), $text );
			if ( preg_match_all( '/\{[a-z_]+(?:="[^"]*")?\}/', $text, $m ) ) {
				foreach ( array_unique( $m[0] ) as $tag ) {
					if ( ! in_array( $tag, array( '{page_title}', '{page_url}', '{form_name}' ), true ) && ! preg_match( '/^\{[a-z0-9_]+\}$/', $tag ) ) {
						$notes[] = 'Zástupná značka ' . $tag . ' nemá ekvivalent a byla ponechána beze změny.';
					}
				}
			}
			return trim( $text );
		};

		$config = array( 'button' => ! empty( $settings['submit_text'] ) ? sanitize_text_field( $settings['submit_text'] ) : 'Odeslat', 'recipient' => '', 'thankyou' => 0, 'subject' => '', 'from_name' => '', 'from_email' => '', 'replyto' => '', 'confirm' => '', 'retention' => 0, 'progress' => $progress_setting, 'progress_text' => '' );
		$notifs = isset( $settings['notifications'] ) && is_array( $settings['notifications'] ) ? $settings['notifications'] : array();
		$first  = null;
		foreach ( $notifs as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			if ( null === $first ) {
				$first = $n;
			} else {
				$notes[] = 'Další notifikace „' . ( isset( $n['notification_name'] ) ? $n['notification_name'] : '' ) . '" nebyla převedena – plugin má jednu notifikaci na formulář.';
			}
		}
		if ( $first ) {
			$config['recipient']  = $this->sanitize_email_list( $replace_tags( isset( $first['email'] ) ? $first['email'] : '' ) );
			$config['subject']    = sanitize_text_field( $replace_tags( isset( $first['subject'] ) ? $first['subject'] : '' ) );
			$config['from_name']  = sanitize_text_field( $replace_tags( isset( $first['sender_name'] ) ? $first['sender_name'] : '' ) );
			$config['from_email'] = sanitize_email( $replace_tags( isset( $first['sender_address'] ) ? $first['sender_address'] : '' ) );
			if ( ! empty( $first['replyto'] ) && preg_match( '/\{field_id="(\d+)"\}/', $first['replyto'], $rm ) && isset( $id_to_key[ $rm[1] ] ) ) {
				$config['replyto'] = $id_to_key[ $rm[1] ];
			}
			if ( $config['from_email'] === get_option( 'admin_email' ) ) {
				$config['from_email'] = ''; // shodné s globálním = použít globální
			}
		}
		$confs = isset( $settings['confirmations'] ) && is_array( $settings['confirmations'] ) ? array_values( $settings['confirmations'] ) : array();
		if ( count( $confs ) > 1 ) {
			$notes[] = 'Formulář má více potvrzení; převedeno jen první.';
		}
		if ( $confs && is_array( $confs[0] ) ) {
			$c = $confs[0];
			$ctype = isset( $c['type'] ) ? $c['type'] : 'message';
			if ( 'page' === $ctype && ! empty( $c['page'] ) ) {
				$config['thankyou'] = (int) $c['page'];
			} elseif ( 'redirect' === $ctype ) {
				$notes[] = 'Potvrzení přesměrovává na externí URL (' . ( isset( $c['redirect'] ) ? $c['redirect'] : '' ) . ') – plugin podporuje jen stránky webu; nastavte děkovací stránku ručně.';
			} else {
				$config['confirm'] = wp_kses_post( $replace_tags( isset( $c['message'] ) ? $c['message'] : '' ) );
			}
		}
		if ( ! empty( $settings['disable_entries'] ) ) {
			$notes[] = 'Ve WPForms bylo ukládání záznamů vypnuté; plugin záznamy ukládá – případně nastavte dobu uchování.';
		}

		return array(
			'title'     => $title,
			'rows'      => $rows,
			'config'    => $config,
			'legacy_id' => isset( $data['id'] ) ? (int) $data['id'] : 0,
			'notes'     => array_values( array_unique( $notes ) ),
		);
	}

	/* =========================================================
	 * Pozvánka do akademického výzkumu (jen informace, žádný sběr)
	 * ======================================================= */

	/**
	 * Běží už na webu nástroj GEO Research? Plugin do výzkumu sám nic
	 * neodesílá – pozvánku jen skryje, aby se nenabízelo něco, co web má.
	 */
	private function research_tool_present() {
		if ( defined( 'GEO_RESEARCH_VERSION' ) || class_exists( 'GEO_Research' ) || class_exists( 'Geo_Research' ) || function_exists( 'geo_research_boot' ) ) {
			return true;
		}
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			if ( false !== strpos( $plugin, 'geo-research' ) ) {
				return true;
			}
		}
		if ( is_multisite() ) {
			foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $plugin ) {
				if ( false !== strpos( $plugin, 'geo-research' ) ) {
					return true;
				}
			}
		}
		// Varianta v jednom souboru pro weby mimo WordPress i vedle něj.
		return file_exists( ABSPATH . 'geo-research-lite.php' );
	}

	/** Pozvánka na obrazovkách pluginu; skryje se po zavření i při zapojeném webu. */
	public function research_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$ours = in_array( $screen->post_type, array( self::CPT_FORM, self::CPT_ENTRY ), true ) || false !== strpos( (string) $screen->id, 'wkf-settings' );
		if ( ! $ours || get_user_meta( get_current_user_id(), '_wkf_research_dismissed', true ) || $this->research_tool_present() ) {
			return;
		}

		echo '<div class="notice notice-info" id="wkf-research-notice"><p><strong>Webklient Forms je zdarma a pod licencí MIT.</strong> Když chcete tvůrcům oplatit, zapojte web do akademického výzkumu Slezské univerzity o tom, jak generativní AI čte české weby – dozvíte se, kteří roboti AI k vám chodí a kolik lidí přijde z odpovědí AI systémů. Je to <em>samostatný</em> plugin se souhlasem a vlastním poučením; Webklient Forms sám nic neodesílá. <a href="https://geo.kubicek.ai/spoluprace/" target="_blank" rel="noopener">Podrobnosti a zapojení →</a></p>';
		echo '</div>';
	}

	public function dismiss_research_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		check_ajax_referer( 'wkf_dismiss_research', 'nonce' );
		update_user_meta( get_current_user_id(), '_wkf_research_dismissed', 1 );
		wp_send_json_success();
	}

	/* =========================================================
	 * Automatické aktualizace z GitHubu
	 * ======================================================= */

	/** Základní URL API pevně nastaveného repozitáře pluginu. */
	private function update_api_url( $path = '' ) {
		return 'https://api.github.com/repos/' . WKF_UPDATE_REPO . $path;
	}

	/** Zapamatuje si, proč se vydání nepodařilo načíst (pro hlášku v nastavení). */
	private function remember_update_error( $reason ) {
		set_site_transient( 'wkf_update_error', (string) $reason, 6 * HOUR_IN_SECONDS );
	}

	/** Argumenty requestu na GitHub – veřejné API, bez autorizace. */
	private function update_request_args() {
		return array(
			'timeout' => 15,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'webklient-forms/' . WKF_VERSION,
			),
		);
	}

	/**
	 * Poslední vydání z GitHubu (cache 6 h). Vrací verzi, URL balíčku,
	 * popis změn a datum – nebo prázdné pole, když se nic nenajde.
	 */
	private function latest_release( $force = false ) {
		$cache_key = 'wkf_update_' . md5( WKF_UPDATE_REPO . WKF_VERSION );
		if ( ! $force ) {
			$cached = get_site_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		// Jen řádná vydání – pre-release se záměrně nenabízejí.
		$response = wp_remote_get( $this->update_api_url( '/releases/latest' ), $this->update_request_args() );
		if ( is_wp_error( $response ) ) {
			$this->remember_update_error( 'Web se nespojil s api.github.com: ' . $response->get_error_message() );
			set_site_transient( $cache_key, array(), HOUR_IN_SECONDS );
			return array();
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			if ( 404 === $code ) {
				// Typický stav nového repozitáře: existuje, ale zatím bez řádného vydání.
				$this->remember_update_error( 'Repozitář ' . WKF_UPDATE_REPO . ' zatím nemá žádné řádné vydání (Releases). Aktualizace se nabídne, až vydání vznikne.' );
			} elseif ( 403 === $code || 429 === $code ) {
				$this->remember_update_error( 'GitHub dočasně odmítl dotaz (limit počtu dotazů, kód ' . $code . '). Zkuste to později.' );
			} else {
				$this->remember_update_error( 'GitHub odpověděl kódem ' . $code . '.' );
			}
			set_site_transient( $cache_key, array(), HOUR_IN_SECONDS );
			return array();
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['tag_name'] ) ) {
			$this->remember_update_error( 'Odpověď GitHubu neobsahuje označení vydání (tag).' );
			set_site_transient( $cache_key, array(), HOUR_IN_SECONDS );
			return array();
		}

		// Balíček: přiložené ZIP assety mají přednost před zdrojovým archivem.
		$package = isset( $body['zipball_url'] ) ? $body['zipball_url'] : '';
		foreach ( isset( $body['assets'] ) ? (array) $body['assets'] : array() as $asset ) {
			if ( ! empty( $asset['browser_download_url'] ) && '.zip' === substr( $asset['browser_download_url'], -4 ) ) {
				$package = $asset['browser_download_url'];
				break;
			}
		}

		$release = array(
			'version'   => ltrim( (string) $body['tag_name'], 'vV' ),
			'package'   => $package,
			'changelog' => isset( $body['body'] ) ? (string) $body['body'] : '',
			'date'      => isset( $body['published_at'] ) ? (string) $body['published_at'] : '',
			'url'       => isset( $body['html_url'] ) ? (string) $body['html_url'] : '',
		);
		delete_site_transient( 'wkf_update_error' );
		set_site_transient( $cache_key, $release, 6 * HOUR_IN_SECONDS );
		return $release;
	}

	/** Ohlásí WordPressu dostupnou aktualizaci. */
	public function check_for_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$release = $this->latest_release();
		if ( empty( $release['version'] ) || empty( $release['package'] ) ) {
			return $transient;
		}
		$basename = plugin_basename( WKF_PLUGIN_FILE );
		$item     = array(
			'id'          => $basename,
			'slug'        => dirname( $basename ),
			'plugin'      => $basename,
			'new_version' => $release['version'],
			'url'         => $release['url'],
			'package'     => $release['package'],
			'tested'      => get_bloginfo( 'version' ),
		);
		if ( version_compare( $release['version'], WKF_VERSION, '>' ) ) {
			$transient->response[ $basename ] = (object) $item;
		} else {
			$transient->no_update[ $basename ] = (object) $item;
		}
		return $transient;
	}

	/** Zapne automatickou instalaci nových vydání tohoto pluginu. */
	public function enable_auto_update( $update, $item ) {
		$basename = plugin_basename( WKF_PLUGIN_FILE );
		if ( ! is_object( $item ) || empty( $item->plugin ) || $basename !== $item->plugin ) {
			return $update;
		}
		// Vypnutá volba nic nevnucuje – rozhodnutí zůstává na přepínači u pluginu.
		$s = $this->get_settings();
		return empty( $s['auto_update'] ) ? $update : true;
	}

	/** Detail aktualizace v okně „Zobrazit podrobnosti". */
	public function update_plugin_info( $result, $action, $args ) {
		$basename = plugin_basename( WKF_PLUGIN_FILE );
		if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( $basename ) !== $args->slug ) {
			return $result;
		}
		$release = $this->latest_release();
		if ( empty( $release['version'] ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Webklient Forms',
			'slug'          => $args->slug,
			'version'       => $release['version'],
			'author'        => '<a href="https://www.webklient.cz">Webklient.cz</a>',
			'homepage'      => 'https://github.com/' . WKF_UPDATE_REPO,
			'download_link' => $release['package'],
			'last_updated'  => $release['date'],
			'sections'      => array(
				'description' => 'Formuláře pro WordPress – builder, podmíněná logika, vícekrokové formuláře, záznamy, exporty a napojení na CRM.',
				'changelog'   => $release['changelog'] ? wpautop( wp_kses_post( $release['changelog'] ) ) : 'Popis změn najdete na GitHubu.',
			),
		);
	}

	/**
	 * Archivy z GitHubu mají v názvu složky commit hash; WordPress by plugin
	 * nainstaloval jako nový. Složka se proto přejmenuje na slug pluginu.
	 */
	public function fix_update_folder( $source, $remote_source, $upgrader, $extra = array() ) {
		global $wp_filesystem;
		$basename = plugin_basename( WKF_PLUGIN_FILE );
		if ( empty( $extra['plugin'] ) || $extra['plugin'] !== $basename ) {
			return $source;
		}
		$desired = trailingslashit( $remote_source ) . dirname( $basename ) . '/';
		if ( $source === $desired ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $desired, true ) ) {
			return $desired;
		}
		return $source;
	}

	/** Ruční „Zkontrolovat aktualizaci" z nastavení pluginu. */
	public function force_update_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_check_update' );

		$release = $this->latest_release( true );
		delete_site_transient( 'update_plugins' );
		$status = empty( $release['version'] )
			? 'fail'
			: ( version_compare( $release['version'], WKF_VERSION, '>' ) ? 'new:' . $release['version'] : 'current' );
		$back = add_query_arg( 'wkf_update', rawurlencode( $status ), admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings' ) );
		wp_safe_redirect( $back . '#wkf-sec-aktualizace' );
		exit;
	}

	/* =========================================================
	 * Migrace záznamů z WPForms
	 * ======================================================= */

	private function wpforms_entries_table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . 'wpforms_entries';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/** Blok s ovládáním migrace ve výpisu záznamů (dávkově přes AJAX). */
	private function render_migration_box() {
		if ( get_option( 'wkf_hide_migration_box' ) ) {
			return;
		}
		global $wpdb;
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpforms_entries" );
		$state = get_option( 'wkf_migration_state', array() );
		$state = is_array( $state ) ? $state : array();
		$nonce = wp_create_nonce( 'wkf_migrate' );
		echo '<div class="notice" style="padding:12px;border-left-color:#960000;position:relative;" id="wkf-migration">';
		echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_toggle_box&wkf_box=migration&wkf_show=0' ), 'wkf_toggle_box' ) ) . '" style="position:absolute;right:10px;top:10px;text-decoration:none;color:#787c82;" title="Skrýt nabídku migrace – vrátíte ji v nastavení">Skrýt ✕</a>';
		echo '<strong>Migrace záznamů z WPForms:</strong> v tabulkách WPForms je ' . $total . ' záznamů. ';
		echo '<button type="button" class="button" data-wkf-migrate="dry">Spustit nanečisto</button> ';
		echo '<button type="button" class="button button-primary" data-wkf-migrate="live">' . ( ! empty( $state['cursor'] ) && empty( $state['done'] ) ? 'Pokračovat v ostrém běhu' : 'Spustit ostrý běh' ) . '</button> ';
		if ( ! empty( $state['cursor'] ) ) {
			echo '<button type="button" class="button-link" data-wkf-migrate="reset">začít ostrý běh znovu od začátku</button> ';
		}
		echo '<span class="description">Data WPForms se nemění. Zpracovává se po dávkách, běh lze přerušit a navázat.</span>';
		echo '<div id="wkf-migration-out" style="margin-top:10px;font-family:monospace;font-size:12px;white-space:pre-wrap;max-height:320px;overflow:auto;background:#fff;padding:8px;border:1px solid #dcdcde;display:none;"></div>';
		echo '<script>(function(){var box=document.getElementById("wkf-migration"),out=document.getElementById("wkf-migration-out");
box.addEventListener("click",function(e){var b=e.target.closest("[data-wkf-migrate]");if(!b)return;var mode=b.getAttribute("data-wkf-migrate");
if(mode==="live"&&!confirm("Spustit ostrý běh migrace? Záznamy se zapíší do Webklient Forms."))return;
out.style.display="block";out.textContent=(mode==="dry"?"Běh nanečisto…":"Ostrý běh…")+"\n";var cursor=0,stats=null;box.querySelectorAll("button").forEach(function(x){x.disabled=true;});
function step(){var d=new FormData();d.append("action","wkf_migrate_batch");d.append("nonce","' . $nonce . '");d.append("mode",mode);d.append("cursor",cursor);
fetch(ajaxurl,{method:"POST",credentials:"same-origin",body:d}).then(function(r){return r.json();}).then(function(j){if(!j||!j.success){out.textContent+="Chyba: "+(j&&j.data&&j.data.message||"neznámá")+"\n";return;}
var r=j.data;cursor=r.cursor;out.textContent+=r.log.join("\n")+(r.log.length?"\n":"");out.scrollTop=out.scrollHeight;
if(r.done){out.textContent+="\n=== PROTOKOL ===\n"+r.summary+"\n";box.querySelectorAll("button").forEach(function(x){x.disabled=false;});if(mode==="live"){setTimeout(function(){location.reload();},1500);}}else{step();}}).catch(function(err){out.textContent+="Chyba spojení: "+err+"\n";});}
step();});})();</script></div>';
	}

	/** Jedna dávka migrace (dry = nic nezapisuje). Kurzor = poslední zpracované entry_id. */
	public function migrate_entries_batch() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Nedostatečná oprávnění.' ) );
		}
		check_ajax_referer( 'wkf_migrate', 'nonce' );
		if ( ! $this->wpforms_entries_table_exists() ) {
			wp_send_json_error( array( 'message' => 'Tabulka wpforms_entries neexistuje.' ) );
		}

		$mode   = isset( $_POST['mode'] ) && 'live' === $_POST['mode'] ? 'live' : ( isset( $_POST['mode'] ) && 'reset' === $_POST['mode'] ? 'reset' : 'dry' );
		$cursor = isset( $_POST['cursor'] ) ? (int) $_POST['cursor'] : 0;
		$log    = array();

		$state = get_option( 'wkf_migration_state', array() );
		$state = is_array( $state ) ? $state : array();
		if ( 'reset' === $mode ) {
			delete_option( 'wkf_migration_state' );
			wp_send_json_success( array( 'done' => true, 'cursor' => 0, 'log' => array( 'Stav ostrého běhu vymazán; příští ostrý běh začne od začátku.' ), 'summary' => '' ) );
		}
		// Ostrý běh navazuje na uložený kurzor (přerušení uprostřed dávky = pokračuje se od poslední dokončené).
		if ( 'live' === $mode && 0 === $cursor && ! empty( $state['cursor'] ) && empty( $state['done'] ) ) {
			$cursor = (int) $state['cursor'];
			$log[]  = 'Navazuji na předchozí běh od záznamu #' . $cursor . '.';
		}
		$stats = 'live' === $mode && $cursor > 0 && ! empty( $state['stats'] ) ? $state['stats'] : array( 'forms' => array(), 'migrated' => 0, 'skipped' => array(), 'files_missing' => 0, 'unmapped_fields' => array() );

		// Mapování WPForms form_id -> cílový formulář (z importéru: _wkf_legacy_wpforms).
		$map = array();
		foreach ( get_posts( array( 'post_type' => self::CPT_FORM, 'post_status' => 'publish', 'posts_per_page' => -1 ) ) as $form_post ) {
			$ids = array_filter( array_map( 'trim', explode( ',', (string) get_post_meta( $form_post->ID, '_wkf_legacy_wpforms', true ) ) ) );
			foreach ( $ids as $legacy_id ) {
				$map[ (int) $legacy_id ] = $form_post;
			}
		}

		$batch = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpforms_entries WHERE entry_id > %d ORDER BY entry_id ASC LIMIT 40", $cursor ), ARRAY_A );
		if ( ! $batch ) {
			if ( 'live' === $mode ) {
				$state['done'] = true;
				update_option( 'wkf_migration_state', array_merge( $state, array( 'cursor' => $cursor, 'stats' => $stats ) ), false );
			}
			wp_send_json_success( array( 'done' => true, 'cursor' => $cursor, 'log' => $log, 'summary' => $this->migration_summary( $stats, $mode ) ) );
		}

		// Existující migrované záznamy (idempotence).
		$existing = array();
		foreach ( $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wkf_source'" ) as $src ) {
			$existing[ $src ] = true;
		}
		$upload = wp_upload_dir();

		foreach ( $batch as $entry ) {
			$cursor  = (int) $entry['entry_id'];
			$form_id = (int) $entry['form_id'];
			$source  = 'wpforms:' . $cursor;
			$fkey    = 'WPForms #' . $form_id;
			if ( ! isset( $stats['forms'][ $fkey ] ) ) {
				$stats['forms'][ $fkey ] = array( 'migrated' => 0, 'skipped' => 0 );
			}

			if ( ! isset( $map[ $form_id ] ) ) {
				$wp_form = get_post( $form_id );
				$reason  = $wp_form && 'trash' === $wp_form->post_status ? 'formulář je v koši a nebyl převeden importérem' : 'formulář nebyl převeden importérem';
				$this->migration_skip( $stats, $fkey, $reason );
				continue;
			}
			if ( isset( $existing[ $source ] ) ) {
				$this->migration_skip( $stats, $fkey, 'už migrováno dříve' );
				continue;
			}
			$target    = $map[ $form_id ];
			$retention = (int) get_post_meta( $target->ID, '_wkf_retention', true );
			if ( $retention > 0 && strtotime( $entry['date'] ) < time() - $retention * DAY_IN_SECONDS ) {
				$this->migration_skip( $stats, $fkey, 'starší než doba uchování (' . $retention . ' dní) u cílového formuláře' );
				continue;
			}

			// Mapování polí: původní ID -> klíč (wpf_id z importéru), záložně podle popisku.
			$rows     = get_post_meta( $target->ID, '_wkf_fields_def', true );
			$rows     = is_array( $rows ) ? $rows : array();
			$by_wpfid = array();
			$by_label = array();
			foreach ( $rows as $row ) {
				if ( empty( $row['key'] ) ) {
					continue;
				}
				if ( ! empty( $row['wpf_id'] ) ) {
					$by_wpfid[ (string) $row['wpf_id'] ] = $row;
				}
				$by_label[ mb_strtolower( trim( (string) $row['label'] ) ) ] = $row;
			}

			$fields_json = json_decode( (string) $entry['fields'], true );
			$labels      = array();
			$values      = array();
			$files       = array();
			foreach ( is_array( $fields_json ) ? $fields_json : array() as $fid => $fd ) {
				if ( ! is_array( $fd ) ) {
					continue;
				}
				$name  = isset( $fd['name'] ) ? sanitize_text_field( $fd['name'] ) : 'Pole ' . $fid;
				$ftype = isset( $fd['type'] ) ? $fd['type'] : '';
				$value = isset( $fd['value'] ) ? (string) $fd['value'] : '';

				if ( 'file-upload' === $ftype ) {
					$items = ! empty( $fd['value_raw'] ) && is_array( $fd['value_raw'] ) ? $fd['value_raw'] : ( $value ? array( array( 'value' => $value, 'file' => isset( $fd['file'] ) ? $fd['file'] : basename( $value ), 'file_user_name' => isset( $fd['file_user_name'] ) ? $fd['file_user_name'] : '' ) ) : array() );
					$names = array();
					foreach ( $items as $item ) {
						$url  = isset( $item['value'] ) ? $item['value'] : ( isset( $item['url'] ) ? $item['url'] : '' );
						if ( ! $url ) {
							continue;
						}
						$local = str_replace( $upload['baseurl'], $upload['basedir'], $url );
						$orig  = ! empty( $item['file_user_name'] ) ? $item['file_user_name'] : basename( $url );
						if ( ! file_exists( $local ) ) {
							$stats['files_missing']++;
							$log[] = '#' . $cursor . ': soubor nenalezen – ' . $url;
							$names[] = $orig . ' (soubor nenalezen)';
							continue;
						}
						if ( 'live' === $mode ) {
							$dest_dir = trailingslashit( $upload['basedir'] ) . 'webklient-forms/migrated/' . $cursor;
							wp_mkdir_p( $dest_dir );
							$dest = $dest_dir . '/' . wp_unique_filename( $dest_dir, sanitize_file_name( $orig ) );
							if ( copy( $local, $dest ) ) {
								$files[] = array( 'field' => $name, 'file' => $dest, 'url' => str_replace( $upload['basedir'], $upload['baseurl'], $dest ), 'name' => basename( $dest ) );
							} else {
								$log[] = '#' . $cursor . ': soubor se nepodařilo zkopírovat – ' . $local;
							}
						}
						$names[] = $orig;
					}
					$value = implode( "\n", $names );
				}
				if ( 'name' === $ftype && '' === $value ) {
					$value = trim( ( isset( $fd['first'] ) ? $fd['first'] : '' ) . ' ' . ( isset( $fd['last'] ) ? $fd['last'] : '' ) );
				}
				$value = sanitize_textarea_field( $value );
				if ( 'divider' === $ftype || 'html' === $ftype || 'content' === $ftype || 'pagebreak' === $ftype ) {
					continue;
				}

				$row = isset( $by_wpfid[ (string) $fid ] ) ? $by_wpfid[ (string) $fid ] : ( isset( $by_label[ mb_strtolower( $name ) ] ) ? $by_label[ mb_strtolower( $name ) ] : null );
				if ( $row ) {
					$labels[ $row['label'] ] = $value;
					$values[ $row['key'] ]   = $value;
					if ( ! empty( $row['role'] ) ) {
						$values[ $row['role'] ] = $value;
					}
				} else {
					$labels[ 'Původní pole: ' . $name ] = $value; // bez protějšku – zůstane čitelné v detailu i exportu
					$stats['unmapped_fields'][ $fkey . ' / ' . $name ] = true;
				}
			}

			if ( 'dry' === $mode ) {
				$stats['migrated']++;
				$stats['forms'][ $fkey ]['migrated']++;
				continue;
			}

			$display  = ! empty( $values['jmeno'] ) ? $values['jmeno'] : ( ! empty( $values['email'] ) ? $values['email'] : '' );
			// WPForms drží datum odeslání v UTC. Do post_date patří místní čas webu,
			// jinak by se záznamy ve výpisu ukazovaly posunuté o časový pos
			// (např. 18:25 místo 20:25).
			$date_gmt   = $entry['date'] ? $entry['date'] : current_time( 'mysql', true );
			$date_local = get_date_from_gmt( $date_gmt );
			$entry_id   = wp_insert_post(
				array(
					'post_type'     => self::CPT_ENTRY,
					'post_status'   => 'publish',
					'post_title'    => sprintf( '%s – %s – %s', $target->post_title, $display, mysql2date( 'j. n. Y H:i', $date_local ) ),
					'post_date'     => $date_local,
					'post_date_gmt' => $date_gmt,
				),
				true
			);
			if ( is_wp_error( $entry_id ) ) {
				$this->migration_skip( $stats, $fkey, 'záznam se nepodařilo založit' );
				continue;
			}
			update_post_meta( $entry_id, '_wkf_form_type', $target->post_name );
			update_post_meta( $entry_id, '_wkf_fields', $labels );
			update_post_meta( $entry_id, '_wkf_values', $values );
			update_post_meta( $entry_id, '_wkf_email', isset( $values['email'] ) ? $values['email'] : '' );
			update_post_meta( $entry_id, '_wkf_phone', isset( $values['telefon'] ) ? $values['telefon'] : '' );
			update_post_meta( $entry_id, '_wkf_ip', isset( $entry['ip_address'] ) ? sanitize_text_field( $entry['ip_address'] ) : '' );
			update_post_meta( $entry_id, '_wkf_mail_sent', 1 );
			update_post_meta( $entry_id, '_wkf_source', $source );
			update_post_meta( $entry_id, '_wkf_migrated_at', current_time( 'mysql' ) );
			if ( $files ) {
				update_post_meta( $entry_id, '_wkf_files', $files );
				update_post_meta( $entry_id, '_wkf_file_url', $files[0]['url'] );
				update_post_meta( $entry_id, '_wkf_file_path', $files[0]['file'] );
			}
			$existing[ $source ] = true;
			$stats['migrated']++;
			$stats['forms'][ $fkey ]['migrated']++;
		}

		if ( 'live' === $mode ) {
			update_option( 'wkf_migration_state', array( 'cursor' => $cursor, 'stats' => $stats, 'done' => false ), false );
		}
		$log[] = sprintf( 'Zpracováno po záznam #%d – převedeno %d, přeskočeno %d.', $cursor, $stats['migrated'], array_sum( $stats['skipped'] ) );
		wp_send_json_success( array( 'done' => false, 'cursor' => $cursor, 'log' => $log, 'summary' => '' ) );
	}

	private function migration_skip( &$stats, $fkey, $reason ) {
		$stats['skipped'][ $reason ] = isset( $stats['skipped'][ $reason ] ) ? $stats['skipped'][ $reason ] + 1 : 1;
		$stats['forms'][ $fkey ]['skipped']++;
	}

	private function migration_summary( $stats, $mode ) {
		$lines   = array( 'dry' === $mode ? 'Běh nanečisto – nic nebylo zapsáno.' : 'Ostrý běh dokončen.' );
		$lines[] = 'Převedeno: ' . (int) $stats['migrated'] . ', přeskočeno: ' . array_sum( $stats['skipped'] ) . ', chybějících souborů: ' . (int) $stats['files_missing'] . '.';
		foreach ( $stats['forms'] as $fkey => $c ) {
			$lines[] = '  ' . $fkey . ': převedeno ' . $c['migrated'] . ', přeskočeno ' . $c['skipped'];
		}
		foreach ( $stats['skipped'] as $reason => $n ) {
			$lines[] = '  přeskočeno – ' . $reason . ': ' . $n;
		}
		if ( ! empty( $stats['unmapped_fields'] ) ) {
			$lines[] = 'Pole bez protějšku (uložena jako „Původní pole: …"): ' . implode( '; ', array_keys( $stats['unmapped_fields'] ) );
		}
		return implode( "\n", $lines );
	}

	/** Uloží nová nastavení formuláře (předmět, odesílatel, hláška, retence) z pole config. */
	private function save_form_config_meta( $post_id, $config ) {
		update_post_meta( $post_id, '_wkf_subject', isset( $config['subject'] ) ? sanitize_text_field( $config['subject'] ) : '' );
		update_post_meta( $post_id, '_wkf_from_name', isset( $config['from_name'] ) ? sanitize_text_field( $config['from_name'] ) : '' );
		update_post_meta( $post_id, '_wkf_from_email', isset( $config['from_email'] ) ? sanitize_email( $config['from_email'] ) : '' );
		update_post_meta( $post_id, '_wkf_replyto', isset( $config['replyto'] ) ? sanitize_key( $config['replyto'] ) : '' );
		update_post_meta( $post_id, '_wkf_confirm', isset( $config['confirm'] ) ? wp_kses_post( $config['confirm'] ) : '' );
		update_post_meta( $post_id, '_wkf_retention', isset( $config['retention'] ) ? absint( $config['retention'] ) : 0 );
		update_post_meta( $post_id, '_wkf_progress', isset( $config['progress'] ) && in_array( $config['progress'], array( 'text', 'bar' ), true ) ? $config['progress'] : 'none' );
		update_post_meta( $post_id, '_wkf_progress_text', isset( $config['progress_text'] ) ? sanitize_text_field( $config['progress_text'] ) : '' );
	}

	/** Import definice formuláře z JSON – vytvoří koncept. */
	public function import_form_json() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_import_form' );

		if ( empty( $_FILES['wkf_import']['tmp_name'] ) ) {
			wp_die( 'Nebyl vybrán soubor.' );
		}
		$json = file_get_contents( $_FILES['wkf_import']['tmp_name'] );
		$data = json_decode( (string) $json, true );
		if ( empty( $data['wkf_form_export'] ) || empty( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			wp_die( 'Soubor není platný export formuláře Webklient Forms.' );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'   => self::CPT_FORM,
				'post_status' => 'draft',
				'post_title'  => isset( $data['title'] ) ? sanitize_text_field( $data['title'] ) : 'Importovaný formulář',
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			wp_die( 'Formulář se nepodařilo vytvořit.' );
		}

		// Řádky projdou stejnou sanitizací jako při ručním uložení; klíče se zachovají.
		$allowed_types = array_merge( array_keys( $this->builder_field_types() ), array( 'select_zdroj', 'checkbox_zdroj' ) );
		$rows          = array();
		$used          = array();
		foreach ( $data['fields'] as $raw_row ) {
			if ( empty( $raw_row['type'] ) || ! in_array( $raw_row['type'], $allowed_types, true ) ) {
				continue;
			}
			$row = $this->normalize_row( $raw_row );
			$row['voppage'] = 0; // ID stránky je vázané na zdrojový web
			if ( '' === $row['key'] || isset( $used[ $row['key'] ] ) ) {
				$row['key'] = ( $row['key'] ? $row['key'] : 'pole' ) . '_' . ( count( $rows ) + 1 );
			}
			$used[ $row['key'] ] = true;
			$rows[]              = $row;
		}
		update_post_meta( $post_id, '_wkf_fields_def', $rows );

		$config = isset( $data['config'] ) && is_array( $data['config'] ) ? $data['config'] : array();
		update_post_meta( $post_id, '_wkf_button', isset( $config['button'] ) ? sanitize_text_field( $config['button'] ) : '' );
		update_post_meta( $post_id, '_wkf_recipient', isset( $config['recipient'] ) ? $this->sanitize_email_list( $config['recipient'] ) : '' );
		update_post_meta( $post_id, '_wkf_ar_enabled', empty( $config['ar_enabled'] ) ? 0 : 1 );
		update_post_meta( $post_id, '_wkf_ar_subject', isset( $config['ar_subject'] ) ? sanitize_text_field( $config['ar_subject'] ) : '' );
		update_post_meta( $post_id, '_wkf_ar_body', isset( $config['ar_body'] ) ? wp_kses_post( $config['ar_body'] ) : '' );
		update_post_meta( $post_id, '_wkf_q_mode', isset( $config['q_mode'] ) && in_array( $config['q_mode'], array( 'custom', 'off' ), true ) ? $config['q_mode'] : '' );
		update_post_meta( $post_id, '_wkf_q_question', isset( $config['q_question'] ) ? sanitize_text_field( $config['q_question'] ) : '' );
		update_post_meta( $post_id, '_wkf_q_answer', isset( $config['q_answer'] ) ? sanitize_text_field( $config['q_answer'] ) : '' );
		$this->save_form_config_meta( $post_id, $config );

		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/* =========================================================
	 * Dashboard widget
	 * ======================================================= */

	public function register_dashboard_widget() {
		if ( current_user_can( 'edit_posts' ) ) {
			wp_add_dashboard_widget( 'wkf_dashboard', 'Formuláře – poptávky', array( $this, 'render_dashboard_widget' ) );
		}
	}

	public function render_dashboard_widget() {
		$days = isset( $_GET['wkf_dash'] ) && 30 === (int) $_GET['wkf_dash'] ? 30 : 7;

		$entries = get_posts(
			array(
				'post_type'      => self::CPT_ENTRY,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'date_query'     => array( array( 'after' => ( $days - 1 ) . ' days ago', 'inclusive' => true ) ),
			)
		);

		// Počty po dnech a po formulářích.
		$per_day  = array();
		$per_form = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$per_day[ wp_date( 'Y-m-d', strtotime( '-' . $i . ' days' ) ) ] = 0;
		}
		foreach ( $entries as $entry ) {
			$day = wp_date( 'Y-m-d', strtotime( $entry->post_date ) );
			if ( isset( $per_day[ $day ] ) ) {
				$per_day[ $day ]++;
			}
			$form_type              = (string) get_post_meta( $entry->ID, '_wkf_form_type', true );
			$per_form[ $form_type ] = isset( $per_form[ $form_type ] ) ? $per_form[ $form_type ] + 1 : 1;
		}

		// SVG graf (bez závislostí): plocha + linka + body v barvě tlačítka.
		$s      = $this->get_settings();
		$color  = $s['btn_bg'] ? $s['btn_bg'] : '#960000';
		$width  = 300;
		$height = 70;
		$max    = max( 1, max( $per_day ) );
		$count  = count( $per_day );
		$step   = $count > 1 ? $width / ( $count - 1 ) : $width;

		$points = array();
		$x      = 0;
		foreach ( $per_day as $value ) {
			$points[] = round( $x, 1 ) . ',' . round( $height - ( $value / $max ) * ( $height - 8 ) - 2, 1 );
			$x       += $step;
		}
		$line = implode( ' ', $points );
		$area = '0,' . $height . ' ' . $line . ' ' . $width . ',' . $height;

		echo '<style>#wkf_dashboard .wkf-dash-forms{margin:8px 0 0;}#wkf_dashboard .wkf-dash-forms li{display:flex;justify-content:space-between;border-top:1px solid #f0f0f1;padding:6px 2px;margin:0;}#wkf_dashboard .wkf-dash-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;}</style>';

		echo '<div class="wkf-dash-head"><strong>Celkem za období: ' . count( $entries ) . '</strong><span>';
		echo 7 === $days ? '<strong>7 dní</strong>' : '<a href="' . esc_url( admin_url( 'index.php?wkf_dash=7' ) ) . '">7 dní</a>';
		echo ' | ';
		echo 30 === $days ? '<strong>30 dní</strong>' : '<a href="' . esc_url( admin_url( 'index.php?wkf_dash=30' ) ) . '">30 dní</a>';
		echo '</span></div>';

		echo '<svg viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" height="80" preserveAspectRatio="none" role="img" aria-label="Počet odeslaných formulářů po dnech">';
		echo '<polygon points="' . esc_attr( $area ) . '" fill="' . esc_attr( $color ) . '" fill-opacity="0.12"/>';
		echo '<polyline points="' . esc_attr( $line ) . '" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="2"/>';
		if ( $count <= 14 ) {
			foreach ( explode( ' ', $line ) as $point ) {
				list( $px, $py ) = explode( ',', $point );
				echo '<circle cx="' . esc_attr( $px ) . '" cy="' . esc_attr( $py ) . '" r="3" fill="#fff" stroke="' . esc_attr( $color ) . '" stroke-width="2"/>';
			}
		}
		echo '</svg>';

		$first_day = array_keys( $per_day )[0];
		echo '<div style="display:flex;justify-content:space-between;color:#787c82;font-size:11px;"><span>' . esc_html( wp_date( 'j. n.', strtotime( $first_day ) ) ) . '</span><span>dnes</span></div>';

		// Rozpad po formulářích s proklikem do filtrovaného výpisu.
		$schemas = $this->form_schemas();
		echo '<ul class="wkf-dash-forms">';
		foreach ( $schemas as $type => $schema ) {
			$form_count = isset( $per_form[ $type ] ) ? $per_form[ $type ] : 0;
			$url        = admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&wkf_form_filter=' . $type );
			echo '<li><span>' . esc_html( $schema['name'] ) . '</span><a href="' . esc_url( $url ) . '"><strong>' . $form_count . '</strong></a></li>';
			unset( $per_form[ $type ] );
		}
		// Záznamy formulářů, které už neexistují.
		foreach ( $per_form as $type => $form_count ) {
			$url = admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&wkf_form_filter=' . $type );
			echo '<li><span>' . esc_html( $type ) . ' <em>(odstraněný)</em></span><a href="' . esc_url( $url ) . '"><strong>' . $form_count . '</strong></a></li>';
		}
		echo '</ul>';

		// Poslední záznam – jedním kliknutím na to, co přišlo naposled.
		$all_url = admin_url( 'edit.php?post_type=' . self::CPT_ENTRY );
		$latest  = get_posts(
			array(
				'post_type'      => self::CPT_ENTRY,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		echo '<p style="margin:10px 0 0;border-top:1px solid #f0f0f1;padding-top:8px;">';
		if ( $latest ) {
			$last      = $latest[0];
			$last_link = get_edit_post_link( $last->ID );
			$last_name = mb_strimwidth( wp_strip_all_tags( get_the_title( $last ) ), 0, 52, '…' );
			$ago       = human_time_diff( strtotime( $last->post_date_gmt . ' GMT' ), time() );
			echo 'Poslední záznam: ';
			if ( $last_link ) {
				echo '<a href="' . esc_url( $last_link ) . '">' . esc_html( $last_name ) . '</a>';
			} else {
				echo esc_html( $last_name );
			}
			echo ' <span style="color:#787c82;">(před ' . esc_html( $ago ) . ')</span><br>';
		} else {
			echo '<span style="color:#787c82;">Zatím nedorazil žádný záznam.</span><br>';
		}
		echo '<a href="' . esc_url( $all_url ) . '">Všechny záznamy →</a></p>';
	}

	/** Filtr výpisu záznamů podle formuláře. */
	public function entries_filter_dropdown( $post_type ) {
		if ( self::CPT_ENTRY !== $post_type ) {
			return;
		}
		$current = isset( $_GET['wkf_form_filter'] ) ? sanitize_key( $_GET['wkf_form_filter'] ) : '';
		$schemas = $this->form_schemas();
		echo '<select name="wkf_form_filter"><option value="">Všechny formuláře</option>';
		foreach ( $schemas as $type => $schema ) {
			echo '<option value="' . esc_attr( $type ) . '" ' . selected( $current, $type, false ) . '>' . esc_html( $schema['name'] ) . '</option>';
		}
		echo '</select>';

		// Export celého výpisu patří k filtrům – vybrané záznamy se exportují
		// přes hromadné akce. Vykreslí se jen jednou, u horní lišty.
		static $export_links_done = false;
		if ( $export_links_done || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$export_links_done = true;
		$filter_args       = array();
		foreach ( array( 'wkf_form_filter', 'm', 's' ) as $carry ) {
			if ( ! empty( $_GET[ $carry ] ) ) {
				$filter_args[ $carry ] = sanitize_text_field( wp_unslash( $_GET[ $carry ] ) );
			}
		}
		$base = add_query_arg( $filter_args, admin_url( 'admin-post.php?action=wkf_export_entries' ) );
		$hint = $filter_args ? 'Exportovat záznamy podle nastaveného filtru' : 'Exportovat všechny záznamy';
		echo '<span style="margin-left:8px;">Export výpisu: ';
		echo '<a href="' . esc_url( wp_nonce_url( add_query_arg( 'format', 'csv', $base ), 'wkf_export_entries' ) ) . '" title="' . esc_attr( $hint ) . '">CSV</a>';
		if ( class_exists( 'ZipArchive' ) ) {
			echo ' | <a href="' . esc_url( wp_nonce_url( add_query_arg( 'format', 'xlsx', $base ), 'wkf_export_entries' ) ) . '" title="' . esc_attr( $hint ) . '">XLSX</a>';
		}
		echo '</span>';
	}

	public function entries_filter_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || self::CPT_ENTRY !== $query->get( 'post_type' ) ) {
			return;
		}
		if ( ! empty( $_GET['wkf_form_filter'] ) ) {
			$query->set(
				'meta_query',
				array( array( 'key' => '_wkf_form_type', 'value' => sanitize_key( $_GET['wkf_form_filter'] ) ) )
			);
		}
	}

	/** Export vybraných záznamů přímo z nabídky hromadných akcí. */
	public function entries_bulk_actions( $actions ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $actions;
		}
		$actions['wkf_export_csv'] = 'Exportovat do CSV';
		if ( class_exists( 'ZipArchive' ) ) {
			$actions['wkf_export_xlsx'] = 'Exportovat do XLSX';
		}
		return $actions;
	}

	/** Vybrané záznamy se rovnou stočí do souboru; stránka se už nepřekresluje. */
	public function handle_entries_bulk_export( $redirect, $action, $post_ids ) {
		if ( 'wkf_export_csv' !== $action && 'wkf_export_xlsx' !== $action ) {
			return $redirect;
		}
		if ( ! current_user_can( 'manage_options' ) || ! $post_ids ) {
			return add_query_arg( 'wkf_export', 'empty', $redirect );
		}
		$entries = get_posts(
			array(
				'post_type'      => self::CPT_ENTRY,
				'post_status'    => 'any',
				'post__in'       => array_map( 'absint', $post_ids ),
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		nocache_headers();
		$this->export_entries_stream( $entries, 'wkf_export_xlsx' === $action ? 'xlsx' : 'csv' );
		exit;
	}

	/** Export záznamů do CSV nebo XLSX – respektuje aktuální filtr výpisu. */
	public function export_entries() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_export_entries' );

		$format = isset( $_GET['format'] ) && 'xlsx' === $_GET['format'] && class_exists( 'ZipArchive' ) ? 'xlsx' : 'csv';

		$args = array(
			'post_type'      => self::CPT_ENTRY,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		// Přenesené filtry z výpisu záznamů.
		if ( ! empty( $_GET['wkf_form_filter'] ) ) {
			$args['meta_query'] = array( array( 'key' => '_wkf_form_type', 'value' => sanitize_key( $_GET['wkf_form_filter'] ) ) );
		}
		if ( ! empty( $_GET['m'] ) && preg_match( '/^\d{6}$/', $_GET['m'] ) ) {
			$args['m'] = sanitize_text_field( $_GET['m'] );
		}
		if ( ! empty( $_GET['s'] ) ) {
			$args['s'] = sanitize_text_field( wp_unslash( $_GET['s'] ) );
		}
		$this->export_entries_stream( get_posts( $args ), $format );
	}

	/** Sestaví soubor exportu ze zadaných záznamů a odešle ho prohlížeči. */
	private function export_entries_stream( $entries, $format ) {
		// Sloupce: pevný kontext + sjednocení všech popisků polí napříč záznamy
		// (v pořadí prvního výskytu).
		$field_columns = array();
		$rows          = array();
		foreach ( $entries as $entry ) {
			$fields = get_post_meta( $entry->ID, '_wkf_fields', true );
			$fields = is_array( $fields ) ? $fields : array();
			foreach ( $fields as $label => $value ) {
				if ( ! in_array( $label, $field_columns, true ) ) {
					$field_columns[] = $label;
				}
			}
			$rows[] = array(
				'date'    => get_the_date( 'j. n. Y H:i', $entry ),
				'form'    => (string) get_post_meta( $entry->ID, '_wkf_form_type', true ),
				'fields'  => $fields,
				'page'    => (string) get_post_meta( $entry->ID, '_wkf_page_title', true ),
				'url'     => (string) get_post_meta( $entry->ID, '_wkf_page_url', true ),
				'address' => (string) get_post_meta( $entry->ID, '_wkf_address_check', true ),
				'journey' => $this->journey_lines( get_post_meta( $entry->ID, '_wkf_journey', true ) ),
				'file'    => implode( ' | ', array_filter( array_merge( array( (string) get_post_meta( $entry->ID, '_wkf_file_url', true ) ), array_map( function ( $f ) { return isset( $f['url'] ) ? $f['url'] : ''; }, array_slice( (array) get_post_meta( $entry->ID, '_wkf_files', true ), 1 ) ) ) ) ),
				'ip'      => (string) get_post_meta( $entry->ID, '_wkf_ip', true ),
			);
		}

		$journey_columns = array( 'Zdroj návštěvy', 'Hledaný výraz', 'Vstupní stránka', 'Odkud přišel', 'Kampaň (UTM)', 'Prohlédnuté stránky', 'Cesta po webu' );
		$has_journey     = false;
		foreach ( $rows as $row ) {
			if ( ! empty( $row['journey'] ) ) {
				$has_journey = true;
				break;
			}
		}
		$header = array_merge(
			array( 'Datum', 'Formulář' ),
			$field_columns,
			array( 'Odesláno ze stránky', 'URL stránky', 'Ověření adresy (RÚIAN)', 'Soubor', 'IP' ),
			$has_journey ? $journey_columns : array()
		);

		$data = array( $header );
		foreach ( $rows as $row ) {
			$line = array( $row['date'], $row['form'] );
			foreach ( $field_columns as $column ) {
				$line[] = isset( $row['fields'][ $column ] ) ? (string) $row['fields'][ $column ] : '';
			}
			$line[] = $row['page'];
			$line[] = $row['url'];
			$line[] = $row['address'];
			$line[] = $row['file'];
			$line[] = $row['ip'];
			if ( $has_journey ) {
				foreach ( $journey_columns as $column ) {
					$line[] = isset( $row['journey'][ $column ] ) ? $row['journey'][ $column ] : '';
				}
			}
			$data[] = $line;
		}

		$filename = 'zaznamy-formularu-' . gmdate( 'Y-m-d' );
		nocache_headers();

		if ( 'xlsx' === $format ) {
			$this->stream_xlsx( $data, $filename . '.xlsx' );
		}
		$this->stream_csv( $data, $filename . '.csv' );
	}

	/**
	 * CSV se středníkem a BOM (kvůli českému Excelu). Buňky začínající
	 * znaky =, +, -, @ se prefixují apostrofem – obrana proti CSV/formula
	 * injection (Excel by jinak hodnotu z formuláře vyhodnotil jako vzorec).
	 */
	private function stream_csv( $data, $filename ) {
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo "\xEF\xBB\xBF";
		$out = fopen( 'php://output', 'w' );
		foreach ( $data as $line ) {
			$safe = array_map(
				static function ( $cell ) {
					$cell = (string) $cell;
					return preg_match( '/^[=+\-@\t\r]/', $cell ) ? "'" . $cell : $cell;
				},
				$line
			);
			fputcsv( $out, $safe, ';' );
		}
		fclose( $out );
		exit;
	}

	/** Minimální XLSX writer (inline strings, bez závislostí, vyžaduje ZipArchive). */
	private function stream_xlsx( $data, $filename ) {
		$tmp = wp_tempnam( 'wkf-xlsx' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
			$this->stream_csv( $data, str_replace( '.xlsx', '.csv', $filename ) );
		}

		$sheet_rows = '';
		foreach ( $data as $r => $line ) {
			$sheet_rows .= '<row r="' . ( $r + 1 ) . '">';
			foreach ( $line as $c => $cell ) {
				$ref = $this->xlsx_col( $c ) . ( $r + 1 );
				$sheet_rows .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
					. htmlspecialchars( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $cell ), ENT_XML1 | ENT_QUOTES, 'UTF-8' )
					. '</t></is></c>';
			}
			$sheet_rows .= '</row>';
		}

		$zip->addFromString(
			'[Content_Types].xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>'
		);
		$zip->addFromString(
			'_rels/.rels',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'
		);
		$zip->addFromString(
			'xl/workbook.xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Záznamy" sheetId="1" r:id="rId1"/></sheets></workbook>'
		);
		$zip->addFromString(
			'xl/_rels/workbook.xml.rels',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
		);
		$zip->addFromString(
			'xl/worksheets/sheet1.xml',
			'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet_rows . '</sheetData></worksheet>'
		);
		$zip->close();

		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $tmp ) );
		readfile( $tmp );
		unlink( $tmp );
		exit;
	}

	/** Excel označení sloupce (0 => A, 26 => AA…). */
	private function xlsx_col( $index ) {
		$col = '';
		$index++;
		while ( $index > 0 ) {
			$mod   = ( $index - 1 ) % 26;
			$col   = chr( 65 + $mod ) . $col;
			$index = (int) ( ( $index - $mod ) / 26 );
		}
		return $col;
	}

	public function register_entry_cpt() {
		register_post_type(
			self::CPT_ENTRY,
			array(
				'labels'          => array(
					'name'          => 'Záznamy formulářů',
					'singular_name' => 'Záznam formuláře',
					'edit_item'     => 'Detail záznamu',
					'search_items'  => 'Hledat záznamy',
					'not_found'     => 'Žádné záznamy nenalezeny.',
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'    => true,
			)
		);
	}

	public function entry_columns( $columns ) {
		$own = array(
			'cb'          => isset( $columns['cb'] ) ? $columns['cb'] : '<input type="checkbox" />',
			'title'       => 'Záznam',
			'wkf_form'    => 'Formulář',
			'wkf_email'   => 'E-mail',
			'wkf_phone'   => 'Telefon',
			'wkf_mail'    => 'Notifikace',
			'wkf_webhook' => 'Lead API',
		);
		// Sloupec Raynetu se ukáže jen tam, kde je napojení vyplněné.
		if ( $this->raynet_is_configured() ) {
			$own['wkf_raynet'] = 'Raynet';
		}
		$own['date'] = 'Datum';
		return $own;
	}

	public function entry_column_content( $column, $post_id ) {
		switch ( $column ) {
			case 'wkf_form':
				$type    = get_post_meta( $post_id, '_wkf_form_type', true );
				$schemas = $this->form_schemas();
				echo isset( $schemas[ $type ] ) ? esc_html( $schemas[ $type ]['name'] ) : esc_html( $type );
				break;
			case 'wkf_email':
				echo esc_html( get_post_meta( $post_id, '_wkf_email', true ) );
				break;
			case 'wkf_phone':
				echo esc_html( get_post_meta( $post_id, '_wkf_phone', true ) );
				break;
			case 'wkf_raynet':
				$lead_id = (int) get_post_meta( $post_id, '_wkf_raynet_lead_id', true );
				$rn      = (string) get_post_meta( $post_id, '_wkf_raynet_result', true );
				if ( $lead_id ) {
					echo '<span style="color:#008a20;" title="' . esc_attr( $rn ) . '">lead ' . (int) $lead_id . '</span>';
				} elseif ( '' === $rn ) {
					echo '<span class="description">—</span>';
				} else {
					echo '<span style="color:#d63638;" title="' . esc_attr( $rn ) . '">' . esc_html( mb_strimwidth( $rn, 0, 60, '…' ) ) . '</span>';
				}
				break;
			case 'wkf_webhook':
				$wh = (string) get_post_meta( $post_id, '_wkf_webhook_result', true );
				if ( '' === $wh ) {
					echo '<span class="description">—</span>';
				} elseif ( 0 === strpos( $wh, 'předáno' ) ) {
					echo '<span style="color:#008a20;">' . esc_html( $wh ) . '</span>';
				} else {
					echo '<span style="color:#d63638;" title="' . esc_attr( $wh ) . '">' . esc_html( mb_strimwidth( $wh, 0, 60, '…' ) ) . '</span>';
				}
				break;
			case 'wkf_mail':
				if ( get_post_meta( $post_id, '_wkf_mail_sent', true ) ) {
					echo '<span style="color:#008a20;">odeslána</span>';
				} else {
					$mail_error = (string) get_post_meta( $post_id, '_wkf_mail_error', true );
					echo '<span style="color:#d63638;">selhala</span>';
					if ( $mail_error ) {
						echo '<br><span class="description" title="' . esc_attr( $mail_error ) . '">' . esc_html( mb_strimwidth( $mail_error, 0, 90, '…' ) ) . '</span>';
					}
				}
				break;
		}
	}

	/** Filtr záznamů podle typu formuláře nad výpisem. */
	public function entry_filter_dropdown( $post_type ) {
		if ( self::CPT_ENTRY !== $post_type ) {
			return;
		}
		$current = isset( $_GET['wkf_form_type'] ) ? sanitize_key( $_GET['wkf_form_type'] ) : '';
		echo '<select name="wkf_form_type"><option value="">Všechny formuláře</option>';
		foreach ( $this->form_schemas() as $type => $schema ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $type ), selected( $current, $type, false ), esc_html( $schema['name'] ) );
		}
		echo '</select>';
	}

	public function entry_filter_query( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return $query;
		}
		if ( self::CPT_ENTRY !== $query->get( 'post_type' ) ) {
			return $query;
		}
		if ( ! empty( $_GET['wkf_form_type'] ) ) {
			$query->set(
				'meta_query',
				array(
					array(
						'key'   => '_wkf_form_type',
						'value' => sanitize_key( $_GET['wkf_form_type'] ),
					),
				)
			);
		}
		return $query;
	}

	public function entry_meta_box() {
		add_meta_box( 'wkf_entry_data', 'Data formuláře', array( $this, 'render_entry_meta_box' ), self::CPT_ENTRY, 'normal', 'high' );
	}

	public function render_entry_meta_box( $post ) {
		$type    = get_post_meta( $post->ID, '_wkf_form_type', true );
		$schemas = $this->form_schemas();
		$fields  = get_post_meta( $post->ID, '_wkf_fields', true );

		echo '<table class="widefat striped"><tbody>';
		echo '<tr><th style="width:260px;text-align:left;">Formulář</th><td>' . esc_html( isset( $schemas[ $type ] ) ? $schemas[ $type ]['name'] : $type ) . '</td></tr>';

		if ( is_array( $fields ) ) {
			foreach ( $fields as $label => $value ) {
				if ( '' === $value || null === $value ) {
					continue;
				}
				echo '<tr><th style="text-align:left;">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( $value ) ) . '</td></tr>';
			}
		}

		$file_url = get_post_meta( $post->ID, '_wkf_file_url', true );
		if ( $file_url ) {
			echo '<tr><th style="text-align:left;">Nahraný soubor</th><td><a href="' . esc_url( $file_url ) . '" target="_blank" rel="noopener">' . esc_html( basename( $file_url ) ) . '</a></td></tr>';
		}

		$referer_info = $this->referer_line(
			get_post_meta( $post->ID, '_wkf_referer', true ),
			get_post_meta( $post->ID, '_wkf_page_url', true )
		);

		$context = array(
			'Ověření adresy (RÚIAN)' => get_post_meta( $post->ID, '_wkf_address_check', true ),
			'Odesláno ze stránky' => get_post_meta( $post->ID, '_wkf_page_title', true ),
			'URL stránky'         => get_post_meta( $post->ID, '_wkf_page_url', true ),
			'Query parametry'     => get_post_meta( $post->ID, '_wkf_query_string', true ),
			key( $referer_info ) ? key( $referer_info ) : 'Odkaz před odesláním' => (string) current( $referer_info ),
			'Kontext návštěvy'    => $this->journey_html( get_post_meta( $post->ID, '_wkf_journey', true ) ),
			'IP adresa'           => get_post_meta( $post->ID, '_wkf_ip', true ),
			'Webhook / Lead API'  => get_post_meta( $post->ID, '_wkf_webhook_result', true ),
			'RAYNET CRM'          => get_post_meta( $post->ID, '_wkf_raynet_result', true ),
			'Zdroj (migrace)'     => get_post_meta( $post->ID, '_wkf_source', true ) ? get_post_meta( $post->ID, '_wkf_source', true ) . ' (migrováno ' . get_post_meta( $post->ID, '_wkf_migrated_at', true ) . ')' : '',
			// Záznam bez souborů má v metu prázdný řetězec; (array) z něj udělá [''] – proto filtr.
			'Nahrané soubory'     => implode( "\n", array_map( function ( $f ) { return ( isset( $f['field'] ) ? $f['field'] . ': ' : '' ) . $f['url']; }, array_filter( (array) get_post_meta( $post->ID, '_wkf_files', true ), function ( $f ) { return is_array( $f ) && isset( $f['url'] ); } ) ) ),
			'Notifikace odeslána' => get_post_meta( $post->ID, '_wkf_mail_sent', true )
				? 'ano'
				: 'ne' . ( get_post_meta( $post->ID, '_wkf_mail_error', true ) ? ' – ' . get_post_meta( $post->ID, '_wkf_mail_error', true ) : '' ),
			'Potvrzení klientovi' => get_post_meta( $post->ID, '_wkf_autoreply_sent', true ) ? 'ano' : 'ne',
		);
		foreach ( $context as $label => $value ) {
			if ( '' === $value || null === $value ) {
				continue;
			}
			// Kontext návštěvy je předpřipravené HTML (odkazy na navštívené stránky).
			$cell = 'Kontext návštěvy' === $label ? wp_kses_post( $value ) : esc_html( $value );
			echo '<tr><th style="text-align:left;">' . esc_html( $label ) . '</th><td>' . $cell . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/* =========================================================
	 * Administrační menu a stránka nastavení
	 * ======================================================= */

	public function admin_menu() {
		$entries_slug = 'edit.php?post_type=' . self::CPT_ENTRY;
		add_menu_page( 'Formuláře', 'Formuláře', 'manage_options', $entries_slug, '', 'dashicons-feedback', 26 );
		add_submenu_page( $entries_slug, 'Záznamy', 'Záznamy', 'manage_options', $entries_slug );
		add_submenu_page( $entries_slug, 'Formuláře', 'Formuláře', 'manage_options', 'edit.php?post_type=' . self::CPT_FORM );
		add_submenu_page( $entries_slug, 'Log e-mailů', 'Log e-mailů', 'manage_options', 'wkf-mail-log', array( $this, 'render_mail_log_page' ) );
		add_submenu_page( $entries_slug, 'Nastavení', 'Nastavení', 'manage_options', 'wkf-settings', array( $this, 'render_settings_page' ) );
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s       = $this->get_settings();
		$pages   = get_pages( array( 'post_status' => 'publish' ) );
		$schemas = $this->build_base_schemas();
		?>
		<div class="wrap">
			<h1>Webklient formuláře a SMTP – nastavení</h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'wkf_settings_group' ); ?>

				<style>
					.wkf-settings-nav { display:flex; gap:6px; flex-wrap:wrap; margin:12px 0 20px; position:sticky; top:32px; background:#f0f0f1; padding:8px 0; z-index:5; }
					.wkf-settings-nav a { display:inline-block; padding:6px 12px; background:#fff; border:1px solid #c3c4c7; border-radius:4px; text-decoration:none; color:#1d2327; }
					.wkf-settings-nav a:hover { border-color:#960000; color:#960000; }
					.wkf-settings-section { background:#fff; border:1px solid #c3c4c7; border-radius:4px; padding:4px 20px 12px; margin-bottom:20px; scroll-margin-top:90px; }
					.wkf-settings-section h3 { font-size:1em; margin:18px 0 4px; padding-top:14px; border-top:1px solid #f0f0f1; }
					.wkf-settings-section h3:first-of-type { border-top:0; padding-top:0; }
					.wkf-settings-intro { margin-top:-4px; }
					/* Ukládací tlačítko zůstává v dohledu i uprostřed dlouhého nastavení. */
					.wkf-save-sticky { position:fixed; right:24px; bottom:24px; z-index:100; margin:0; padding:10px 14px; background:#fff; border:1px solid #c3c4c7; border-radius:6px; box-shadow:0 2px 14px rgba(0,0,0,.18); }
					.wkf-save-sticky .button { margin:0; }
					/* Místo dole, aby tlačítko nepřekrývalo konec stránky. */
					.wkf-settings-bottom-space { height:70px; }
					@media screen and (max-width:782px) {
						.wkf-save-sticky { right:12px; bottom:12px; }
					}
				</style>
				<p class="description" style="font-size:14px;">Tady je jen to, co platí pro celý web. Pole, příjemce, děkovací stránku, automatickou odpověď i webhook si nastavíte u každého formuláře zvlášť v přehledu <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . self::CPT_FORM ) ); ?>">Formuláře</a>.</p>
				<nav class="wkf-settings-nav">
					<a href="#wkf-sec-email">E-maily</a>
					<a href="#wkf-sec-spam">Ochrana proti spamu</a>
					<a href="#wkf-sec-integrace">Napojení na služby</a>
					<a href="#wkf-sec-raynet">RAYNET CRM</a>
					<a href="#wkf-sec-vzhled">Vzhled</a>
					<a href="#wkf-sec-aktualizace">Aktualizace</a>
				</nav>

				<div class="wkf-settings-section" id="wkf-sec-email">
				<h2 class="wkf-settings-title">E-maily z formulářů</h2>
				<p class="description wkf-settings-intro">Odkud notifikace odcházejí a přes jaký server. Bez SMTP se použije standardní odesílání WordPressu, které mnohé hostingy a schránky zahazují – pokud notifikace nechodí, začněte zde.</p>
				<h3>Odesílatel e-mailů</h3>
				<p class="description">Limit celkové velikosti příloh notifikace: <input type="number" style="width:80px;" min="1" max="50" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[attach_limit_mb]" value="<?php echo esc_attr( $s['attach_limit_mb'] ); ?>"> MB – nad ním notifikace obsahuje jen odkazy ke stažení.</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_from_name">Jméno odesílatele</label></th>
						<td><input type="text" id="wkf_from_name" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[from_name]" value="<?php echo esc_attr( $s['from_name'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_from_email">E-mail odesílatele</label></th>
						<td><input type="email" id="wkf_from_email" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[from_email]" value="<?php echo esc_attr( $s['from_email'] ); ?>"></td>
					</tr>
				</table>

				<h3>SMTP odesílání</h3>
				<?php if ( is_multisite() ) : ?>
					<p class="description">Tohle nastavení platí jen pro <strong><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>. Každý web v síti má vlastní odesílatele, vlastní SMTP server i vlastní log pošty – nastavují se tedy na každém webu zvlášť.</p>
				<?php endif; ?>
				<?php if ( class_exists( 'Webklient_SMTP_Logger_Pro' ) ) : ?>
					<p class="description"><strong>Na webu běží Webklient SMTP Logger Pro – odesílání e-mailů řídí on a nastavení níže se nepoužije.</strong></p>
				<?php endif; ?>
				<?php if ( isset( $_GET['wkf_smtp_test'] ) ) : ?>
					<div class="notice notice-<?php echo 'ok' === $_GET['wkf_smtp_test'] ? 'success' : 'error'; ?> inline"><p>
						<?php
						$test_notice_to = isset( $_GET['wkf_smtp_to'] ) ? sanitize_email( wp_unslash( $_GET['wkf_smtp_to'] ) ) : '';
						if ( 'ok' === $_GET['wkf_smtp_test'] ) {
							echo 'Testovací e-mail byl odeslán' . ( $test_notice_to ? ' na adresu <strong>' . esc_html( $test_notice_to ) . '</strong>' : '' ) . ' – zkontrolujte schránku (i spam).';
						} else {
							echo 'Testovací e-mail' . ( $test_notice_to ? ' na adresu <strong>' . esc_html( $test_notice_to ) . '</strong>' : '' ) . ' se nepodařilo odeslat – zkontrolujte údaje SMTP serveru.';
						}
						if ( isset( $_GET['wkf_smtp_used'] ) && '' !== $_GET['wkf_smtp_used'] ) {
							echo '<br><strong>Odesláno jako:</strong> ' . esc_html( sanitize_text_field( wp_unslash( $_GET['wkf_smtp_used'] ) ) );
						}
						if ( isset( $_GET['wkf_smtp_reason'] ) && '' !== $_GET['wkf_smtp_reason'] ) {
							echo '<br><strong>Důvod:</strong> ' . esc_html( sanitize_text_field( wp_unslash( $_GET['wkf_smtp_reason'] ) ) );
						}
						?>
					</p></div>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_smtp_mode">Režim</label></th>
						<td><select id="wkf_smtp_mode" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[smtp_mode]">
							<option value="" <?php selected( $s['smtp_mode'], '' ); ?>>vypnuto (výchozí odesílání WordPressu)</option>
							<option value="forms" <?php selected( $s['smtp_mode'], 'forms' ); ?>>jen e-maily formulářů</option>
							<option value="all" <?php selected( $s['smtp_mode'], 'all' ); ?>>všechny e-maily webu</option>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_smtp_host">SMTP server</label></th>
						<td><input type="text" id="wkf_smtp_host" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[smtp_host]" value="<?php echo esc_attr( $s['smtp_host'] ); ?>" placeholder="smtp.seznam.cz">
						&nbsp;<label for="wkf_smtp_secure">Zabezpečení:</label> <select id="wkf_smtp_secure" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[smtp_secure]">
							<option value="tls" data-wkf-port="587" <?php selected( $s['smtp_secure'], 'tls' ); ?>>TLS (STARTTLS, port 587)</option>
							<option value="ssl" data-wkf-port="465" <?php selected( $s['smtp_secure'], 'ssl' ); ?>>SSL (port 465)</option>
							<option value="" data-wkf-port="25" <?php selected( $s['smtp_secure'], '' ); ?>>žádné (port 25)</option>
						</select>
						&nbsp;<label for="wkf_smtp_port">Port:</label> <input type="number" id="wkf_smtp_port" style="width:90px;" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[smtp_port]" value="<?php echo esc_attr( $s['smtp_port'] ); ?>">
						<p class="description">Port se při změně zabezpečení doplní sám (TLS 587, SSL 465, bez šifrování 25). Nestandardní port, který si zadáte ručně, zůstane zachován.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_smtp_user">Přihlášení</label></th>
						<td><input type="text" id="wkf_smtp_user" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[smtp_user]" value="<?php echo esc_attr( $s['smtp_user'] ); ?>" placeholder="uživatel (e-mail)" autocomplete="off">
						&nbsp;<input type="password" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[smtp_pass]" value="" placeholder="<?php echo $s['smtp_pass'] ? 'heslo uloženo – vyplňte jen pro změnu' : 'heslo'; ?>" autocomplete="new-password">
						<p class="description">Heslo se ukládá šifrovaně (AES-256, klíč odvozený ze security saltů webu). Odesílatel a jméno se přebírají ze sekce Odesílatel e-mailů výše.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_smtp_test_to">Testovací e-mail</label></th>
						<td>
						<?php if ( $s['smtp_mode'] && $s['smtp_host'] ) : ?>
							<input type="email" id="wkf_smtp_test_to" class="regular-text" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" placeholder="adresa, kam test odejít" autocomplete="off">
							&nbsp;<a id="wkf_smtp_test_btn" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_smtp_test' ), 'wkf_smtp_test' ) ); ?>" class="button">Odeslat testovací e-mail</a>
							<p class="description">Test se odesílá podle <strong>uloženého</strong> nastavení – pokud jste údaje právě měnili, nejdřív nastavení uložte. Prázdné pole = test půjde na adresu přihlášeného uživatele. Když server přihlášení přijme, ale odeslat odmítne, bývá na vině <strong>e-mail odesílatele</strong> v sekci výše – musí patřit k tomu SMTP účtu nebo být jeho povolený alias.</p>
						<?php else : ?>
							<p class="description">Test bude k dispozici po uložení režimu a adresy SMTP serveru.</p>
						<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_mail_log">Log odeslané pošty</label></th>
						<td><label><input type="checkbox" id="wkf_mail_log" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mail_log_enabled]" value="1" <?php checked( ! empty( $s['mail_log_enabled'] ) ); ?>> Zaznamenávat každý odeslaný e-mail webu</label>
						&nbsp;&nbsp;Uchovávat <input type="number" style="width:80px;" min="1" max="365" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mail_log_days]" value="<?php echo esc_attr( $s['mail_log_days'] ); ?>"> dní
						<p class="description">Příjemce, předmět, čas, úspěch či důvod selhání a přes jaký server zpráva šla – včetně pošty, kterou posílají jiné pluginy. Obsah zprávy ani přílohy se neukládají. Výpis a graf najdete v <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-mail-log' ) ); ?>">Log e-mailů</a>; starší záznamy se každý den samy mažou.</p></td>
					</tr>
				</table>
				<script>
				(function(){
					var sec  = document.getElementById('wkf_smtp_secure'),
						port = document.getElementById('wkf_smtp_port');
					if ( sec && port ) {
						// Standardní porty se přepnou samy, ručně zadaný nestandardní port zůstává.
						var standard = [ '', '25', '465', '587' ];
						sec.addEventListener( 'change', function () {
							var opt = sec.options[ sec.selectedIndex ],
								def = opt ? opt.getAttribute( 'data-wkf-port' ) : '';
							if ( ! def ) {
								return;
							}
							if ( standard.indexOf( String( port.value ).trim() ) === -1 ) {
								return;
							}
							port.value = def;
						} );
					}
					var to  = document.getElementById('wkf_smtp_test_to'),
						btn = document.getElementById('wkf_smtp_test_btn');
					if ( ! to || ! btn ) {
						return;
					}
					var base = btn.getAttribute('href');
					function sync() {
						var val = to.value.trim();
						btn.setAttribute( 'href', val ? base + '&wkf_test_to=' + encodeURIComponent( val ) : base );
					}
					to.addEventListener( 'input', sync );
					to.addEventListener( 'keydown', function ( e ) {
						// Enter v poli spustí test, ne uložení celého nastavení.
						if ( 'Enter' === e.key ) {
							e.preventDefault();
							sync();
							btn.click();
						}
					} );
					sync();
				})();
				</script>

				</div>

				<div class="wkf-settings-section" id="wkf-sec-spam">
				<h2 class="wkf-settings-title">Ochrana proti spamu</h2>
				<p class="description wkf-settings-intro">Cloudflare Turnstile chrání všechny formuláře neviditelně; kontrolní otázka je záložní ochrana pro weby bez Turnstile. Formuláře mají navíc vždy honeypot a limit počtu odeslání z jedné adresy.</p>
				<h3>Ochrana proti spamu</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_ts_site">Turnstile Site Key</label></th>
						<td><input type="text" id="wkf_ts_site" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[turnstile_site_key]" value="<?php echo esc_attr( $s['turnstile_site_key'] ); ?>">
						<p class="description">Oba klíče získáte zdarma v <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener">Cloudflare → Turnstile</a>: přidejte web (Add site), vyplňte jeho doménu a Cloudflare vypíše Site Key i Secret Key. Bezplatný účet stačí a web nemusí být na Cloudflare hostovaný.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_ts_secret">Turnstile Secret Key</label></th>
						<td><input type="text" id="wkf_ts_secret" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[turnstile_secret_key]" value="<?php echo esc_attr( $s['turnstile_secret_key'] ); ?>">
						<p class="description">Secret Key je ten druhý z dvojice u téhož webu v <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener">Cloudflare → Turnstile</a>; zůstává na serveru a ověřuje se jím odeslaný formulář. Bez vyplněných klíčů se ověření Turnstile přeskočí.</p></td>
					</tr>
					<tr>
						<th scope="row">Kontrolní otázka</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[antispam_enabled]" value="1" <?php checked( $s['antispam_enabled'] ); ?>> Zobrazovat ve formulářích kontrolní otázku</label></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_as_q">Text otázky</label></th>
						<td><input type="text" id="wkf_as_q" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[antispam_question]" value="<?php echo esc_attr( $s['antispam_question'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_as_a">Správná odpověď</label></th>
						<td><input type="text" id="wkf_as_a" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[antispam_answer]" value="<?php echo esc_attr( $s['antispam_answer'] ); ?>">
						<p class="description">Porovnává se bez ohledu na velikost písmen a mezery na okrajích.</p></td>
					</tr>
				</table>

				</div>

				<div class="wkf-settings-section" id="wkf-sec-integrace">
				<h2 class="wkf-settings-title">Napojení na služby</h2>
				<p class="description wkf-settings-intro">Klíče pro našeptávání adres (Mapy.cz), ověřování adres v RÚIAN a předávání poptávek do CRM nebo automatizací (Make, n8n) přes webhook.</p>
				<h3>API klíče pro našeptávání a ověřování</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_mapy_key">Mapy.cz API klíč</label></th>
						<td><input type="text" id="wkf_mapy_key" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mapy_api_key]" value="<?php echo esc_attr( $s['mapy_api_key'] ); ?>">
						<p class="description">Našeptávání adres funguje i bez klíče (veřejné Photon API nad OSM daty pocházejícími z RÚIAN, omezené na ČR). Vyplněním klíče z <a href="https://developer.mapy.com/" target="_blank" rel="noopener">developer.mapy.com</a> se přepne na Mapy.cz Suggest API s garantovanou kvalitou a kvótou – klíč vznikne po registraci založením projektu v sekci REST API. Volání jdou přes server webu a klíč se nikdy neposílá do prohlížeče.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_fnx_key">RUIAN API klíč (ruian.fnx.io)</label></th>
						<td><input type="text" id="wkf_fnx_key" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[fnx_api_key]" value="<?php echo esc_attr( $s['fnx_api_key'] ); ?>">
						<p class="description">Klíč zdarma na <a href="https://ruian.fnx.io" target="_blank" rel="noopener">ruian.fnx.io</a>. Každá odeslaná adresa realizace se ověří a do notifikace i záznamu se doplní výsledek (shoda, normalizovaná podoba adresy). Ověření nikdy neblokuje odeslání formuláře; prázdné pole = vypnuto.</p></td>
					</tr>
				</table>

				<h3>Kontext návštěvy u poptávek</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Co se ukládá</th>
						<td><p class="description" style="margin-top:0;">Ke každé poptávce se zaznamená <strong>zdroj návštěvy</strong> (vyhledávač, sociální síť, kampaň podle UTM, odkaz z jiného webu, nebo přímý vstup), <strong>vstupní stránka</strong>, <strong>odkud návštěvník přišel</strong> a <strong>cesta po webu</strong> před odesláním. Bez toho by u poptávky zůstala jen stránka s formulářem – server při odeslání nic jiného nevidí.</p>
						<p class="description">Zaznamenává se vždy. Data se drží jen v prohlížeči návštěvníka (sessionStorage, žádné cookies, nic na třetí strany) a odešlou se teprve ve chvíli, kdy návštěvník sám odešle formulář. Uloží se k záznamu a smažou se s ním.</p>
						<p class="description">Délka cesty: maximálně <input type="number" style="width:70px;" min="5" max="100" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[journey_steps]" value="<?php echo esc_attr( $s['journey_steps'] ); ?>"> kroků. Vyhledávače dnes hledaný výraz většinou nepředávají – naplní se hlavně u placených kampaní s <code>utm_term</code>.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_journey_consent">Vázat na souhlas</label></th>
						<td><input type="text" id="wkf_journey_consent" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[journey_consent]" value="<?php echo esc_attr( $s['journey_consent'] ); ?>" placeholder="název_cookie:hodnota (např. wk_consent:analytics)">
						<p class="description">Nepovinné. Když vyplníte, záznam kontextu se pořídí jen tehdy, obsahuje-li uvedená cookie danou hodnotu – tím se dá navázat na cookie lištu, pokud web staví na souhlasu místo oprávněného zájmu. Prázdné = zaznamenávat vždy.</p></td>
					</tr>
				</table>

				<h3>Lead API / webhook</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_webhook_url">URL endpointu</label></th>
						<td><input type="url" id="wkf_webhook_url" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[webhook_url]" value="<?php echo esc_attr( $s['webhook_url'] ); ?>" placeholder="https://crm.example.cz/api/lead/prijem">
						<p class="description">Každé odeslání formuláře se pošle jako JSON POST (id, jmeno, email, telefon, zprava, formular, url a mapa všech polí v <code>pole</code>). Funguje s Lead API, Make, n8n i vlastními systémy. Prázdné = vypnuto.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_webhook_key">Autorizace</label></th>
						<td>Hlavička: <input type="text" id="wkf_webhook_header" style="width:160px;" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[webhook_header]" value="<?php echo esc_attr( $s['webhook_header'] ); ?>">
						&nbsp;Klíč: <input type="password" id="wkf_webhook_key" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[webhook_key]" value="" placeholder="<?php echo $s['webhook_key'] ? 'klíč uložen – vyplňte jen pro změnu' : 'klíč'; ?>" autocomplete="new-password">
						<p class="description">Klíč se ukládá šifrovaně a posílá se v uvedené hlavičce. Výsledek předání vidíte u každého záznamu.</p></td>
					</tr>
				</table>

				</div>

				<div class="wkf-settings-section" id="wkf-sec-raynet">
				<h2 class="wkf-settings-title">RAYNET CRM</h2>
				<p class="description wkf-settings-intro">Odeslané formuláře se zakládají přímo jako leady v Raynetu. Zapíná se u každého formuláře zvlášť; webhook výše funguje dál a dá se používat souběžně.</p>
				<?php
				$rn         = $this->raynet_catalog();
				$rn_note    = isset( $_GET['wkf_raynet_note'] ) ? sanitize_text_field( wp_unslash( $_GET['wkf_raynet_note'] ) ) : '';
				$rn_status  = isset( $_GET['wkf_raynet'] ) ? sanitize_key( $_GET['wkf_raynet'] ) : '';
				$rn_ready   = $this->raynet_is_configured();
				if ( $rn_status ) :
					$rn_class = in_array( $rn_status, array( 'ok', 'test-ok' ), true ) ? 'success' : ( 'part' === $rn_status ? 'warning' : 'error' );
					?>
					<div class="notice notice-<?php echo esc_attr( $rn_class ); ?> inline"><p>
						<?php
						switch ( $rn_status ) {
							case 'ok':
								echo 'Připojení funguje, číselníky i volitelná pole jsou načtené.';
								break;
							case 'part':
								echo 'Připojení funguje, ale část údajů se načíst nepodařilo.';
								break;
							case 'test-ok':
								echo 'Testovací lead se v Raynetu založil.';
								break;
							case 'test-fail':
								echo 'Testovací lead se založit nepodařilo.';
								break;
							default:
								echo 'Připojení k Raynetu se nepodařilo navázat.';
						}
						if ( $rn_note ) {
							echo '<br><strong>Podrobnosti:</strong> ' . esc_html( $rn_note );
						}
						?>
					</p></div>
				<?php endif; ?>

				<h3>Připojení</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_raynet_region">Oblast instance</label></th>
						<td><select id="wkf_raynet_region" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_region]">
							<?php
							foreach ( array(
								'cz'     => 'Česko – app.raynet.cz',
								'sk'     => 'Slovensko – app.raynetcrm.sk',
								'com'    => 'Mezinárodní – app.raynetcrm.com',
								'eu'     => 'EU – eu.raynetcrm.com',
								'custom' => 'vlastní adresa API',
							) as $region_key => $region_label ) :
								?>
								<option value="<?php echo esc_attr( $region_key ); ?>" <?php selected( $s['raynet_region'], $region_key ); ?>><?php echo esc_html( $region_label ); ?></option>
							<?php endforeach; ?>
						</select>
						&nbsp;<input type="url" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_api_url]" value="<?php echo esc_attr( $s['raynet_api_url'] ); ?>" placeholder="https://vlastni.server/api/v2/">
						<p class="description">Vlastní adresa se použije jen u volby „vlastní adresa API“ a musí končit na <code>/api/v2/</code>.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_raynet_instance">Název instance</label></th>
						<td><input type="text" id="wkf_raynet_instance" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_instance]" value="<?php echo esc_attr( $s['raynet_instance'] ); ?>" placeholder="nazev-instance">
						<p class="description">Posílá se v hlavičce <code>X-Instance-Name</code>. Je to ta část, kterou máte v adrese Raynetu po přihlášení.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_raynet_user">Uživatel a API klíč</label></th>
						<td><input type="email" id="wkf_raynet_user" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_user]" value="<?php echo esc_attr( $s['raynet_user'] ); ?>" placeholder="uzivatel@firma.cz" autocomplete="off">
						&nbsp;<input type="password" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_key]" value="" placeholder="<?php echo $s['raynet_key'] ? 'klíč uložen – vyplňte jen pro změnu' : 'API klíč'; ?>" autocomplete="new-password">
						<p class="description">Klíč vytvoří administrátor Raynetu v Nastavení aplikace → Pro vývojáře → API klíče. Ukládá se šifrovaně (AES-256) a nikde se nezobrazuje.</p>
						<p>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_raynet_catalog' ), 'wkf_raynet_catalog' ) ); ?>" class="button">Ověřit připojení a načíst číselníky</a>
							<?php if ( $rn_ready ) : ?>
								&nbsp;<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_raynet_test' ), 'wkf_raynet_test' ) ); ?>" class="button" onclick="return confirm('V Raynetu vznikne testovací lead, který pak můžete smazat. Pokračovat?');">Odeslat testovací lead</a>
							<?php endif; ?>
						</p>
						<p class="description">
						<?php
						if ( $rn['loaded'] ) {
							printf(
								'Načteno %s: %d uživatelů, %d kategorií, %d zdrojů kontaktu, %d volitelných polí.',
								esc_html( mysql2date( 'j. n. Y H:i', $rn['loaded'] ) ),
								count( $rn['owners'] ),
								count( $rn['categories'] ),
								count( $rn['sources'] ),
								count( $rn['fields'] )
							);
						} else {
							echo 'Číselníky zatím načtené nejsou – bez nich nejdou vybrat vlastník, kategorie ani zdroj kontaktu.';
						}
						?>
						</p></td>
					</tr>
				</table>

				<h3>Výchozí hodnoty leadu</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_raynet_subject">Předmět</label></th>
						<td><input type="text" id="wkf_raynet_subject" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_subject]" value="<?php echo esc_attr( $s['raynet_subject'] ); ?>">
						<p class="description">Značky <code>{formular}</code>, <code>{firma}</code>, <code>{jmeno}</code>, <code>{email}</code>, <code>{telefon}</code>. Prázdná značka po sobě nenechá osiřelý oddělovač.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_raynet_priority">Priorita a vlastník</label></th>
						<td><select id="wkf_raynet_priority" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_priority]">
							<?php foreach ( array( 'MINOR' => 'nízká', 'DEFAULT' => 'běžná', 'CRITICAL' => 'kritická' ) as $prio => $prio_label ) : ?>
								<option value="<?php echo esc_attr( $prio ); ?>" <?php selected( $s['raynet_priority'], $prio ); ?>><?php echo esc_html( $prio_label ); ?></option>
							<?php endforeach; ?>
						</select>
						&nbsp;Vlastník:
						<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_owner]">
							<option value="0">– nepřiřazovat –</option>
							<?php foreach ( $rn['owners'] as $owner_id => $owner_name ) : ?>
								<option value="<?php echo (int) $owner_id; ?>" <?php selected( (int) $s['raynet_owner'], (int) $owner_id ); ?>><?php echo esc_html( $owner_name ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row">Kategorie a zdroj</th>
						<td>Kategorie leadu:
						<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_category]">
							<option value="0">– nevyplňovat –</option>
							<?php foreach ( $rn['categories'] as $cat_id => $cat_name ) : ?>
								<option value="<?php echo (int) $cat_id; ?>" <?php selected( (int) $s['raynet_category'], (int) $cat_id ); ?>><?php echo esc_html( $cat_name ); ?></option>
							<?php endforeach; ?>
						</select>
						&nbsp;Zdroj kontaktu:
						<select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_source]">
							<option value="0">– nevyplňovat –</option>
							<?php foreach ( $rn['sources'] as $src_id => $src_name ) : ?>
								<option value="<?php echo (int) $src_id; ?>" <?php selected( (int) $s['raynet_source'], (int) $src_id ); ?>><?php echo esc_html( $src_name ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_raynet_tags">Štítky a upozornění</label></th>
						<td><input type="text" id="wkf_raynet_tags" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_tags]" value="<?php echo esc_attr( $s['raynet_tags'] ); ?>" placeholder="štítky oddělené čárkou">
						&nbsp;<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_notify]" value="<?php echo esc_attr( $s['raynet_notify'] ); ?>" placeholder="e-maily pro upozornění, oddělené čárkou">
						<p class="description">Na uvedené adresy pošle upozornění na nový lead sám Raynet. Notifikace z formuláře se nastavují zvlášť v sekci E-maily.</p></td>
					</tr>
					<tr>
						<th scope="row">Poznámka leadu</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_path]" value="1" <?php checked( ! empty( $s['raynet_path'] ) ); ?>> Připojit i cestu návštěvníka po webu</label>
						<p class="description">Poznámka vždy obsahuje všechna vyplněná pole, název formuláře, stránku odeslání a původ návštěvy. Cesta po webu bývá dlouhá, proto je zvlášť.</p></td>
					</tr>
				</table>

				<h3>Původ návštěvy do volitelných polí</h3>
				<?php if ( ! $rn['fields'] ) : ?>
					<p class="description">Volitelná pole leadu zatím nejsou načtená. Načtěte číselníky tlačítkem výše; pokud v Raynetu žádná volitelná pole u leadu nemáte, tahle část se nepoužije.</p>
				<?php else : ?>
					<p class="description">Ke každému údaji lze přiřadit volitelné pole leadu. Do číselných, logických a datových polí se nic nezapíše, proto se v nabídce neukazují. Když adresa stránky s formulářem nese vlastní UTM, použije se celá tahle sada; jinak ta z cesty návštěvníka.</p>
					<table class="form-table" role="presentation">
						<?php foreach ( $this->raynet_field_tokens() as $token => $token_label ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $token_label ); ?></th>
								<td><select name="<?php echo esc_attr( self::OPTION_KEY ); ?>[raynet_fields][<?php echo esc_attr( $token ); ?>]">
									<option value="">– nepřiřazeno –</option>
									<?php
									$current_field = isset( $s['raynet_fields'][ $token ] ) ? $s['raynet_fields'][ $token ] : '';
									foreach ( $rn['fields'] as $field ) :
										if ( in_array( $field['type'], array( 'BIG_DECIMAL', 'BOOLEAN', 'DATE' ), true ) ) {
											continue;
										}
										?>
										<option value="<?php echo esc_attr( $field['name'] ); ?>" <?php selected( $current_field, $field['name'] ); ?>><?php echo esc_html( $field['label'] . ' (' . $field['name'] . ')' ); ?></option>
									<?php endforeach; ?>
								</select></td>
							</tr>
						<?php endforeach; ?>
					</table>
				<?php endif; ?>

				</div>

				<div class="wkf-settings-section" id="wkf-sec-aktualizace">
				<h2 class="wkf-settings-title">Aktualizace pluginu</h2>
				<p class="description wkf-settings-intro">Plugin se aktualizuje přímo z GitHubu – nové vydání se nabídne v přehledu pluginů jako každá jiná aktualizace. Zdroj je pevně dán repozitářem pluginu a nenastavuje se.</p>
				<?php if ( isset( $_GET['wkf_update'] ) ) :
					$upd = sanitize_text_field( wp_unslash( $_GET['wkf_update'] ) );
					?>
					<div class="notice notice-<?php echo 0 === strpos( $upd, 'new:' ) ? 'warning' : ( 'current' === $upd ? 'success' : 'error' ); ?> inline"><p>
						<?php
						if ( 0 === strpos( $upd, 'new:' ) ) {
							echo 'K dispozici je verze ' . esc_html( substr( $upd, 4 ) ) . ' – nainstalujete ji tlačítkem níže.';
						} elseif ( 'current' === $upd ) {
							echo 'Máte nejnovější vydanou verzi.';
						} else {
							echo 'Vydání se nepodařilo načíst.';
							$upd_reason = get_site_transient( 'wkf_update_error' );
							if ( $upd_reason ) {
								echo '<br><strong>Důvod:</strong> ' . esc_html( $upd_reason );
							}
						}
						?>
					</p></div>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<?php
					$release  = $this->latest_release();
					$has_new  = ! empty( $release['version'] ) && version_compare( $release['version'], WKF_VERSION, '>' );
					$basename = plugin_basename( WKF_PLUGIN_FILE );
					?>
					<tr>
						<th scope="row">Automatické aktualizace</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[auto_update]" value="1" <?php checked( ! empty( $s['auto_update'] ) ); ?>> Instalovat nová vydání sama, bez čekání na kliknutí</label>
						<p class="description">WordPress novou verzi doinstaluje na svém pravidelném cronu, obvykle do půl dne od vydání. Po vypnutí se aktualizace jen nabídne a rozhodnutí zůstane na přepínači u pluginu v přehledu Pluginy.</p></td>
					</tr>
					<tr>
						<th scope="row">Verze</th>
						<td><p class="description">Nainstalováno: <strong><?php echo esc_html( WKF_VERSION ); ?></strong><?php
							if ( $has_new ) {
								echo ', k dispozici <strong>' . esc_html( $release['version'] ) . '</strong>';
							} else {
								echo ', novější vydání není';
							}
						?>. Zdroj: <a href="https://github.com/<?php echo esc_attr( WKF_UPDATE_REPO ); ?>/releases" target="_blank" rel="noopener"><code><?php echo esc_html( WKF_UPDATE_REPO ); ?></code></a>, jen řádná vydání, předběžná (pre-release) nikoliv.</p>
						<p>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_check_update' ), 'wkf_check_update' ) ); ?>" class="button">Zkontrolovat aktualizaci</a>
							<?php if ( $has_new && current_user_can( 'update_plugins' ) ) : ?>
								&nbsp;<a href="<?php echo esc_url( wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $basename ) ), 'upgrade-plugin_' . $basename ) ); ?>" class="button button-primary">Aktualizovat na <?php echo esc_html( $release['version'] ); ?></a>
							<?php endif; ?>
						</p></td>
					</tr>
				</table>
				</div>

				<div class="wkf-settings-section" id="wkf-sec-vzhled">
				<h2 class="wkf-settings-title">Vzhled</h2>
				<p class="description wkf-settings-intro">Barvy tlačítka Odeslat na všech formulářích. Ostatní vzhled přebírá formulář ze šablony webu.</p>
				<p class="description">Podpis pod formulářem: <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[credit]" value="1" <?php checked( ! empty( $s['credit'] ) ); ?>> zobrazovat nenápadný odkaz „Formulář od Webklient.cz"</label></p>

				<h3>Jazyk a e-maily</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_language">Jazyk formulářů</label></th>
						<td>
							<select id="wkf_language" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[language]">
								<option value="auto" <?php selected( $s['language'], 'auto' ); ?>>Automaticky podle jazyka webu</option>
								<?php foreach ( wkf_languages() as $wkf_code => $wkf_name ) : ?>
									<option value="<?php echo esc_attr( $wkf_code ); ?>" <?php selected( $s['language'], $wkf_code ); ?>><?php echo esc_html( $wkf_name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">Tlačítka, chybová hlášení, nahrávání souborů, poděkování a notifikační e-mail. Funguje i s Polylang a WPML, každá jazyková verze webu dostane formulář ve svém jazyce. Jiné jazyky než čeština, slovenština a němčina dostanou angličtinu. Popisky polí, které zadáváte v builderu, se nepřekládají.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Notifikace</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[mail_html]" value="1" <?php checked( ! empty( $s['mail_html'] ) ); ?>> posílat jako grafický HTML e-mail v barvě tlačítka (s textovou alternativou)</label></td>
					</tr>
				</table>

				<h3>Tlačítko Odeslat</h3>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_btn_bg">Barva pozadí</label></th>
						<td><input type="color" id="wkf_btn_bg" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[btn_bg]" value="<?php echo esc_attr( $s['btn_bg'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_btn_bg_hover">Barva pozadí – hover</label></th>
						<td><input type="color" id="wkf_btn_bg_hover" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[btn_bg_hover]" value="<?php echo esc_attr( $s['btn_bg_hover'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_btn_color">Barva textu</label></th>
						<td><input type="color" id="wkf_btn_color" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[btn_color]" value="<?php echo esc_attr( $s['btn_color'] ); ?>"></td>
					</tr>
				</table>

				</div>

				<?php
				// Blok presetů se zobrazuje jen na webech, které je reálně používají.
				// Nepočítá se uložená matice polí (zapisuje se při každém uložení
				// nastavení) ani příjemce rovný výchozí hodnotě (admin e-mail webu).
				$uses_presets = '' !== trim( (string) $s['legacy_map'] );
				$admin_email  = (string) get_option( 'admin_email' );
				foreach ( array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ) as $preset_check ) {
					$preset_recipient = (string) $s[ 'recipient_' . $preset_check ];
					if ( ( '' !== $preset_recipient && $preset_recipient !== $admin_email )
						|| (int) $s[ 'thankyou_' . $preset_check ]
						|| ! empty( $s[ 'autoreply_' . $preset_check . '_enabled' ] ) ) {
						$uses_presets = true;
					}
				}
				if ( $uses_presets ) :
				?>
				<details style="margin:24px 0;border:1px solid #ccd0d4;border-radius:4px;padding:8px 16px;background:#fff;">
				<summary style="cursor:pointer;font-size:1.1em;font-weight:600;padding:6px 0;">Vestavěné presety (kompatibilita) – kontakt, sluzby, kariera, poptavka</summary>
				<p class="description">Historické presety pro shortcody <code>[wk_form type="kontakt|sluzby|kariera|poptavka"]</code> a mapování WPForms. Pro nové formuláře používejte <strong>Formuláře</strong> s tlačítky předloh – tam se vše nastavuje na jednom místě.</p>
				<h2>Zdroje dat</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_kontakt_tax">Kontakt – taxonomie „Typ služby"</label></th>
						<td><input type="text" id="wkf_kontakt_tax" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[kontakt_taxonomy]" value="<?php echo esc_attr( $s['kontakt_taxonomy'] ); ?>">
						<p class="description">Ponechte prázdné, pokud kontaktní formulář nemá mít výběr služby (např. <code>category</code>).</p></td>
					</tr>
					<tr>
						<th scope="row">Poptávka služeb – zdroj nabídky</th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[sluzby_source]" value="taxonomy" <?php checked( $s['sluzby_source'], 'taxonomy' ); ?>> Taxonomie</label>
							&nbsp;&nbsp;
							<label><input type="radio" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[sluzby_source]" value="post_type" <?php checked( $s['sluzby_source'], 'post_type' ); ?>> Post type</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_sluzby_slug">Poptávka služeb – slug zdroje</label></th>
						<td><input type="text" id="wkf_sluzby_slug" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[sluzby_slug]" value="<?php echo esc_attr( $s['sluzby_slug'] ); ?>">
						<p class="description">Slug taxonomie (např. <code>category</code>) nebo post typu (např. <code>sluzba</code>).</p></td>
					</tr>
					<tr>
						<th scope="row">Výchozí rubrika</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[exclude_default_cat]" value="1" <?php checked( $s['exclude_default_cat'] ); ?>> Skrýt výchozí rubriku (Nezařazené), pokud je zdrojem <code>category</code></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_kariera_pt">Kariéra – post type pozic</label></th>
						<td><input type="text" id="wkf_kariera_pt" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[kariera_post_type]" value="<?php echo esc_attr( $s['kariera_post_type'] ); ?>">
						<p class="description">Kariérní formulář nabízí publikované příspěvky tohoto post typu (výchozí <code>job</code>).</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="wkf_interests">Poptávka – volby „Zajímám se o"</label></th>
						<td><textarea id="wkf_interests" class="large-text" rows="6" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[poptavka_interests]"><?php echo esc_textarea( $s['poptavka_interests'] ); ?></textarea>
						<p class="description">Jedna volba na řádek. Ponechte prázdné, pokud se checkboxy nemají zobrazovat.</p></td>
					</tr>
				</table>

				<h2>Kompatibilita s WPForms</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wkf_legacy_map">Mapování starých shortcodů</label></th>
						<td><textarea id="wkf_legacy_map" class="large-text code" rows="6" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[legacy_map]" placeholder="20469 = kontakt&#10;20512 = poptavka"><?php echo esc_textarea( $s['legacy_map'] ); ?></textarea>
						<p class="description">Staré shortcody <code>[wpforms id="..."]</code> v obsahu a šablonách zůstanou funkční – zde přiřaďte každému WPForms ID typ nového formuláře, jedna dvojice <code>ID = typ</code> na řádek. Typy: <code>kontakt</code> (jméno, e-mail, telefon, zpráva), <code>sluzby</code> (poptávka služeb – výběr služby, adresa realizace, podrobnosti), <code>kariera</code> (pozice + životopis), <code>poptavka</code> (obecná poptávka s checkboxy zájmů, bez adresy). Převzetí shortcodu se aktivuje až po deaktivaci pluginu WPForms; dokud je WPForms aktivní, formuláře vykresluje on. Atributy <code>title</code> a <code>description</code> se ignorují.</p></td>
					</tr>
				</table>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Pole IČO</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[ico_enabled]" value="1" <?php checked( $s['ico_enabled'] ); ?>> Zobrazovat ve všech formulářích volitelné pole IČO s našeptáváním z ARES</label>
						<p class="description">Návštěvník začne psát IČO nebo název firmy a z registru ARES se mu nabídne firma – výběrem se doplní IČO, název do pole jména a případně sídlo do adresy.</p></td>
					</tr>
				</table>

				<?php foreach ( $schemas as $type => $schema ) : ?>
					<h2><?php echo esc_html( $schema['name'] ); ?> – <code>[wk_form type="<?php echo esc_attr( $type ); ?>"]</code></h2>
					<table class="widefat striped" style="max-width:640px;margin-bottom:12px;">
						<thead><tr><th>Pole</th><th style="width:90px;">Zobrazit</th><th style="width:90px;">Povinné</th></tr></thead>
						<tbody>
						<?php foreach ( $schema['fields'] as $field ) :
							$state    = $this->field_state( $type, $field );
							$is_email = 'email' === $field['key'];
							$base     = self::OPTION_KEY . '[field_overrides][' . esc_attr( $type ) . '][' . esc_attr( $field['key'] ) . ']';
						?>
							<tr>
								<td><?php echo esc_html( $field['label'] ); ?> <code style="opacity:.6;"><?php echo esc_html( $field['key'] ); ?></code></td>
								<td>
									<?php if ( $is_email ) : ?>
										<input type="checkbox" checked disabled><input type="hidden" name="<?php echo esc_attr( $base ); ?>[enabled]" value="1">
									<?php else : ?>
										<input type="checkbox" name="<?php echo esc_attr( $base ); ?>[enabled]" value="1" <?php checked( $state['enabled'] ); ?>>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $is_email ) : ?>
										<input type="checkbox" checked disabled><input type="hidden" name="<?php echo esc_attr( $base ); ?>[required]" value="1">
									<?php else : ?>
										<input type="checkbox" name="<?php echo esc_attr( $base ); ?>[required]" value="1" <?php checked( $state['required'] ); ?>>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="wkf_rec_<?php echo esc_attr( $type ); ?>">Příjemce notifikace</label></th>
							<td><input type="text" id="wkf_rec_<?php echo esc_attr( $type ); ?>" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[recipient_<?php echo esc_attr( $type ); ?>]" value="<?php echo esc_attr( $s[ 'recipient_' . $type ] ); ?>">
							<p class="description">Více adres oddělte čárkou.</p></td>
						</tr>
						<tr>
							<th scope="row"><label for="wkf_ty_<?php echo esc_attr( $type ); ?>">Děkovací stránka</label></th>
							<td>
								<select id="wkf_ty_<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[thankyou_<?php echo esc_attr( $type ); ?>]">
									<option value="0">— nepřesměrovávat, zobrazit hlášku —</option>
									<?php foreach ( $pages as $p ) : ?>
										<option value="<?php echo (int) $p->ID; ?>" <?php selected( $s[ 'thankyou_' . $type ], $p->ID ); ?>><?php echo esc_html( $p->post_title ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row">Automatická odpověď klientovi</th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[autoreply_<?php echo esc_attr( $type ); ?>_enabled]" value="1" <?php checked( $s[ 'autoreply_' . $type . '_enabled' ] ); ?>> Posílat potvrzení klientovi</label>
							<p class="description">Zástupné značky: <code>{jmeno}</code>, <code>{email}</code>, <code>{telefon}</code>, <code>{sluzba}</code>, <code>{pozice}</code>, <code>{zprava}</code> a další podle klíčů polí. E-mail se odesílá jako HTML v e-mailově bezpečné šabloně.</p></td>
						</tr>
						<tr>
							<th scope="row"><label for="wkf_ar_<?php echo esc_attr( $type ); ?>_subject">Předmět potvrzení</label></th>
							<td><input type="text" id="wkf_ar_<?php echo esc_attr( $type ); ?>_subject" class="large-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[autoreply_<?php echo esc_attr( $type ); ?>_subject]" value="<?php echo esc_attr( $s[ 'autoreply_' . $type . '_subject' ] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row">Text potvrzení</th>
							<td>
							<?php
							wp_editor(
								$s[ 'autoreply_' . $type . '_body' ],
								'wkf_ar_' . $type . '_body',
								array(
									'textarea_name' => self::OPTION_KEY . '[autoreply_' . $type . '_body]',
									'textarea_rows' => 6,
									'media_buttons' => false,
									'teeny'         => true,
									'quicktags'     => true,
								)
							);
							?>
							</td>
						</tr>
					</table>
				<?php endforeach; ?>
				</details>
				<?php endif; ?>

				<?php
				$hidden_boxes = array();
				foreach ( $this->hideable_boxes() as $box_key => $box ) {
					if ( get_option( $box['option'] ) ) {
						$hidden_boxes[ $box_key ] = $box;
					}
				}
				if ( $hidden_boxes ) :
					?>
					<p class="description">Skryté nápovědné bloky:
					<?php foreach ( $hidden_boxes as $box_key => $box ) : ?>
						<strong><?php echo esc_html( $box['label'] ); ?></strong> (<?php echo esc_html( $box['where'] ); ?>)
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_toggle_box&wkf_box=' . $box_key . '&wkf_show=1' ), 'wkf_toggle_box' ) ); ?>">zobrazit znovu</a><?php echo count( $hidden_boxes ) > 1 ? ' &nbsp;' : ''; ?>
					<?php endforeach; ?>
					</p>
				<?php endif; ?>

				<div class="wkf-settings-bottom-space"></div>
				<div class="wkf-save-sticky"><?php submit_button( 'Uložit nastavení', 'primary', 'submit', false ); ?></div>
			</form>
			<script>
			(function(){
				// Výsledek testu SMTP i kontroly aktualizace se nese v adrese stránky.
				// Po zobrazení se z ní odstraní, aby obnovení stránky, tlačítko zpět ani
				// obnovená záložka neukazovaly starý výsledek jako aktuální.
				if ( ! window.history || ! window.history.replaceState || ! window.URL ) {
					return;
				}
				var url   = new URL( window.location.href ),
					keys  = [ 'wkf_smtp_test', 'wkf_smtp_to', 'wkf_smtp_reason', 'wkf_smtp_used', 'wkf_update', 'wkf_raynet', 'wkf_raynet_note' ],
					dirty = false;
				keys.forEach( function ( key ) {
					if ( url.searchParams.has( key ) ) {
						url.searchParams.delete( key );
						dirty = true;
					}
				} );
				if ( dirty ) {
					window.history.replaceState( null, '', url.toString() );
				}

				// Uložení nastavení vrací stránku na začátek. Zapamatujeme si, kde
				// uživatel byl, a po návratu ho tam vrátíme – s tlačítkem v rohu se ukládá
				// odkudkoli, takže skok nahoru je pokaždé ztráta místa.
				var form = document.querySelector('.wrap form[action$="options.php"]');
				if ( form ) {
					form.addEventListener( 'submit', function () {
						try {
							sessionStorage.setItem( 'wkfSettingsScroll', String( window.scrollY ) );
						} catch ( e ) {}
					} );
				}
				try {
					var saved = sessionStorage.getItem( 'wkfSettingsScroll' );
					if ( null !== saved ) {
						sessionStorage.removeItem( 'wkfSettingsScroll' );
						if ( ! window.location.hash ) {
							window.scrollTo( 0, parseInt( saved, 10 ) || 0 );
						}
					}
				} catch ( e ) {}
			})();
			</script>
		</div>
		<?php
	}

	/* =========================================================
	 * Assety
	 * ======================================================= */

	/**
	 * Sledovací skript běží na celém webu (jinak by cesta začínala až na
	 * stránce s formulářem). Data zůstávají v sessionStorage prohlížeče.
	 */
	public function enqueue_journey() {
		$s = $this->get_settings();
		if ( is_admin() ) {
			return;
		}
		// Volitelná vazba na souhlas: skript se načte, jen když cookie nese danou hodnotu.
		if ( $s['journey_consent'] ) {
			list( $cookie_name, $needle ) = array_pad( explode( ':', $s['journey_consent'], 2 ), 2, '' );
			$cookie_name = trim( $cookie_name );
			$needle      = trim( $needle );
			if ( ! isset( $_COOKIE[ $cookie_name ] ) || ( '' !== $needle && false === strpos( wp_unslash( $_COOKIE[ $cookie_name ] ), $needle ) ) ) {
				return;
			}
		}
		wp_enqueue_script( 'wkf-journey', WKF_PLUGIN_URL . 'assets/journey.js', array(), WKF_VERSION, false );
		wp_localize_script( 'wkf-journey', 'wkfJourneyConfig', array( 'maxSteps' => (int) $s['journey_steps'] ) );
	}

	public function register_assets() {
		wp_register_style( 'wkf-forms', WKF_PLUGIN_URL . 'assets/forms.css', array(), WKF_VERSION );
		wp_register_script( 'wkf-forms', WKF_PLUGIN_URL . 'assets/forms.js', array(), WKF_VERSION, true );
		wp_register_script( 'cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true );
	}

	private function enqueue_assets() {
		$s = $this->get_settings();
		wp_enqueue_style( 'wkf-forms' );
		wp_add_inline_style(
			'wkf-forms',
			sprintf(
				'.wkf-form{--wkf-brand:%1$s;}.wkf-submit{padding:10px 20px;border-radius:8px;background:%1$s;color:%3$s;border:none;font-size:18px;font-weight:800;}.wkf-submit:hover{background:%2$s;color:%3$s;}',
				esc_attr( $s['btn_bg'] ),
				esc_attr( $s['btn_bg_hover'] ),
				esc_attr( $s['btn_color'] )
			)
		);
		wp_enqueue_script( 'wkf-forms' );
		if ( $s['turnstile_site_key'] ) {
			wp_enqueue_script( 'cf-turnstile' );
		}
		wp_localize_script(
			'wkf-forms',
			'wkfForms',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'lang'    => wkf_lang(),
				'i18n'    => wkf_js_strings(),
			)
		);
	}

	/* =========================================================
	 * Shortcode a generický renderer
	 * ======================================================= */

	public function register_shortcode() {
		add_shortcode( 'wk_form', array( $this, 'render_form_shortcode' ) );
	}

	/**
	 * Kompatibilita se starými shortcody [wpforms id="..."].
	 * Registruje se jen v případě, že plugin WPForms není aktivní,
	 * aby nedošlo ke konfliktu během postupné migrace.
	 */
	public function register_legacy_shortcode() {
		if ( ! shortcode_exists( 'wpforms' ) ) {
			add_shortcode( 'wpforms', array( $this, 'render_legacy_shortcode' ) );
		}
		if ( ! shortcode_exists( 'contact-form-7' ) && ! class_exists( 'WPCF7' ) ) {
			add_shortcode( 'contact-form-7', array( $this, 'render_legacy_cf7_shortcode' ) );
		}
	}

	/**
	 * Mapa starých shortcodů na typy formulářů. Skládá se z globálního
	 * nastavení („ID = typ", jen WPForms) a z mapování u jednotlivých
	 * vlastních formulářů (WPForms i Contact Form 7); to má přednost.
	 */
	private function legacy_map( $system = 'wpforms' ) {
		$map = array();

		// Globální mapování z nastavení (historické, pouze WPForms).
		if ( 'wpforms' === $system ) {
			$s = $this->get_settings();
			foreach ( explode( "\n", (string) $s['legacy_map'] ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$parts = preg_split( '/[=\s]+/', $line, 2 );
				if ( 2 !== count( $parts ) ) {
					continue;
				}
				$id   = trim( $parts[0] );
				$type = sanitize_key( trim( $parts[1] ) );
				if ( $id && $type ) {
					$map[ $id ] = $type;
				}
			}
		}

		// Mapování z jednotlivých vlastních formulářů (má přednost).
		$meta_key = 'wpforms' === $system ? '_wkf_legacy_wpforms' : '_wkf_legacy_cf7';
		$posts    = get_posts( array( 'post_type' => self::CPT_FORM, 'post_status' => 'publish', 'posts_per_page' => -1 ) );
		foreach ( $posts as $post ) {
			$ids = get_post_meta( $post->ID, $meta_key, true );
			foreach ( array_filter( array_map( 'trim', explode( ',', (string) $ids ) ) ) as $id ) {
				$map[ $id ] = $post->post_name;
			}
		}

		return $map;
	}

	public function render_legacy_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'          => 0,
				'title'       => 'false',
				'description' => 'false',
			),
			$atts,
			'wpforms'
		);

		$id  = trim( (string) $atts['id'] );
		$map = $this->legacy_map( 'wpforms' );

		if ( '' === $id || empty( $map[ $id ] ) ) {
			return current_user_can( 'manage_options' )
				? '<p><strong>Webklient Forms:</strong> shortcode <code>[wpforms id="' . esc_html( $id ) . '"]</code> nemá přiřazený formulář. Doplňte mapování v nastavení vlastního formuláře, nebo v Nastavení → Kompatibilita s WPForms.</p>'
				: '';
		}

		return $this->render_form_shortcode( array( 'type' => $map[ $id ] ) );
	}

	/** Kompatibilita se shortcody Contact Form 7 ([contact-form-7 id="..."]). */
	public function render_legacy_cf7_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => '', 'title' => '', 'html_id' => '', 'html_class' => '' ), $atts, 'contact-form-7' );

		$id  = trim( (string) $atts['id'] );
		$map = $this->legacy_map( 'cf7' );

		if ( '' === $id || empty( $map[ $id ] ) ) {
			return current_user_can( 'manage_options' )
				? '<p><strong>Webklient Forms:</strong> shortcode <code>[contact-form-7 id="' . esc_html( $id ) . '"]</code> nemá přiřazený formulář. Doplňte ID v nastavení vlastního formuláře (Převzetí starých shortcodů).</p>'
				: '';
		}

		return $this->render_form_shortcode( array( 'type' => $map[ $id ] ) );
	}

	public function render_form_shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'type' => 'kontakt', 'button' => '', 'sluzba' => '' ), $atts, 'wk_form' );
		$type    = sanitize_key( $atts['type'] );
		$schemas = $this->form_schemas();

		if ( ! isset( $schemas[ $type ] ) ) {
			return current_user_can( 'manage_options' )
				? '<p><strong>Webklient Forms:</strong> neznámý typ formuláře „' . esc_html( $type ) . '". Dostupné typy: ' . esc_html( implode( ', ', array_keys( $schemas ) ) ) . '.</p>'
				: '';
		}

		$this->enqueue_assets();

		$schema = $schemas[ $type ];

		// Atribut sluzba="..." napevno předvyplní pole služby a skryje dropdown
		// (typicky na stránce konkrétní služby). Hodnota musí odpovídat existující položce.
		$fixed_service = sanitize_text_field( $atts['sluzba'] );
		if ( $fixed_service ) {
			foreach ( $schema['fields'] as $index => $field ) {
				if ( 'sluzba' === $field['key'] && 'select_dynamic' === $field['type'] ) {
					if ( in_array( $fixed_service, $this->dynamic_options( $field ), true ) ) {
						$schema['fields'][ $index ]['fixed_value'] = $fixed_service;
					} elseif ( current_user_can( 'manage_options' ) ) {
						return '<p><strong>Webklient Forms:</strong> služba „' . esc_html( $fixed_service ) . '" neexistuje ve zdroji nabídky. Zkontrolujte atribut <code>sluzba</code> shortcodu.</p>';
					}
					break;
				}
			}
		}

		$button = $atts['button'] ? $atts['button'] : $schema['button'];
		$html   = $this->render_schema( $type, $schema, $button );

		// Formulář běží na vestavěném presetu (žádný vlastní formulář ho
		// nenahradil): přihlášeným redaktorům se nad ním ukáže, kam chodí
		// notifikace a jak formulář převzít. Návštěvníci lištu nevidí.
		$is_preset = in_array( $type, array( 'kontakt', 'sluzby', 'kariera', 'poptavka' ), true ) && empty( $schema['_custom'] );
		if ( $is_preset && is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			$config    = $this->form_config( $type );
			$recipient = $config['recipient'] ? $config['recipient'] : get_option( 'admin_email' );
			$forms_url = admin_url( 'edit.php?post_type=' . self::CPT_FORM );
			$note      = '<div class="wkf-admin-note" style="margin:0 0 12px;padding:10px 14px;background:#fcf9e8;border:1px solid #dba617;border-radius:4px;font-size:14px;line-height:1.5;">'
				. '<strong>Poznámka pro redakci</strong> (návštěvníci ji nevidí): formulář běží na vestavěném presetu „' . esc_html( $type ) . '" a notifikace chodí na <strong>' . esc_html( $recipient ) . '</strong>. '
				. 'Odeslané zprávy najdete v <a href="' . esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY ) ) . '">Záznamech</a>. '
				. 'Po otevření přehledu <a href="' . esc_url( $forms_url ) . '">Formuláře</a> se automaticky převede na editovatelný formulář se stejnými poli i nastavením.'
				. '</div>';
			$html = $note . $html;
		}

		return $html;
	}

	/** Vykreslí posloupnost polí; dvojice polovičních polí vedle sebe. */
	private function render_field_sequence( $type, $fields ) {
		$count = count( $fields );
		$i     = 0;
		while ( $i < $count ) {
			$field = $fields[ $i ];
			if ( ! empty( $field['half'] ) && isset( $fields[ $i + 1 ] ) && ! empty( $fields[ $i + 1 ]['half'] ) ) {
				echo '<div class="wkf-row"><div class="wkf-col">';
				$this->render_field_wrapped( $type, $field );
				echo '</div><div class="wkf-col">';
				$this->render_field_wrapped( $type, $fields[ $i + 1 ] );
				echo '</div></div>';
				$i += 2;
				continue;
			}
			$this->render_field_wrapped( $type, $field );
			$i++;
		}
	}

	/** Vykreslí pole; podmíněná pole obalí kontejnerem s data atributy pro JS. */
	private function render_field_wrapped( $form_type, $field ) {
		ob_start();
		$this->render_field( $form_type, $field );
		$html = ob_get_clean();

		// Nápověda pod polem (soubor si ji vypisuje sám).
		if ( ! empty( $field['hint'] ) && ! in_array( $field['type'], array( 'file', 'heading', 'content', 'hidden' ), true ) ) {
			$pos = strrpos( $html, '</div>' );
			$tag = '</div>';
			if ( substr( rtrim( $html ), -11 ) === '</fieldset>' ) {
				$pos = strrpos( $html, '</fieldset>' );
				$tag = '</fieldset>';
			}
			if ( false !== $pos ) {
				$html = substr( $html, 0, $pos ) . '<p class="wkf-hint">' . esc_html( $field['hint'] ) . '</p>' . substr( $html, $pos );
			}
		}

		if ( empty( $field['cond'] ) ) {
			echo $html; // phpcs:ignore -- složeno z escapovaných částí
			return;
		}
		echo '<div class="wkf-cond" data-wkf-cond="' . esc_attr( wp_json_encode( $field['cond'], JSON_UNESCAPED_UNICODE ) ) . '" data-wkf-cond-key="' . esc_attr( $field['key'] ) . '" hidden>';
		echo $html; // phpcs:ignore
		echo '</div>';
	}

	/**
	 * Je pole viditelné? Vyhodnotí režim zobrazit/skrýt a skupiny pravidel
	 * (skupiny = NEBO, pravidla ve skupině = A). Řídicí pole, které je samo
	 * skryté, se chová jako prázdné – přes libovolný počet úrovní.
	 */
	private function cond_met( $field, $all_fields = array(), $depth = 0 ) {
		// Pole ve skrytém kroku je skryté bez ohledu na vlastní podmínku.
		if ( ! empty( $field['step_cond'] ) && $depth < 10 ) {
			if ( ! $this->cond_met( array( 'key' => '', 'cond' => $field['step_cond'] ), $all_fields, $depth + 1 ) ) {
				return false;
			}
		}
		if ( empty( $field['cond'] ) || empty( $field['cond']['groups'] ) ) {
			return true;
		}
		$by_key = array();
		foreach ( $all_fields as $f ) {
			if ( isset( $f['key'] ) ) {
				$by_key[ $f['key'] ] = $f;
			}
		}
		$any_group = false;
		foreach ( $field['cond']['groups'] as $group ) {
			$all_rules = true;
			foreach ( $group as $rule ) {
				$values = array();
				$ctrl   = isset( $by_key[ $rule['field'] ] ) ? $by_key[ $rule['field'] ] : null;
				$hidden = $ctrl && $depth < 10 && ! $this->cond_met( $ctrl, $all_fields, $depth + 1 );
				if ( ! $hidden ) {
					$posted = 'wkf_' . $rule['field'];
					if ( isset( $_POST[ $posted ] ) ) {
						$values = is_array( $_POST[ $posted ] )
							? array_map( 'sanitize_text_field', array_map( 'wp_unslash', $_POST[ $posted ] ) )
							: array( sanitize_text_field( wp_unslash( $_POST[ $posted ] ) ) );
					}
					$values = array_values( array_filter( $values, 'strlen' ) );
				}
				if ( ! $this->rule_matches( $rule['op'], $values, isset( $rule['value'] ) ? $rule['value'] : '' ) ) {
					$all_rules = false;
					break;
				}
			}
			if ( $all_rules ) {
				$any_group = true;
				break;
			}
		}
		return 'hide' === $field['cond']['mode'] ? ! $any_group : $any_group;
	}

	/** Vyhodnocení jednoho pravidla nad hodnotami řídicího pole (stejná logika jako v JS). */
	private function rule_matches( $op, $values, $expected ) {
		$joined = implode( "\n", $values );
		$lower  = mb_strtolower( $joined );
		$exp_l  = mb_strtolower( (string) $expected );
		switch ( $op ) {
			case 'empty':
				return empty( $values );
			case 'not_empty':
				return ! empty( $values );
			case 'eq':
				return in_array( (string) $expected, $values, true );
			case 'neq':
				return ! in_array( (string) $expected, $values, true );
			case 'contains':
				return '' !== $exp_l && false !== mb_strpos( $lower, $exp_l );
			case 'not_contains':
				return '' === $exp_l || false === mb_strpos( $lower, $exp_l );
			case 'starts':
				return '' !== $exp_l && 0 === mb_strpos( $lower, $exp_l );
			case 'ends':
				return '' !== $exp_l && mb_substr( $lower, -mb_strlen( $exp_l ) ) === $exp_l;
			case 'gt':
				return $values && is_numeric( str_replace( ',', '.', $values[0] ) ) && (float) str_replace( ',', '.', $values[0] ) > (float) str_replace( ',', '.', $expected );
			case 'lt':
				return $values && is_numeric( str_replace( ',', '.', $values[0] ) ) && (float) str_replace( ',', '.', $values[0] ) < (float) str_replace( ',', '.', $expected );
		}
		return false;
	}

	/** Vykreslení formuláře podle schématu; v režimu náhledu bez antispamu a kontextu. */
	private function render_schema( $type, $schema, $button, $preview = false ) {
		// Výchozí popisek tlačítka v jazyce formuláře (vlastní popisek zůstává).
		if ( '' === (string) $button || 'Odeslat' === $button ) {
			$button = wkf_t( 'submit' );
		}
		$has_file = false;
		foreach ( $schema['fields'] as $field ) {
			if ( 'file' === $field['type'] ) {
				$has_file = true;
			}
		}

		ob_start();
		if ( $preview ) {
			// Náhled žije uvnitř admin formuláře editace příspěvku – vnořený
			// <form> by HTML parser při innerHTML zahodil, proto obal jako <div>.
			echo '<div class="wkf-form wkf-form-' . esc_attr( $type ) . '">';
		} else {
			echo '<form class="wkf-form wkf-form-' . esc_attr( $type ) . '" data-wkf-form="' . esc_attr( $type ) . '" method="post" novalidate';
			echo $has_file ? ' enctype="multipart/form-data">' : '>';
		}

		// Rozdělení do kroků podle zlomů (formulář bez zlomu = jeden krok).
		$steps = array( array( 'fields' => array(), 'title' => '', 'btn_next' => '', 'btn_prev' => '', 'hide_prev' => false, 'cond' => null ) );
		foreach ( $schema['fields'] as $field ) {
			if ( 'pagebreak' === $field['type'] ) {
				$steps[] = array(
					'fields'    => array(),
					'title'     => $field['label'],
					'btn_next'  => $field['btn_next'],
					'btn_prev'  => $field['btn_prev'],
					'hide_prev' => ! empty( $field['hide_prev'] ),
					'cond'      => ! empty( $field['cond'] ) ? $field['cond'] : null,
				);
				continue;
			}
			$steps[ count( $steps ) - 1 ]['fields'][] = $field;
		}
		$multi = count( $steps ) > 1;

		if ( $multi ) {
			$progress      = isset( $schema['progress'] ) ? $schema['progress'] : 'none';
			$progress_text = ! empty( $schema['progress_text'] ) ? $schema['progress_text'] : wkf_t( 'progress_default' );
			echo '<div class="wkf-steps-head" hidden>';
			if ( 'none' !== $progress ) {
				echo '<div class="wkf-progress wkf-progress-' . esc_attr( $progress ) . '" data-wkf-progress="' . esc_attr( $progress ) . '" data-wkf-progress-text="' . esc_attr( $progress_text ) . '"></div>';
			}
			echo '<div class="wkf-step-live wkf-visually-hidden" aria-live="polite" aria-atomic="true"></div>';
			echo '<div class="wkf-step-errors" role="alert" tabindex="-1" hidden></div>';
			echo '</div>';
		}

		foreach ( $steps as $index => $step ) {
			if ( $multi ) {
				$cond_attr = $step['cond'] ? ' data-wkf-step-cond="' . esc_attr( wp_json_encode( $step['cond'], JSON_UNESCAPED_UNICODE ) ) . '"' : '';
				$title     = $step['title'] ? $step['title'] : wkf_t( 'step_n', $index + 1 );
				echo '<section class="wkf-step" data-wkf-step="' . $index . '" data-wkf-step-title="' . esc_attr( $title ) . '"' . $cond_attr . '>';
				echo '<h3 class="wkf-step-title" tabindex="-1">' . esc_html( $title ) . '</h3>';
			}
			$this->render_field_sequence( $type, $step['fields'] );
			if ( $multi ) {
				$next = isset( $steps[ $index + 1 ] ) ? $steps[ $index + 1 ] : null;
				echo '<div class="wkf-step-nav" hidden>';
				if ( $index > 0 && ! $step['hide_prev'] ) {
					echo '<button type="button" class="wkf-step-prev" aria-label="' . esc_attr( wkf_t( 'step_prev_aria' ) ) . '">' . esc_html( $step['btn_prev'] ? $step['btn_prev'] : wkf_t( 'step_prev' ) ) . '</button>';
				}
				if ( $next ) {
					echo '<button type="button" class="wkf-step-next" aria-label="' . esc_attr( wkf_t( 'step_next_aria' ) ) . '">' . esc_html( $next['btn_next'] ? $next['btn_next'] : wkf_t( 'step_next' ) ) . '</button>';
				}
				echo '</div>';
				echo '</section>';
			}
		}

		if ( ! $preview ) {
			echo $this->antispam_field( $type );
			echo $this->hidden_context_fields();
			echo '<input type="hidden" name="wkf_form_type" value="' . esc_attr( $type ) . '">';
			echo $this->turnstile_widget();
		}
		$s_credit = $this->get_settings();
		if ( ! empty( $s_credit['credit'] ) && ! $preview ) {
			echo '<p class="wkf-credit"><a href="https://www.webklient.cz/" target="_blank" rel="noopener">' . esc_html( wkf_t( 'credit' ) ) . '</a></p>';
		}

		$has_prices = false;
		foreach ( $schema['fields'] as $field ) {
			if ( ! empty( $field['prices'] ) ) {
				$has_prices = true;
				break;
			}
		}
		if ( $has_prices ) {
			echo '<div class="wkf-total" data-wkf-total hidden>' . esc_html( wkf_t( 'total_label' ) ) . ': <strong><span data-wkf-total-amount>0 Kč</span></strong></div>';
		}

		echo '<div class="wkf-message" data-wkf-message role="alert"></div>';
		if ( $preview ) {
			echo '<button type="button" class="wkf-submit">' . esc_html( $button ) . '</button>';
			echo '</div>';
		} else {
			echo '<button type="submit" class="wkf-submit">' . esc_html( $button ) . '</button>';
			echo '</form>';
		}

		return ob_get_clean();
	}

	/** Vykreslení jednoho pole podle definice. */
	private function render_field( $form_type, $field ) {
		$id       = 'wkf-' . $form_type . '-' . $field['key'];
		$name     = 'wkf_' . $field['key'];
		$required = ! empty( $field['required'] );
		$req_mark = $required ? ' <span class="wkf-req">*</span>' : '';
		$default  = isset( $field['default'] ) ? (string) $field['default'] : '';
		$defaults = array_values( array_filter( array_map( 'trim', preg_split( '/[\n,]/', $default ) ) ) );
		$ph_attr  = ! empty( $field['placeholder'] ) ? ' placeholder="' . esc_attr( $field['placeholder'] ) . '"' : '';
		$val_attr = '' !== $default ? ' value="' . esc_attr( $default ) . '"' : '';

		switch ( $field['type'] ) {
			case 'heading':
				echo '<h3 class="wkf-section-title">' . esc_html( $field['label'] ) . '</h3>';
				break;

			case 'content':
				echo '<div class="wkf-field wkf-content">' . wp_kses_post( isset( $field['content'] ) ? $field['content'] : '' ) . '</div>';
				break;

			case 'pagebreak':
				break;

			case 'hidden':
				echo '<input type="hidden" name="' . esc_attr( $name ) . '"' . $val_attr . '>';
				break;

			case 'number':
			case 'date':
			case 'url':
				$range = '';
				if ( 'number' === $field['type'] ) {
					$range .= '' !== (string) $field['min'] ? ' min="' . esc_attr( $field['min'] ) . '"' : '';
					$range .= '' !== (string) $field['max'] ? ' max="' . esc_attr( $field['max'] ) . '"' : '';
					$range .= '' !== (string) $field['step'] ? ' step="' . esc_attr( $field['step'] ) . '"' : ' step="any"';
					$range .= ' inputmode="decimal"';
				}
				echo '<div class="wkf-field">';
				echo '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . $req_mark . '</label>';
				echo '<input type="' . esc_attr( $field['type'] ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $range . $ph_attr . $val_attr . ( $required ? ' required' : '' ) . '>';
				echo '</div>';
				break;

			case 'select_static':
				$options = isset( $field['options'] ) ? $field['options'] : array();
				$prices  = isset( $field['prices'] ) ? $field['prices'] : array();
				if ( empty( $options ) ) {
					break;
				}
				echo '<div class="wkf-field">';
				echo '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . $req_mark . '</label>';
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( $prices ? ' data-wkf-priced="1"' : '' ) . ( $required ? ' required' : '' ) . '>';
				echo '<option value="">' . esc_html( isset( $field['placeholder'] ) ? $field['placeholder'] : '– vyberte –' ) . '</option>';
				foreach ( $options as $option ) {
					$price_attr = isset( $prices[ $option ] ) ? ' data-wkf-price="' . esc_attr( $prices[ $option ] ) . '"' : '';
					$text       = isset( $prices[ $option ] ) ? $option . ' – ' . $this->format_price( $prices[ $option ] ) : $option;
					echo '<option value="' . esc_attr( $option ) . '"' . $price_attr . ( in_array( $option, $defaults, true ) ? ' selected' : '' ) . '>' . esc_html( $text ) . '</option>';
				}
				echo '</select>';
				if ( ! empty( $field['qty_enabled'] ) ) {
					echo '<span class="wkf-qty-wrap wkf-qty-select" hidden>× <input type="number" class="wkf-qty" name="' . esc_attr( $name ) . '_qty" value="1" min="1" max="999"> ks</span>';
				}
				echo '</div>';
				break;

			case 'text':
			case 'email':
			case 'tel':
				$autocomplete = 'tel' === $field['type'] ? ' autocomplete="tel"' : '';
				$suggest      = ! empty( $field['suggest'] ) ? $field['suggest'] : '';
				echo '<div class="wkf-field">';
				echo '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . $req_mark . '</label>';
				if ( $suggest ) {
					echo '<div class="wkf-suggest-wrap">';
				}
				$prefill_attr = '';
				if ( ! empty( $field['prefill'] ) ) {
					$prefill_attr = ' data-wkf-prefill="' . esc_attr( $field['prefill'] ) . '"';
					if ( 'query' === $field['prefill'] && ! empty( $field['prefill_param'] ) ) {
						$prefill_attr .= ' data-wkf-prefill-param="' . esc_attr( $field['prefill_param'] ) . '"';
					}
				}
				echo '<input type="' . esc_attr( $field['type'] ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $autocomplete . $prefill_attr . $ph_attr . $val_attr . ( $required ? ' required' : '' ) . ( $suggest ? ' data-wkf-suggest="' . esc_attr( $suggest ) . '" autocomplete="off" role="combobox" aria-expanded="false"' : '' ) . '>';
				if ( $suggest ) {
					echo '<div class="wkf-suggest" role="listbox" hidden></div></div>';
				}
				// Nápovědu pod pole doplní render_field_wrapped() pro všechny typy naráz.
				echo '</div>';
				break;

			case 'textarea':
				$rows    = isset( $field['rows'] ) ? (int) $field['rows'] : 6;
				$suggest = ! empty( $field['suggest'] ) ? $field['suggest'] : '';
				echo '<div class="wkf-field">';
				echo '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . $req_mark . '</label>';
				if ( $suggest ) {
					echo '<div class="wkf-suggest-wrap">';
				}
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="' . $rows . '"' . $ph_attr . ( $required ? ' required' : '' ) . ( $suggest ? ' data-wkf-suggest="' . esc_attr( $suggest ) . '"' : '' ) . '>' . esc_textarea( $default ) . '</textarea>';
				if ( $suggest ) {
					echo '<div class="wkf-suggest" role="listbox" hidden></div></div>';
				}
				echo '</div>';
				break;

			case 'select_dynamic':
				if ( empty( $field['source_slug'] ) ) {
					// Návštěvníkům se pole tiše nevykreslí; redakce dostane vysvětlení.
					if ( current_user_can( 'edit_posts' ) ) {
						echo '<div class="wkf-field"><p style="margin:0;padding:8px 12px;background:#fcf9e8;border:1px dashed #dba617;border-radius:4px;font-size:13px;">Pole „' . esc_html( $field['label'] ) . '" se návštěvníkům nezobrazuje – dynamický zdroj nabídky nemá vyplněný slug. Doplňte ho v editaci formuláře, nebo přepněte volby na „ručně zadané".</p></div>';
					}
					break;
				}
				// Napevno daná služba (atribut shortcodu) – skryté pole místo dropdownu.
				if ( ! empty( $field['fixed_value'] ) ) {
					echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $field['fixed_value'] ) . '">';
					break;
				}
				$options = $this->dynamic_options( $field );
				if ( empty( $options ) ) {
					if ( current_user_can( 'edit_posts' ) ) {
						echo '<div class="wkf-field"><p style="margin:0;padding:8px 12px;background:#fcf9e8;border:1px dashed #dba617;border-radius:4px;font-size:13px;">Pole „' . esc_html( $field['label'] ) . '" se návštěvníkům nezobrazuje – zdroj „' . esc_html( $field['source'] . ': ' . $field['source_slug'] ) . '" nevrací žádné publikované položky.</p></div>';
					}
					break;
				}
				$prices  = isset( $field['prices'] ) ? $field['prices'] : array();
				echo '<div class="wkf-field">';
				echo '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . $req_mark . '</label>';
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( $prices ? ' data-wkf-priced="1"' : '' ) . ( $required ? ' required' : '' ) . '>';
				echo '<option value="">' . esc_html( isset( $field['placeholder'] ) ? $field['placeholder'] : '– vyberte –' ) . '</option>';
				foreach ( $options as $option ) {
					$price_attr = isset( $prices[ $option ] ) ? ' data-wkf-price="' . esc_attr( $prices[ $option ] ) . '"' : '';
					$text       = isset( $prices[ $option ] ) ? $option . ' – ' . $this->format_price( $prices[ $option ] ) : $option;
					echo '<option value="' . esc_attr( $option ) . '"' . $price_attr . ( in_array( $option, $defaults, true ) ? ' selected' : '' ) . '>' . esc_html( $text ) . '</option>';
				}
				echo '</select>';
				if ( ! empty( $field['qty_enabled'] ) ) {
					echo '<span class="wkf-qty-wrap wkf-qty-select" hidden>× <input type="number" class="wkf-qty" name="' . esc_attr( $name ) . '_qty" value="1" min="1" max="999"> ks</span>';
				}
				echo '</div>';
				break;

			case 'checkbox_dynamic':
			case 'checkbox_static':
				if ( 'checkbox_dynamic' === $field['type'] && empty( $field['source_slug'] ) ) {
					if ( current_user_can( 'edit_posts' ) ) {
						echo '<div class="wkf-field"><p style="margin:0;padding:8px 12px;background:#fcf9e8;border:1px dashed #dba617;border-radius:4px;font-size:13px;">Pole „' . esc_html( $field['label'] ) . '" se návštěvníkům nezobrazuje – dynamický zdroj voleb nemá vyplněný slug.</p></div>';
					}
					break;
				}
				$options = 'checkbox_dynamic' === $field['type'] ? $this->dynamic_options( $field ) : ( isset( $field['options'] ) ? $field['options'] : array() );
				if ( 'checkbox_static' === $field['type'] && empty( $options ) ) {
					break; // Prázdný seznam voleb – pole se nevykreslí.
				}
				$inline = ! empty( $field['inline'] ) ? ' wkf-checkboxes-inline' : '';
				$single = ! empty( $field['single'] );
				echo '<fieldset class="wkf-field wkf-checkboxes' . $inline . '"' . ( $required ? ' data-wkf-required-group="1"' : '' ) . '>';
				echo '<legend class="wkf-label">' . esc_html( $field['label'] ) . $req_mark . '</legend>';
				if ( $options ) {
					$prices     = isset( $field['prices'] ) ? $field['prices'] : array();
					$use_qty    = ! empty( $field['qty_enabled'] );
					$input_type = $single ? 'radio' : 'checkbox';
					$input_name = $single ? $name : $name . '[]';
					foreach ( $options as $opt_index => $option ) {
						$price_attr = isset( $prices[ $option ] ) ? ' data-wkf-price="' . esc_attr( $prices[ $option ] ) . '"' : '';
						$suffix     = isset( $prices[ $option ] ) ? ' <span class="wkf-price">' . esc_html( $this->format_price( $prices[ $option ] ) ) . '</span>' : '';
						$qty_html   = '';
						if ( $use_qty && isset( $prices[ $option ] ) ) {
							$qty_html = ' <span class="wkf-qty-wrap" hidden>× <input type="number" class="wkf-qty" name="' . esc_attr( $name ) . '_qty[' . $opt_index . ']" value="1" min="1" max="999"> ks</span>';
						}
						echo '<label class="wkf-check"><input type="' . $input_type . '" name="' . esc_attr( $input_name ) . '" value="' . esc_attr( $option ) . '"' . $price_attr . ( in_array( $option, $defaults, true ) ? ' checked' : '' ) . ( $single && $required ? ' required' : '' ) . '> ' . esc_html( $option ) . $suffix . $qty_html . '</label>';
					}
				} else {
					echo '<p class="wkf-empty">' . esc_html( isset( $field['empty_text'] ) ? $field['empty_text'] : wkf_t( 'no_items' ) ) . '</p>';
				}
				echo '</fieldset>';
				break;

			case 'vop':
				$page_id   = ! empty( $field['page_id'] ) ? (int) $field['page_id'] : 0;
				$page_link = '';
				if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
					$page_link = ' <a href="' . esc_url( get_permalink( $page_id ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $page_id ) ) . '</a>';
				}
				echo '<div class="wkf-field wkf-vop">';
				echo '<label class="wkf-check"><input type="checkbox" name="' . esc_attr( $name ) . '" value="ano" required> ' . esc_html( $field['label'] ) . $page_link . ' <span class="wkf-req">*</span></label>';
				echo '</div>';
				break;

			case 'file':
				$allowed_ext = ! empty( $field['allowed_ext'] ) ? (array) $field['allowed_ext'] : array( 'doc', 'docx', 'odt', 'pdf', 'jpg', 'png' );
				if ( in_array( 'jpg', $allowed_ext, true ) && ! in_array( 'jpeg', $allowed_ext, true ) ) {
					$allowed_ext[] = 'jpeg';
				}
				$max_mb = ! empty( $field['max_mb'] ) ? (int) $field['max_mb'] : 10;
				$accept = '.' . implode( ',.', $allowed_ext );
				echo '<div class="wkf-field">';
				echo '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . $req_mark . '</label>';
				echo '<div class="wkf-dropzone" data-wkf-dropzone>';
				$max_files = ! empty( $field['max_files'] ) ? (int) $field['max_files'] : 1;
				echo '<input type="file" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . ( $max_files > 1 ? '[]" multiple' : '"' ) . ' accept="' . esc_attr( $accept ) . '" data-wkf-ext="' . esc_attr( implode( ',', $allowed_ext ) ) . '" data-wkf-max="' . esc_attr( $max_mb * MB_IN_BYTES ) . '" data-wkf-maxfiles="' . $max_files . '"' . ( $required ? ' required' : '' ) . '>';
				echo '<span class="wkf-dropzone-text">' . wp_kses( $max_files > 1 ? wkf_t( 'drop_many', $max_files ) : wkf_t( 'drop_one' ), array( 'u' => array() ) ) . '</span>';
				echo '<span class="wkf-dropzone-file" data-wkf-filename></span>';
				echo '</div>';
				if ( ! empty( $field['hint'] ) ) {
					echo '<p class="wkf-hint">' . esc_html( $field['hint'] ) . '</p>';
				}
				echo '</div>';
				break;
		}
	}

	/** Volby dynamického pole z taxonomie nebo post typu. */
	private function dynamic_options( $field ) {
		if ( empty( $field['source_slug'] ) ) {
			return array();
		}
		$s = $this->get_settings();

		if ( 'post_type' === $field['source'] ) {
			$posts = get_posts(
				array(
					'post_type'      => $field['source_slug'],
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'orderby'        => 'title',
					'order'          => 'ASC',
				)
			);
			return array_map( 'get_the_title', $posts );
		}

		$args = array(
			'taxonomy'   => $field['source_slug'],
			'hide_empty' => false,
			'orderby'    => 'name',
			'order'      => 'ASC',
		);
		if ( $s['exclude_default_cat'] && 'category' === $field['source_slug'] ) {
			$args['exclude'] = array( (int) get_option( 'default_category' ) );
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		return wp_list_pluck( $terms, 'name' );
	}

	private function turnstile_widget() {
		$s = $this->get_settings();
		if ( ! $s['turnstile_site_key'] ) {
			return '';
		}
		return '<div class="wkf-field wkf-turnstile"><div class="cf-turnstile" data-sitekey="' . esc_attr( $s['turnstile_site_key'] ) . '" data-language="cs"></div></div>';
	}

	/**
	 * Kontrolní otázka pro daný formulář. Vlastní formuláře mohou globální
	 * nastavení přepsat (vlastní otázka/odpověď) nebo otázku vypnout.
	 */
	private function antispam_config( $form_type ) {
		$s      = $this->get_settings();
		$config = array(
			'enabled'  => (bool) $s['antispam_enabled'],
			'question' => $s['antispam_question'],
			'answer'   => $s['antispam_answer'],
		);

		$schemas = $this->form_schemas();
		$post_id = isset( $schemas[ $form_type ]['_custom'] ) ? (int) $schemas[ $form_type ]['_custom'] : 0;
		if ( ! $post_id ) {
			return $config;
		}

		$mode = get_post_meta( $post_id, '_wkf_q_mode', true );
		if ( 'off' === $mode ) {
			$config['enabled'] = false;
		} elseif ( 'custom' === $mode ) {
			$question = get_post_meta( $post_id, '_wkf_q_question', true );
			$answer   = get_post_meta( $post_id, '_wkf_q_answer', true );
			if ( $question && $answer ) {
				$config['enabled']  = true;
				$config['question'] = $question;
				$config['answer']   = $answer;
			}
		}
		return $config;
	}

	private function antispam_field( $form_type ) {
		$config = $this->antispam_config( $form_type );
		if ( ! $config['enabled'] ) {
			return '';
		}
		$id = 'wkf-' . $form_type . '-antispam';
		return '<div class="wkf-field">'
			. '<label class="wkf-label" for="' . esc_attr( $id ) . '">' . esc_html( wkf_t( 'antispam_label' ) ) . ' <span class="wkf-req">*</span></label>'
			. '<p class="wkf-hint wkf-antispam-hint">' . esc_html( $config['question'] ) . '</p>'
			. '<input type="text" id="' . esc_attr( $id ) . '" name="wkf_antispam" autocomplete="off" required>'
			. '</div>';
	}

	private function hidden_context_fields() {
		global $post;
		$page_title   = is_singular() && $post ? get_the_title( $post ) : wp_get_document_title();
		$request_uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$page_url     = home_url( $request_uri );
		$query_string = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';

		// Hodnoty se na klientu aktualizují JavaScriptem (kvůli page cache).
		$html  = '<input type="hidden" name="wkf_page_title" value="' . esc_attr( $page_title ) . '">';
		$html .= '<input type="hidden" name="wkf_page_url" data-wkf-page-url value="' . esc_url( $page_url ) . '">';
		$html .= '<input type="hidden" name="wkf_query_string" data-wkf-query-string value="' . esc_attr( $query_string ) . '">';
		$html .= '<input type="hidden" name="wkf_journey" data-wkf-journey value="">';
		// Honeypot – skryté pole, které lidé nevyplní.
		$html .= '<input type="hidden" name="wkf_lang" value="' . esc_attr( wkf_lang() ) . '">';
		$html .= '<div class="wkf-hp" aria-hidden="true"><label>' . esc_html( wkf_t( 'honeypot' ) ) . '<input type="text" name="wkf_website_hp" tabindex="-1" autocomplete="off"></label></div>';
		return $html;
	}

	/**
	 * Sanitizace cesty návštěvníka z prohlížeče. Struktura je pevná,
	 * délka omezená; do záznamu se nedostane nic, co neprošlo tímto sítem.
	 */
	private function parse_journey( $raw ) {
		if ( ! $raw ) {
			return array();
		}
		$data = json_decode( (string) $raw, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$s     = $this->get_settings();
		$limit = max( 5, min( 100, (int) $s['journey_steps'] ) );

		$safe_url = static function ( $url ) {
			$url = esc_url_raw( (string) $url );
			return preg_match( '#^https?://#i', $url ) ? $url : '';
		};
		$out = array(
			'landing'       => isset( $data['landing'] ) ? $safe_url( $data['landing'] ) : '',
			'landing_title' => isset( $data['landingTitle'] ) ? sanitize_text_field( $data['landingTitle'] ) : '',
			'referrer'      => isset( $data['referrer'] ) ? $safe_url( $data['referrer'] ) : '',
			'source'        => isset( $data['source'] ) ? sanitize_text_field( $data['source'] ) : '',
			'keyword'       => isset( $data['keyword'] ) ? sanitize_text_field( $data['keyword'] ) : '',
			'minutes'       => isset( $data['minutes'] ) ? max( 0, (int) $data['minutes'] ) : 0,
			'pages'         => isset( $data['pages'] ) ? max( 0, (int) $data['pages'] ) : 0,
			'utm'           => array(),
			'steps'         => array(),
		);
		foreach ( isset( $data['utm'] ) && is_array( $data['utm'] ) ? $data['utm'] : array() as $key => $value ) {
			$key = sanitize_key( $key );
			if ( in_array( $key, array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid' ), true ) ) {
				$out['utm'][ $key ] = sanitize_text_field( $value );
			}
		}
		foreach ( array_slice( isset( $data['steps'] ) && is_array( $data['steps'] ) ? $data['steps'] : array(), 0, $limit ) as $step ) {
			if ( empty( $step['url'] ) ) {
				continue;
			}
			$url = $safe_url( $step['url'] );
			if ( ! $url ) {
				continue;
			}
			$out['steps'][] = array(
				'url'   => $url,
				'title' => isset( $step['title'] ) ? sanitize_text_field( $step['title'] ) : '',
				't'     => isset( $step['t'] ) ? max( 0, (int) $step['t'] ) : 0,
			);
		}
		return ( $out['steps'] || $out['landing'] ) ? $out : array();
	}

	/** Shrnutí cesty do řádků pro notifikaci, webhook a export. */
	/**
	 * Referer odeslaní říká jen to, na které stránce prohlížeč právě byl – u formuláře
	 * odesílaného AJAXem je to vždy táž stránka. Jako „odkud návštěvník přišel“ ho lze
	 * brát jen tehdy, když ukazuje mimo web; jinak je to krok po webu, nebo nic.
	 */
	private function referer_line( $referer, $page_url ) {
		if ( ! $referer ) {
			return array();
		}
		$normalize = static function ( $host ) {
			return preg_replace( '/^www\./', '', strtolower( (string) $host ) );
		};
		$ref_host  = $normalize( wp_parse_url( $referer, PHP_URL_HOST ) );
		$site_host = $normalize( wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( $ref_host && $ref_host !== $site_host ) {
			return array( wkf_t( 'ref_external' ) => $referer );
		}
		if ( untrailingslashit( (string) $referer ) === untrailingslashit( (string) $page_url ) ) {
			return array();
		}
		return array( wkf_t( 'ref_internal' ) => $referer );
	}


	/**
	 * Zdroj návštěvy ukládá journey.js v ustálených českých výrazech
	 * („přímý vstup", „… / vyhledávání"); do e-mailu se převedou do jazyka formuláře.
	 */
	private function localize_source( $source ) {
		$source = (string) $source;
		if ( 'přímý vstup' === $source ) {
			return wkf_t( 'src_direct' );
		}
		$map = array(
			' / vyhledávání'  => ' / ' . wkf_t( 'src_search' ),
			' / sociální síť' => ' / ' . wkf_t( 'src_social' ),
			' / odkaz'        => ' / ' . wkf_t( 'src_link' ),
		);
		foreach ( $map as $suffix => $localized ) {
			if ( substr( $source, -strlen( $suffix ) ) === $suffix ) {
				return substr( $source, 0, -strlen( $suffix ) ) . $localized;
			}
		}
		return $source;
	}
	private function journey_lines( $journey ) {
		if ( empty( $journey ) || ! is_array( $journey ) ) {
			return array();
		}
		$lines = array();
		if ( ! empty( $journey['source'] ) ) {
			$lines[ wkf_t( 'j_source' ) ] = $this->localize_source( $journey['source'] );
		}
		if ( ! empty( $journey['keyword'] ) ) {
			$lines[ wkf_t( 'j_keyword' ) ] = $journey['keyword'];
		}
		if ( ! empty( $journey['landing'] ) ) {
			$lines[ wkf_t( 'j_landing' ) ] = ( $journey['landing_title'] ? $journey['landing_title'] . ' – ' : '' ) . $journey['landing'];
		}
		if ( ! empty( $journey['referrer'] ) ) {
			$lines[ wkf_t( 'j_referrer' ) ] = $journey['referrer'];
		}
		if ( ! empty( $journey['utm'] ) ) {
			$utm = array();
			foreach ( $journey['utm'] as $key => $value ) {
				$utm[] = $key . '=' . $value;
			}
			$lines[ wkf_t( 'j_utm' ) ] = implode( ', ', $utm );
		}
		if ( ! empty( $journey['steps'] ) ) {
			$lines[ wkf_t( 'j_pages' ) ] = wkf_t( 'j_pages_value', count( $journey['steps'] ), (int) $journey['minutes'] );
			$path = array();
			foreach ( $journey['steps'] as $index => $step ) {
				$path[] = ( $index + 1 ) . '. ' . ( $step['title'] ? $step['title'] : $step['url'] ) . ' (' . gmdate( 'i:s', $step['t'] ) . ')';
			}
			$lines[ wkf_t( 'j_path' ) ] = implode( "\n", $path );
		}
		return $lines;
	}

	/** Přehledný výpis cesty návštěvníka v detailu záznamu (HTML). */
	private function journey_html( $journey ) {
		if ( empty( $journey ) || ! is_array( $journey ) ) {
			return '';
		}
		$html = '<div class="wkf-journey">';
		$meta = array();
		if ( ! empty( $journey['source'] ) ) {
			$meta[] = '<strong>Zdroj:</strong> ' . esc_html( $journey['source'] );
		}
		if ( ! empty( $journey['keyword'] ) ) {
			$meta[] = '<strong>Hledaný výraz:</strong> ' . esc_html( $journey['keyword'] );
		}
		if ( ! empty( $journey['pages'] ) ) {
			$meta[] = '<strong>Na webu:</strong> ' . (int) $journey['pages'] . ' stránek za ' . (int) $journey['minutes'] . ' min';
		}
		if ( $meta ) {
			$html .= '<p style="margin:0 0 6px;">' . implode( ' &nbsp;|&nbsp; ', $meta ) . '</p>';
		}
		if ( ! empty( $journey['utm'] ) ) {
			$utm = array();
			foreach ( $journey['utm'] as $key => $value ) {
				$utm[] = esc_html( $key . '=' . $value );
			}
			$html .= '<p style="margin:0 0 6px;"><strong>Kampaň:</strong> ' . implode( ', ', $utm ) . '</p>';
		}
		if ( ! empty( $journey['referrer'] ) ) {
			$html .= '<p style="margin:0 0 6px;"><strong>Odkud přišel:</strong> <a href="' . esc_url( $journey['referrer'] ) . '" target="_blank" rel="noopener nofollow">' . esc_html( $journey['referrer'] ) . '</a></p>';
		}
		if ( ! empty( $journey['steps'] ) ) {
			$html .= '<ol style="margin:0 0 0 18px;padding:0;">';
			foreach ( $journey['steps'] as $index => $step ) {
				$html .= '<li style="margin:2px 0;"><a href="' . esc_url( $step['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $step['title'] ? $step['title'] : $step['url'] ) . '</a> <span style="color:#787c82;">' . esc_html( gmdate( 'i:s', $step['t'] ) ) . ( 0 === $index ? ' – vstupní stránka' : '' ) . '</span></li>';
			}
			$html .= '</ol>';
		}
		return $html . '</div>';
	}

	/* =========================================================
	 * Zpracování odeslání (AJAX)
	 * ======================================================= */

	public function handle_submit() {
		// Nonce se záměrně neověřuje – stránky jdou z page cache a vložený nonce
		// po 24 h expiruje, což by odesílání rozbilo (stejný důvod, proč nonce
		// nepoužívá ani WPForms). Ochranu zajišťuje Turnstile, kontrolní otázka,
		// honeypot a rate limit dle IP.

		// Jazyk, ve kterém byl formulář vykreslen – platí pro hlášení i e-mail.
		if ( isset( $_POST['wkf_lang'] ) ) {
			wkf_lang( sanitize_key( wp_unslash( $_POST['wkf_lang'] ) ) );
		}

		if ( ! $this->rate_limit_ok( 'submit', 10 ) ) {
			wp_send_json_error( array( 'message' => wkf_t( 'too_many' ) ) );
		}

		$s       = $this->get_settings();
		$schemas = $this->form_schemas();

		// Honeypot – tiše ukončíme jako úspěch.
		if ( ! empty( $_POST['wkf_website_hp'] ) ) {
			wp_send_json_success( array( 'redirect' => '' ) );
		}

		$form_type = isset( $_POST['wkf_form_type'] ) ? sanitize_key( wp_unslash( $_POST['wkf_form_type'] ) ) : '';
		if ( ! isset( $schemas[ $form_type ] ) ) {
			wp_send_json_error( array( 'message' => wkf_t( 'invalid_form' ) ) );
		}
		$schema = $schemas[ $form_type ];

		// Kontrolní otázka (per formulář, s globálním výchozím nastavením).
		$antispam = $this->antispam_config( $form_type );
		if ( $antispam['enabled'] ) {
			$answer = isset( $_POST['wkf_antispam'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_antispam'] ) ) : '';
			if ( '' === $answer || strtolower( trim( $answer ) ) !== strtolower( trim( $antispam['answer'] ) ) ) {
				wp_send_json_error( array( 'message' => wkf_t( 'antispam_wrong' ) ) );
			}
		}

		// Turnstile.
		if ( $s['turnstile_secret_key'] ) {
			$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
			if ( ! $token || ! $this->verify_turnstile( $token, $s['turnstile_secret_key'] ) ) {
				wp_send_json_error( array( 'message' => wkf_t( 'turnstile_failed' ) ) );
			}
		}

		// Sběr a validace polí podle schématu.
		$values    = array(); // key => hodnota (string)
		$labels    = array(); // label => hodnota (pro záznam a e-mail)
		$errors    = array();
		$file_info = null;

		foreach ( $schema['fields'] as $field ) {
			$key      = $field['key'];
			$name     = 'wkf_' . $key;
			$required = ! empty( $field['required'] );

			// Pole s nesplněnou podmínkou se nevaliduje ani nesbírá.
			if ( ! $this->cond_met( $field, $schema['fields'] ) ) {
				continue;
			}

			switch ( $field['type'] ) {
				case 'heading':
					continue 2; // Nadpis nenese hodnotu.

				case 'select_static':
					$value   = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
					$allowed = isset( $field['options'] ) ? $field['options'] : array();
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'select_named', $field['label'] );
					}
					if ( $value && ! in_array( $value, $allowed, true ) ) {
						$errors[] = wkf_t( 'invalid_value' );
					}
					break;

				case 'email':
					$value = isset( $_POST[ $name ] ) ? sanitize_email( wp_unslash( $_POST[ $name ] ) ) : '';
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'email_required' );
					} elseif ( '' !== $value && ! is_email( $value ) ) {
						$errors[] = wkf_t( 'email_invalid' );
					}
					break;

				case 'tel':
					$value = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'fill_named', $field['label'] );
					} elseif ( '' !== $value ) {
						$digits = preg_replace( '/[\s\-().]/', '', $value );
						if ( ! preg_match( '/^\+?\d{9,15}$/', $digits ) ) {
							$errors[] = wkf_t( 'phone_invalid' );
						} else {
							$value = $digits;
						}
					}
					break;

				case 'textarea':
					$value = isset( $_POST[ $name ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) ) : '';
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'fill_named', $field['label'] );
					}
					break;

				case 'select_dynamic':
					$value = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
					if ( empty( $field['source_slug'] ) ) {
						$value = '';
						break;
					}
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'select_named', $field['label'] );
					}
					if ( $value && ! in_array( $value, $this->dynamic_options( $field ), true ) ) {
						$errors[] = wkf_t( 'invalid_value' );
					}
					break;

				case 'checkbox_dynamic':
				case 'checkbox_static':
					$allowed = 'checkbox_dynamic' === $field['type'] ? $this->dynamic_options( $field ) : ( isset( $field['options'] ) ? $field['options'] : array() );
					if ( ! empty( $field['single'] ) ) {
						// Režim „jedna možnost" (přepínač) – skalární hodnota.
						$value = isset( $_POST[ $name ] ) && ! is_array( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
						if ( $value && ! in_array( $value, $allowed, true ) ) {
							$errors[] = wkf_t( 'invalid_value' );
							$value    = '';
						}
						if ( $required && '' === $value ) {
							$errors[] = wkf_t( 'radio_named', $field['label'] );
						}
						break;
					}
					$raw = isset( $_POST[ $name ] ) && is_array( $_POST[ $name ] ) ? array_map( 'sanitize_text_field', array_map( 'wp_unslash', $_POST[ $name ] ) ) : array();
					$raw = array_values( array_intersect( $raw, $allowed ) );
					if ( $required && empty( $raw ) ) {
						$errors[] = wkf_t( 'check_one_named', $field['label'] );
					}
					$value = implode( "\n", $raw );
					break;

				case 'content':
				case 'pagebreak':
					continue 2; // Obsahový blok a zlom kroku nic neodesílají.

				case 'hidden':
					$value = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
					break;

				case 'number':
					$raw_num = isset( $_POST[ $name ] ) ? trim( str_replace( array( ' ', ',' ), array( '', '.' ), sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) ) : '';
					$value   = '';
					if ( '' !== $raw_num ) {
						if ( ! is_numeric( $raw_num ) ) {
							$errors[] = wkf_t( 'number_nan', $field['label'] );
						} else {
							$num = (float) $raw_num;
							if ( '' !== (string) $field['min'] && $num < (float) $field['min'] ) {
								$errors[] = wkf_t( 'number_min', $field['label'], $field['min'] );
							}
							if ( '' !== (string) $field['max'] && $num > (float) $field['max'] ) {
								$errors[] = wkf_t( 'number_max', $field['label'], $field['max'] );
							}
							$value = fmod( $num, 1 ) ? rtrim( rtrim( number_format( $num, 4, '.', '' ), '0' ), '.' ) : (string) (int) $num;
						}
					} elseif ( $required ) {
						$errors[] = wkf_t( 'fill_named', $field['label'] );
					}
					break;

				case 'date':
					$value = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
					if ( '' !== $value && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
						$errors[] = wkf_t( 'date_invalid', $field['label'] );
					} elseif ( $required && '' === $value ) {
						$errors[] = wkf_t( 'fill_named', $field['label'] );
					}
					break;

				case 'url':
					$value = isset( $_POST[ $name ] ) ? esc_url_raw( trim( wp_unslash( $_POST[ $name ] ) ) ) : '';
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'fill_named', $field['label'] );
					}
					break;

				case 'vop':
					$value = isset( $_POST[ $name ] ) && 'ano' === $_POST[ $name ] ? 'ano' : '';
					if ( '' === $value ) {
						$errors[] = wkf_t( 'terms_required' );
					}
					break;

				case 'file':
					$value = '';
					$names = isset( $_FILES[ $name ]['name'] ) ? array_filter( (array) $_FILES[ $name ]['name'], 'strlen' ) : array();
					if ( empty( $names ) ) {
						if ( $required ) {
							$errors[] = wkf_t( 'upload_named', $field['label'] );
						}
					} elseif ( count( $names ) > max( 1, (int) $field['max_files'] ) ) {
						$errors[] = wkf_t( 'upload_max_named', $field['label'], (int) $field['max_files'] );
					}
					break;

				default: // text, tel
					$value = isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
					if ( $required && '' === $value ) {
						$errors[] = wkf_t( 'fill_named', $field['label'] );
					}
					break;
			}

			$values[ $key ]            = isset( $value ) ? $value : '';
			$labels[ $field['label'] ] = $values[ $key ];
			// Role pole (jméno, e-mail, telefon…) zpřístupní hodnotu pod rolí
			// nezávisle na klíči – notifikace, Reply-To i webhook čtou roli.
			if ( ! empty( $field['role'] ) && $field['role'] !== $key && ( ! isset( $values[ $field['role'] ] ) || '' === $values[ $field['role'] ] ) ) {
				$values[ $field['role'] ] = $values[ $key ];
			}
		}

		// IČO: nepovinné, ale pokud je vyplněné, musí mít 8 číslic.
		if ( isset( $values['ico'] ) && '' !== $values['ico'] ) {
			$ico_digits = preg_replace( '/\s+/', '', $values['ico'] );
			if ( ! preg_match( '/^\d{8}$/', $ico_digits ) ) {
				$errors[] = wkf_t( 'company_id_length' );
			} else {
				$values['ico'] = $ico_digits;
				foreach ( $schema['fields'] as $field ) {
					if ( 'ico' === $field['key'] ) {
						$labels[ $field['label'] ] = $ico_digits;
						break;
					}
				}
			}
		}

		if ( $errors ) {
			wp_send_json_error( array( 'message' => implode( ' ', $errors ) ) );
		}

		// Upload souborů (po validaci ostatních polí) – více polí i více souborů v poli.
		$uploaded_files = array();
		foreach ( $schema['fields'] as $field ) {
			if ( 'file' !== $field['type'] || ! $this->cond_met( $field, $schema['fields'] ) ) {
				continue;
			}
			$name = 'wkf_' . $field['key'];
			if ( empty( $_FILES[ $name ] ) ) {
				continue;
			}
			$batch = $_FILES[ $name ];
			$list  = array();
			if ( is_array( $batch['name'] ) ) {
				foreach ( $batch['name'] as $i => $fname ) {
					if ( '' === $fname ) {
						continue;
					}
					$list[] = array( 'name' => $fname, 'type' => $batch['type'][ $i ], 'tmp_name' => $batch['tmp_name'][ $i ], 'error' => $batch['error'][ $i ], 'size' => $batch['size'][ $i ] );
				}
			} elseif ( '' !== $batch['name'] ) {
				$list[] = $batch;
			}
			$names_out = array();
			foreach ( $list as $single_file ) {
				$file_info = $this->handle_upload(
					$single_file,
					! empty( $field['allowed_ext'] ) ? (array) $field['allowed_ext'] : null,
					! empty( $field['max_mb'] ) ? (int) $field['max_mb'] * MB_IN_BYTES : null
				);
				if ( is_wp_error( $file_info ) ) {
					wp_send_json_error( array( 'message' => $file_info->get_error_message() ) );
				}
				$uploaded_files[] = array( 'field' => $field['label'], 'file' => $file_info['file'], 'url' => $file_info['url'], 'name' => basename( $file_info['file'] ) );
				$names_out[]      = basename( $file_info['file'] );
			}
			if ( $names_out ) {
				$values[ $field['key'] ]   = implode( "\n", $names_out );
				$labels[ $field['label'] ] = implode( "\n", $names_out );
			}
		}
		$file_info = $uploaded_files ? array( 'file' => $uploaded_files[0]['file'], 'url' => $uploaded_files[0]['url'] ) : null;

		$journey      = $this->parse_journey( isset( $_POST['wkf_journey'] ) ? wp_unslash( $_POST['wkf_journey'] ) : '' );
		$page_title   = isset( $_POST['wkf_page_title'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_page_title'] ) ) : '';
		$page_url     = isset( $_POST['wkf_page_url'] ) ? esc_url_raw( wp_unslash( $_POST['wkf_page_url'] ) ) : '';
		$query_string = isset( $_POST['wkf_query_string'] ) ? sanitize_text_field( wp_unslash( $_POST['wkf_query_string'] ) ) : '';
		$referer      = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

		// Záznam do administrace.
		$display_name = ! empty( $values['jmeno'] ) ? $values['jmeno'] : ( isset( $values['email'] ) ? $values['email'] : '' );
		$entry_id     = wp_insert_post(
			array(
				'post_type'   => self::CPT_ENTRY,
				'post_status' => 'publish',
				'post_title'  => sprintf( '%s – %s – %s', $schema['name'], $display_name, wp_date( 'j. n. Y H:i' ) ),
			),
			true
		);

		// Orientační cena: součet cen zvolených položek podle definice formuláře,
		// volitelně násobených počtem kusů (klientský součet se nikdy nepřebírá).
		$total = 0.0;
		foreach ( $schema['fields'] as $field ) {
			if ( empty( $field['prices'] ) || ! isset( $values[ $field['key'] ] ) || '' === $values[ $field['key'] ] ) {
				continue;
			}
			$qty_name  = 'wkf_' . $field['key'] . '_qty';
			$use_qty   = ! empty( $field['qty_enabled'] );
			$display   = array();
			$is_multi  = in_array( $field['type'], array( 'checkbox_static', 'checkbox_dynamic' ), true ) && empty( $field['single'] );
			$opts_list = isset( $field['options'] ) ? $field['options'] : $this->dynamic_options( $field );
			$chosen    = $is_multi ? explode( "\n", $values[ $field['key'] ] ) : array( $values[ $field['key'] ] );

			foreach ( $chosen as $choice ) {
				if ( ! isset( $field['prices'][ $choice ] ) ) {
					$display[] = $choice;
					continue;
				}
				$qty = 1;
				if ( $use_qty ) {
					if ( $is_multi ) {
						$opt_index = array_search( $choice, $opts_list, true );
						if ( false !== $opt_index && isset( $_POST[ $qty_name ][ $opt_index ] ) ) {
							$qty = (int) $_POST[ $qty_name ][ $opt_index ];
						}
					} elseif ( isset( $_POST[ $qty_name ] ) && ! is_array( $_POST[ $qty_name ] ) ) {
						$qty = (int) $_POST[ $qty_name ];
					}
					$qty = min( max( 1, $qty ), 999 );
				}
				$total    += (float) $field['prices'][ $choice ] * $qty;
				$display[] = $qty > 1 ? $choice . ' × ' . $qty . ' ks' : $choice;
			}

			if ( $use_qty ) {
				$labels[ $field['label'] ] = implode( "\n", $display );
			}
		}
		if ( $total > 0 ) {
			$labels[ wkf_t( 'total_label' ) ] = $this->format_price( $total );
		}

		// Ověření adresy realizace v RÚIAN (pole typu adresa, nebo klíč adresa).
		$address_value = '';
		foreach ( $schema['fields'] as $field ) {
			$is_address = ! empty( $field['ruian'] )
				|| 'adresa' === $field['key']
				|| ( isset( $field['role'] ) && 'adresa' === $field['role'] );
			if ( $is_address && ! empty( $values[ $field['key'] ] ) ) {
				$address_value = $values[ $field['key'] ];
				break;
			}
		}
		$address_check = $address_value ? $this->validate_address_ruian( $address_value ) : '';

		if ( ! is_wp_error( $entry_id ) ) {
			update_post_meta( $entry_id, '_wkf_form_type', $form_type );
			update_post_meta( $entry_id, '_wkf_fields', $labels );
			// Hodnoty podle klíčů polí. Popisky se dají kdykoli přejmenovat, klíče ne,
			// takže reporty a napojení mají na čem stavět i po úpravě formuláře.
			update_post_meta( $entry_id, '_wkf_values', $values );
			update_post_meta( $entry_id, '_wkf_email', isset( $values['email'] ) ? $values['email'] : '' );
			update_post_meta( $entry_id, '_wkf_phone', isset( $values['telefon'] ) ? $values['telefon'] : '' );
			if ( $journey ) {
				update_post_meta( $entry_id, '_wkf_journey', $journey );
			}
			update_post_meta( $entry_id, '_wkf_page_title', $page_title );
			update_post_meta( $entry_id, '_wkf_page_url', $page_url );
			update_post_meta( $entry_id, '_wkf_query_string', $query_string );
			update_post_meta( $entry_id, '_wkf_referer', $referer );
			update_post_meta( $entry_id, '_wkf_ip', $this->client_ip() );
			if ( $address_check ) {
				update_post_meta( $entry_id, '_wkf_address_check', $address_check );
			}
			if ( $file_info ) {
				update_post_meta( $entry_id, '_wkf_file_url', $file_info['url'] );
				update_post_meta( $entry_id, '_wkf_file_path', $file_info['file'] );
			}
			if ( $uploaded_files ) {
				update_post_meta( $entry_id, '_wkf_files', $uploaded_files );
			}
		}

		// Notifikační e-mail.
		$this->current_uploads = $uploaded_files;
		$this->current_journey = $journey;
		$mail_sent = $this->send_notification( $form_type, $schema, $labels, $values, $page_title, $page_url, $query_string, $referer, $file_info, $address_check );
		if ( ! is_wp_error( $entry_id ) ) {
			update_post_meta( $entry_id, '_wkf_mail_sent', $mail_sent ? 1 : 0 );
			if ( ! $mail_sent ) {
				update_post_meta( $entry_id, '_wkf_mail_error', sanitize_text_field( $this->last_mail_error ? $this->last_mail_error : 'Bez podrobností – wp_mail selhal ještě před předáním mail serveru.' ) );
			}
			$this->send_webhook( $entry_id, $form_type, $schema, $labels, $values, $page_url, $referer, $query_string );
			$this->queue_raynet_lead( $entry_id, $form_type, $schema, $labels, $values, $page_url, $page_title, $referer, $query_string );
		}

		// Automatická odpověď klientovi.
		$autoreply_sent = $this->send_autoreply( $form_type, $values );
		if ( ! is_wp_error( $entry_id ) ) {
			update_post_meta( $entry_id, '_wkf_autoreply_sent', $autoreply_sent ? 1 : 0 );
		}

		// Přesměrování na děkovací stránku.
		$config      = $this->form_config( $form_type );
		$thankyou_id = (int) $config['thankyou'];
		$redirect    = $thankyou_id ? get_permalink( $thankyou_id ) : '';

		// Shrnutí odeslaných údajů – zobrazí se místo formuláře (bez přesměrování).
		$summary = '';
		if ( ! $redirect && $labels ) {
			$summary = '<div class="wkf-summary"><h3 class="wkf-summary-title">' . esc_html( wkf_t( 'summary_title' ) ) . '</h3><dl>';
			foreach ( $labels as $summary_label => $summary_value ) {
				if ( '' === trim( (string) $summary_value ) ) {
					continue;
				}
				$summary .= '<dt>' . esc_html( $summary_label ) . '</dt><dd>' . nl2br( esc_html( $summary_value ) ) . '</dd>';
			}
			$summary .= '</dl></div>';
		}

		$confirm = $config['confirm'] ? wp_kses_post( $this->fill_placeholders( $config['confirm'], $values, $schema, $page_title, $page_url ) ) : '';

		wp_send_json_success(
			array(
				'redirect' => $redirect ? $redirect : '',
				'message'  => $confirm ? $confirm : wkf_t( 'thanks' ),
				'summary'  => $summary,
			)
		);
	}

	/* =========================================================
	 * Našeptávání (ARES, Mapy.cz) – serverová proxy s cache
	 * ======================================================= */

	public function handle_suggest() {
		// Nonce se záměrně neověřuje: stránky se servírují z cache a vložený
		// nonce expiruje, což by našeptávání rozbilo (HTTP 403). Endpoint nic
		// nemění a vrací jen veřejná data; zneužití brání rate limit dle IP.
		if ( ! $this->rate_limit_ok( 'suggest', 30 ) ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$kind = isset( $_GET['kind'] ) ? sanitize_key( $_GET['kind'] ) : '';
		$q    = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$q    = trim( $q );

		if ( ! in_array( $kind, array( 'ares', 'address' ), true ) || mb_strlen( $q ) < 3 ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$cache_key = 'wkf_sg_' . $kind . '_' . md5( $q );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			wp_send_json_success( array( 'items' => $cached ) );
		}

		$items = 'ares' === $kind ? $this->suggest_ares( $q ) : $this->suggest_address( $q );

		set_transient( $cache_key, $items, HOUR_IN_SECONDS );
		wp_send_json_success( array( 'items' => $items ) );
	}

	/** ARES: 8 číslic = lookup dle IČO, jinak fulltext dle obchodního jména. */
	private function suggest_ares( $q ) {
		$items  = array();
		$digits = preg_replace( '/\s+/', '', $q );

		if ( preg_match( '/^\d{8}$/', $digits ) ) {
			$response = wp_remote_get(
				'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/' . $digits,
				array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/json' ) )
			);
			if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( ! empty( $body['ico'] ) ) {
					$items[] = array(
						'ico'    => sanitize_text_field( $body['ico'] ),
						'nazev'  => sanitize_text_field( isset( $body['obchodniJmeno'] ) ? $body['obchodniJmeno'] : '' ),
						'adresa' => sanitize_text_field( isset( $body['sidlo']['textovaAdresa'] ) ? $body['sidlo']['textovaAdresa'] : '' ),
					);
				}
			}
			return $items;
		}

		$response = wp_remote_post(
			'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/vyhledat',
			array(
				'timeout' => 8,
				'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
				'body'    => wp_json_encode( array( 'obchodniJmeno' => $q, 'pocet' => 5 ) ),
			)
		);
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $body['ekonomickeSubjekty'] ) && is_array( $body['ekonomickeSubjekty'] ) ) {
				foreach ( array_slice( $body['ekonomickeSubjekty'], 0, 5 ) as $subject ) {
					$items[] = array(
						'ico'    => sanitize_text_field( isset( $subject['ico'] ) ? $subject['ico'] : '' ),
						'nazev'  => sanitize_text_field( isset( $subject['obchodniJmeno'] ) ? $subject['obchodniJmeno'] : '' ),
						'adresa' => sanitize_text_field( isset( $subject['sidlo']['textovaAdresa'] ) ? $subject['sidlo']['textovaAdresa'] : '' ),
					);
				}
			}
		}
		return $items;
	}

	/* =========================================================
	 * Ověření adresy v RÚIAN (ruian.fnx.io)
	 * ======================================================= */

	/**
	 * Heuristické rozložení volně napsané adresy na komponenty pro validaci.
	 * Vrací pole s klíči street, cp, co, zip, municipalityName.
	 */
	private function parse_address( $text ) {
		$text = trim( preg_replace( '/\s+/u', ' ', str_replace( array( "\r", "\n" ), ', ', (string) $text ) ) );

		$parts = array( 'street' => '', 'cp' => '', 'co' => '', 'zip' => '', 'municipalityName' => '' );

		// PSČ.
		if ( preg_match( '/\b(\d{3})\s?(\d{2})\b/', $text, $m ) ) {
			$parts['zip'] = $m[1] . $m[2];
			$text         = trim( str_replace( $m[0], '', $text ), " ,\t" );
		}

		$segments = array_values( array_filter( array_map( 'trim', explode( ',', $text ) ) ) );
		if ( ! $segments ) {
			return $parts;
		}

		// První segment: ulice + čísla (385/34 nebo 385).
		$first = $segments[0];
		if ( preg_match( '/(\d+[a-zA-Z]?)\s*\/\s*(\d+[a-zA-Z]?)/', $first, $m ) ) {
			$parts['cp'] = $m[1];
			$parts['co'] = $m[2];
			$first       = trim( str_replace( $m[0], '', $first ) );
		} elseif ( preg_match( '/\b(\d+[a-zA-Z]?)\b(?!.*\d)/', $first, $m ) ) {
			$parts['cp'] = $m[1];
			$first       = trim( str_replace( $m[0], '', $first ) );
		}
		$parts['street'] = trim( $first, " ,\t" );

		// Poslední segment bez číslic = obec; jinak fallback na ulici/část obce.
		$last = end( $segments );
		if ( count( $segments ) > 1 ) {
			$parts['municipalityName'] = trim( preg_replace( '/\d+/', '', $last ), " ,\t\/" );
		}
		if ( '' === $parts['municipalityName'] ) {
			$parts['municipalityName'] = $parts['street'];
		}

		return $parts;
	}

	/**
	 * Ověří adresu v RÚIAN. Vrací čitelný řetězec s výsledkem, nebo prázdný
	 * řetězec, pokud ověření není nakonfigurované či selhalo. Nikdy neblokuje odeslání.
	 */
	private function validate_address_ruian( $address_text ) {
		$s = $this->get_settings();
		if ( ! $s['fnx_api_key'] || '' === trim( (string) $address_text ) ) {
			return '';
		}

		$parts = $this->parse_address( $address_text );
		if ( '' === $parts['municipalityName'] && '' === $parts['zip'] ) {
			return '';
		}

		$query = array( 'apiKey' => $s['fnx_api_key'] );
		foreach ( array( 'municipalityName', 'street', 'cp', 'co', 'zip' ) as $key ) {
			if ( '' !== $parts[ $key ] ) {
				$query[ $key ] = $parts[ $key ];
			}
		}

		$response = wp_remote_get(
			add_query_arg( array_map( 'rawurlencode', $query ), 'https://ruian.fnx.io/api/v1/ruian/validate' ),
			array( 'timeout' => 6, 'headers' => array( 'Accept' => 'application/json' ) )
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['status'] ) ) {
			return '';
		}

		if ( 'NOT_FOUND' === $body['status'] || empty( $body['place'] ) ) {
			return 'nenalezena v RÚIAN – zkontrolujte adresu';
		}
		if ( ! in_array( $body['status'], array( 'MATCH', 'POSSIBLE' ), true ) ) {
			return '';
		}

		$place      = $body['place'];
		$number     = trim( ( isset( $place['cp'] ) ? $place['cp'] : '' ) . ( ! empty( $place['co'] ) ? '/' . $place['co'] : '' ) );
		$normalized = trim(
			( ! empty( $place['streetName'] ) ? $place['streetName'] . ' ' : '' ) . $number
			. ( ! empty( $place['municipalityPartName'] ) ? ', ' . $place['municipalityPartName'] : '' )
			. ( ! empty( $place['zip'] ) ? ', ' . $place['zip'] : '' )
			. ( ! empty( $place['municipalityName'] ) ? ' ' . $place['municipalityName'] : '' ),
			' ,'
		);
		$confidence = isset( $place['confidence'] ) ? round( 100 * (float) $place['confidence'] ) : null;

		return sprintf(
			'%s%s – %s',
			'MATCH' === $body['status'] ? 'ověřena' : 'pravděpodobná shoda',
			null !== $confidence ? ' (' . $confidence . ' %)' : '',
			sanitize_text_field( $normalized )
		);
	}

	/**
	 * Našeptávání adres. S vyplněným klíčem se používá Mapy.cz Suggest API
	 * (RÚIAN data, garantovaná kvalita), bez klíče veřejné Photon API nad
	 * OpenStreetMap (česká adresní data v OSM pocházejí z importu RÚIAN).
	 */
	private function suggest_address( $q ) {
		$s = $this->get_settings();
		return $s['mapy_api_key'] ? $this->suggest_address_mapy( $q, $s['mapy_api_key'] ) : $this->suggest_address_photon( $q );
	}

	/** Mapy.cz Suggest API – klíč zůstává na serveru. */
	private function suggest_address_mapy( $q, $api_key ) {
		$url = add_query_arg(
			array(
				'query'  => rawurlencode( $q ),
				'limit'  => 5,
				'lang'   => 'cs',
				'locale' => 'cs',
				'type'   => 'regional.address',
				'apikey' => rawurlencode( $api_key ),
			),
			'https://api.mapy.cz/v1/suggest'
		);

		$items    = array();
		$response = wp_remote_get( $url, array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $body['items'] ) && is_array( $body['items'] ) ) {
				foreach ( array_slice( $body['items'], 0, 5 ) as $item ) {
					$name     = isset( $item['name'] ) ? $item['name'] : '';
					$location = isset( $item['location'] ) ? $item['location'] : '';
					$value    = trim( $name . ( $location ? ', ' . $location : '' ) );
					if ( $value ) {
						$items[] = array( 'value' => sanitize_text_field( $value ) );
					}
				}
			}
		}
		return $items;
	}

	/** Photon (OSM) – bez klíče; výsledky omezené na území ČR. */
	private function suggest_address_photon( $q ) {
		$url = 'https://photon.komoot.io/api/?q=' . rawurlencode( $q ) . '&limit=6&bbox=12.09,48.55,18.87,51.06';

		$items    = array();
		$seen     = array();
		$response = wp_remote_get( $url, array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return $items;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['features'] ) || ! is_array( $body['features'] ) ) {
			return $items;
		}

		foreach ( $body['features'] as $feature ) {
			$p = isset( $feature['properties'] ) ? $feature['properties'] : array();

			$street = isset( $p['street'] ) ? $p['street'] : '';
			$number = isset( $p['housenumber'] ) ? $p['housenumber'] : '';
			$zip    = isset( $p['postcode'] ) ? str_replace( ' ', '', $p['postcode'] ) : '';
			$city   = isset( $p['city'] ) ? $p['city'] : '';

			// Ulice bez čísla (typ street) nebo obec – použije se name.
			if ( '' === $street && ! empty( $p['name'] ) && in_array( isset( $p['type'] ) ? $p['type'] : '', array( 'street', 'city', 'district', 'locality' ), true ) ) {
				$street = $p['name'];
			}
			if ( '' === $street && '' === $city ) {
				continue;
			}

			$value = trim(
				trim( $street . ' ' . $number )
				. ( $zip || $city ? ', ' . trim( $zip . ' ' . $city ) : '' ),
				' ,'
			);
			$key = mb_strtolower( $value );
			if ( '' === $value || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$items[]      = array( 'value' => sanitize_text_field( $value ) );
			if ( count( $items ) >= 5 ) {
				break;
			}
		}
		return $items;
	}

	/* =========================================================
	 * Vlastní SMTP odesílání
	 * ======================================================= */

	/** Šifrování tajemství klíčem odvozeným ze saltů webu (AES-256-CBC). */
	private function encrypt_secret( $plain ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'b64:' . base64_encode( $plain );
		}
		$key    = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return 'enc:' . base64_encode( $iv . $cipher );
	}

	private function decrypt_secret( $stored ) {
		if ( 0 === strpos( (string) $stored, 'b64:' ) ) {
			return base64_decode( substr( $stored, 4 ) );
		}
		if ( 0 !== strpos( (string) $stored, 'enc:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 4 ) );
		if ( strlen( $raw ) <= 16 ) {
			return '';
		}
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		return (string) openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
	}

	/* =========================================================
	 * Retence záznamů (GDPR)
	 * ======================================================= */

	public function schedule_retention() {
		if ( ! wp_next_scheduled( 'wkf_daily_retention' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wkf_daily_retention' );
		}
	}

	/** Smaže záznamy starší než doba uchování nastavená u formuláře, včetně souborů. */
	public function run_retention() {
		// Úklid logu pošty podle nastavené doby uchování.
		$settings = $this->get_settings();
		$log_days = (int) $settings['mail_log_days'];
		if ( $log_days > 0 ) {
			global $wpdb;
			$log_table = $this->mail_log_table();
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM `{$log_table}` WHERE created_at < %s",
					wp_date( 'Y-m-d H:i:s', strtotime( '-' . $log_days . ' days' ) )
				)
			);
		}

		$forms = get_posts( array( 'post_type' => self::CPT_FORM, 'post_status' => 'any', 'posts_per_page' => -1 ) );
		foreach ( $forms as $form ) {
			$days = (int) get_post_meta( $form->ID, '_wkf_retention', true );
			if ( $days < 1 || ! $form->post_name ) {
				continue;
			}
			$old = get_posts(
				array(
					'post_type'      => self::CPT_ENTRY,
					'post_status'    => 'any',
					'posts_per_page' => 200,
					'fields'         => 'ids',
					'date_query'     => array( array( 'before' => $days . ' days ago' ) ),
					'meta_query'     => array( array( 'key' => '_wkf_form_type', 'value' => $form->post_name ) ),
				)
			);
			foreach ( $old as $entry_id ) {
				$files = get_post_meta( $entry_id, '_wkf_files', true );
				foreach ( is_array( $files ) ? $files : array() as $f ) {
					if ( ! empty( $f['file'] ) && file_exists( $f['file'] ) ) {
						wp_delete_file( $f['file'] );
					}
				}
				$single = get_post_meta( $entry_id, '_wkf_file_path', true );
				if ( $single && file_exists( $single ) ) {
					wp_delete_file( $single );
				}
				wp_delete_post( $entry_id, true );
			}
		}
	}

	/* =========================================================
	 * RAYNET CRM – zakládání leadů
	 * ======================================================= */

	/** Údaje o původu návštěvy, které lze přiřadit k volitelným polím leadu. */
	private function raynet_field_tokens() {
		return array(
			'utm_source'   => 'UTM source',
			'utm_medium'   => 'UTM medium',
			'utm_campaign' => 'UTM campaign',
			'utm_term'     => 'UTM term',
			'utm_content'  => 'UTM content',
			'gclid'        => 'GCLID',
			'visit_source' => 'Zdroj návštěvy',
			'landing'      => 'Vstupní stránka',
			'referrer'     => 'Odkud návštěvník přišel',
			'form_url'     => 'Stránka s formulářem',
			'form_name'    => 'Název formuláře',
		);
	}

	/** Adresa API podle zvolené oblasti, nebo vlastní. */
	private function raynet_base_url() {
		$s = $this->get_settings();
		if ( 'custom' === $s['raynet_region'] ) {
			$url = trim( (string) $s['raynet_api_url'] );
			return $url ? trailingslashit( $url ) : '';
		}
		$regions = array(
			'cz'  => 'https://app.raynet.cz/api/v2/',
			'sk'  => 'https://app.raynetcrm.sk/api/v2/',
			'com' => 'https://app.raynetcrm.com/api/v2/',
			'eu'  => 'https://eu.raynetcrm.com/api/v2/',
		);
		return isset( $regions[ $s['raynet_region'] ] ) ? $regions[ $s['raynet_region'] ] : $regions['cz'];
	}

	/** Je napojení vyplněné natolik, že má smysl volat API? */
	private function raynet_is_configured() {
		$s = $this->get_settings();
		return (bool) ( $s['raynet_instance'] && $s['raynet_user'] && $s['raynet_key'] && $this->raynet_base_url() );
	}

	/**
	 * Jeden požadavek na Raynet. Vrací pole ok / code / data / message / retry.
	 * API klíč se nikam nevypisuje – do výsledku se dostane jen zpráva od Raynetu.
	 */
	private function raynet_request( $method, $path, $body = null ) {
		if ( ! $this->raynet_is_configured() ) {
			return array( 'ok' => false, 'code' => 0, 'data' => array(), 'message' => 'Napojení na Raynet není vyplněné.', 'retry' => false );
		}
		$s    = $this->get_settings();
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization'   => 'Basic ' . base64_encode( $s['raynet_user'] . ':' . $this->decrypt_secret( $s['raynet_key'] ) ), // phpcs:ignore -- HTTP Basic dle dokumentace Raynetu
				'X-Instance-Name' => $s['raynet_instance'],
				'Accept'          => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body, JSON_UNESCAPED_UNICODE );
		}

		$response = wp_remote_request( $this->raynet_base_url() . ltrim( $path, '/' ), $args );
		if ( is_wp_error( $response ) ) {
			// Spojení nevyšlo – data jsou v pořádku, má smysl to zkusit znovu.
			return array( 'ok' => false, 'code' => 0, 'data' => array(), 'message' => 'Spojení s Raynetem selhalo: ' . $response->get_error_message(), 'retry' => true );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		if ( $code >= 200 && $code < 300 ) {
			return array( 'ok' => true, 'code' => $code, 'data' => $data, 'message' => '', 'retry' => false );
		}

		return array(
			'ok'      => false,
			'code'    => $code,
			'data'    => $data,
			'message' => $this->raynet_error_message( $code, $data ),
			// Chyba v datech ani odmítnuté přihlášení se neopakují: opakované
			// přihlášení se špatnými údaji vede k zablokování IP adresy na hodinu.
			'retry'   => ( 429 === $code || $code >= 500 ),
		);
	}

	/** Srozumitelný důvod odmítnutí. */
	private function raynet_error_message( $code, $data ) {
		$detail = '';
		if ( ! empty( $data['translatedMessage'] ) ) {
			$detail = (string) $data['translatedMessage'];
		} elseif ( ! empty( $data['message'] ) ) {
			$detail = (string) $data['message'];
		}
		if ( 503 === $code && isset( $data['type'] ) && 'RequestLimitReached' === $data['type'] ) {
			return 'Raynet odmítl požadavek, je vyčerpaný denní limit 24 000 dotazů. Zkusí se to znovu později.';
		}
		switch ( $code ) {
			case 401:
			case 403:
				$prefix = 'Raynet odmítl přihlášení – zkontrolujte uživatele a API klíč. Opakovat se to nebude, protože po dvaceti pokusech se špatnými údaji Raynet zablokuje IP adresu webu na hodinu.';
				break;
			case 404:
				$prefix = 'Raynet adresu nezná – zkontrolujte oblast instance a její název.';
				break;
			case 429:
				$prefix = 'Raynet požadavek zatím odmítl kvůli počtu dotazů.';
				break;
			default:
				$prefix = $code >= 500 ? 'Raynet hlásí chybu na své straně (HTTP ' . $code . ').' : 'Raynet požadavek odmítl (HTTP ' . $code . ').';
		}
		return $detail ? $prefix . ' ' . mb_strimwidth( $detail, 0, 300, '…' ) : $prefix;
	}

	/** Načtené uživatele, číselníky a volitelná pole si plugin drží mimo nastavení. */
	private function raynet_catalog() {
		$catalog = get_option( 'wkf_raynet_catalog', array() );
		return is_array( $catalog ) ? wp_parse_args( $catalog, array( 'owners' => array(), 'categories' => array(), 'sources' => array(), 'fields' => array(), 'loaded' => '' ) ) : array( 'owners' => array(), 'categories' => array(), 'sources' => array(), 'fields' => array(), 'loaded' => '' );
	}

	/** Číselník id => název z odpovědi Raynetu (název je v code01). */
	private function raynet_codelist( $path ) {
		$result = $this->raynet_request( 'GET', $path . '?limit=1000' );
		if ( ! $result['ok'] ) {
			return $result;
		}
		$items = array();
		foreach ( isset( $result['data']['data'] ) ? (array) $result['data']['data'] : array() as $item ) {
			if ( ! empty( $item['id'] ) ) {
				$items[ (int) $item['id'] ] = sanitize_text_field( isset( $item['code01'] ) ? $item['code01'] : ( isset( $item['name'] ) ? $item['name'] : '#' . $item['id'] ) );
			}
		}
		$result['items'] = $items;
		return $result;
	}

	/** Možní vlastníci leadu: kontaktní osoby platných uživatelských účtů. */
	private function raynet_owners() {
		$owners = array();
		$offset = 0;
		do {
			$result = $this->raynet_request( 'GET', 'userAccount/?limit=1000&offset=' . $offset );
			if ( ! $result['ok'] ) {
				return $result;
			}
			$rows = isset( $result['data']['data'] ) ? (array) $result['data']['data'] : array();
			foreach ( $rows as $row ) {
				if ( isset( $row['rowInfo']['rowAccess'] ) && 'INVALID' === $row['rowInfo']['rowAccess'] ) {
					continue;
				}
				if ( ! empty( $row['person']['id'] ) ) {
					$owners[ (int) $row['person']['id'] ] = sanitize_text_field( isset( $row['person']['fullName'] ) ? $row['person']['fullName'] : '#' . $row['person']['id'] );
				}
			}
			$offset += 1000;
		} while ( count( $rows ) >= 1000 && $offset < 10000 );
		$result['items'] = $owners;
		return $result;
	}

	/** Volitelná pole leadu i s datovým typem – podle něj se rozhoduje, co se smí zapsat. */
	private function raynet_custom_fields() {
		$result = $this->raynet_request( 'GET', 'customField/config/' );
		if ( ! $result['ok'] ) {
			return $result;
		}
		$fields = array();
		foreach ( isset( $result['data']['data']['Lead'] ) ? (array) $result['data']['data']['Lead'] : array() as $field ) {
			if ( empty( $field['name'] ) ) {
				continue;
			}
			$fields[] = array(
				'name'  => sanitize_text_field( $field['name'] ),
				'label' => sanitize_text_field( isset( $field['label'] ) ? $field['label'] : $field['name'] ),
				'type'  => sanitize_text_field( isset( $field['dataType'] ) ? $field['dataType'] : '' ),
			);
		}
		$result['items'] = $fields;
		return $result;
	}

	/** Tlačítko „Ověřit připojení a načíst číselníky“. */
	public function raynet_refresh_catalog() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_raynet_catalog' );

		$status = 'ok';
		$note   = '';
		if ( ! $this->raynet_is_configured() ) {
			$status = 'fail';
			$note   = 'Vyplňte název instance, uživatele a API klíč.';
		} else {
			$owners     = $this->raynet_owners();
			$categories = $this->raynet_codelist( 'leadCategory/' );
			$sources    = $this->raynet_codelist( 'contactSource/' );
			$fields     = $this->raynet_custom_fields();

			$failed = array();
			foreach ( array( 'uživatelé' => $owners, 'kategorie leadu' => $categories, 'zdroje kontaktu' => $sources, 'volitelná pole' => $fields ) as $what => $part ) {
				if ( ! $part['ok'] ) {
					$failed[] = $what . ': ' . $part['message'];
				}
			}
			// Přihlášení neprošlo – dál nemá smysl pokračovat a hlásí se jediná příčina.
			if ( count( $failed ) === 4 ) {
				$status = 'fail';
				$note   = $owners['message'];
			} else {
				// Co se načíst nepodařilo, zůstane z předchozího načtení.
				$previous = $this->raynet_catalog();
				update_option(
					'wkf_raynet_catalog',
					array(
						'owners'     => $owners['ok'] ? $owners['items'] : $previous['owners'],
						'categories' => $categories['ok'] ? $categories['items'] : $previous['categories'],
						'sources'    => $sources['ok'] ? $sources['items'] : $previous['sources'],
						'fields'     => $fields['ok'] ? $fields['items'] : $previous['fields'],
						'loaded'     => current_time( 'mysql' ),
					),
					false
				);
				$status = $failed ? 'part' : 'ok';
				$note   = implode( ' | ', $failed );
			}
		}

		$back = add_query_arg(
			array(
				'wkf_raynet'      => $status,
				'wkf_raynet_note' => rawurlencode( mb_strimwidth( $note, 0, 300, '…' ) ),
			),
			admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings' )
		);
		wp_safe_redirect( $back . '#wkf-sec-raynet' );
		exit;
	}

	/** Tlačítko „Odeslat testovací lead“. */
	public function raynet_test_lead() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_raynet_test' );

		$s    = $this->get_settings();
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$lead = array(
			'topic'      => 'TEST – Webklient Forms (' . $host . ')',
			'priority'   => $s['raynet_priority'],
			'leadDate'   => wp_date( 'Y-m-d' ),
			'leadPerson' => true,
			'notice'     => "Testovací lead z pluginu Webklient Forms.\nWeb: " . home_url() . "\nOdesláno: " . wp_date( 'j. n. Y H:i' ) . "\n\nTenhle lead vznikl ověřením napojení a dá se smazat.",
		);
		foreach ( array( 'owner' => 'raynet_owner', 'category' => 'raynet_category', 'contactSource' => 'raynet_source' ) as $field => $key ) {
			if ( $s[ $key ] ) {
				$lead[ $field ] = (int) $s[ $key ];
			}
		}

		$result = $this->raynet_request( 'PUT', 'lead/', $lead );
		$status = $result['ok'] ? 'test-ok' : 'test-fail';
		$note   = $result['ok']
			? 'ID leadu: ' . (string) ( isset( $result['data']['data']['id'] ) ? $result['data']['data']['id'] : '?' )
			: $result['message'];

		$back = add_query_arg(
			array(
				'wkf_raynet'      => $status,
				'wkf_raynet_note' => rawurlencode( mb_strimwidth( $note, 0, 300, '…' ) ),
			),
			admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings' )
		);
		wp_safe_redirect( $back . '#wkf-sec-raynet' );
		exit;
	}

	/**
	 * Předmět leadu ze šablony. Prázdná značka nesmí nechat osiřelý oddělovač,
	 * aby z „{formular} – {firma} – {jmeno}“ nevzniklo „Kontakt –  – Jan Novák“.
	 */
	private function raynet_subject( $template, $tokens ) {
		$subject = strtr( (string) $template, $tokens );
		$before  = '';
		// Oddělovač bez obsahu na jedné straně se škrtá, dokud se text mění.
		while ( $before !== $subject ) {
			$before  = $subject;
			$subject = preg_replace( '/^[\s\x{2013}\x{2014}\-|,;:]+/u', '', $subject );
			$subject = preg_replace( '/[\s\x{2013}\x{2014}\-|,;:]+$/u', '', $subject );
			$subject = preg_replace( '/([\x{2013}\x{2014}\-|,;:])\s*\1/u', '$1', $subject );
			$subject = preg_replace( '/\s{2,}/u', ' ', $subject );
		}
		return $subject ? $subject : 'Poptávka z webu';
	}

	/** Jméno na křestní a příjmení: poslední slovo je příjmení, zbytek křestní. */
	private function raynet_split_name( $name ) {
		$parts = preg_split( '/\s+/u', trim( (string) $name ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parts ) {
			return array( '', '' );
		}
		if ( 1 === count( $parts ) ) {
			return array( '', $parts[0] );
		}
		$last = array_pop( $parts );
		return array( implode( ' ', $parts ), $last );
	}

	/**
	 * Původ návštěvy pro volitelná pole. UTM ze stránky s formulářem má přednost
	 * před UTM z cesty návštěvníka, ale sady se nemíchají – buď jedna, nebo druhá.
	 */
	private function raynet_origin( $journey, $page_url ) {
		$origin = array(
			'utm_source'   => '',
			'utm_medium'   => '',
			'utm_campaign' => '',
			'utm_term'     => '',
			'utm_content'  => '',
			'gclid'        => '',
			'visit_source' => isset( $journey['source'] ) ? (string) $journey['source'] : '',
			'landing'      => isset( $journey['landing'] ) ? (string) $journey['landing'] : '',
			'referrer'     => isset( $journey['referrer'] ) ? (string) $journey['referrer'] : '',
			'form_url'     => (string) $page_url,
			'form_name'    => '',
		);

		$page_query = (string) wp_parse_url( (string) $page_url, PHP_URL_QUERY );
		$page_utm   = array();
		if ( $page_query ) {
			parse_str( $page_query, $page_params );
			foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid' ) as $key ) {
				if ( ! empty( $page_params[ $key ] ) && is_string( $page_params[ $key ] ) ) {
					$page_utm[ $key ] = sanitize_text_field( $page_params[ $key ] );
				}
			}
		}

		$journey_utm = array();
		foreach ( isset( $journey['utm'] ) && is_array( $journey['utm'] ) ? $journey['utm'] : array() as $key => $value ) {
			$journey_utm[ sanitize_key( $key ) ] = sanitize_text_field( (string) $value );
		}

		$set = $page_utm ? $page_utm : $journey_utm;
		foreach ( $set as $key => $value ) {
			if ( isset( $origin[ $key ] ) ) {
				$origin[ $key ] = $value;
			}
		}
		return $origin;
	}

	/** Hodnoty pro volitelná pole leadu podle přiřazení v nastavení a typu pole. */
	private function raynet_custom_values( $origin ) {
		$s      = $this->get_settings();
		$map    = is_array( $s['raynet_fields'] ) ? $s['raynet_fields'] : array();
		$types  = array();
		foreach ( $this->raynet_catalog()['fields'] as $field ) {
			$types[ $field['name'] ] = $field['type'];
		}

		$values = array();
		foreach ( $map as $token => $field_name ) {
			if ( empty( $origin[ $token ] ) || '' === $field_name ) {
				continue;
			}
			// Do čísel, logických hodnot a dat se text neposílá.
			$type = isset( $types[ $field_name ] ) ? $types[ $field_name ] : '';
			if ( in_array( $type, array( 'BIG_DECIMAL', 'BOOLEAN', 'DATE' ), true ) ) {
				continue;
			}
			$values[ $field_name ] = mb_strimwidth( (string) $origin[ $token ], 0, 255, '…' );
		}
		return $values;
	}

	/** Sestaví lead z odeslaného formuláře a předá ho k odeslání na pozadí. */
	private function queue_raynet_lead( $entry_id, $form_type, $schema, $labels, $values, $page_url, $page_title = '', $referer = '', $query_string = '' ) {
		if ( ! $this->raynet_is_configured() ) {
			return;
		}
		// Raynet se zapíná u každého formuláře zvlášť a ve výchozím stavu je vypnutý.
		$post_id = isset( $schema['_custom'] ) ? (int) $schema['_custom'] : 0;
		if ( ! $post_id || '1' !== get_post_meta( $post_id, '_wkf_raynet', true ) ) {
			return;
		}

		$s         = $this->get_settings();
		$form_name = isset( $schema['name'] ) ? $schema['name'] : $form_type;
		$company   = isset( $values['firma'] ) ? trim( (string) $values['firma'] ) : '';
		$reg_num   = isset( $values['ico'] ) ? trim( (string) $values['ico'] ) : '';
		list( $first_name, $last_name ) = $this->raynet_split_name( isset( $values['jmeno'] ) ? $values['jmeno'] : '' );

		$per_form = static function ( $meta_key ) use ( $post_id ) {
			return trim( (string) get_post_meta( $post_id, $meta_key, true ) );
		};

		$subject = $this->raynet_subject(
			$per_form( '_wkf_raynet_subject' ) ? $per_form( '_wkf_raynet_subject' ) : $s['raynet_subject'],
			array(
				'{formular}' => $form_name,
				'{firma}'    => $company,
				'{jmeno}'    => isset( $values['jmeno'] ) ? trim( (string) $values['jmeno'] ) : '',
				'{email}'    => isset( $values['email'] ) ? trim( (string) $values['email'] ) : '',
				'{telefon}'  => isset( $values['telefon'] ) ? trim( (string) $values['telefon'] ) : '',
			)
		);

		$origin              = $this->raynet_origin( $this->current_journey, $page_url );
		$origin['form_name'] = $form_name;

		// Poznámka: celý formulář plus kontext, aby obchodník nemusel nikam chodit.
		$notice = array( 'Formulář: ' . $form_name );
		if ( $page_title || $page_url ) {
			$notice[] = 'Odesláno ze stránky: ' . trim( $page_title . ' ' . ( $page_url ? '(' . $page_url . ')' : '' ) );
		}
		$notice[] = '';
		foreach ( $labels as $label => $value ) {
			$notice[] = $label . ': ' . ( is_array( $value ) ? implode( ', ', $value ) : $value );
		}
		if ( $this->current_uploads ) {
			$notice[] = '';
			foreach ( $this->current_uploads as $upload ) {
				$notice[] = 'Soubor: ' . $upload['url'];
			}
		}
		$journey_lines = $this->journey_lines( $this->current_journey );
		if ( $journey_lines ) {
			$notice[] = '';
			$notice[] = '--- Původ návštěvy ---';
			foreach ( $journey_lines as $jlabel => $jvalue ) {
				// Cesta po webu je dlouhá, do poznámky jde jen když se o ni stojí.
				if ( 'Cesta po webu' === $jlabel && empty( $s['raynet_path'] ) ) {
					continue;
				}
				$notice[] = $jlabel . ': ' . $jvalue;
			}
		}
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid' ) as $utm_key ) {
			if ( ! empty( $origin[ $utm_key ] ) ) {
				$notice[] = $utm_key . ': ' . $origin[ $utm_key ];
			}
		}
		if ( $query_string ) {
			$notice[] = 'Query parametry: ' . $query_string;
		}
		if ( $referer ) {
			foreach ( $this->referer_line( $referer, $page_url ) as $ref_label => $ref_value ) {
				$notice[] = $ref_label . ': ' . $ref_value;
			}
		}

		$tags = $per_form( '_wkf_raynet_tags' ) ? $per_form( '_wkf_raynet_tags' ) : $s['raynet_tags'];
		$tags = array_values( array_filter( array_map( 'trim', explode( ',', (string) $tags ) ) ) );

		$notify = array_values( array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) $s['raynet_notify'] ) ) ) ) );

		$lead = array(
			'topic'      => $subject,
			'priority'   => $s['raynet_priority'],
			'leadDate'   => wp_date( 'Y-m-d' ),
			// Bez firmy i bez IČO jde o poptávku fyzické osoby.
			'leadPerson' => ( '' === $company && '' === $reg_num ),
			'notice'     => implode( "\n", $notice ),
		);
		if ( '' !== $company ) {
			$lead['companyName'] = $company;
		}
		if ( '' !== $reg_num ) {
			$lead['regNumber'] = $reg_num;
		}
		if ( '' !== $first_name ) {
			$lead['firstName'] = $first_name;
		}
		if ( '' !== $last_name ) {
			$lead['lastName'] = $last_name;
		}
		$owner    = $per_form( '_wkf_raynet_owner' ) ? (int) $per_form( '_wkf_raynet_owner' ) : (int) $s['raynet_owner'];
		$category = $per_form( '_wkf_raynet_category' ) ? (int) $per_form( '_wkf_raynet_category' ) : (int) $s['raynet_category'];
		$source   = $per_form( '_wkf_raynet_source' ) ? (int) $per_form( '_wkf_raynet_source' ) : (int) $s['raynet_source'];
		if ( $owner ) {
			$lead['owner'] = $owner;
		}
		if ( $category ) {
			$lead['category'] = $category;
		}
		if ( $source ) {
			$lead['contactSource'] = $source;
		}
		if ( $tags ) {
			$lead['tags'] = $tags;
		}
		if ( $notify ) {
			$lead['notificationEmailAddresses'] = $notify;
		}

		$contact = array();
		if ( ! empty( $values['email'] ) ) {
			$contact['email'] = sanitize_email( $values['email'] );
		}
		if ( ! empty( $values['telefon'] ) ) {
			$contact['tel1'] = sanitize_text_field( $values['telefon'] );
		}
		if ( $contact ) {
			$lead['contactInfo'] = $contact;
		}

		$custom = $this->raynet_custom_values( $origin );
		if ( $custom ) {
			$lead['customFields'] = $custom;
		}

		update_post_meta( $entry_id, '_wkf_raynet_lead', wp_json_encode( $lead, JSON_UNESCAPED_UNICODE ) );
		update_post_meta( $entry_id, '_wkf_raynet_attempts', 0 );

		// Odeslání na pozadí – návštěvník nečeká, až se Raynet ozve.
		if ( ! wp_next_scheduled( 'wkf_raynet_send', array( $entry_id ) ) ) {
			wp_schedule_single_event( time(), 'wkf_raynet_send', array( $entry_id ) );
		}
	}

	/**
	 * Odešle připravený lead. Souběh automatického opakování a ruční akce hlídá
	 * zámek v options (add_option selže, když řádek už existuje), takže ani dvě
	 * současná volání nezaloží dva leady.
	 */
	public function raynet_dispatch( $entry_id, $force = false ) {
		$entry_id = (int) $entry_id;
		$lead     = (string) get_post_meta( $entry_id, '_wkf_raynet_lead', true );
		if ( '' === $lead || ! $this->raynet_is_configured() ) {
			return;
		}
		// Lead už existuje – podruhé jen na výslovné přání z administrace.
		if ( ! $force && get_post_meta( $entry_id, '_wkf_raynet_lead_id', true ) ) {
			return;
		}

		$lock_key = 'wkf_raynet_lock_' . $entry_id;
		$locked   = add_option( $lock_key, time(), '', false );
		if ( ! $locked ) {
			$since = (int) get_option( $lock_key );
			// Zámek po spadlém běhu se po dvou minutách přebírá.
			if ( $since && ( time() - $since ) < 2 * MINUTE_IN_SECONDS ) {
				return;
			}
			update_option( $lock_key, time(), false );
		}

		$attempt = (int) get_post_meta( $entry_id, '_wkf_raynet_attempts', true ) + 1;
		update_post_meta( $entry_id, '_wkf_raynet_attempts', $attempt );

		$data = json_decode( $lead, true );
		$data = is_array( $data ) ? $data : array();
		/**
		 * Data leadu těsně před odesláním do Raynetu.
		 *
		 * @param array $data     Tělo požadavku PUT lead/.
		 * @param int   $entry_id ID záznamu formuláře.
		 */
		$data   = apply_filters( 'wkf_raynet_lead_data', $data, $entry_id );
		$result = $this->raynet_request( 'PUT', 'lead/', $data );

		if ( $result['ok'] ) {
			$lead_id = isset( $result['data']['data']['id'] ) ? (int) $result['data']['data']['id'] : 0;
			update_post_meta( $entry_id, '_wkf_raynet_lead_id', $lead_id );
			update_post_meta( $entry_id, '_wkf_raynet_result', 'lead založen' . ( $lead_id ? ' (ID ' . $lead_id . ')' : '' ) . ' [pokus ' . $attempt . ', ' . wp_date( 'j. n. H:i' ) . ']' );
			/**
			 * Lead v Raynetu je založený.
			 *
			 * @param int $lead_id  ID leadu v Raynetu.
			 * @param int $entry_id ID záznamu formuláře.
			 */
			do_action( 'wkf_raynet_lead_created', $lead_id, $entry_id );
		} else {
			$retry = $result['retry'] && $attempt < 4;
			update_post_meta(
				$entry_id,
				'_wkf_raynet_result',
				$result['message'] . ' [pokus ' . $attempt . ', ' . wp_date( 'j. n. H:i' ) . ']' . ( $retry ? ' – zkusí se znovu' : '' )
			);
			if ( $retry ) {
				$delays = array( 1 => 2 * MINUTE_IN_SECONDS, 2 => 15 * MINUTE_IN_SECONDS, 3 => HOUR_IN_SECONDS );
				wp_schedule_single_event( time() + $delays[ $attempt ], 'wkf_raynet_send', array( $entry_id ) );
			}
		}

		delete_option( $lock_key );
	}

	/** Ruční odeslání záznamu do Raynetu z administrace. */
	public function raynet_resend() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		check_admin_referer( 'wkf_raynet_resend_' . $entry_id );

		// Opakování u záznamu, který lead už má, založí v Raynetu další – proto potvrzení.
		$existing = (int) get_post_meta( $entry_id, '_wkf_raynet_lead_id', true );
		$confirm  = isset( $_GET['confirm'] ) && '1' === $_GET['confirm'];
		if ( $existing && ! $confirm ) {
			wp_die(
				esc_html( 'K tomuhle záznamu už lead v Raynetu patří (ID ' . $existing . '). Dalším odesláním vznikne druhý lead, Raynet duplicity nespojuje.' ),
				'Odeslat znovu do Raynetu?',
				array(
					'response'  => 409,
					'back_link' => true,
					'link_url'  => esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_raynet_resend&confirm=1&entry=' . $entry_id ), 'wkf_raynet_resend_' . $entry_id ) ),
					'link_text' => 'Ano, založit další lead',
				)
			);
		}

		$this->raynet_dispatch( $entry_id, true );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . self::CPT_ENTRY ) );
		exit;
	}

	/* =========================================================
	 * Lead API / webhook
	 * ======================================================= */

	/**
	 * Sestaví payload dle konvence Lead API (id, jmeno, email, telefon,
	 * firma, ico, zprava, formular, url, pole) a odešle na endpoint.
	 * Neúspěch se opakuje automaticky po 5 a 30 minutách; díky stabilnímu
	 * "id" nevznikají duplicity. Payload se ukládá k záznamu, aby šlo
	 * odeslání kdykoli zopakovat i ručně.
	 */
	private function send_webhook( $entry_id, $form_type, $schema, $labels, $values, $page_url, $referer = '', $query_string = '' ) {
		$s = $this->get_settings();
		if ( ! $s['webhook_url'] ) {
			return;
		}
		// Per formulář lze webhook vypnout (meta _wkf_webhook = '0').
		$post_id = isset( $schema['_custom'] ) ? (int) $schema['_custom'] : 0;
		if ( $post_id && '0' === get_post_meta( $post_id, '_wkf_webhook', true ) ) {
			return;
		}

		// Doplňková pole pro obchodníka (kontext, který nemá systémové pole).
		$pole = $labels;
		if ( $referer ) {
			$pole['Odkazující stránka'] = $referer;
		}
		if ( $query_string ) {
			$pole['Query parametry URL'] = $query_string;
		}
		if ( $this->current_uploads ) {
			$pole['Soubory'] = implode( "\n", array_map( function ( $f ) { return $f['url']; }, $this->current_uploads ) );
		}
		foreach ( $this->journey_lines( $this->current_journey ) as $jlabel => $jvalue ) {
			$pole[ $jlabel ] = $jvalue;
		}

		$host    = wp_parse_url( home_url(), PHP_URL_HOST );
		$payload = array(
			'id'       => $host . '-wkf-' . $entry_id, // stabilní: opakování nezaloží duplicitu
			'jmeno'    => isset( $values['jmeno'] ) ? $values['jmeno'] : '',
			'email'    => isset( $values['email'] ) ? $values['email'] : '',
			'telefon'  => isset( $values['telefon'] ) ? $values['telefon'] : '',
			'firma'    => isset( $values['firma'] ) ? $values['firma'] : '',
			'ico'      => isset( $values['ico'] ) ? $values['ico'] : '',
			'zprava'   => isset( $values['zprava'] ) ? $values['zprava'] : '',
			// 'zdroj' se záměrně neposílá – určuje ho klíč přiřazený webu.
			'formular' => isset( $schema['name'] ) ? $schema['name'] : $form_type,
			'url'      => $page_url,
			'pole'     => $pole,
			'test'     => false,
		);

		update_post_meta( $entry_id, '_wkf_webhook_payload', wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ) );
		update_post_meta( $entry_id, '_wkf_webhook_attempts', 0 );
		$this->webhook_dispatch( $entry_id );
	}

	/** Odešle uložený payload záznamu; při neúspěchu naplánuje opakování (5 a 30 min). */
	public function webhook_dispatch( $entry_id ) {
		$entry_id = (int) $entry_id;
		$s        = $this->get_settings();
		$payload  = (string) get_post_meta( $entry_id, '_wkf_webhook_payload', true );
		if ( ! $s['webhook_url'] || '' === $payload ) {
			return;
		}

		$attempt = (int) get_post_meta( $entry_id, '_wkf_webhook_attempts', true ) + 1;
		update_post_meta( $entry_id, '_wkf_webhook_attempts', $attempt );

		$headers = array( 'Content-Type' => 'application/json' );
		$key     = $this->decrypt_secret( $s['webhook_key'] );
		if ( $key ) {
			$headers[ $s['webhook_header'] ] = $key;
		}

		$response = wp_remote_post(
			$s['webhook_url'],
			array(
				'timeout' => 8,
				'headers' => $headers,
				'body'    => $payload,
			)
		);

		if ( is_wp_error( $response ) ) {
			$result  = 'chyba: ' . $response->get_error_message();
			$success = false;
		} else {
			$code    = (int) wp_remote_retrieve_response_code( $response );
			$success = 200 === $code;
			$result  = $success
				? 'předáno (200)' . ( false !== strpos( (string) wp_remote_retrieve_body( $response ), '"duplicate"' ) ? ' – duplicitní, v CRM už existuje' : '' )
				: 'odmítnuto (HTTP ' . $code . '): ' . mb_strimwidth( (string) wp_remote_retrieve_body( $response ), 0, 200 );
		}

		update_post_meta( $entry_id, '_wkf_webhook_result', $result . ' [pokus ' . $attempt . ', ' . wp_date( 'j. n. H:i' ) . ']' );

		// Automatické opakování: po 5 minutách a po dalších 25 (celkem ~30 min).
		if ( ! $success && $attempt < 3 ) {
			wp_schedule_single_event( time() + ( 1 === $attempt ? 5 * MINUTE_IN_SECONDS : 25 * MINUTE_IN_SECONDS ), 'wkf_webhook_retry', array( $entry_id ) );
		}
	}

	/** Ruční opakované odeslání záznamu do Lead API z administrace. */
	public function webhook_resend() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		check_admin_referer( 'wkf_webhook_resend_' . $entry_id );

		$this->webhook_dispatch( $entry_id );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . self::CPT_ENTRY ) );
		exit;
	}

	/** Uloží důvod selhání e-mailu (WordPress ho jinak zahodí). */
	/** Zaznamená skutečnou konfiguraci PHPMaileru těsně před odesláním. */
	public function capture_mail_debug( $phpmailer ) {
		$this->current_mail_from = (string) $phpmailer->From;
		if ( 'smtp' === strtolower( (string) $phpmailer->Mailer ) ) {
			$transport = 'SMTP ' . $phpmailer->Host . ':' . $phpmailer->Port
				. ( $phpmailer->SMTPSecure ? ' ' . strtoupper( (string) $phpmailer->SMTPSecure ) : ' bez šifrování' )
				. ( $phpmailer->SMTPAuth ? ', přihlášen jako ' . $phpmailer->Username : ', bez přihlášení' );
		} else {
			$transport = 'funkce mail() serveru – SMTP se vůbec nepoužilo';
		}
		$this->current_mail_transport = $transport;
		if ( $this->sending_form_mail ) {
			$this->last_mail_debug = 'odesílatel ' . $phpmailer->From . ' (' . $transport . ')';
		}
	}

	public function capture_mail_error( $wp_error ) {
		$message = is_wp_error( $wp_error ) ? $wp_error->get_error_message() : '';
		if ( $this->sending_form_mail ) {
			$this->last_mail_error = $message;
		}
		$this->mail_log_write( 'failed', $message );
	}

	/** Nastaví PHPMailer podle SMTP konfigurace pluginu. */
	public function setup_smtp( $phpmailer ) {
		$s = $this->get_settings();
		if ( ! $s['smtp_mode'] || ! $s['smtp_host'] ) {
			return;
		}
		// Když běží samostatný Webklient SMTP Logger Pro, odesílání řídí on.
		if ( class_exists( 'Webklient_SMTP_Logger_Pro' ) ) {
			return;
		}
		// Režim „jen formuláře": mimo odesílání pluginu se nezasahuje.
		if ( 'forms' === $s['smtp_mode'] && ! $this->sending_form_mail ) {
			return;
		}

		$phpmailer->isSMTP();
		$phpmailer->Host     = $s['smtp_host'];
		$phpmailer->Port     = $s['smtp_port'] ? (int) $s['smtp_port'] : 587;
		$phpmailer->SMTPAuth = '' !== $s['smtp_user'];
		if ( $phpmailer->SMTPAuth ) {
			$phpmailer->Username = $s['smtp_user'];
			$phpmailer->Password = $this->decrypt_secret( $s['smtp_pass'] );
		}
		if ( $s['smtp_secure'] ) {
			$phpmailer->SMTPSecure = $s['smtp_secure'];
		} else {
			$phpmailer->SMTPSecure  = '';
			$phpmailer->SMTPAutoTLS = false;
		}
		// Odesílatel ze sekce „Odesílatel e-mailů“ – bez něj by zůstala výchozní adresa
		// WordPressu (wordpress@doména), kterou většina SMTP serverů odmítne.
		if ( ! empty( $s['from_email'] ) && is_email( $s['from_email'] ) ) {
			$phpmailer->setFrom( $s['from_email'], $s['from_name'] ? $s['from_name'] : 'WordPress', false );
			$phpmailer->Sender = $s['from_email'];
		}
	}

	/* =========================================================
	 * Log odeslané pošty
	 * ======================================================= */

	private function mail_log_table() {
		global $wpdb;
		return $wpdb->prefix . 'wkf_mail_log';
	}

	/** Založí tabulku logu; po prvním vytvoření se jen přeskočí podle volby. */
	public function maybe_create_mail_log_table() {
		if ( '1' === get_option( 'wkf_mail_log_db', '' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = $this->mail_log_table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				status varchar(10) NOT NULL DEFAULT 'sent',
				to_email text NOT NULL,
				subject text NOT NULL,
				from_email varchar(190) NOT NULL DEFAULT '',
				transport varchar(190) NOT NULL DEFAULT '',
				source varchar(20) NOT NULL DEFAULT 'site',
				error text NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY status (status)
			) {$collate};"
		);
		update_option( 'wkf_mail_log_db', '1' );
	}

	/** Zapamatuje si argumenty právě odesílaného wp_mail. */
	public function mail_log_capture_args( $args ) {
		$this->current_mail           = is_array( $args ) ? $args : array();
		$this->current_mail_transport = '';
		$this->current_mail_from      = '';
		return $args;
	}

	/** Úspěšné odeslání (hook wp_mail_succeeded, WordPress 5.9 a novější). */
	public function mail_log_success( $mail_data ) {
		if ( is_array( $mail_data ) && ! $this->current_mail ) {
			$this->current_mail = $mail_data;
		}
		$this->mail_log_write( 'sent' );
	}

	/** Jeden řádek logu. Volá se z hooků úspěchu i selhání. */
	private function mail_log_write( $status, $error = '' ) {
		$s = $this->get_settings();
		if ( empty( $s['mail_log_enabled'] ) || ! $this->current_mail ) {
			$this->current_mail = array();
			return;
		}
		global $wpdb;
		$to      = isset( $this->current_mail['to'] ) ? $this->current_mail['to'] : '';
		$to      = is_array( $to ) ? implode( ', ', $to ) : (string) $to;
		$subject = isset( $this->current_mail['subject'] ) ? (string) $this->current_mail['subject'] : '';

		$wpdb->insert(
			$this->mail_log_table(),
			array(
				'created_at' => current_time( 'mysql' ),
				'status'     => 'sent' === $status ? 'sent' : 'failed',
				'to_email'   => mb_strimwidth( $to, 0, 500, '…' ),
				'subject'    => mb_strimwidth( $subject, 0, 500, '…' ),
				'from_email' => mb_strimwidth( $this->current_mail_from, 0, 190, '…' ),
				'transport'  => mb_strimwidth( $this->current_mail_transport, 0, 190, '…' ),
				'source'     => $this->sending_form_mail ? 'form' : 'site',
				'error'      => mb_strimwidth( (string) $error, 0, 500, '…' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$this->current_mail = array();
	}

	/** Nápovědné bloky administrace, které si jde schovat. */
	private function hideable_boxes() {
		return array(
			'import'    => array( 'option' => 'wkf_hide_wpforms_import', 'label' => 'Import z WPForms', 'where' => 'v přehledu formulářů' ),
			'seed'      => array( 'option' => 'wkf_hide_seed_box', 'label' => 'Založit z předlohy', 'where' => 'v přehledu formulářů' ),
			'migration' => array( 'option' => 'wkf_hide_migration_box', 'label' => 'Migrace záznamů z WPForms', 'where' => 've výpisu záznamů' ),
		);
	}

	/** Skrytí nebo opětovné zobrazení nápovědného bloku. */
	public function toggle_admin_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_toggle_box' );
		$boxes = $this->hideable_boxes();
		$which = isset( $_GET['wkf_box'] ) ? sanitize_key( $_GET['wkf_box'] ) : '';
		if ( isset( $boxes[ $which ] ) ) {
			if ( isset( $_GET['wkf_show'] ) && '1' === $_GET['wkf_show'] ) {
				delete_option( $boxes[ $which ]['option'] );
			} else {
				update_option( $boxes[ $which ]['option'], '1' );
			}
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'edit.php?post_type=' . self::CPT_FORM ) );
		exit;
	}

	/** Vyprázdnění logu z administrace. */
	public function mail_log_clear() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_mail_log_clear' );
		global $wpdb;
		$table = $this->mail_log_table();
		$wpdb->query( "TRUNCATE TABLE `{$table}`" );
		wp_safe_redirect( add_query_arg( 'wkf_log', 'cleared', admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-mail-log' ) ) );
		exit;
	}

	/** Počty odeslaných a neúspěšných e-mailů po dnech za zadané období. */
	private function mail_log_stats( $days ) {
		global $wpdb;
		$table = $this->mail_log_table();
		$per_day = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$per_day[ wp_date( 'Y-m-d', strtotime( '-' . $i . ' days' ) ) ] = array( 'sent' => 0, 'failed' => 0 );
		}
		$since = wp_date( 'Y-m-d', strtotime( '-' . ( $days - 1 ) . ' days' ) ) . ' 00:00:00';
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT DATE(created_at) AS den, status, COUNT(*) AS pocet FROM `{$table}` WHERE created_at >= %s GROUP BY den, status", $since )
		);
		foreach ( (array) $rows as $row ) {
			if ( isset( $per_day[ $row->den ][ $row->status ] ) ) {
				$per_day[ $row->den ][ $row->status ] = (int) $row->pocet;
			}
		}
		return $per_day;
	}

	/** Sloupcový graf odeslané pošty (SVG, bez závislostí). */
	private function mail_log_chart( $per_day ) {
		$s      = $this->get_settings();
		$color  = $s['btn_bg'] ? $s['btn_bg'] : '#960000';
		$width  = 720;
		$height = 120;
		$count  = max( 1, count( $per_day ) );
		$slot   = $width / $count;
		$bar    = max( 3, $slot - ( $count > 14 ? 2 : 8 ) );
		$max    = 1;
		foreach ( $per_day as $d ) {
			$max = max( $max, $d['sent'] + $d['failed'] );
		}

		echo '<svg viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" height="140" preserveAspectRatio="none" role="img" aria-label="Odeslané e-maily po dnech">';
		$x = 0;
		foreach ( $per_day as $day => $d ) {
			$total    = $d['sent'] + $d['failed'];
			$full     = $total ? ( $total / $max ) * ( $height - 12 ) : 0;
			$fail_h   = $total ? ( $d['failed'] / $total ) * $full : 0;
			$sent_h   = $full - $fail_h;
			$bar_x    = $x + ( $slot - $bar ) / 2;
			$title    = wp_date( 'j. n.', strtotime( $day ) ) . ': odesláno ' . $d['sent'] . ', neúspěšných ' . $d['failed'];
			echo '<g><title>' . esc_html( $title ) . '</title>';
			if ( $sent_h > 0 ) {
				echo '<rect x="' . round( $bar_x, 1 ) . '" y="' . round( $height - $full, 1 ) . '" width="' . round( $bar, 1 ) . '" height="' . round( $sent_h, 1 ) . '" fill="' . esc_attr( $color ) . '"/>';
			}
			if ( $fail_h > 0 ) {
				echo '<rect x="' . round( $bar_x, 1 ) . '" y="' . round( $height - $fail_h, 1 ) . '" width="' . round( $bar, 1 ) . '" height="' . round( $fail_h, 1 ) . '" fill="#d63638"/>';
			}
			if ( 0 === $total ) {
				echo '<rect x="' . round( $bar_x, 1 ) . '" y="' . ( $height - 2 ) . '" width="' . round( $bar, 1 ) . '" height="2" fill="#dcdcde"/>';
			}
			echo '</g>';
			$x += $slot;
		}
		echo '</svg>';

		$first = array_keys( $per_day );
		echo '<div style="display:flex;justify-content:space-between;color:#787c82;font-size:11px;margin-bottom:10px;">';
		echo '<span>' . esc_html( wp_date( 'j. n.', strtotime( $first[0] ) ) ) . '</span>';
		echo '<span><span style="display:inline-block;width:10px;height:10px;background:' . esc_attr( $color ) . ';margin-right:4px;"></span>odesláno';
		echo ' &nbsp;<span style="display:inline-block;width:10px;height:10px;background:#d63638;margin:0 4px 0 8px;"></span>neúspěšné</span>';
		echo '<span>dnes</span></div>';
	}

	/** Stránka Log e-mailů: graf, filtr a výpis odeslané pošty. */
	public function render_mail_log_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$this->maybe_create_mail_log_table();
		$table    = $this->mail_log_table();
		$s        = $this->get_settings();
		$days     = isset( $_GET['wkf_days'] ) && 30 === (int) $_GET['wkf_days'] ? 30 : 7;
		$status   = isset( $_GET['wkf_status'] ) && in_array( $_GET['wkf_status'], array( 'sent', 'failed' ), true ) ? $_GET['wkf_status'] : '';
		$paged    = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$per_page = 25;
		$base_url = admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-mail-log' );

		if ( $status ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE status = %s", $status ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", $status, $per_page, ( $paged - 1 ) * $per_page ) );
		} else {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) );
		}
		$per_day = $this->mail_log_stats( $days );
		$sum     = array( 'sent' => 0, 'failed' => 0 );
		foreach ( $per_day as $d ) {
			$sum['sent']   += $d['sent'];
			$sum['failed'] += $d['failed'];
		}
		?>
		<div class="wrap">
			<h1>Log e-mailů</h1>
			<?php if ( isset( $_GET['wkf_log'] ) && 'cleared' === $_GET['wkf_log'] ) : ?>
				<div class="notice notice-success inline"><p>Log byl vyprázdněn.</p></div>
			<?php endif; ?>
			<?php if ( empty( $s['mail_log_enabled'] ) ) : ?>
				<div class="notice notice-warning inline"><p>Zaznamenávání pošty je vypnuté v <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings#wkf-sec-email' ) ); ?>">nastavení</a>, nové e-maily se do logu nepřidávají.</p></div>
			<?php endif; ?>

			<div style="background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:12px 16px;margin:16px 0;">
				<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
					<strong>Za posledních <?php echo (int) $days; ?> dní: odesláno <?php echo (int) $sum['sent']; ?>, neúspěšných <?php echo (int) $sum['failed']; ?></strong>
					<span>
						<?php if ( 7 === $days ) : ?><strong>7 dní</strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( 'wkf_days', 7, $base_url ) ); ?>">7 dní</a><?php endif; ?>
						|
						<?php if ( 30 === $days ) : ?><strong>30 dní</strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( 'wkf_days', 30, $base_url ) ); ?>">30 dní</a><?php endif; ?>
					</span>
				</div>
				<?php $this->mail_log_chart( $per_day ); ?>
			</div>

			<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
				<span>
					<?php if ( '' === $status ) : ?><strong>Vše</strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( 'wkf_days', $days, $base_url ) ); ?>">Vše</a><?php endif; ?>
					(<?php echo (int) $total; ?>)
					|
					<?php if ( 'sent' === $status ) : ?><strong>Odeslané</strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( array( 'wkf_days' => $days, 'wkf_status' => 'sent' ), $base_url ) ); ?>">Odeslané</a><?php endif; ?>
					|
					<?php if ( 'failed' === $status ) : ?><strong>Neúspěšné</strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( array( 'wkf_days' => $days, 'wkf_status' => 'failed' ), $base_url ) ); ?>">Neúspěšné</a><?php endif; ?>
				</span>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wkf_mail_log_clear' ), 'wkf_mail_log_clear' ) ); ?>" class="button" onclick="return confirm('Opravdu smazat celý log odeslané pošty?');">Vyprázdnit log</a>
			</div>

			<table class="widefat striped">
				<thead><tr>
					<th style="width:140px;">Čas</th>
					<th style="width:90px;">Stav</th>
					<th style="width:200px;">Příjemce</th>
					<th>Předmět</th>
					<th style="width:80px;">Zdroj</th>
					<th style="width:220px;">Odesláno přes</th>
				</tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="6">Zatím tu nic není. Jakmile web odešle e-mail, objeví se tady.</td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( mysql2date( 'j. n. Y H:i', $row->created_at ) ); ?></td>
							<td><?php echo 'sent' === $row->status
								? '<span style="color:#008a20;">odesláno</span>'
								: '<span style="color:#d63638;font-weight:600;">selhalo</span>'; ?></td>
							<td><?php echo esc_html( $row->to_email ); ?></td>
							<td><?php echo esc_html( $row->subject ); ?>
								<?php if ( 'failed' === $row->status && $row->error ) : ?>
									<br><span style="color:#d63638;">Důvod: <?php echo esc_html( $row->error ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo 'form' === $row->source ? 'formulář' : 'web'; ?></td>
							<td style="color:#787c82;"><?php echo esc_html( $row->transport ? $row->transport : '—' ); ?>
								<?php if ( $row->from_email ) : ?><br>od <?php echo esc_html( $row->from_email ); ?><?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<?php
			$pages = (int) ceil( $total / $per_page );
			if ( $pages > 1 ) {
				echo '<p style="margin-top:12px;">' . paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%', add_query_arg( array( 'wkf_days' => $days, 'wkf_status' => $status ), $base_url ) ),
						'format'    => '',
						'current'   => $paged,
						'total'     => $pages,
						'prev_text' => '‹',
						'next_text' => '›',
					)
				) . '</p>';
			}
			?>
			<p class="description">Log se sám čistí po <?php echo (int) $s['mail_log_days']; ?> dnech, délku i vypnutí najdete v <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings' ) ); ?>">nastavení</a>.</p>
		</div>
		<?php
	}

	/** Testovací e-mail přes nastavené SMTP. */
	public function smtp_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		check_admin_referer( 'wkf_smtp_test' );

		$user = wp_get_current_user();
		$to   = isset( $_GET['wkf_test_to'] ) ? sanitize_email( wp_unslash( $_GET['wkf_test_to'] ) ) : '';
		if ( ! $to || ! is_email( $to ) ) {
			$to = $user->user_email;
		}
		$s       = $this->get_settings();
		$headers = array();
		if ( ! empty( $s['from_email'] ) && is_email( $s['from_email'] ) ) {
			$headers[] = sprintf( 'From: %s <%s>', $s['from_name'], $s['from_email'] );
		}
		$body = "Tento e-mail ověřuje nastavení SMTP odesílání v pluginu Webklient Forms.\n\n"
			. 'Server: ' . $s['smtp_host'] . ':' . $s['smtp_port'] . ' (' . ( $s['smtp_secure'] ? strtoupper( $s['smtp_secure'] ) : 'bez šifrování' ) . ")\n"
			. 'Přihlášení: ' . ( $s['smtp_user'] ? $s['smtp_user'] : 'bez autentizace' ) . "\n"
			. 'Odesílatel: ' . ( ! empty( $s['from_email'] ) ? $s['from_email'] : 'výchozí WordPressu' ) . "\n"
			. 'Odesláno: ' . wp_date( 'j. n. Y H:i:s' );

		$this->last_mail_error   = '';
		$this->last_mail_debug   = '';
		$this->sending_form_mail = true;
		$sent = wp_mail(
			$to,
			'Webklient Forms – test SMTP (' . wp_parse_url( home_url(), PHP_URL_HOST ) . ')',
			$body,
			$headers
		);
		$this->sending_form_mail = false;

		$redirect = add_query_arg( 'wkf_smtp_test', $sent ? 'ok' : 'fail', admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&page=wkf-settings' ) );
		$redirect = add_query_arg( 'wkf_smtp_to', rawurlencode( $to ), $redirect );
		if ( $this->last_mail_debug ) {
			$redirect = add_query_arg( 'wkf_smtp_used', rawurlencode( mb_strimwidth( $this->last_mail_debug, 0, 200 ) ), $redirect );
		}
		if ( ! $sent && $this->last_mail_error ) {
			$redirect = add_query_arg( 'wkf_smtp_reason', rawurlencode( mb_strimwidth( $this->last_mail_error, 0, 300 ) ), $redirect );
		}
		wp_safe_redirect( $redirect . '#wkf-sec-email' );
		exit;
	}

	private function verify_turnstile( $token, $secret ) {
		$response = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => $secret,
					'response' => $token,
					'remoteip' => $this->client_ip(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return ! empty( $body['success'] );
	}

	private function handle_upload( $file, $allowed_ext = null, $max_bytes = null ) {
		if ( ! empty( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new WP_Error( 'wkf_upload', wkf_t( 'upload_failed' ) );
		}
		// Explicitní zákaz dotfiles (.htaccess, .user.ini apod.).
		if ( 0 === strpos( ltrim( basename( (string) $file['name'] ) ), '.' ) ) {
			return new WP_Error( 'wkf_upload', wkf_t( 'upload_type' ) );
		}

		// Per-pole limity z builderu; bez nich platí výchozí konstanty.
		$mimes = self::ALLOWED_MIMES;
		if ( is_array( $allowed_ext ) && $allowed_ext ) {
			if ( in_array( 'jpg', $allowed_ext, true ) && ! in_array( 'jpeg', $allowed_ext, true ) ) {
				$allowed_ext[] = 'jpeg';
			}
			$mimes = array_intersect_key( self::ALLOWED_MIMES, array_flip( $allowed_ext ) );
			if ( ! $mimes ) {
				$mimes = self::ALLOWED_MIMES;
			}
		}
		$max_bytes = $max_bytes ? (int) $max_bytes : self::MAX_FILE_SIZE;

		if ( $file['size'] > $max_bytes ) {
			return new WP_Error( 'wkf_upload', wkf_t( 'upload_big', (int) ceil( $max_bytes / MB_IN_BYTES ) ) );
		}

		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $mimes );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) || ! array_key_exists( $check['ext'], $mimes ) ) {
			return new WP_Error( 'wkf_upload', wkf_t( 'upload_type_allowed', '.' . implode( ', .', array_keys( $mimes ) ) ) );
		}

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$this->protect_upload_dir();

		add_filter( 'upload_dir', array( $this, 'custom_upload_dir' ) );
		$result = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => $mimes,
				'unique_filename_callback' => function ( $dir, $name, $ext ) {
					return sanitize_file_name( pathinfo( $name, PATHINFO_FILENAME ) ) . '-' . wp_generate_password( 8, false ) . $ext;
				},
			)
		);
		remove_filter( 'upload_dir', array( $this, 'custom_upload_dir' ) );

		if ( isset( $result['error'] ) ) {
			return new WP_Error( 'wkf_upload', wkf_t( 'upload_save', $result['error'] ) );
		}
		return $result;
	}

	public function custom_upload_dir( $dirs ) {
		$dirs['subdir'] = '/webklient-forms' . $dirs['subdir'];
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];
		return $dirs;
	}

	/**
	 * Obrana do hloubky pro adresář s nahranými soubory:
	 * zákaz spouštění skriptů a listování adresáře (Apache/LiteSpeed),
	 * prázdný index.html jako pojistka pro servery ignorující .htaccess.
	 */
	private function protect_upload_dir() {
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/webklient-forms';

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "Options -Indexes\n"
				. "<FilesMatch \"\\.(?i:php|phtml|pht|php[0-9]|pl|py|cgi|sh|asp|aspx)$\">\n"
				. "\t<IfModule mod_authz_core.c>\n"
				. "\t\tRequire all denied\n"
				. "\t</IfModule>\n"
				. "\t<IfModule !mod_authz_core.c>\n"
				. "\t\tOrder deny,allow\n"
				. "\t\tDeny from all\n"
				. "\t</IfModule>\n"
				. "</FilesMatch>\n";
			@file_put_contents( $htaccess, $rules );
		}

		$index = $dir . '/index.html';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, '' );
		}
	}

	private function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/** Jednoduchý rate limit: max. $limit požadavků za 60 s na IP a akci. */
	private function rate_limit_ok( $action, $limit ) {
		$ip = $this->client_ip();
		if ( '' === $ip ) {
			return true;
		}
		$key   = 'wkf_rl_' . $action . '_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/* =========================================================
	 * E-mailové notifikace (interní, plain text)
	 * ======================================================= */

	private function send_notification( $form_type, $schema, $labels, $values, $page_title, $page_url, $query_string, $referer, $file_info, $address_check = '' ) {
		$s      = $this->get_settings();
		$config = $this->form_config( $form_type );
		$to = $this->email_list_to_array( $config['recipient'] );
		if ( ! $to ) {
			return false;
		}

		$separator = '--------------------------------';
		$subject   = $config['subject']
			? $this->fill_placeholders( $config['subject'], $values, $schema, $page_title, $page_url )
			: $schema['name'] . ' - ' . wkf_t( 'mail_subject_form' ) . ' | ' . $page_title;

		$lines = array();
		foreach ( $labels as $label => $value ) {
			// Nevyplněná pole se zobrazí s pomlčkou, aby příjemce viděl, že pole existuje.
			if ( '' === $value ) {
				$lines[] = $label . ': —';
				continue;
			}
			// Víceřádkové hodnoty oddělíme vizuálně.
			if ( false !== strpos( $value, "\n" ) ) {
				$lines[] = $separator;
				$lines[] = $label . ':';
				$lines[] = '';
				$lines[] = $value;
				$lines[] = $separator;
			} else {
				$lines[] = $label . ': ' . $value;
			}
		}

		// Údaje o odeslání – pro textovou i HTML verzi.
		$sent_at = wp_date( 'j. n. Y H:i' );
		$meta    = array();
		if ( $address_check ) {
			$meta[] = array( wkf_t( 'mail_address_check' ), $address_check, '' );
		}
		$meta[] = array( wkf_t( 'mail_page' ), $page_title, $page_url );
		$meta[] = array( wkf_t( 'mail_time' ), $sent_at, '' );
		if ( $query_string ) {
			$meta[] = array( wkf_t( 'mail_query' ), $query_string, '' );
		}
		foreach ( $this->referer_line( $referer, $page_url ) as $ref_label => $ref_value ) {
			$meta[] = array( $ref_label, $ref_value, $ref_value );
		}

		$lines[] = '';
		if ( $address_check ) {
			$lines[] = wkf_t( 'mail_address_check' ) . ': ' . $address_check;
		}
		$lines[] = wkf_t( 'mail_sent_from_line', $page_title, $page_url, $sent_at );
		if ( $query_string ) {
			$lines[] = wkf_t( 'mail_query' ) . ': ' . $query_string;
		}
		foreach ( $this->referer_line( $referer, $page_url ) as $ref_label => $ref_value ) {
			$lines[] = $ref_label . ': ' . $ref_value;
		}

		$from_name  = $config['from_name'] ? $config['from_name'] : $s['from_name'];
		$from_email = $config['from_email'] && is_email( $config['from_email'] ) ? $config['from_email'] : $s['from_email'];
		$as_html    = ! empty( $s['mail_html'] );
		$headers    = array(
			$as_html ? 'Content-Type: text/html; charset=UTF-8' : 'Content-Type: text/plain; charset=UTF-8',
			sprintf( 'From: %s <%s>', $from_name, $from_email ),
		);
		$reply_to = $config['replyto'] && ! empty( $values[ $config['replyto'] ] ) ? $values[ $config['replyto'] ] : ( ! empty( $values['email'] ) ? $values['email'] : '' );
		$has_reply_to = false;
		if ( $reply_to && is_email( $reply_to ) ) {
			$headers[]    = 'Reply-To: ' . $reply_to;
			$has_reply_to = true;
		}

		// Kontext návštěvy (vstupní stránka, zdroj, cesta po webu).
		$journey_lines = $this->journey_lines( $this->current_journey );
		if ( $journey_lines ) {
			$lines[] = $separator;
			$lines[] = wkf_t( 'mail_context' ) . ':';
			foreach ( $journey_lines as $jlabel => $jvalue ) {
				$lines[] = $jlabel . ': ' . $jvalue;
			}
		}

		// Přílohy: všechny nahrané soubory; nad limitem velikosti jen odkazy.
		$attachments = array();
		$file_links  = array();
		$total_size  = 0;
		foreach ( $this->current_uploads as $up ) {
			if ( ! empty( $up['file'] ) && file_exists( $up['file'] ) ) {
				$attachments[] = $up['file'];
				$total_size   += (int) filesize( $up['file'] );
			}
		}
		$limit_bytes = max( 1, (int) $s['attach_limit_mb'] ) * MB_IN_BYTES;
		if ( $attachments && $total_size > $limit_bytes ) {
			$attachments = array();
			$lines[]     = $separator;
			$lines[]     = wkf_t( 'mail_attach_limit', (int) $s['attach_limit_mb'] );
			foreach ( $this->current_uploads as $up ) {
				$lines[]      = $up['name'] . ': ' . $up['url'];
				$file_links[] = array( $up['name'], $up['url'] );
			}
		}

		$text_body = implode( "\n", $lines );
		$body      = $text_body;
		if ( $as_html ) {
			$body           = $this->notification_html( $schema, $labels, $meta, $journey_lines, $file_links, (int) $s['attach_limit_mb'], $has_reply_to );
			$this->alt_body = $text_body;
			add_action( 'phpmailer_init', array( $this, 'set_alt_body' ) );
		}

		$this->last_mail_error   = '';
		$this->sending_form_mail = true;
		$sent = wp_mail( $to, $subject, $body, $headers, $attachments );
		$this->sending_form_mail = false;
		if ( $as_html ) {
			remove_action( 'phpmailer_init', array( $this, 'set_alt_body' ) );
			$this->alt_body = '';
		}

		if ( ! $sent ) {
			$reason = $this->last_mail_error ? $this->last_mail_error : 'wp_mail vrátil chybu bez podrobností (zkontrolujte SMTP nastavení nebo mail server).';
			$this->last_mail_error = 'Příjemce: ' . implode( ', ', $to ) . ' – ' . $reason;
		}
		return $sent;
	}

	/**
	 * Grafická notifikace: hlavička v barvě tlačítka, pole v přehledné tabulce,
	 * údaje o odeslání a kontext návštěvy. Tabulkový layout s inline styly,
	 * max. šířka 640 px – drží v Outlooku, Gmailu i Apple Mail.
	 */
	private function notification_html( $schema, $labels, $meta, $journey_lines, $file_links, $limit_mb, $has_reply_to ) {
		$s         = $this->get_settings();
		$brand     = $s['btn_bg'] ? $s['btn_bg'] : '#960000';
		$brand_txt = $s['btn_color'] ? $s['btn_color'] : '#ffffff';
		$site_name = get_bloginfo( 'name' );
		$font      = 'font-family:Arial,Helvetica,sans-serif;';

		$value_html = static function ( $value ) {
			$value = (string) $value;
			if ( '' === trim( $value ) ) {
				return '<span style="color:#9aa0a6;">—</span>';
			}
			return nl2br( make_clickable( esc_html( $value ) ) );
		};

		$rows = '';
		foreach ( $labels as $label => $value ) {
			$rows .= '<tr>'
				. '<td style="' . $font . 'padding:12px 16px;border-bottom:1px solid #eceef1;width:34%;vertical-align:top;font-size:13px;line-height:1.45;color:#5f6368;font-weight:bold;">' . esc_html( $label ) . '</td>'
				. '<td style="' . $font . 'padding:12px 16px;border-bottom:1px solid #eceef1;vertical-align:top;font-size:15px;line-height:1.5;color:#202124;">' . $value_html( $value ) . '</td>'
				. '</tr>';
		}

		$small_table = static function ( $items ) use ( $font ) {
			$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
			foreach ( $items as $item ) {
				$label = $item[0];
				$value = $item[1];
				$link  = isset( $item[2] ) ? $item[2] : '';
				$shown = $link
					? '<a href="' . esc_url( $link ) . '" style="color:#3c4043;">' . esc_html( $value ) . '</a>'
					: nl2br( esc_html( $value ) );
				$html .= '<tr>'
					. '<td style="' . $font . 'padding:4px 12px 4px 0;width:34%;vertical-align:top;font-size:12px;line-height:1.45;color:#80868b;">' . esc_html( $label ) . '</td>'
					. '<td style="' . $font . 'padding:4px 0;vertical-align:top;font-size:12px;line-height:1.45;color:#3c4043;">' . $shown . '</td>'
					. '</tr>';
			}
			return $html . '</table>';
		};

		$section = static function ( $title, $inner ) use ( $font ) {
			return '<tr><td style="padding:20px 24px 4px;">'
				. '<p style="' . $font . 'margin:0 0 8px;font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:#80868b;font-weight:bold;">' . esc_html( $title ) . '</p>'
				. $inner
				. '</td></tr>';
		};

		$extra = $section( wkf_t( 'mail_submission' ), $small_table( $meta ) );

		if ( $journey_lines ) {
			$items = array();
			foreach ( $journey_lines as $jlabel => $jvalue ) {
				$items[] = array( $jlabel, $jvalue, '' );
			}
			$extra .= $section( wkf_t( 'mail_context' ), $small_table( $items ) );
		}

		if ( $file_links ) {
			$list = '<p style="' . $font . 'margin:0 0 6px;font-size:13px;color:#3c4043;">' . esc_html( wkf_t( 'mail_attach_limit', $limit_mb ) ) . '</p><ul style="' . $font . 'margin:0;padding-left:18px;font-size:13px;line-height:1.6;">';
			foreach ( $file_links as $file ) {
				$list .= '<li><a href="' . esc_url( $file[1] ) . '" style="color:' . esc_attr( $brand ) . ';">' . esc_html( $file[0] ) . '</a></li>';
			}
			$extra .= $section( wkf_t( 'mail_files' ), $list . '</ul>' );
		}

		$reply = $has_reply_to
			? '<tr><td style="padding:16px 24px 0;"><p style="' . $font . 'margin:0;padding:10px 14px;background:#f1f3f4;border-radius:6px;font-size:13px;line-height:1.45;color:#3c4043;">' . esc_html( wkf_t( 'mail_reply_hint' ) ) . '</p></td></tr>'
			: '';

		return '<!DOCTYPE html>'
			. '<html lang="' . esc_attr( wkf_lang() ) . '"><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
			. '<title>' . esc_html( $schema['name'] ) . '</title></head>'
			. '<body style="margin:0;padding:0;background-color:#f4f5f7;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;">'
			. '<tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="640" cellpadding="0" cellspacing="0" border="0" style="width:640px;max-width:100%;background-color:#ffffff;border-radius:10px;overflow:hidden;">'
			. '<tr><td style="background-color:' . esc_attr( $brand ) . ';padding:22px 24px;">'
			. '<p style="' . $font . 'margin:0 0 4px;font-size:13px;line-height:1.4;color:' . esc_attr( $brand_txt ) . ';opacity:.85;">' . esc_html( $site_name ) . '</p>'
			. '<p style="' . $font . 'margin:0;font-size:20px;line-height:1.3;font-weight:bold;color:' . esc_attr( $brand_txt ) . ';">' . esc_html( $schema['name'] ) . '</p>'
			. '<p style="' . $font . 'margin:6px 0 0;font-size:13px;line-height:1.4;color:' . esc_attr( $brand_txt ) . ';opacity:.85;">' . esc_html( wkf_t( 'mail_heading' ) ) . '</p>'
			. '</td></tr>'
			. $reply
			. '<tr><td style="padding:16px 24px 0;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #eceef1;border-radius:8px;border-collapse:separate;">'
			. $rows
			. '</table></td></tr>'
			. $extra
			. '<tr><td style="' . $font . 'padding:20px 24px 24px;font-size:12px;line-height:1.5;color:#9aa0a6;">'
			. esc_html( wkf_t( 'mail_footer', $site_name ) )
			. '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/* =========================================================
	 * Automatická odpověď klientovi (HTML)
	 * ======================================================= */

	private function send_autoreply( $form_type, $values ) {
		$s      = $this->get_settings();
		$config = $this->form_config( $form_type );

		if ( empty( $config['ar_enabled'] ) ) {
			return false;
		}
		if ( empty( $values['email'] ) || ! is_email( $values['email'] ) ) {
			return false;
		}

		$subject = $config['ar_subject'];
		$body    = $config['ar_body'];

		// Zástupné značky {klic} pro všechna pole formuláře; data escapovaná pro HTML.
		$replacements = array();
		foreach ( $values as $key => $value ) {
			$replacements[ '{' . $key . '}' ] = esc_html( str_replace( "\n", ', ', (string) $value ) );
		}
		if ( isset( $replacements['{sluzba}'] ) && '' === $replacements['{sluzba}'] ) {
			$replacements['{sluzba}'] = wkf_t( 'ar_default_service' );
		}

		$subject = strtr( $subject, array_map( 'wp_specialchars_decode', $replacements ) );
		$body    = strtr( $body, $replacements );

		// Obsah z WYSIWYG editoru: doplnění odstavců a inline stylů pro poštovní klienty.
		$content = wpautop( $body );
		$content = preg_replace( '/<p(?![^>]*style)/i', '<p style="margin:0 0 16px;"', $content );
		$content = preg_replace( '/<a(?![^>]*style)/i', '<a style="color:' . esc_attr( $s['btn_bg'] ) . ';"', $content );
		$content = preg_replace( '/<(ul|ol)(?![^>]*style)/i', '<$1 style="margin:0 0 16px;padding-left:24px;"', $content );

		$html = $this->autoreply_html_template( $content );

		// Plain-text alternativa pro klienty bez HTML a lepší doručitelnost.
		$this->alt_body = trim( wp_strip_all_tags( str_replace( array( '</p>', '<br>', '<br/>', '<br />' ), "\n", $content ) ) );

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $s['from_name'], $s['from_email'] ),
		);
		// Odpověď klienta míří na příjemce daného formuláře (první adresu).
		$reply_to = $config['recipient'];
		if ( $reply_to ) {
			$first = trim( strtok( $reply_to, ',' ) );
			if ( $first && is_email( $first ) ) {
				$headers[] = 'Reply-To: ' . $first;
			}
		}

		add_action( 'phpmailer_init', array( $this, 'set_alt_body' ) );
		$this->sending_form_mail = true;
		$sent = wp_mail( $values['email'], $subject, $html, $headers );
		$this->sending_form_mail = false;
		remove_action( 'phpmailer_init', array( $this, 'set_alt_body' ) );
		$this->alt_body = '';

		return $sent;
	}

	/** Plain-text alternativa HTML e-mailu (multipart/alternative). */
	public function set_alt_body( $phpmailer ) {
		if ( $this->alt_body ) {
			$phpmailer->AltBody = $this->alt_body;
		}
	}

	/** E-mailově bezpečná HTML šablona – tabulkový layout, inline styly, max. šířka 600 px. */
	private function autoreply_html_template( $content ) {
		$site_name = esc_html( get_bloginfo( 'name' ) );
		return '<!DOCTYPE html>'
			. '<html lang="' . esc_attr( wkf_lang() ) . '"><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
			. '<title>' . $site_name . '</title></head>'
			. '<body style="margin:0;padding:0;background-color:#f4f4f4;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f4f4;">'
			. '<tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:100%;background-color:#ffffff;border-radius:8px;">'
			. '<tr><td style="padding:32px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#333333;">'
			. $content
			. '</td></tr>'
			. '<tr><td style="padding:16px 32px 24px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#888888;border-top:1px solid #eeeeee;">'
			. esc_html( wkf_t( 'ar_footer', get_bloginfo( 'name' ) ) )
			. '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}
}

Webklient_Forms::instance();
