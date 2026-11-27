<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Jobs/JobManager.php
 * Funkció: Aszinkron feladatsor kezelése (202 Accepted + háttér CLI worker indítás + zárolásmentes HTTP lépéses tartalékfeldolgozás).
 */

namespace App\Jobs;

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Logging\DebugLogger;
use App\Modules\ModuleRegistry;
use App\Services\DiaSearchService;
use App\Services\EbookConverterService;
use App\Services\PdfToolkitService;
use PDO;
use RuntimeException;
use Throwable;

final class JobManager
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly DatabaseManager $db,
        private readonly DebugLogger $logger,
        private readonly DiaSearchService $searchService,
        private readonly EbookConverterService $converterService,
        private readonly PdfToolkitService $pdfToolkit,
        private readonly ModuleRegistry $moduleRegistry,
    ) {
    }

    /**
     * Létrehoz egy aszinkron DIA katalógus-kereső feladatot (lépéses feldolgozással proxy timeout ellen).
     *
     * @return array{job_id: string}
     */
    public function createSearchJob(string $query, string $sessionId): array
    {
        $jobId = 'srch_' . bin2hex(random_bytes(10));
        $now = time();

        $payload = [
            'query' => trim($query),
            'step' => 0,
            'partial_results' => [],
        ];

        $stmt = $this->db->connection()->prepare(
            'INSERT INTO jobs (id, job_type, tool_key, status, progress, status_text, session_id, download_token_hash, payload_json, created_at)
             VALUES (:id, :type, NULL, :status, :progress, :stext, :sess, NULL, :payload, :now)'
        );
        $stmt->execute([
            ':id' => $jobId,
            ':type' => 'dia_search',
            ':status' => 'pending',
            ':progress' => 10,
            ':stext' => 'DIA katalógus keresés előkészítése...',
            ':sess' => $sessionId,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ':now' => $now,
        ]);

        return ['job_id' => $jobId];
    }

    /**
     * Létrehoz egy e-könyv konvertáló háttérfeladatot, és megkísérli elindítani a CLI workert.
     *
     * @return array{job_id: string, download_token: string}
     */
    public function createEbookConvertJob(
        string $directEpubUrl,
        string $format,
        bool $useDyslexic,
        string $downloadName,
        string $sessionId,
    ): array {
        $jobId = 'conv_' . bin2hex(random_bytes(10));
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $now = time();

        $payload = [
            'direct_epub_url' => $directEpubUrl,
            'format' => $format,
            'use_dyslexic' => $useDyslexic,
        ];

        $stmt = $this->db->connection()->prepare(
            'INSERT INTO jobs (id, job_type, tool_key, status, progress, status_text, session_id, download_token_hash, payload_json, download_name, created_at)
             VALUES (:id, :type, :tool, :status, :progress, :stext, :sess, :thash, :payload, :dname, :now)'
        );
        $stmt->execute([
            ':id' => $jobId,
            ':type' => 'ebook_convert',
            ':tool' => $format,
            ':status' => 'pending',
            ':progress' => 5,
            ':stext' => 'Konvertálási feladat ütemezve...',
            ':sess' => $sessionId,
            ':thash' => $tokenHash,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ':dname' => $downloadName,
            ':now' => $now,
        ]);

        $this->trySpawnBackgroundWorker($jobId);

        return [
            'job_id' => $jobId,
            'download_token' => $rawToken,
        ];
    }

    /**
     * Létrehoz egy moduláris PDF feldolgozó háttérfeladatot, és megkísérli elindítani a CLI workert.
     *
     * @param array<string, list<string>> $uploadedSlots
     * @param array<string, mixed> $cleanParams
     * @return array{job_id: string, download_token: string}
     */
    public function createPdfToolJob(
        string $toolKey,
        array $uploadedSlots,
        array $cleanParams,
        string $downloadName,
        string $sessionId,
    ): array {
        $jobId = 'pdf_' . bin2hex(random_bytes(10));
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $now = time();

        $payload = [
            'tool_key' => $toolKey,
            'uploaded_slots' => $uploadedSlots,
            'params' => $cleanParams,
        ];

        $stmt = $this->db->connection()->prepare(
            'INSERT INTO jobs (id, job_type, tool_key, status, progress, status_text, session_id, download_token_hash, payload_json, download_name, created_at)
             VALUES (:id, :type, :tool, :status, :progress, :stext, :sess, :thash, :payload, :dname, :now)'
        );
        $stmt->execute([
            ':id' => $jobId,
            ':type' => 'pdf_tool',
            ':tool' => $toolKey,
            ':status' => 'pending',
            ':progress' => 10,
            ':stext' => 'PDF feldolgozás ütemezve...',
            ':sess' => $sessionId,
            ':thash' => $tokenHash,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ':dname' => $downloadName,
            ':now' => $now,
        ]);

        $this->trySpawnBackgroundWorker($jobId);

        return [
            'job_id' => $jobId,
            'download_token' => $rawToken,
        ];
    }

    /**
     * Lekérdezi a feladat állapotát, és szükség esetén (pl. dia_search lépésnél, vagy ha a megosztott tárhelyen
     * nem indult el háttér CLI worker) zárolásmentesen végrehajtja a következő feldolgozási lépést.
     *
     * @return array<string, mixed>|null
     */
    public function pollAndAdvanceJob(string $jobId, string $sessionId): ?array
    {
        $pdo = $this->db->connection();
        $stmt = $pdo->prepare('SELECT * FROM jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($job)) {
            return null;
        }

        if (!hash_equals((string) ($job['session_id'] ?? ''), $sessionId)) {
            throw new RuntimeException('Nincs jogosultságod ennek a feladatnak az állapotát lekérdezni.');
        }

        $type = (string) ($job['job_type'] ?? '');
        $status = (string) ($job['status'] ?? '');
        $createdAt = (int) ($job['created_at'] ?? 0);

        if ($type === 'dia_search' && in_array($status, ['pending', 'step_1_done'], true)) {
            $this->advanceSearchJobStep($job);
            $stmt->execute([':id' => $jobId]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC) ?: $job;
        } elseif ($status === 'pending' && (time() - $createdAt) >= 1) {
            // Tartalék végrehajtás olyan tárhelyeken, ahol a háttérbeli CLI & indítás nem engedélyezett
            $this->runJobSynchronously($jobId);
            $stmt->execute([':id' => $jobId]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC) ?: $job;
        }

        $response = [
            'id' => (string) $job['id'],
            'job_type' => (string) $job['job_type'],
            'tool_key' => $job['tool_key'],
            'status' => (string) $job['status'],
            'progress' => (int) ($job['progress'] ?? 0),
            'status_text' => (string) ($job['status_text'] ?? ''),
            'download_name' => $job['download_name'],
            'error_message' => $job['error_message'],
        ];

        if (($job['status'] ?? '') === 'completed' && !empty($job['result_data_json'])) {
            $response['data'] = json_decode((string) $job['result_data_json'], true);
        }

        return $response;
    }

    /**
     * Teljes szinkron végrehajtás (a bin/worker.php CLI munkás vagy az atomi fallback hívja).
     */
    public function runJobSynchronously(string $jobId): void
    {
        $pdo = $this->db->connection();

        // Atomi állapotfoglalás: megakadályozza, hogy két folyamat egyszerre dolgozza fel ugyanazt a feladatot
        $claim = $pdo->prepare(
            "UPDATE jobs SET status = 'processing', started_at = :now, progress = 15, status_text = 'Feldolgozás elindult...'
             WHERE id = :id AND status = 'pending'"
        );
        $claim->execute([
            ':now' => time(),
            ':id' => $jobId,
        ]);

        if ($claim->rowCount() === 0) {
            return;
        }

        $stmt = $pdo->prepare('SELECT * FROM jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($job)) {
            return;
        }

        $jobType = (string) ($job['job_type'] ?? '');
        $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }

        try {
            ignore_user_abort(true);
            @set_time_limit(600);

            if ($jobType === 'dia_search') {
                $query = (string) ($payload['query'] ?? '');
                $this->updateProgress($jobId, 40, 'Keresés a DIA katalógusban...');
                $results = $this->searchService->searchLiveAndCache($query);

                $done = $pdo->prepare(
                    "UPDATE jobs SET status = 'completed', progress = 100, status_text = 'Keresés kész!', result_data_json = :res, completed_at = :now WHERE id = :id"
                );
                $done->execute([
                    ':res' => json_encode($results, JSON_UNESCAPED_UNICODE),
                    ':now' => time(),
                    ':id' => $jobId,
                ]);
                return;
            }

            if ($jobType === 'ebook_convert') {
                $resultInternalFile = $this->converterService->downloadAndConvert(
                    (string) ($payload['direct_epub_url'] ?? ''),
                    (string) ($payload['format'] ?? 'epub'),
                    (bool) ($payload['use_dyslexic'] ?? false),
                    fn(int $pct, string $msg) => $this->updateProgress($jobId, $pct, $msg)
                );

                $done = $pdo->prepare(
                    "UPDATE jobs SET status = 'completed', progress = 100, status_text = 'E-könyv elkészült!', result_file = :rfile, completed_at = :now WHERE id = :id"
                );
                $done->execute([
                    ':rfile' => $resultInternalFile,
                    ':now' => time(),
                    ':id' => $jobId,
                ]);
                return;
            }

            if ($jobType === 'pdf_tool') {
                $toolKey = (string) ($payload['tool_key'] ?? '');
                /** @var array<string, list<string>> $uploadedSlots */
                $uploadedSlots = is_array($payload['uploaded_slots'] ?? null) ? $payload['uploaded_slots'] : [];
                /** @var array<string, mixed> $params */
                $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

                try {
                    $module = $this->moduleRegistry->get($toolKey);
                    if ($module === null) {
                        throw new RuntimeException('Ismeretlen PDF modul: ' . $toolKey);
                    }

                    $ext = strtolower(pathinfo((string) ($job['download_name'] ?? 'out.pdf'), PATHINFO_EXTENSION)) ?: 'pdf';
                    $internalOutName = 'pdf_out_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    $outputPath = $this->config->tempPath($internalOutName);

                    $module->execute(
                        $uploadedSlots,
                        $params,
                        $outputPath,
                        $this->pdfToolkit,
                        fn(int $pct, string $msg) => $this->updateProgress($jobId, $pct, $msg)
                    );

                    $done = $pdo->prepare(
                        "UPDATE jobs SET status = 'completed', progress = 100, status_text = 'PDF művelet sikeresen befejeződött!', result_file = :rfile, completed_at = :now WHERE id = :id"
                    );
                    $done->execute([
                        ':rfile' => $internalOutName,
                        ':now' => time(),
                        ':id' => $jobId,
                    ]);
                } finally {
                    $this->cleanupUploadedSlots($uploadedSlots);
                }
                return;
            }

            throw new RuntimeException('Nem támogatott háttérfeladat-típus: ' . $jobType);
        } catch (Throwable $e) {
            $this->logger->error('Háttérfeladat végrehajtási hiba', [
                'job_id' => $jobId,
                'type' => $jobType,
                'error' => $e->getMessage(),
            ]);

            $fail = $pdo->prepare(
                "UPDATE jobs SET status = 'error', status_text = 'Hiba történt', error_message = :err, completed_at = :now WHERE id = :id"
            );
            $fail->execute([
                ':err' => $e->getMessage(),
                ':now' => time(),
                ':id' => $jobId,
            ]);
        }
    }

    /**
     * Lépésekre bontott DIA katalógus-lekérdezés:
     * 1. lépés: Cím szerinti lekérdezés -> 55%
     * 2. lépés: Szerző szerinti lekérdezés + egyesítés + cache mentés -> 100%
     *
     * @param array<string, mixed> $job
     */
    private function advanceSearchJobStep(array $job): void
    {
        $jobId = (string) $job['id'];
        $currentStatus = (string) $job['status'];
        $pdo = $this->db->connection();

        $claim = $pdo->prepare(
            "UPDATE jobs SET status = 'processing', started_at = COALESCE(started_at, :now)
             WHERE id = :id AND status = :expected"
        );
        $claim->execute([
            ':now' => time(),
            ':id' => $jobId,
            ':expected' => $currentStatus,
        ]);

        if ($claim->rowCount() === 0) {
            return;
        }

        $payload = json_decode((string) ($job['payload_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }

        $query = (string) ($payload['query'] ?? '');

        try {
            if ($currentStatus === 'pending') {
                $titleResults = $this->searchService->fetchSingleCatalogMode($query, 'title');
                $payload['step'] = 1;
                $payload['partial_results'] = $titleResults;

                $upd = $pdo->prepare(
                    "UPDATE jobs SET status = 'step_1_done', progress = 55, status_text = 'Címek lekérdezve, szerzői katalógus vizsgálata...', payload_json = :payload WHERE id = :id"
                );
                $upd->execute([
                    ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    ':id' => $jobId,
                ]);
                return;
            }

            $titleResults = is_array($payload['partial_results'] ?? null) ? $payload['partial_results'] : [];
            $authorResults = $this->searchService->fetchSingleCatalogMode($query, 'author');
            $finalResults = $this->searchService->mergeUniqueBooks($titleResults, $authorResults);

            $this->searchService->saveCachedResults($query, $finalResults);

            $done = $pdo->prepare(
                "UPDATE jobs SET status = 'completed', progress = 100, status_text = 'Keresés befejezve!', payload_json = '{}', result_data_json = :res, completed_at = :now WHERE id = :id"
            );
            $done->execute([
                ':res' => json_encode($finalResults, JSON_UNESCAPED_UNICODE),
                ':now' => time(),
                ':id' => $jobId,
            ]);
        } catch (Throwable $e) {
            $this->logger->error('Lépéses DIA keresési hiba', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            $fail = $pdo->prepare(
                "UPDATE jobs SET status = 'error', error_message = :err, completed_at = :now WHERE id = :id"
            );
            $fail->execute([
                ':err' => 'Hiba a DIA katalógus elérésekor: ' . $e->getMessage(),
                ':now' => time(),
                ':id' => $jobId,
            ]);
        }
    }

    private function updateProgress(string $jobId, int $progress, string $statusText): void
    {
        $clamped = max(0, min(99, $progress));
        $stmt = $this->db->connection()->prepare(
            'UPDATE jobs SET progress = :prog, status_text = :stext WHERE id = :id'
        );
        $stmt->execute([
            ':prog' => $clamped,
            ':stext' => mb_substr($statusText, 0, 250, 'UTF-8'),
            ':id' => $jobId,
        ]);
    }

    private function trySpawnBackgroundWorker(string $jobId): void
    {
        if (!function_exists('exec')) {
            return;
        }

        $workerScript = $this->config->projectRoot . '/bin/worker.php';
        if (!is_file($workerScript)) {
            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = sprintf('start /B "" %s %s %s > NUL 2>&1', escapeshellarg($this->config->phpBin), escapeshellarg($workerScript), escapeshellarg($jobId));
            @pclose(@popen($cmd, 'r'));
            return;
        }

        $cmd = sprintf(
            '%s %s %s > /dev/null 2>&1 &',
            escapeshellcmd($this->config->phpBin),
            escapeshellarg($workerScript),
            escapeshellarg($jobId)
        );

        $this->logger->debug('Háttér CLI worker indítása', ['job_id' => $jobId]);
        @exec($cmd);
    }

    /**
     * @param array<string, list<string>> $uploadedSlots
     */
    private function cleanupUploadedSlots(array $uploadedSlots): void
    {
        foreach ($uploadedSlots as $files) {
            foreach ($files as $path) {
                if (is_string($path) && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }
}