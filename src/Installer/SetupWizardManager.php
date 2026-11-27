<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Installer/SetupWizardManager.php
 * Funkció: Követelmény-ellenőrzés, SQLite/MySQL kapcsolat-tesztelés, védett config/config.php generálás, installed.lock és jelszóvédett reset.
 */

namespace App\Installer;

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Logging\DebugLogger;
use App\Security\SecurityManager;
use RuntimeException;

final class SetupWizardManager
{
    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    /**
     * Teljes rendszerkövetelmény-ellenőrzés (a pontos szerver PHP verziószám kiírása nélkül!).
     *
     * @return array{all_critical_ok: bool, checks: list<array{label: string, ok: bool, required: bool, hint: string}>}
     */
    public function runEnvironmentChecks(): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');

        // Mappák előzetes létrehozási kísérlete
        foreach (['config', 'storage', 'storage/database', 'storage/logs', 'storage/temp', 'storage/uploads', 'storage/cache'] as $rel) {
            $dir = $root . '/' . $rel;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        $hasSqlite = extension_loaded('pdo_sqlite');
        $hasMysql = extension_loaded('pdo_mysql');
        $hasAnyDbDriver = extension_loaded('pdo') && ($hasSqlite || $hasMysql);

        $phpRuntimeOk = PHP_VERSION_ID >= 80300;
        $phpTarget85 = PHP_VERSION_ID >= 80500;

        $checks = [
            [
                'label' => 'PHP 8.5 futtatókörnyezet kompatibilitás',
                'ok' => $phpRuntimeOk,
                'required' => true,
                'hint' => $phpTarget85
                    ? 'Natív PHP 8.5+ környezet aktív'
                    : ($phpRuntimeOk ? 'Kompatibilis modern PHP környezet' : 'Frissítés szükséges (legalább PHP 8.5 ajánlott)'),
            ],
            [
                'label' => 'PDO Adatbázis meghajtó (SQLite vagy MySQL/MariaDB)',
                'ok' => $hasAnyDbDriver,
                'required' => true,
                'hint' => sprintf('SQLite: %s | MySQL: %s', $hasSqlite ? 'Elérhető' : 'Hiányzik', $hasMysql ? 'Elérhető' : 'Hiányzik'),
            ],
            [
                'label' => 'cURL, DOM, LibXML, Mbstring, Fileinfo és Zip kiterjesztések',
                'ok' => extension_loaded('curl')
                    && extension_loaded('dom')
                    && extension_loaded('libxml')
                    && extension_loaded('mbstring')
                    && extension_loaded('fileinfo')
                    && extension_loaded('zip'),
                'required' => true,
                'hint' => 'DIA keresőhöz, MIME ellenőrzéshez és ZIP csomagoláshoz szükségesek',
            ],
            [
                'label' => 'Írható konfigurációs és belső tárolómappák (config/, storage/*)',
                'ok' => is_writable($root . '/config')
                    && is_writable($root . '/storage')
                    && is_writable($root . '/storage/database')
                    && is_writable($root . '/storage/logs')
                    && is_writable($root . '/storage/temp')
                    && is_writable($root . '/storage/uploads'),
                'required' => true,
                'hint' => 'Adatbázis, naplók és ideiglenes konvertálások tárolása',
            ],
            [
                'label' => 'Calibre CLI (ebook-convert) elérhetősége',
                'ok' => $this->checkCliBinary('ebook-convert', ['/usr/bin/ebook-convert', '/usr/local/bin/ebook-convert', '/opt/calibre/ebook-convert']),
                'required' => false,
                'hint' => 'Opcionális: MOBI / AZW3 / PDF / DOCX konvertáláshoz és OpenDyslexic beágyazáshoz',
            ],
            [
                'label' => 'PDFTK CLI (pdftk) elérhetősége',
                'ok' => $this->checkCliBinary('pdftk', ['/usr/bin/pdftk', '/usr/local/bin/pdftk', '/snap/bin/pdftk']),
                'required' => false,
                'hint' => 'Opcionális: PDF összefűzéshez, vágáshoz, forgatáshoz, titkosításhoz és vízjelezéshez',
            ],
            [
                'label' => 'PHP Imagick kiterjesztés',
                'ok' => extension_loaded('imagick'),
                'required' => false,
                'hint' => 'Opcionális: A Könyvgerinc Szétvágó (SpineSplit) PDF modulhoz',
            ],
            [
                'label' => 'Helyi OpenDyslexic betűkészlet (fonts/OpenDyslexic/)',
                'ok' => $this->hasOpenDyslexicFonts($root . '/fonts/OpenDyslexic'),
                'required' => false,
                'hint' => 'Ha jelen van, offline ágyazza be az akadálymentes betűtípust',
            ],
        ];

        $allCriticalOk = true;
        foreach ($checks as $item) {
            if ($item['required'] && !$item['ok']) {
                $allCriticalOk = false;
            }
        }

        return [
            'all_critical_ok' => $allCriticalOk,
            'checks' => $checks,
        ];
    }

