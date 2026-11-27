<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Config/Translations.php
 * Funkció: Központi magyar nyelvi szótár a szerveroldali sablonokhoz és a kliensoldali ES modulokhoz.
 */

namespace App\Config;

final class Translations
{
    /** @var array<string, string> */
    public const array HU = [
        // Fejléc és navigáció
        'app_title' => 'PIM / DIA Könyv Letöltő & PDF Stúdió',
        'app_subtitle' => 'Digitális Irodalmi Akadémia kereső, e-könyv konvertáló, akadálymentesítő és moduláris PDF eszköztár',
        'toggle_dark_mode' => 'Sötét / Világos téma váltása',
        'admin_button' => 'Karbantartás',
        'footer_note' => 'Katalógus forrása: Digitális Irodalmi Akadémia (dia.hu / opac.dia.hu)',

        // Fülek
        'tab_search' => 'DIA Kereső',
        'tab_generator' => 'E-könyv Konvertáló',
        'tab_pdf' => 'PDF Eszköztár',

        // Keresés fül
        'search_placeholder' => 'Szerző vagy mű címe (pl. Kosztolányi, Esterházy, Szabó Magda)...',
        'search_filter_placeholder' => 'Gyors szűrés a találatok között (ékezet-független)...',
        'search_btn' => 'Keresés',
        'search_no_input' => 'Írj be legalább 3 karaktert a PIM / DIA katalógusban való kereséshez!',
        'search_error_min_chars' => 'Kérlek, adj meg legalább 3 karaktert a kereséshez!',
        'search_loading' => 'Katalógus lekérdezése folyamatban (cím és szerző alapján)...',
        'search_no_results' => 'Nem található könyv a megadott kifejezéssel. Próbálj rövidebb kulcsszót vagy ellenőrizd az opac.dia.hu oldalon.',
        'search_select_book' => 'Tovább a konvertáláshoz',
        'search_cached_badge' => 'Gyorsítótárból',
        'search_live_badge' => 'Élő lekérdezés',

        // Generátor / E-könyv konvertáló fül
        'gen_manual_title' => 'Használati útmutató kézi linkkel',
        'gen_manual_step1' => 'Válassz könyvet a DIA Kereső fülön, vagy nyisd meg az opac.dia.hu oldalt.',
        'gen_manual_step2' => 'Kattints a kiválasztott műnél az OLVASÁS gombra.',
        'gen_manual_step3' => 'Illeszd be az olvasói URL-t (reader.dia.hu/document/...) az alábbi mezőbe.',
        'label_reader_url' => 'DIA Olvasói URL',
        'placeholder_reader_url' => 'https://reader.dia.hu/document/szerzo-mu-cime-1234',
        'label_format' => 'Kimeneti formátum',
        'format_epub' => 'EPUB — Eredeti e-könyv (azonnali direkt link)',
        'format_azw3' => 'AZW3 — Amazon Kindle (modern, betűkészlettel)',
        'format_mobi' => 'MOBI — Régebbi Kindle olvasókhoz',
        'format_pdf' => 'PDF — Nyomtatható / fix tördelésű dokumentum',
        'format_docx' => 'DOCX — Microsoft Word szerkeszthető dokumentum',
        'format_fb2' => 'FB2 — PocketBook / Onyx Boox e-olvasókhoz',
        'format_txt' => 'TXT — Tiszta UTF-8 szövegfájl',
        'format_rtf' => 'RTF — Rich Text formátum',
        'format_info' => 'A konvertálást a szerveren futó Calibre motor végzi háttérfolyamatként.',
        'label_dyslexic' => 'Akadálymentesítés: OpenDyslexic betűtípus beágyazása',
        'info_dyslexic' => 'A helyi OpenDyslexic betűkészletre cseréli a könyv szövegét és növeli a sorközt a könnyebb olvashatóság érdekében.',
        'btn_generate' => 'Könyv Elkészítése / Letöltési Link',
        'text_processing' => 'Feldolgozás folyamatban, kérlek várj...',
        'res_filename_label' => 'Elkészült fájlnév',
        'res_qr_label' => 'Mobil letöltés (QR-kód)',
        'btn_download' => 'Fájl Letöltése',
        'btn_downloaded_locked' => 'Letöltve (Törölve a szerverről)',
        'security_self_destruct_notice' => 'Biztonsági védelem: a generált fájl az első letöltés után azonnal és véglegesen törlődik a szerverről!',

        // PDF Eszköztár
        'pdf_intro_title' => 'Moduláris Szerveroldali PDF Stúdió',
        'pdf_intro_desc' => 'Válassz eszközt a lenti kártyák közül. Az új eszközmodulok a src/Modules/Tools/ mappába másolva automatikusan megjelennek.',
        'pdf_back_to_menu' => 'Vissza az összes PDF eszközhöz',
        'pdf_execute_btn' => 'Művelet Indítása',
        'pdf_uploading' => 'Fájlok biztonságos feltöltése...',
        'err_pdf_only' => 'Csak érvényes PDF (.pdf) fájlok választhatók ki!',
        'err_pdf_min_two' => 'Legalább 2 PDF fájl szükséges az összefűzéshez!',
        'err_pdf_max_limit' => 'Legfeljebb 300 PDF fájl fűzhető össze egyszerre!',

        // Általános és hibák
        'err_missing_url' => 'Kérlek, add meg az olvasói URL-t!',
        'err_url_format' => 'Érvénytelen DIA olvasói URL formátum (nem található könyv-azonosító a végén).',
        'err_csrf' => 'Érvénytelen vagy lejárt munkamenet-azonosító (CSRF). Frissítsd az oldalt!',
        'err_recaptcha' => 'A robotok elleni (reCAPTCHA) ellenőrzés sikertelen volt.',
        'toast_copied' => 'A vágólapra másolva!',
    ];

    public static function get(string $key, array $replacements = []): string
    {
        $text = self::HU[$key] ?? $key;
        foreach ($replacements as $placeholder => $value) {
            $text = str_replace('{' . $placeholder . '}', (string) $value, $text);
        }
        return $text;
    }

    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::HU;
    }
}