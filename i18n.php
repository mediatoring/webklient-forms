<?php
/**
 * Jazyky formulářů: čeština, slovenština, angličtina a němčina.
 *
 * Texty, které vidí návštěvník (tlačítka, chybová hlášení, nahrávání
 * souborů, poděkování), a notifikační e-mail se řídí jazykem webu
 * (Polylang a WPML přepínají locale podle jazykové verze), nebo jazykem
 * nastaveným napevno v Nastavení → Vzhled. Jiné jazyky dostanou angličtinu.
 * Administrace pluginu zůstává česky.
 *
 * Při odeslání formulář posílá jazyk, ve kterém byl vykreslen (pole
 * wkf_lang), aby hlášení ze serveru i e-mail odpovídaly stránce.
 *
 * @package Webklient_Forms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Podporované jazyky formulářů. */
function wkf_languages() {
	return array(
		'cs' => 'Čeština',
		'sk' => 'Slovenčina',
		'en' => 'English',
		'de' => 'Deutsch',
	);
}

/** Kód jazyka z locale (sk_SK → sk); nepodporované jazyky → en. */
function wkf_lang_from_locale( $locale ) {
	$code = strtolower( substr( (string) $locale, 0, 2 ) );
	return array_key_exists( $code, wkf_languages() ) ? $code : 'en';
}

/**
 * Aktuální jazyk formulářů. Bez argumentu vrací nastavený jazyk;
 * s argumentem ho nastaví (platný kód) a vrátí.
 */
function wkf_lang( $set = null ) {
	static $current = null;
	if ( null !== $set && array_key_exists( $set, wkf_languages() ) ) {
		$current = $set;
	}
	if ( null === $current ) {
		$current = wkf_detect_lang();
	}
	return $current;
}

/** Jazyk podle nastavení pluginu, jinak podle jazyka webu. */
function wkf_detect_lang() {
	$settings = get_option( 'wkf_settings', array() );
	$fixed    = is_array( $settings ) && isset( $settings['language'] ) ? $settings['language'] : 'auto';
	if ( array_key_exists( $fixed, wkf_languages() ) ) {
		return $fixed;
	}
	// Na frontendu determine_locale() vrací jazyk stránky (i s Polylang/WPML).
	$locale = ( function_exists( 'determine_locale' ) && ! is_admin() ) ? determine_locale() : get_locale();
	return wkf_lang_from_locale( $locale );
}

/**
 * Přeložený text. Další argumenty se dosadí přes sprintf (%s, %1$s…).
 * Chybějící překlad → angličtina → čeština → klíč.
 */
function wkf_t( $key ) {
	static $strings = null;
	if ( null === $strings ) {
		$strings = wkf_strings();
	}
	$lang = wkf_lang();
	if ( isset( $strings[ $key ][ $lang ] ) ) {
		$text = $strings[ $key ][ $lang ];
	} elseif ( isset( $strings[ $key ]['en'] ) ) {
		$text = $strings[ $key ]['en'];
	} elseif ( isset( $strings[ $key ]['cs'] ) ) {
		$text = $strings[ $key ]['cs'];
	} else {
		$text = $key;
	}
	$args = array_slice( func_get_args(), 1 );
	return $args ? vsprintf( $text, $args ) : $text;
}

/** Texty pro skript formuláře (assets/forms.js), v aktuálním jazyce. */
function wkf_js_strings() {
	$keys = array(
		'upload_required', 'upload_max_files', 'file_too_big', 'file_type', 'confirm_named', 'confirm_required',
		'email_fill', 'number_nan', 'number_min', 'number_max', 'select_named', 'select_value', 'fill_named',
		'fill_all', 'check_one_named', 'check_one', 'email_invalid', 'phone_invalid', 'searching', 'company_id',
		'progress_label', 'current_step', 'fix_before', 'sending', 'thanks', 'send_failed', 'send_offline',
	);
	$out = array();
	foreach ( $keys as $key ) {
		$out[ $key ] = wkf_t( $key );
	}
	return $out;
}