    /**
     * Végrehajtja a telepítést: ellenőrzi az adatbázist, létrehozza a táblákat, generálja a védett
     * config/config.php fájlt (Argon2ID admin jelszó hash-sel) és létrehozza a storage/installed.lock fájlt.
     *
     * @param array<string, mixed> $input
     */
    public function performInstallation(array $input): void
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');

        if (AppConfig::isInstalled($root)) {
            throw new RuntimeException('Az alkalmazás már telepítve van! Újratelepítéshez előbb végezz környezet-visszaállítást.');
        }

        $appName = trim((string) ($input['app_name'] ?? 'PIM / DIA Könyv Letöltő & PDF Stúdió'));
        $driver = ((string) ($input['db_driver'] ?? 'sqlite')) === 'mysql' ? 'mysql' : 'sqlite';

        $adminPassword = (string) ($input['admin_password'] ?? '');
        $adminPasswordConfirm = (string) ($input['admin_password_confirm'] ?? '');

        if (mb_strlen($adminPassword, 'UTF-8') < 8) {
            throw new RuntimeException('Az adminisztrátori / törlési jelszónak legalább 8 karakter hosszúnak kell lennie!');
        }
        if ($adminPassword !== $adminPasswordConfirm) {
            throw new RuntimeException('A két megadott adminisztrátori jelszó nem egyezik!');
        }

        $sqlitePath = $root . '/storage/database/app.sqlite';
        $dbParams = [
            'driver' => $driver,
            'sqlite_path' => $sqlitePath,
            'host' => trim((string) ($input['mysql_host'] ?? '127.0.0.1')),
            'port' => max(1, (int) ($input['mysql_port'] ?? 3306)),
            'database' => trim((string) ($input['mysql_database'] ?? '')),
            'username' => trim((string) ($input['mysql_username'] ?? '')),
            'password' => (string) ($input['mysql_password'] ?? ''),
        ];

        $test = DatabaseManager::testConnection($dbParams);
        if (!$test['ok']) {
            throw new RuntimeException($test['message']);
        }

        $passwordHash = SecurityManager::hashAdminPassword($adminPassword);

        $configData = [
            'app_name' => $appName !== '' ? $appName : 'PIM / DIA Könyv Letöltő & PDF Stúdió',
            'db' => $dbParams,
            'binaries' => [
                'calibre' => trim((string) ($input['calibre_bin'] ?? 'ebook-convert')) ?: 'ebook-convert',
                'pdftk' => trim((string) ($input['pdftk_bin'] ?? 'pdftk')) ?: 'pdftk',
                'php' => trim((string) ($input['php_bin'] ?? (PHP_BINARY ?: 'php'))) ?: 'php',
            ],
            'security' => [
                'admin_password_hash' => $passwordHash,
                'recaptcha_site_key' => trim((string) ($input['recaptcha_site_key'] ?? '')),
                'recaptcha_secret_key' => trim((string) ($input['recaptcha_secret_key'] ?? '')),
            ],
            'limits' => [
                'job_ttl_seconds' => 3600,
                'search_cache_ttl_seconds' => 86400,
            ],
        ];

