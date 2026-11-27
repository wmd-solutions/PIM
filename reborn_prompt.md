# Átültetési Prompt — Másold be ezt az új AI beszélgetés első üzeneteként!

Szeretnék egy már meglévő projektet átültetni egy modern, **keretrendszer- és build-mentes** webes architektúrába, amely közvetlenül feltölthető és futtatható **PHP 8.5** alatt (pl. **ispmanager** / Apache környezetben), Node.js, npm, Vite, Vue vagy React nélkül.

A projekt rövid leírása és célja:
**\[Könyv konvertáló, petőfi irodalmi múzeum könyv letöltő és pdf eszköztár webes alkalmazásban\]**

## 1. Kötelező technológiai alapelvek

### Backend (Tiszta PHP 8.5)

* **Szigorú típusosság és rejtett verzióinformáció:** Minden PHP fájl elején `declare(strict_types=1);` és PHP 8.5 szintaxis (`readonly`, `match`, típusos konstansok). A HTTP válaszfejlécekből (`header_remove('X-Powered-By')`) és a felületről a PHP verziószámot el kell távolítani.

* **Front Controller (`index.php`):** Egyetlen belépési pont, amely kezeli a nézetek renderelését és a `/api/...` REST végpontokat (JSON, szükség esetén valós idejű NDJSON stream vagy aszinkron háttérmunkás). Automatikusan felismeri az alkönyvtáras telepítést (`$basePath`).

