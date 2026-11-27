<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Config/AppConfig.php
 * Funkció: Típusos PHP 8.5 konfigurációs objektum, útvonal-feloldás, mappavédelem és OpenDyslexic font elérés.
 */

namespace App\Config;

final readonly class AppConfig
{
    public const string LOCK_FILENAME = 'installed.lock';
    public const int DEFAULT_JOB_TTL_SECONDS = 3600;
    public const int DEFAULT_SEARCH_CACHE_TTL_SECONDS = 86400;
    public const int MAX_MERGE_FILES = 300;

    public function __construct(
        public string $projectRoot,
        public string $basePath,
        public string $appName,
        public string $dbDriver,
        public string $sqlitePath,
        public string $mysqlHost,
        public int $mysqlPort,
        public string $mysqlDatabase,
        public string $mysqlUsername,
        public string $mysqlPassword,
        public string $adminPasswordHash,
        public string $calibreBin,
        public string $pdftkBin,
        public string $phpBin,
        public string $recaptchaSiteKey,
        public string $recaptchaSecretKey,
        public int $jobTtlSeconds = self::DEFAULT_JOB_TTL_SECONDS,
        public int $searchCacheTtlSeconds = self::DEFAULT_SEARCH_CACHE_TTL_SECONDS,
    ) {
    }

    /**
     * Automatikusan detektálja az alkönyvtáras telepítést ($basePath) Linux és Windows környezetben is.
     */
    public static function detectBasePath(): string
    {
        if (PHP_SAPI === 'cli') {
            return '';
        }

        $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = str_replace('\\', '/', dirname($scriptName));
        $dir = rtrim($dir, '/.');

        return ($dir === '' || $dir === '/') ? '' : $dir;
    }

    /**
     * Ellenőrzi, hogy az alkalmazás már telepítve van-e.
     */
    public static function isInstalled(string $projectRoot): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $configFile = $root . '/config/config.php';
        $lockFile = $root . '/storage/' . self::LOCK_FILENAME;

        return is_file($configFile) && is_file($lockFile);
    }

    /**
     * Betölti a konfigurációt a config/config.php fájlból (vagy alapértelmezett példányt ad vissza).
     */
    public static function load(string $projectRoot, ?string $basePath = null): self
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $resolvedBase = $basePath ?? self::detectBasePath();

        if (!defined('APP_INTERNAL_BOOT')) {
            define('APP_INTERNAL_BOOT', true);
        }

        $raw = [];
        $configFile = $root . '/config/config.php';
        if (is_file($configFile)) {
            $loaded = require $configFile;
            if (is_array($loaded)) {
                $raw = $loaded;
            }
        }

        $db = is_array($raw['db'] ?? null) ? $raw['db'] : [];
        $binaries = is_array($raw['binaries'] ?? null) ? $raw['binaries'] : [];
        $security = is_array($raw['security'] ?? null) ? $raw['security'] : [];
        $limits = is_array($raw['limits'] ?? null) ? $raw['limits'] : [];

        $defaultSqlite = $root . '/storage/database/app.sqlite';
        $detectedPhpBin = (defined('PHP_BINARY') && is_string(PHP_BINARY) && PHP_BINARY !== '')
            ? PHP_BINARY
            : 'php';

        $instance = new self(
            projectRoot: $root,
            basePath: $resolvedBase,
            appName: (string) ($raw['app_name'] ?? 'PIM / DIA Könyv Letöltő és PDF Eszköztár'),
            dbDriver: match ((string) ($db['driver'] ?? 'sqlite')) {
                'mysql', 'mariadb' => 'mysql',
                default => 'sqlite',
            },
            sqlitePath: (string) ($db['sqlite_path'] ?? $defaultSqlite),
            mysqlHost: (string) ($db['host'] ?? '127.0.0.1'),
            mysqlPort: max(1, (int) ($db['port'] ?? 3306)),
            mysqlDatabase: (string) ($db['database'] ?? ''),
            mysqlUsername: (string) ($db['username'] ?? ''),
            mysqlPassword: (string) ($db['password'] ?? ''),
            adminPasswordHash: (string) ($security['admin_password_hash'] ?? ''),
            calibreBin: (string) ($binaries['calibre'] ?? 'ebook-convert'),
            pdftkBin: (string) ($binaries['pdftk'] ?? 'pdftk'),
            phpBin: (string) ($binaries['php'] ?? $detectedPhpBin),
            recaptchaSiteKey: trim((string) ($security['recaptcha_site_key'] ?? '')),
            recaptchaSecretKey: trim((string) ($security['recaptcha_secret_key'] ?? '')),
            jobTtlSeconds: max(300, (int) ($limits['job_ttl_seconds'] ?? self::DEFAULT_JOB_TTL_SECONDS)),
            searchCacheTtlSeconds: max(300, (int) ($limits['search_cache_ttl_seconds'] ?? self::DEFAULT_SEARCH_CACHE_TTL_SECONDS)),
        );

        $instance->ensureStorageStructure();

        return $instance;
    }

    public function storagePath(string $sub = ''): string
    {
        return $this->joinPath($this->projectRoot . '/storage', $sub);
    }

    public function logsPath(string $sub = ''): string
    {
        return $this->joinPath($this->projectRoot . '/storage/logs', $sub);
    }

    public function tempPath(string $sub = ''): string
    {
        return $this->joinPath($this->projectRoot . '/storage/temp', $sub);
    }

    public function uploadsPath(string $sub = ''): string
    {
        return $this->joinPath($this->projectRoot . '/storage/uploads', $sub);
    }

    public function cachePath(string $sub = ''): string
    {
        return $this->joinPath($this->projectRoot . '/storage/cache', $sub);
    }

    public function databaseDir(): string
    {
        return $this->projectRoot . '/storage/database';
    }

    public function fontsDir(): string
    {
        return $this->projectRoot . '/fonts/OpenDyslexic';
    }

    /**
     * Feloldja az OpenDyslexic betűkészlet fájl helyi elérési útját CSS @font-face számára,
     * vagy tartalékként visszaadja a hivatalos távoli forrást.
     */
    public function resolveOpenDyslexicFontSource(string $filename): string
    {
        $cleanName = basename($filename);
        $localCandidate = $this->fontsDir() . '/' . $cleanName;

        if (is_file($localCandidate)) {
            $real = realpath($localCandidate);
            if ($real !== false) {
                return str_replace('\\', '/', $real);
            }
        }

        return 'https://raw.githubusercontent.com/antijingoist/open-dyslexic/master/open-dyslexic/' . rawurlencode($cleanName);
    }

    public function hasRecaptcha(): bool
    {
        return $this->recaptchaSiteKey !== ''
            && $this->recaptchaSecretKey !== ''
            && $this->recaptchaSiteKey !== 'example'
            && $this->recaptchaSecretKey !== 'example';
    }

    /**
     * Létrehozza és .htaccess + index.html fájllal védi a belső tárolómappákat.
     */
    public function ensureStorageStructure(): void
    {
        $directories = [
            $this->storagePath(),
            $this->databaseDir(),
            $this->logsPath(),
            $this->tempPath(),
            $this->uploadsPath(),
            $this->cachePath(),
        ];

        $htaccessGuard = <<<'HTACCESS'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
HTACCESS;

        foreach ($directories as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $htFile = $dir . '/.htaccess';
            if (is_dir($dir)) {
                $existingHt = is_file($htFile) ? (string) @file_get_contents($htFile) : '';
                if ($existingHt === '' || str_contains($existingHt, 'Options -Indexes')) {
                    @file_put_contents($htFile, $htaccessGuard . PHP_EOL);
                }
            }
            $indexGuard = $dir . '/index.html';
            if (is_dir($dir) && !is_file($indexGuard)) {
                @file_put_contents($indexGuard, '');
            }
        }
    }

    private function joinPath(string $base, string $sub): string
    {
        $cleanSub = ltrim(str_replace('\\', '/', $sub), '/');
        return $cleanSub === '' ? $base : $base . '/' . $cleanSub;
    }
}