        $this->writeProtectedConfigFile($root . '/config/config.php', $configData);

        // Konfiguráció betöltése, tárolómappák védelme és adatbázis séma inicializálása
        $config = AppConfig::load($root);
        $logger = new DebugLogger($config->logsPath());
        $dbManager = new DatabaseManager($config, $logger);
        $dbManager->initializeSchema();
        $dbManager->logAuditEvent('application_installed', ['driver' => $driver]);

        $lockPayload = json_encode([
            'installed_at' => date('c'),
            'db_driver' => $driver,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        if (@file_put_contents($config->storagePath(AppConfig::LOCK_FILENAME), $lockPayload . PHP_EOL) === false) {
            throw new RuntimeException('Nem sikerült létrehozni a storage/installed.lock zárolási fájlt.');
        }
    }

    /**
     * Jelszóval védett környezet-reset: törli az ideiglenes állományokat, a lock fájlt és a config.php-t.
     */
    public function resetEnvironment(): void
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');

        foreach (['storage/temp', 'storage/uploads', 'storage/cache'] as $sub) {
            $dir = $root . '/' . $sub;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $item) {
                $base = basename($item);
                if ($base !== '.htaccess' && $base !== 'index.html' && is_file($item)) {
                    @unlink($item);
                }
            }
        }

        $lockFile = $root . '/storage/' . AppConfig::LOCK_FILENAME;
        if (is_file($lockFile)) {
            @unlink($lockFile);
        }

        $configFile = $root . '/config/config.php';
        if (is_file($configFile)) {
            @unlink($configFile);
        }
    }

    /**
     * Generálja a közvetlen HTTP hozzáférés ellen 403 Forbidden válasszal védett config/config.php fájlt.
     *
     * @param array<string, mixed> $configData
     */
    private function writeProtectedConfigFile(string $targetPath, array $configData): void
    {
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new RuntimeException('A config/ mappa nem hozható létre.');
        }

        $htaccessPath = $dir . '/.htaccess';
        $htContent = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
        $existingHt = is_file($htaccessPath) ? (string) @file_get_contents($htaccessPath) : '';
        if ($existingHt === '' || str_contains($existingHt, 'Options -Indexes')) {
            @file_put_contents($htaccessPath, $htContent);
        }

        $exported = var_export($configData, true);

        $phpContent = <<<PHP
<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: config/config.php
 * Funkció: A webes telepítő által generált védett konfiguráció. Közvetlen HTTP kérés esetén 403 Forbidden.
 */

if (!defined('APP_INTERNAL_BOOT')) {
    http_response_code(403);
    exit('403 Forbidden');
}

return {$exported};

PHP;

        if (@file_put_contents($targetPath, $phpContent, LOCK_EX) === false) {
            throw new RuntimeException('Nem sikerült írni a config/config.php fájlt. Ellenőrizd a mappa jogosultságait!');
        }
    }

    private function hasOpenDyslexicFonts(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($ext, ['otf', 'ttf'], true) && is_file($dir . '/' . $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $commonPaths
     */
    private function checkCliBinary(string $defaultCmd, array $commonPaths): bool
    {
        foreach ($commonPaths as $path) {
            if (is_file($path)) {
                return true;
            }
        }

        if (!function_exists('exec')) {
            return false;
        }

        $out = [];
        $code = 1;
        $envPrefix = PHP_OS_FAMILY === 'Windows' ? '' : 'export PATH=$PATH:/usr/local/bin:/usr/bin:/bin:/opt/calibre:/snap/bin; ';
        @exec($envPrefix . escapeshellcmd($defaultCmd) . ' --version 2>&1', $out, $code);

        return $code === 0;
    }
}