* **PSR-4 Autoloading Composer nélkül is:** A `src/` mappa az `App\` névteret használja. Az `index.php` betölti a `vendor/autoload.php`-t, ha létezik, egyébként beépített `spl_autoload_register` gondoskodik az osztályok betöltéséről (`composer install` ne legyen kötelező).

* **Konfiguráció (`src/Config/AppConfig.php` + `config/config.php`):** A `config/config.php` tömböt ad vissza, és közvetlen HTTP elérés esetén `403 Forbidden`-t dob (emellett `.htaccess` és `index.php` is védi a `config/`, `storage/`, `src/` és egyéb belső mappákat).

* **Hibrid adatbázis réteg (`PDO`):** Támogassa mind a nulla-konfigurációs **SQLite** (`storage/database/app.sqlite`, WAL móddal), mind az ispmanager-es **MariaDB / MySQL** (`utf8mb4`) kapcsolatot, kizárólag `prepared statement`-ekkel és automatikus sémalétrehozással.

* **Automatikus modul- / tartalomfelderítés (`drop-in` bővíthetőség):** Az alkalmazás domain-moduljait egy dedikált mappából (pl. `src/Modules/` vagy a témához illeszkedő bővítménymappából) automatikusan felderítő mechanizmus töltse be, hogy új modulokat vagy típusokat kódmódosítás nélkül, pusztán a megfelelő helyre másolással lehessen kiterjeszteni.

* **Moduláris nézetmotor (`src/View/PartialRenderer.php`):**
  
  * `templates/layout.php` + `templates/partials/*.php` szerkezet.
  
  * Biztonságos escape helper (`$e()`), alkönyvtár-tudatos URL helper (`$url()`), `filemtime` cache-busting helper (`$asset()`).
  
  * **Dinamikus ES Modul `<script type="importmap">` generálás:** A renderer automatikusan feltérképezi az `assets/js/` alatti összes `.js` fájlt, és `?v=<filemtime>` verziózással építi be az importmap-be, hogy a böngésző cache-ben sose ragadjon be régi almodul.

* **Részletes naplózás (`src/Logging/DebugLogger.php`):** Globális hiba-, kivétel- és shutdown-kezelő `storage/logs/debug.log` fájlba, kérés-azonosítóval (`request_id`), futási idővel, csúcs memóriahasználattal és automatikus 5 MB-os log-rotációval.

* **Hosszú vagy külső API-műveletek aszinkron kezelése:** Ha a program hosszú futású folyamatokat vagy külső API-kat használ (amelyek proxy/tárhely mellett `500`/`524` időtúllépést okozhatnak), azokat aszinkron feladat-sorral (`202 Accepted` + állapotlekérdezés + rövid lépésekre bontott feldolgozás, `session_write_close()` zárolás-feloldással) kell megoldani.

### Frontend (Natív Vanilla JS + Tailwind CDN)

* **Build-mentes ES Modulok:** `assets/js/app.js` belépési pont + moduláris fájlok az `assets/js/modules/` mappában (`app-state.js`, UI modulok, API modulok stb.).

* **Központi kliens állapot (`app-state.js`):**
  
  * `resolveAppUrl()` alkönyvtár-kompatibilis útvonalfeloldás.
  
  * `apiFetch()` burkoló, amely minden módosító (`POST`/`PUT`/`DELETE`) kéréshez automatikusan csatolja az `X-CSRF-Token` fejlécet.
  
  * Nem-blokkoló `showToast()` értesítési rendszer és egyedi modális megerősítés — **`alert()` és `confirm()` használata szigorúan tilos!**

* **Stílus, kereső és UI:**
  
  * **Tailwind CSS** (v3 CDN — csak érvényes v3 osztályok használhatók!) és **Font Awesome** (CDN).
  
  * Modern, sötét/világos módú, glassmorphism (`glass-panel`) reszponzív felület (`100dvh`, mobil- és asztali nézetre optimalizálva).
  
  * Nagy listáknál szakaszos betöltés / végtelen görgetés (`IntersectionObserver`), `loading="lazy"` képek, ékezet-független keresés, valamint a keresőmező védelme a böngészők kéretlen automatikus kitöltése (`autofill`) ellen.

### Biztonság és Telepítő

* **Webes telepítő (`install.php` + `src/Installer/SetupWizardManager.php`):**
  
  * Rendszerkövetelmény-ellenőrzés (PHP verzió, szükséges kiterjesztések, mappák írhatósága).
  
  * Adatbázis választó (SQLite / MySQL) + „Kapcsolat tesztelése” gomb.
  
  * Kötelező admin / törlési jelszó létrehozása (`PASSWORD_ARGON2ID` / `PASSWORD_DEFAULT` hash-elve tárolva a `config/config.php`-ban).
  
  * Telepítés után `storage/installed.lock`, jelszóval védett környezet-reset és `install.php` önmegsemmisítő törlés gomb.

* **API védelem:**
  
  * Session-alapú CSRF védelem (`cookie_httponly`, `cookie_samesite: Strict`, HTTPS esetén `cookie_secure`).
  
  * Minden destruktív vagy admin művelet csak `POST` kéréssel, `X-CSRF-Token` + `X-Admin-Password` fejléccel és brute-force elleni munkamenet-zárolással (5 hiba után 5 perc tiltás) engedélyezett.

## 2. Elvárt mappaszerkezet

* `index.php` — Front Controller

* `install.php` — Telepítő varázsló

* `composer.json` — Csak PHP kiterjesztések és PSR-4 definíció

* `config/config.php` — Telepítő által generált védett konfiguráció

* `database/schema.sql` — Adatbázis séma

* `src/Config/`, `src/Database/`, `src/Installer/`, `src/Logging/`, `src/Security/`, `src/View/` + a projekt saját domain névterei (`src/...`)

* `templates/layout.php` + `templates/partials/*.php`

* `assets/css/app.css` + `assets/js/app.js` + `assets/js/modules/*.js`

* `storage/` — Védett belső tárhely (`database/`, `logs/`, `cache/`)

## 3. Hogyan dolgozzunk együtt?

1. **Először fogadd be a meglévő projektem fájljait!** Szólni fogok, amikor minden fájlt átadtam — addig ne generálj kódot, csak nyugtázd a beérkezett fájlokat.

2. Ha minden fájlt megkaptál, **készíts egy tömör átültetési tervet** (melyik régi fájlból/funkcióból mi lesz az új szerkezetben, milyen adatbázis-táblák és API végpontok kellenek).

3. A terv jóváhagyása után **több körben, körönként 3–4 teljes, hiánytalan, azonnal futtatható fájlt** generálj (helyőrzők és kihagyott kódrészletek nélkül), minden fájl tetején fejléckommenttel, amely tartalmazza a pontos mentési útvonalat.

Kezdhetjük? Ha értetted a szabályokat, nyugtázd röviden, és máris küldöm a meglévő projekt első fájljait!