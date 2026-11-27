<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Database/DatabaseManager.php
 * Funkció: Hibrid PDO adatbázis-kapcsolat (SQLite WAL és MariaDB/MySQL utf8mb4), automatikus sémalétrehozás és kapcsolat-tesztelés.
 */

namespace App\Database;

use App\Config\AppConfig;
use App\Logging\DebugLogger;
use PDO;
use PDOException;
use RuntimeException;

final class DatabaseManager
{
    private ?PDO $pdo = null;
    private bool $schemaVerified = false;

    public function __construct(
        private readonly AppConfig $config,
        private readonly DebugLogger $logger,
    ) {
    }

    public function getDriver(): string
    {
        return $this->config->dbDriver;
    }

    public function connection(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $this->pdo = self::createPdo([
            'driver' => $this->config->dbDriver,
            'sqlite_path' => $this->config->sqlitePath,
            'host' => $this->config->mysqlHost,
            'port' => $this->config->mysqlPort,
            'database' => $this->config->mysqlDatabase,
            'username' => $this->config->mysqlUsername,
            'password' => $this->config->mysqlPassword,
        ]);

        if (!$this->schemaVerified) {
            $this->initializeSchema($this->pdo, $this->config->dbDriver);
            $this->schemaVerified = true;
        }

        return $this->pdo;
    }