function wkf_strings() {
	return array(

		// ----- Skript formuláře (kontrola před odesláním) -----
		'upload_required' => array(
			'cs' => 'Nahrajte prosím soubor.',
			'sk' => 'Nahrajte, prosím, súbor.',
			'en' => 'Please upload a file.',
			'de' => 'Bitte laden Sie eine Datei hoch.',
		),
		'upload_max_files' => array(
			'cs' => 'Lze nahrát nejvýše %s souborů.',
			'sk' => 'Môžete nahrať najviac %s súborov.',
			'en' => 'You can upload at most %s files.',
			'de' => 'Sie können höchstens %s Dateien hochladen.',
		),
		'file_too_big' => array(
			'cs' => 'Soubor „%1$s" je příliš velký. Maximální velikost je %2$s MB.',
			'sk' => 'Súbor „%1$s" je príliš veľký. Maximálna veľkosť je %2$s MB.',
			'en' => 'The file "%1$s" is too large. The maximum size is %2$s MB.',
			'de' => 'Die Datei „%1$s" ist zu groß. Die maximale Größe beträgt %2$s MB.',
		),
		'file_type' => array(
			'cs' => 'Nepodporovaný typ souboru „%1$s". Povoleno: %2$s.',
			'sk' => 'Nepodporovaný typ súboru „%1$s". Povolené: %2$s.',
			'en' => 'Unsupported file type "%1$s". Allowed: %2$s.',
			'de' => 'Nicht unterstützter Dateityp „%1$s". Erlaubt: %2$s.',
		),
		'confirm_named' => array(
			'cs' => 'Potvrďte prosím „%s".',
			'sk' => 'Potvrďte, prosím, „%s".',
			'en' => 'Please confirm "%s".',
			'de' => 'Bitte bestätigen Sie „%s".',
		),
		'confirm_required' => array(
			'cs' => 'Potvrďte prosím povinný souhlas.',
			'sk' => 'Potvrďte, prosím, povinný súhlas.',
			'en' => 'Please confirm the required consent.',
			'de' => 'Bitte bestätigen Sie die erforderliche Einwilligung.',
		),
		'email_fill' => array(
			'cs' => 'Vyplňte prosím platnou e-mailovou adresu.',
			'sk' => 'Vyplňte, prosím, platnú e-mailovú adresu.',
			'en' => 'Please enter a valid e-mail address.',
			'de' => 'Bitte geben Sie eine gültige E-Mail-Adresse ein.',
		),
		'number_nan' => array(
			'cs' => 'Pole „%s" musí obsahovat číslo.',
			'sk' => 'Pole „%s" musí obsahovať číslo.',
			'en' => 'The field "%s" must contain a number.',
			'de' => 'Das Feld „%s" muss eine Zahl enthalten.',
		),
		'number_min' => array(
			'cs' => 'Pole „%1$s" musí být nejméně %2$s.',
			'sk' => 'Pole „%1$s" musí byť najmenej %2$s.',
			'en' => 'The field "%1$s" must be at least %2$s.',
			'de' => 'Das Feld „%1$s" muss mindestens %2$s betragen.',
		),
		'number_max' => array(
			'cs' => 'Pole „%1$s" smí být nejvýše %2$s.',
			'sk' => 'Pole „%1$s" môže byť najviac %2$s.',
			'en' => 'The field "%1$s" may be at most %2$s.',
			'de' => 'Das Feld „%1$s" darf höchstens %2$s betragen.',
		),
		'select_named' => array(
			'cs' => 'Vyberte prosím „%s".',
			'sk' => 'Vyberte, prosím, „%s".',
			'en' => 'Please select "%s".',
			'de' => 'Bitte wählen Sie „%s".',
		),
		'select_value' => array(
			'cs' => 'Vyberte prosím hodnotu.',
			'sk' => 'Vyberte, prosím, hodnotu.',
			'en' => 'Please select a value.',
			'de' => 'Bitte wählen Sie einen Wert.',
		),
		'fill_named' => array(
			'cs' => 'Vyplňte prosím pole „%s".',
			'sk' => 'Vyplňte, prosím, pole „%s".',
			'en' => 'Please fill in the field "%s".',
			'de' => 'Bitte füllen Sie das Feld „%s" aus.',
		),
		'fill_all' => array(
			'cs' => 'Vyplňte prosím všechna povinná pole.',
			'sk' => 'Vyplňte, prosím, všetky povinné polia.',
			'en' => 'Please fill in all required fields.',
			'de' => 'Bitte füllen Sie alle Pflichtfelder aus.',
		),
		'check_one_named' => array(
			'cs' => 'Vyberte prosím alespoň jednu položku v poli „%s".',
			'sk' => 'Vyberte, prosím, aspoň jednu položku v poli „%s".',
			'en' => 'Please select at least one item in the field "%s".',
			'de' => 'Bitte wählen Sie im Feld „%s" mindestens eine Option.',
		),
		'check_one' => array(
			'cs' => 'Vyberte prosím alespoň jednu položku.',
			'sk' => 'Vyberte, prosím, aspoň jednu položku.',
			'en' => 'Please select at least one item.',
			'de' => 'Bitte wählen Sie mindestens eine Option.',
		),
		'email_invalid' => array(
			'cs' => 'E-mailová adresa nemá platný tvar.',
			'sk' => 'E-mailová adresa nemá platný tvar.',
			'en' => 'The e-mail address is not valid.',
			'de' => 'Die E-Mail-Adresse ist ungültig.',
		),
		'phone_invalid' => array(
			'cs' => 'Telefonní číslo nemá platný tvar.',
			'sk' => 'Telefónne číslo nemá platný tvar.',
			'en' => 'The phone number is not valid.',
			'de' => 'Die Telefonnummer ist ungültig.',
		),
		'searching' => array( 'cs' => 'Hledám…', 'sk' => 'Hľadám…', 'en' => 'Searching…', 'de' => 'Suche…' ),
		'company_id' => array( 'cs' => 'IČO', 'sk' => 'IČO', 'en' => 'Company ID', 'de' => 'Firmen-ID' ),
		'progress_label' => array(
			'cs' => 'Postup formulářem',
			'sk' => 'Postup formulárom',
			'en' => 'Form progress',
			'de' => 'Formularfortschritt',
		),
		'current_step' => array(
			'cs' => 'Aktuální krok: ',
			'sk' => 'Aktuálny krok: ',
			'en' => 'Current step: ',
			'de' => 'Aktueller Schritt: ',
		),
		'fix_before' => array(
			'cs' => 'Před pokračováním prosím opravte:',
			'sk' => 'Pred pokračovaním, prosím, opravte:',
			'en' => 'Please correct the following before continuing:',
			'de' => 'Bitte korrigieren Sie vor dem Fortfahren:',
		),
		'sending' => array( 'cs' => 'Odesílám…', 'sk' => 'Odosielam…', 'en' => 'Sending…', 'de' => 'Wird gesendet…' ),
		'thanks' => array(
			'cs' => 'Děkujeme, formulář byl úspěšně odeslán.',
			'sk' => 'Ďakujeme, formulár bol úspešne odoslaný.',
			'en' => 'Thank you, the form has been sent.',
			'de' => 'Vielen Dank, das Formular wurde erfolgreich gesendet.',
		),
		'send_failed' => array(
			'cs' => 'Odeslání se nezdařilo. Zkuste to prosím znovu.',
			'sk' => 'Odoslanie sa nepodarilo. Skúste to, prosím, znova.',
			'en' => 'Sending failed. Please try again.',
			'de' => 'Das Senden ist fehlgeschlagen. Bitte versuchen Sie es erneut.',
		),
		'send_offline' => array(
			'cs' => 'Odeslání se nezdařilo. Zkontrolujte prosím připojení a zkuste to znovu.',
			'sk' => 'Odoslanie sa nepodarilo. Skontrolujte, prosím, pripojenie a skúste to znova.',
			'en' => 'Sending failed. Please check your connection and try again.',
			'de' => 'Das Senden ist fehlgeschlagen. Bitte prüfen Sie Ihre Verbindung und versuchen Sie es erneut.',
		),

		// ----- Vykreslení formuláře -----
		'submit' => array( 'cs' => 'Odeslat', 'sk' => 'Odoslať', 'en' => 'Send', 'de' => 'Senden' ),
		'step_n' => array( 'cs' => 'Krok %d', 'sk' => 'Krok %d', 'en' => 'Step %d', 'de' => 'Schritt %d' ),
		'progress_default' => array(
			'cs' => 'Krok {n} z {total}',
			'sk' => 'Krok {n} z {total}',
			'en' => 'Step {n} of {total}',
			'de' => 'Schritt {n} von {total}',
		),
		'step_prev' => array( 'cs' => 'Zpět', 'sk' => 'Späť', 'en' => 'Back', 'de' => 'Zurück' ),
		'step_prev_aria' => array(
			'cs' => 'Zpět na předchozí krok',
			'sk' => 'Späť na predchádzajúci krok',
			'en' => 'Back to the previous step',
			'de' => 'Zurück zum vorherigen Schritt',
		),
		'step_next' => array( 'cs' => 'Pokračovat', 'sk' => 'Pokračovať', 'en' => 'Continue', 'de' => 'Weiter' ),
		'step_next_aria' => array(
			'cs' => 'Pokračovat na další krok',
			'sk' => 'Pokračovať na ďalší krok',
			'en' => 'Continue to the next step',
			'de' => 'Weiter zum nächsten Schritt',
		),
		'credit' => array(
			'cs' => 'Formulář od Webklient.cz',
			'sk' => 'Formulár od Webklient.cz',
			'en' => 'Form by Webklient.cz',
			'de' => 'Formular von Webklient.cz',
		),
		'total_label' => array(
			'cs' => 'Orientační cena celkem',
			'sk' => 'Orientačná cena spolu',
			'en' => 'Estimated total',
			'de' => 'Voraussichtlicher Gesamtpreis',
		),
		'no_items' => array(
			'cs' => 'Žádné položky k výběru.',
			'sk' => 'Žiadne položky na výber.',
			'en' => 'No items to choose from.',
			'de' => 'Keine Optionen verfügbar.',
		),
		'drop_one' => array(
			'cs' => 'Přetáhněte soubor sem nebo <u>klikněte pro výběr</u>',
			'sk' => 'Presuňte súbor sem alebo <u>kliknite a vyberte ho</u>',
			'en' => 'Drag a file here or <u>click to choose</u>',
			'de' => 'Datei hierher ziehen oder <u>zum Auswählen klicken</u>',
		),
		'drop_many' => array(
			'cs' => 'Přetáhněte až %d souborů sem nebo <u>klikněte pro výběr</u>',
			'sk' => 'Presuňte sem až %d súborov alebo <u>kliknite a vyberte ich</u>',
			'en' => 'Drag up to %d files here or <u>click to choose</u>',
			'de' => 'Bis zu %d Dateien hierher ziehen oder <u>zum Auswählen klicken</u>',
		),
		'antispam_label' => array( 'cs' => 'Ochrana před spamem', 'sk' => 'Ochrana pred spamom', 'en' => 'Spam protection', 'de' => 'Spamschutz' ),
		'honeypot' => array( 'cs' => 'Nevyplňujte', 'sk' => 'Nevypĺňajte', 'en' => 'Leave empty', 'de' => 'Nicht ausfüllen' ),
		'summary_title' => array(
			'cs' => 'Souhrn odeslané zprávy',
			'sk' => 'Súhrn odoslanej správy',
			'en' => 'Summary of your message',
			'de' => 'Zusammenfassung Ihrer Nachricht',
		),

		// ----- Kontrola na serveru -----
		'too_many' => array(
			'cs' => 'Příliš mnoho pokusů o odeslání. Zkuste to prosím za chvíli.',
			'sk' => 'Príliš veľa pokusov o odoslanie. Skúste to, prosím, o chvíľu.',
			'en' => 'Too many attempts. Please try again in a moment.',
			'de' => 'Zu viele Versuche. Bitte versuchen Sie es in Kürze erneut.',
		),
		'invalid_form' => array(
			'cs' => 'Neplatný formulář. Obnovte prosím stránku a zkuste to znovu.',
			'sk' => 'Neplatný formulár. Obnovte, prosím, stránku a skúste to znova.',
			'en' => 'Invalid form. Please reload the page and try again.',
			'de' => 'Ungültiges Formular. Bitte laden Sie die Seite neu und versuchen Sie es erneut.',
		),
		'antispam_wrong' => array(
			'cs' => 'Odpověď na kontrolní otázku není správná. Zkuste to prosím znovu.',
			'sk' => 'Odpoveď na kontrolnú otázku nie je správna. Skúste to, prosím, znova.',
			'en' => 'The answer to the check question is not correct. Please try again.',
			'de' => 'Die Antwort auf die Kontrollfrage ist nicht korrekt. Bitte versuchen Sie es erneut.',
		),
		'turnstile_failed' => array(
			'cs' => 'Ověření proti spamu se nezdařilo. Obnovte prosím stránku a zkuste to znovu.',
			'sk' => 'Overenie proti spamu sa nepodarilo. Obnovte, prosím, stránku a skúste to znova.',
			'en' => 'The spam check failed. Please reload the page and try again.',
			'de' => 'Die Spamprüfung ist fehlgeschlagen. Bitte laden Sie die Seite neu und versuchen Sie es erneut.',
		),
		'invalid_value' => array(
			'cs' => 'Vybraná hodnota není platná. Obnovte prosím stránku a zkuste to znovu.',
			'sk' => 'Vybraná hodnota nie je platná. Obnovte, prosím, stránku a skúste to znova.',
			'en' => 'The selected value is not valid. Please reload the page and try again.',
			'de' => 'Der gewählte Wert ist ungültig. Bitte laden Sie die Seite neu und versuchen Sie es erneut.',
		),
		'email_required' => array(
			'cs' => 'Vyplňte prosím e-mailovou adresu.',
			'sk' => 'Vyplňte, prosím, e-mailovú adresu.',
			'en' => 'Please enter your e-mail address.',
			'de' => 'Bitte geben Sie Ihre E-Mail-Adresse ein.',
		),
		'radio_named' => array(
			'cs' => 'Vyberte prosím jednu z možností v poli „%s".',
			'sk' => 'Vyberte, prosím, jednu z možností v poli „%s".',
			'en' => 'Please choose one of the options in the field "%s".',
			'de' => 'Bitte wählen Sie eine der Optionen im Feld „%s".',
		),
		'date_invalid' => array(
			'cs' => 'Pole „%s" musí obsahovat platné datum.',
			'sk' => 'Pole „%s" musí obsahovať platný dátum.',
			'en' => 'The field "%s" must contain a valid date.',
			'de' => 'Das Feld „%s" muss ein gültiges Datum enthalten.',
		),
		'terms_required' => array(
			'cs' => 'Bez potvrzení souhlasu s podmínkami nelze formulář odeslat.',
			'sk' => 'Bez potvrdenia súhlasu s podmienkami nemožno formulár odoslať.',
			'en' => 'The form cannot be sent without accepting the terms.',
			'de' => 'Ohne Zustimmung zu den Bedingungen kann das Formular nicht gesendet werden.',
		),
		'upload_named' => array(
			'cs' => 'Nahrajte prosím soubor v poli „%s".',
			'sk' => 'Nahrajte, prosím, súbor v poli „%s".',
			'en' => 'Please upload a file in the field "%s".',
			'de' => 'Bitte laden Sie im Feld „%s" eine Datei hoch.',
		),
		'upload_max_named' => array(
			'cs' => 'V poli „%1$s" lze nahrát nejvýše %2$d souborů.',
			'sk' => 'V poli „%1$s" môžete nahrať najviac %2$d súborov.',
			'en' => 'You can upload at most %2$d files in the field "%1$s".',
			'de' => 'Im Feld „%1$s" können höchstens %2$d Dateien hochgeladen werden.',
		),
		'company_id_length' => array(
			'cs' => 'IČO musí mít 8 číslic.',
			'sk' => 'IČO musí mať 8 číslic.',
			'en' => 'The company ID (IČO) must have 8 digits.',
			'de' => 'Die Firmen-ID (IČO) muss 8 Ziffern haben.',
		),
		'upload_failed' => array(
			'cs' => 'Soubor se nepodařilo nahrát. Zkuste to prosím znovu.',
			'sk' => 'Súbor sa nepodarilo nahrať. Skúste to, prosím, znova.',
			'en' => 'The file could not be uploaded. Please try again.',
			'de' => 'Die Datei konnte nicht hochgeladen werden. Bitte versuchen Sie es erneut.',
		),
		'upload_type' => array(
			'cs' => 'Nepodporovaný typ souboru.',
			'sk' => 'Nepodporovaný typ súboru.',
			'en' => 'Unsupported file type.',
			'de' => 'Nicht unterstützter Dateityp.',
		),
		'upload_big' => array(
			'cs' => 'Soubor je příliš velký. Maximální velikost je %d MB.',
			'sk' => 'Súbor je príliš veľký. Maximálna veľkosť je %d MB.',
			'en' => 'The file is too large. The maximum size is %d MB.',
			'de' => 'Die Datei ist zu groß. Die maximale Größe beträgt %d MB.',
		),
		'upload_type_allowed' => array(
			'cs' => 'Nepodporovaný typ souboru. Povoleno: %s.',
			'sk' => 'Nepodporovaný typ súboru. Povolené: %s.',
			'en' => 'Unsupported file type. Allowed: %s.',
			'de' => 'Nicht unterstützter Dateityp. Erlaubt: %s.',
		),
		'upload_save' => array(
			'cs' => 'Soubor se nepodařilo uložit: %s',
			'sk' => 'Súbor sa nepodarilo uložiť: %s',
			'en' => 'The file could not be saved: %s',
			'de' => 'Die Datei konnte nicht gespeichert werden: %s',
		),

		// ----- Notifikační e-mail -----
		'mail_subject_form' => array( 'cs' => 'formulář', 'sk' => 'formulár', 'en' => 'form', 'de' => 'Formular' ),
		'mail_heading' => array(
			'cs' => 'Nová zpráva z formuláře',
			'sk' => 'Nová správa z formulára',
			'en' => 'New form submission',
			'de' => 'Neue Formularnachricht',
		),
		'mail_sent_from_line' => array(
			'cs' => 'Odesláno z: %1$s (%2$s) dne %3$s',
			'sk' => 'Odoslané z: %1$s (%2$s) dňa %3$s',
			'en' => 'Sent from: %1$s (%2$s) on %3$s',
			'de' => 'Gesendet von: %1$s (%2$s) am %3$s',
		),
		'mail_page' => array( 'cs' => 'Stránka', 'sk' => 'Stránka', 'en' => 'Page', 'de' => 'Seite' ),
		'mail_time' => array( 'cs' => 'Odesláno', 'sk' => 'Odoslané', 'en' => 'Sent', 'de' => 'Gesendet' ),
		'mail_query' => array( 'cs' => 'Parametry URL', 'sk' => 'Parametre URL', 'en' => 'URL parameters', 'de' => 'URL-Parameter' ),
		'mail_address_check' => array(
			'cs' => 'Ověření adresy (RÚIAN)',
			'sk' => 'Overenie adresy (RÚIAN)',
			'en' => 'Address check (RÚIAN)',
			'de' => 'Adressprüfung (RÚIAN)',
		),
		'mail_submission' => array( 'cs' => 'Odeslání', 'sk' => 'Odoslanie', 'en' => 'Submission', 'de' => 'Übermittlung' ),
		'mail_context' => array( 'cs' => 'Kontext návštěvy', 'sk' => 'Kontext návštevy', 'en' => 'Visit context', 'de' => 'Kontext des Besuchs' ),
		'mail_files' => array( 'cs' => 'Soubory ke stažení', 'sk' => 'Súbory na stiahnutie', 'en' => 'Files to download', 'de' => 'Dateien zum Herunterladen' ),
		'mail_attach_limit' => array(
			'cs' => 'Přílohy překročily limit %d MB, soubory jsou ke stažení:',
			'sk' => 'Prílohy prekročili limit %d MB, súbory sú na stiahnutie:',
			'en' => 'The attachments exceeded the %d MB limit; the files are available for download:',
			'de' => 'Die Anhänge überschreiten das Limit von %d MB; die Dateien stehen zum Download bereit:',
		),
		'mail_reply_hint' => array(
			'cs' => 'Odpovědí na tento e-mail napíšete přímo odesílateli.',
			'sk' => 'Odpoveďou na tento e-mail napíšete priamo odosielateľovi.',
			'en' => 'Replying to this e-mail writes directly to the sender.',
			'de' => 'Mit einer Antwort auf diese E-Mail schreiben Sie direkt an den Absender.',
		),
		'mail_footer' => array(
			'cs' => 'Zpráva z formuláře na webu %s.',
			'sk' => 'Správa z formulára na webe %s.',
			'en' => 'Message from a form on %s.',
			'de' => 'Nachricht aus einem Formular auf %s.',
		),
		'ref_external' => array( 'cs' => 'Odkud přišel na web', 'sk' => 'Odkiaľ prišiel na web', 'en' => 'Came to the site from', 'de' => 'Gekommen von' ),
		'ref_internal' => array( 'cs' => 'Předchozí stránka na webu', 'sk' => 'Predchádzajúca stránka na webe', 'en' => 'Previous page on the site', 'de' => 'Vorherige Seite der Website' ),
		'src_direct' => array( 'cs' => 'přímý vstup', 'sk' => 'priamy vstup', 'en' => 'direct', 'de' => 'direkter Aufruf' ),
		'src_search' => array( 'cs' => 'vyhledávání', 'sk' => 'vyhľadávanie', 'en' => 'search', 'de' => 'Suche' ),
		'src_social' => array( 'cs' => 'sociální síť', 'sk' => 'sociálna sieť', 'en' => 'social network', 'de' => 'soziales Netzwerk' ),
		'src_link' => array( 'cs' => 'odkaz', 'sk' => 'odkaz', 'en' => 'referral', 'de' => 'Verweis' ),
		'j_source' => array( 'cs' => 'Zdroj návštěvy', 'sk' => 'Zdroj návštevy', 'en' => 'Traffic source', 'de' => 'Besuchsquelle' ),
		'j_keyword' => array( 'cs' => 'Hledaný výraz', 'sk' => 'Hľadaný výraz', 'en' => 'Search term', 'de' => 'Suchbegriff' ),
		'j_landing' => array( 'cs' => 'Vstupní stránka', 'sk' => 'Vstupná stránka', 'en' => 'Landing page', 'de' => 'Einstiegsseite' ),
		'j_referrer' => array( 'cs' => 'Odkud přišel', 'sk' => 'Odkiaľ prišiel', 'en' => 'Referrer', 'de' => 'Verweisende Seite' ),
		'j_utm' => array( 'cs' => 'Kampaň (UTM)', 'sk' => 'Kampaň (UTM)', 'en' => 'Campaign (UTM)', 'de' => 'Kampagne (UTM)' ),
		'j_pages' => array( 'cs' => 'Prohlédnuté stránky', 'sk' => 'Prezreté stránky', 'en' => 'Pages viewed', 'de' => 'Angesehene Seiten' ),
		'j_pages_value' => array(
			'cs' => '%1$d za %2$d min',
			'sk' => '%1$d za %2$d min',
			'en' => '%1$d in %2$d min',
			'de' => '%1$d in %2$d Min.',
		),
		'j_path' => array( 'cs' => 'Cesta po webu', 'sk' => 'Cesta po webe', 'en' => 'Path through the site', 'de' => 'Weg durch die Website' ),

		// ----- Automatická odpověď -----
		'ar_footer' => array(
			'cs' => 'Tato zpráva byla odeslána automaticky z webu %s.',
			'sk' => 'Táto správa bola odoslaná automaticky z webu %s.',
			'en' => 'This message was sent automatically from %s.',
			'de' => 'Diese Nachricht wurde automatisch von %s gesendet.',
		),
		'ar_default_service' => array( 'cs' => 'váš dotaz', 'sk' => 'váš dopyt', 'en' => 'your enquiry', 'de' => 'Ihre Anfrage' ),
	);
}
