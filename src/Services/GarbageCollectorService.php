<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Services/GarbageCollectorService.php
 * Funkció: Elavult ideiglenes fájlok, árva feltöltések, lejárt jobok és gyorsítótár automatikus vagy adminisztrátori takarítása + diagnosztika.
 */

namespace App\Services;

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Logging\DebugLogger;
use PDO;

final class GarbageCollectorService
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly DatabaseManager $db,
        private readonly DebugLogger $logger,
    ) {
    }

    /**
     * Automatikus vagy kézi takarítás: törli a lejárt jobokat, ideiglenes fájlokat és lejárt keresési gyorsítótárat.
     *
     * @return array{deleted_files: int, deleted_jobs: int, deleted_cache: int}
     */
    public function cleanUp(bool $purgeAllTempAndJobs = false): array
    {
        $now = time();
        $cutoff = $purgeAllTempAndJobs ? ($now + 10) : ($now - $this->config->jobTtlSeconds);
        $deletedFiles = 0;
        $deletedJobs = 0;
        $deletedCache = 0;

        $pdo = $this->db->connection();

        // 1. Lejárt keresési cache törlése
        $cacheStmt = $pdo->prepare('DELETE FROM search_cache WHERE expires_at < :now');
        $cacheStmt->execute([':now' => $now]);
        $deletedCache += $cacheStmt->rowCount();

        // 2. Lejárt jobok kimeneti fájljainak és adatbázis rekordjainak törlése
        $selectJobs = $pdo->prepare('SELECT id, result_file, payload_json FROM jobs WHERE created_at < :cutoff');
        $selectJobs->execute([':cutoff' => $cutoff]);
        $oldJobs = $selectJobs->fetchAll(PDO::FETCH_ASSOC);

        foreach ($oldJobs as $job) {
            $resFile = basename((string) ($job['result_file'] ?? ''));
            if ($resFile !== '') {
                $fullRes = $this->config->tempPath($resFile);
                if (is_file($fullRes) && @unlink($fullRes)) {
                    $deletedFiles++;
                }
            }

            $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true);
            if (is_array($payload) && isset($payload['uploaded_slots']) && is_array($payload['uploaded_slots'])) {
                foreach ($payload['uploaded_slots'] as $slotFiles) {
                    if (is_array($slotFiles)) {
                        foreach ($slotFiles as $f) {
                            if (is_string($f) && is_file($f) && @unlink($f)) {
                                $deletedFiles++;
                            }
                        }
                    }
                }
            }
        }

        $delJobs = $pdo->prepare('DELETE FROM jobs WHERE created_at < :cutoff');
        $delJobs->execute([':cutoff' => $cutoff]);
        $deletedJobs += $delJobs->rowCount();

        // 3. Árva fájlok eltávolítása a storage/temp és storage/uploads mappákból
        foreach ([$this->config->tempPath(), $this->config->uploadsPath()] as $dir) {
            $deletedFiles += $this->cleanDirectoryFiles($dir, $cutoff);
        }

        // 4. 30 napnál régebbi audit naplóbejegyzések ritkítása
        $auditCutoff = $now - (30 * 86400);
        $pdo->prepare('DELETE FROM audit_logs WHERE created_at < :acut')->execute([':acut' => $auditCutoff]);

        return [
            'deleted_files' => $deletedFiles,
            'deleted_jobs' => $deletedJobs,
            'deleted_cache' => $deletedCache,
        ];
    }

    /**
     * A teljes DIA keresési gyorsítótár azonnali ürítése.
     */
    public function purgeSearchCache(): int
    {
        $stmt = $this->db->connection()->prepare('DELETE FROM search_cache');
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Összegyűjti az adminisztrátori karbantartó felület számára a rendszerdiagnosztikai mutatókat.
     *
     * @return array<string, mixed>
     */
    public function collectDiagnostics(
        EbookConverterService $converter,
        PdfToolkitService $pdfToolkit,
    ): array {
        $pdo = $this->db->connection();

        $jobsTotal = (int) ($pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn() ?: 0);
        $jobsActive = (int) ($pdo->query("SELECT COUNT(*) FROM jobs WHERE status IN ('pending', 'processing')")->fetchColumn() ?: 0);
        $cacheEntries = (int) ($pdo->query('SELECT COUNT(*) FROM search_cache')->fetchColumn() ?: 0);
        $cacheHits = (int) ($pdo->query('SELECT COALESCE(SUM(hit_count), 0) FROM search_cache')->fetchColumn() ?: 0);

        $tempStats = $this->measureDirectory($this->config->tempPath());
        $uploadStats = $this->measureDirectory($this->config->uploadsPath());

        $logFile = $this->config->logsPath('debug.log');
        $logSizeMb = is_file($logFile) ? round(((int) filesize($logFile)) / 1_048_576, 2) : 0.0;
        $recentLogs = $this->tailLogLines($logFile, 20);

        return [
            'db_driver' => strtoupper($this->config->dbDriver),
            'jobs_total' => $jobsTotal,
            'jobs_active' => $jobsActive,
            'cache_entries' => $cacheEntries,
            'cache_total_hits' => $cacheHits,
            'temp_files' => $tempStats['count'],
            'temp_size_mb' => round($tempStats['bytes'] / 1_048_576, 2),
            'upload_files' => $uploadStats['count'],
            'upload_size_mb' => round($uploadStats['bytes'] / 1_048_576, 2),
            'log_size_mb' => $logSizeMb,
            'capabilities' => [
                'calibre' => $converter->isCalibreAvailable(),
                'opendyslexic_local' => $converter->hasLocalOpenDyslexicFonts(),
                'pdftk' => $pdfToolkit->isPdftkAvailable(),
                'imagick' => $pdfToolkit->isImagickAvailable(),
                'install_file_present' => is_file($this->config->projectRoot . '/install.php'),
            ],
            'recent_logs' => $recentLogs,
        ];
    }

    private function cleanDirectoryFiles(string $dir, int $cutoffTimestamp): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        $items = glob($dir . '/*') ?: [];
        foreach ($items as $item) {
            $base = basename($item);
            if ($base === '.htaccess' || $base === 'index.html' || str_starts_with($base, '.')) {
                continue;
            }

            if (is_file($item) && (int) @filemtime($item) < $cutoffTimestamp) {
                if (@unlink($item)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * @return array{count: int, bytes: int}
     */
    private function measureDirectory(string $dir): array
    {
        if (!is_dir($dir)) {
            return ['count' => 0, 'bytes' => 0];
        }

        $count = 0;
        $bytes = 0;
        $items = glob($dir . '/*') ?: [];
        foreach ($items as $item) {
            $base = basename($item);
            if ($base === '.htaccess' || $base === 'index.html' || !is_file($item)) {
                continue;
            }
            $count++;
            $bytes += (int) @filesize($item);
        }

        return ['count' => $count, 'bytes' => $bytes];
    }

    /**
     * @return list<string>
     */
    private function tailLogLines(string $filePath, int $maxLines): array
    {
        if (!is_file($filePath)) {
            return [];
        }

        $size = (int) @filesize($filePath);
        if ($size === 0) {
            return [];
        }

        $readBytes = min($size, 16_384);
        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            return [];
        }

        fseek($fp, -$readBytes, SEEK_END);
        $chunk = (string) fread($fp, $readBytes);
        fclose($fp);

        $lines = preg_split('/\r\n|\r|\n/', trim($chunk)) ?: [];
        return array_slice($lines, -$maxLines);
    }
}