    /**
     * Telepítő varázsló számára kapcsolat-tesztelő segédmetódus.
     *
     * @param array<string, mixed> $params
     * @return array{ok: bool, message: string}
     */
    public static function testConnection(array $params): array
    {
        try {
            $pdo = self::createPdo($params);
            $driver = match ((string) ($params['driver'] ?? 'sqlite')) {
                'mysql', 'mariadb' => 'mysql',
                default => 'sqlite',
            };

            $stmt = $pdo->query('SELECT 1');
            if ($stmt === false) {
                return ['ok' => false, 'message' => 'A teszt lekérdezés sikertelen volt.'];
            }

            return [
                'ok' => true,
                'message' => $driver === 'sqlite'
                    ? 'SQLite (WAL mód) kapcsolat sikeresen létrejött és írható!'
                    : 'MySQL / MariaDB (utf8mb4) kapcsolat sikeresen létrejött!',
            ];
        } catch (PDOException | RuntimeException $e) {
            return [
                'ok' => false,
                'message' => 'Adatbázis hiba: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function createPdo(array $params): PDO
    {
        $driver = match ((string) ($params['driver'] ?? 'sqlite')) {
            'mysql', 'mariadb' => 'mysql',
            default => 'sqlite',
        };

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) {
                throw new RuntimeException('A pdo_sqlite PHP kiterjesztés nem érhető el a szerveren.');
            }

            $sqlitePath = trim((string) ($params['sqlite_path'] ?? ''));
            if ($sqlitePath === '') {
                throw new RuntimeException('Az SQLite adatbázis fájl útvonala nincs megadva.');
            }

            $dir = dirname($sqlitePath);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                throw new RuntimeException('Nem sikerült létrehozni az SQLite mappát: ' . $dir);
            }

            $pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA synchronous = NORMAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');

            return $pdo;
        }

        if (!extension_loaded('pdo_mysql')) {
            throw new RuntimeException('A pdo_mysql PHP kiterjesztés nem érhető el a szerveren.');
        }

        $host = trim((string) ($params['host'] ?? '127.0.0.1'));
        $port = max(1, (int) ($params['port'] ?? 3306));
        $database = trim((string) ($params['database'] ?? ''));
        $username = (string) ($params['username'] ?? '');
        $password = (string) ($params['password'] ?? '');

        if ($database === '' || $username === '') {
            throw new RuntimeException('MySQL kapcsolatnál az adatbázis név és a felhasználónév kötelező.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database);
        $pdo = new PDO($dsn, $username, $password, $options);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

        return $pdo;
    }

    /**
     * Automatikusan létrehozza a szükséges táblákat a választott dialektusnak megfelelően.
     */
    public function initializeSchema(?PDO $customPdo = null, ?string $customDriver = null): void
    {
        $pdo = $customPdo ?? $this->connection();
        $driver = $customDriver ?? $this->config->dbDriver;

        try {
            if ($driver === 'sqlite') {
                $pdo->exec(<<<'SQL'
                    CREATE TABLE IF NOT EXISTS jobs (
                        id TEXT NOT NULL PRIMARY KEY,
                        job_type TEXT NOT NULL,
                        tool_key TEXT DEFAULT NULL,
                        status TEXT NOT NULL DEFAULT 'pending',
                        progress INTEGER NOT NULL DEFAULT 0,
                        status_text TEXT NOT NULL DEFAULT '',
                        session_id TEXT NOT NULL,
                        download_token_hash TEXT DEFAULT NULL,
                        payload_json TEXT NOT NULL,
                        result_data_json TEXT DEFAULT NULL,
                        result_file TEXT DEFAULT NULL,
                        download_name TEXT DEFAULT NULL,
                        error_message TEXT DEFAULT NULL,
                        created_at INTEGER NOT NULL,
                        started_at INTEGER DEFAULT NULL,
                        completed_at INTEGER DEFAULT NULL
                    );
                    CREATE INDEX IF NOT EXISTS idx_jobs_status_created ON jobs (status, created_at);
                    CREATE INDEX IF NOT EXISTS idx_jobs_session ON jobs (session_id);

                    CREATE TABLE IF NOT EXISTS search_cache (
                        query_hash TEXT NOT NULL PRIMARY KEY,
                        query_text TEXT NOT NULL,
                        results_json TEXT NOT NULL,
                        result_count INTEGER NOT NULL DEFAULT 0,
                        hit_count INTEGER NOT NULL DEFAULT 1,
                        created_at INTEGER NOT NULL,
                        expires_at INTEGER NOT NULL
                    );
                    CREATE INDEX IF NOT EXISTS idx_search_cache_expires ON search_cache (expires_at);

                    CREATE TABLE IF NOT EXISTS audit_logs (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        event_type TEXT NOT NULL,
                        ip_hash TEXT NOT NULL,
                        details_json TEXT DEFAULT NULL,
                        created_at INTEGER NOT NULL
                    );
                    CREATE INDEX IF NOT EXISTS idx_audit_logs_created ON audit_logs (created_at);
                SQL);
            } else {
                $pdo->exec(<<<'SQL'
                    CREATE TABLE IF NOT EXISTS jobs (
                        id VARCHAR(64) NOT NULL PRIMARY KEY,
                        job_type VARCHAR(32) NOT NULL,
                        tool_key VARCHAR(64) DEFAULT NULL,
                        status VARCHAR(24) NOT NULL DEFAULT 'pending',
                        progress INT NOT NULL DEFAULT 0,
                        status_text VARCHAR(255) NOT NULL DEFAULT '',
                        session_id VARCHAR(128) NOT NULL,
                        download_token_hash VARCHAR(128) DEFAULT NULL,
                        payload_json MEDIUMTEXT NOT NULL,
                        result_data_json LONGTEXT DEFAULT NULL,
                        result_file VARCHAR(255) DEFAULT NULL,
                        download_name VARCHAR(255) DEFAULT NULL,
                        error_message TEXT DEFAULT NULL,
                        created_at BIGINT NOT NULL,
                        started_at BIGINT DEFAULT NULL,
                        completed_at BIGINT DEFAULT NULL,
                        INDEX idx_jobs_status_created (status, created_at),
                        INDEX idx_jobs_session (session_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                SQL);

                $pdo->exec(<<<'SQL'
                    CREATE TABLE IF NOT EXISTS search_cache (
                        query_hash VARCHAR(64) NOT NULL PRIMARY KEY,
                        query_text VARCHAR(255) NOT NULL,
                        results_json LONGTEXT NOT NULL,
                        result_count INT NOT NULL DEFAULT 0,
                        hit_count INT NOT NULL DEFAULT 1,
                        created_at BIGINT NOT NULL,
                        expires_at BIGINT NOT NULL,
                        INDEX idx_search_cache_expires (expires_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                SQL);

                $pdo->exec(<<<'SQL'
                    CREATE TABLE IF NOT EXISTS audit_logs (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        event_type VARCHAR(64) NOT NULL,
                        ip_hash VARCHAR(64) NOT NULL,
                        details_json TEXT DEFAULT NULL,
                        created_at BIGINT NOT NULL,
                        INDEX idx_audit_logs_created (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                SQL);
            }
        } catch (PDOException $e) {
            $this->logger->error('Adatbázis séma inicializálási hiba', ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Audit esemény rögzítése prepared statement használatával.
     *
     * @param array<string, mixed> $details
     */
    public function logAuditEvent(string $eventType, array $details = []): void
    {
        try {
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
            $ipHash = hash('sha256', $ip);
            $stmt = $this->connection()->prepare(
                'INSERT INTO audit_logs (event_type, ip_hash, details_json, created_at) VALUES (:type, :ip, :details, :now)'
            );
            $stmt->execute([
                ':type' => $eventType,
                ':ip' => $ipHash,
                ':details' => $details !== [] ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                ':now' => time(),
            ]);
        } catch (PDOException $e) {
            $this->logger->warning('Audit napló írása sikertelen', ['error' => $e->getMessage()]);
        }
    }
}