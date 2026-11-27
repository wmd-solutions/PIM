<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Http/ApiController.php
 * Funkció: Minden /api/... REST végpont kiszolgálása (JSON válaszok, 202 Accepted aszinkron jobok, CSRF + Admin védelem).
 */

namespace App\Http;

use App\Config\AppConfig;
use App\Config\Translations;
use App\Database\DatabaseManager;
use App\Jobs\JobManager;
use App\Logging\DebugLogger;
use App\Modules\ModuleRegistry;
use App\Security\SecurityManager;
use App\Services\DiaSearchService;
use App\Services\EbookConverterService;
use App\Services\GarbageCollectorService;
use App\Services\PdfToolkitService;
use finfo;
use RuntimeException;
use Throwable;

final class ApiController
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly DatabaseManager $db,
        private readonly SecurityManager $security,
        private readonly DebugLogger $logger,
        private readonly DiaSearchService $searchService,
        private readonly EbookConverterService $converterService,
        private readonly PdfToolkitService $pdfToolkit,
        private readonly ModuleRegistry $moduleRegistry,
        private readonly JobManager $jobManager,
        private readonly GarbageCollectorService $garbageCollector,
    ) {
    }

    /**
     * Irányítja az /api/... kéréseket a HTTP metódus és az útvonal alapján.
     */
    public function dispatch(string $method, string $routePath): never
    {
        match (true) {
            $method === 'POST' && $routePath === '/api/search' => $this->handleSearch(),
            $method === 'POST' && $routePath === '/api/convert' => $this->handleConvert(),
            $method === 'POST' && $routePath === '/api/pdf/upload-batch' => $this->handlePdfBatchUpload(),
            $method === 'POST' && $routePath === '/api/pdf/execute' => $this->handlePdfExecute(),
            $method === 'GET' && $routePath === '/api/jobs/status' => $this->handleJobStatus(),
            $method === 'POST' && $routePath === '/api/admin/diagnostics' => $this->handleAdminDiagnostics(),
            $method === 'POST' && $routePath === '/api/admin/cleanup' => $this->handleAdminCleanup(),
            default => $this->jsonResponse(404, [
                'status' => 'error',
                'message' => 'Ismeretlen API végpont: ' . $routePath,
            ]),
        };
    }

    /**
     * POST /api/search
     * Gyorsítótár találatnál azonnali 200 OK, élő lekérésnél 202 Accepted + lépéses aszinkron feladat.
     */
    private function handleSearch(): never
    {
        $this->assertCsrf();
        $body = $this->readRequestData();

        if (!$this->security->verifyRecaptcha((string) ($body['recaptcha_token'] ?? ''), 'search')) {
            $this->jsonResponse(403, ['status' => 'error', 'message' => Translations::get('err_recaptcha')]);
        }

        $query = trim((string) ($body['query'] ?? ''));
        if (mb_strlen($query, 'UTF-8') < 3) {
            $this->jsonResponse(400, ['status' => 'error', 'message' => Translations::get('search_error_min_chars')]);
        }

        $sessionId = $this->security->getSessionId();
        $this->security->releaseSessionLock();

        $cached = $this->searchService->getCachedResults($query);
        if ($cached !== null) {
            $this->jsonResponse(200, [
                'status' => 'completed',
                'cached' => true,
                'data' => $cached,
            ]);
        }

        $created = $this->jobManager->createSearchJob($query, $sessionId);
        $this->jsonResponse(202, [
            'status' => 'accepted',
            'cached' => false,
            'job_id' => $created['job_id'],
            'message' => Translations::get('search_loading'),
        ]);
    }

    /**
     * POST /api/convert
     * Tiszta EPUB kérésnél azonnali direkt link (200 OK), konvertálás vagy OpenDyslexic esetén 202 Accepted.
     */
    private function handleConvert(): never
    {
        $this->assertCsrf();
        $body = $this->readRequestData();

        if (!$this->security->verifyRecaptcha((string) ($body['recaptcha_token'] ?? ''), 'generate')) {
            $this->jsonResponse(403, ['status' => 'error', 'message' => Translations::get('err_recaptcha')]);
        }

        $readerUrl = trim((string) ($body['reader_url'] ?? ''));
        $format = strtolower(trim((string) ($body['format'] ?? 'epub')));
        $useDyslexic = filter_var($body['use_opendyslexic'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!in_array($format, EbookConverterService::SUPPORTED_FORMATS, true)) {
            $this->jsonResponse(400, ['status' => 'error', 'message' => 'Érvénytelen kimeneti formátum.']);
        }

        try {
            $parsed = $this->converterService->parseReaderUrl($readerUrl, $useDyslexic);
        } catch (RuntimeException $e) {
            $this->jsonResponse(400, ['status' => 'error', 'message' => $e->getMessage()]);
        }

        $downloadName = $parsed['filename_base'] . '.' . $format;

        // Ha nincs szükség szerveroldali Calibre futtatásra, azonnal visszaadjuk a nyilvános PIM EPUB linket
        if ($format === 'epub' && !$useDyslexic) {
            $this->jsonResponse(200, [
                'status' => 'ready',
                'direct_url' => $parsed['direct_epub_url'],
                'download_name' => $downloadName,
            ]);
        }

        $sessionId = $this->security->getSessionId();
        $this->security->releaseSessionLock();

        $job = $this->jobManager->createEbookConvertJob(
            $parsed['direct_epub_url'],
            $format,
            $useDyslexic,
            $downloadName,
            $sessionId
        );

        $this->jsonResponse(202, [
            'status' => 'accepted',
            'job_id' => $job['job_id'],
            'download_token' => $job['download_token'],
            'download_name' => $downloadName,
        ]);
    }

    /**
     * POST /api/pdf/upload-batch
     * Csoportos részfeltöltések (chunked upload) fogadása és validálása max_file_uploads korlát megkerüléséhez.
     */
    private function handlePdfBatchUpload(): never
    {
        $this->assertCsrf();

        if (!$this->security->verifyRecaptcha((string) ($_POST['recaptcha_token'] ?? ''), 'pdf_tool')) {
            $this->jsonResponse(403, ['status' => 'error', 'message' => Translations::get('err_recaptcha')]);
        }

        $this->security->releaseSessionLock();

        try {
            $savedTokens = $this->receiveUploadedPdfArray('pdf_files', 1, 30);
        } catch (RuntimeException $e) {
            $this->jsonResponse(400, ['status' => 'error', 'message' => $e->getMessage()]);
        }

        $this->jsonResponse(200, [
            'status' => 'success',
            'uploaded_tokens' => $savedTokens,
        ]);
    }

    /**
     * POST /api/pdf/execute
     * Drop-in PDF modul paramétereinek és fájljainak validálása, majd aszinkron 202 Accepted feladat indítása.
     */
    private function handlePdfExecute(): never
    {
        $this->assertCsrf();

        $toolKey = trim((string) ($_POST['tool_key'] ?? ''));
        if (!$this->security->verifyRecaptcha((string) ($_POST['recaptcha_token'] ?? ''), 'pdf_tool')) {
            $this->jsonResponse(403, ['status' => 'error', 'message' => Translations::get('err_recaptcha')]);
        }

        $module = $this->moduleRegistry->get($toolKey);
        if ($module === null) {
            $this->jsonResponse(400, ['status' => 'error', 'message' => 'Ismeretlen PDF eszközmodul: ' . $toolKey]);
        }

        if (!$module->isAvailable($this->pdfToolkit)) {
            $this->jsonResponse(503, [
                'status' => 'error',
                'message' => $module->getUnavailableReason($this->pdfToolkit) ?? 'A modul jelenleg nem érhető el.',
            ]);
        }

        $sessionId = $this->security->getSessionId();
        $this->security->releaseSessionLock();

        $schema = $module->getClientSchema($this->pdfToolkit);
        /** @var array<string, list<string>> $uploadedSlots */
        $uploadedSlots = [];

        try {
            if (!empty($schema['chunked_upload']) && !empty($_POST['pre_uploaded_tokens'])) {
                $tokens = json_decode((string) $_POST['pre_uploaded_tokens'], true);
                if (!is_array($tokens)) {
                    throw new RuntimeException('Érvénytelen előfeltöltött fájllista.');
                }
                $uploadedSlots['files'] = $this->resolvePreUploadedTokens($tokens);
            } else {
                foreach (($schema['slots'] ?? []) as $slotDef) {
                    $slotName = (string) ($slotDef['name'] ?? 'files');
                    $min = (int) ($slotDef['min_files'] ?? 1);
                    $max = (int) ($slotDef['max_files'] ?? 1);
                    $tokens = $this->receiveUploadedPdfArray('slot_' . $slotName, $min, $max);
                    $uploadedSlots[$slotName] = $this->resolvePreUploadedTokens($tokens);
                }
            }

            $rawParamsJson = (string) ($_POST['params_json'] ?? '{}');
            $rawParams = json_decode($rawParamsJson, true);
            if (!is_array($rawParams)) {
                $rawParams = [];
            }

            $prepared = $module->validateAndPrepare($uploadedSlots, $rawParams);
            $downloadName = sprintf('PDF_%s_%s.%s', ucfirst($toolKey), date('Ymd_His'), $prepared['output_ext']);

            $job = $this->jobManager->createPdfToolJob(
                $toolKey,
                $uploadedSlots,
                $prepared['clean_params'],
                $downloadName,
                $sessionId
            );

            $this->jsonResponse(202, [
                'status' => 'accepted',
                'job_id' => $job['job_id'],
                'download_token' => $job['download_token'],
                'download_name' => $downloadName,
            ]);
        } catch (Throwable $e) {
            // Hiba esetén azonnal eltakarítjuk a már lemezre mentett ideiglenes feltöltéseket
            foreach ($uploadedSlots as $paths) {
                foreach ($paths as $p) {
                    if (is_file($p)) {
                        @unlink($p);
                    }
                }
            }
            $this->jsonResponse(400, ['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    /**
     * GET /api/jobs/status?job_id=...
     * Feloldja a session zárolást, előrelépteti a feladatot (ha szükséges), és visszaadja az állapotot.
     */
    private function handleJobStatus(): never
    {
        $rawId = (string) ($_GET['job_id'] ?? '');
        $jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $rawId) ?? '';

        if ($jobId === '') {
            $this->jsonResponse(400, ['status' => 'error', 'message' => 'Hiányzó job_id paraméter.']);
        }

        $sessionId = $this->security->getSessionId();
        $this->security->releaseSessionLock();

        try {
            $jobState = $this->jobManager->pollAndAdvanceJob($jobId, $sessionId);
        } catch (RuntimeException $e) {
            $this->jsonResponse(403, ['status' => 'error', 'message' => $e->getMessage()]);
        }

        if ($jobState === null) {
            $this->jsonResponse(404, ['status' => 'error', 'message' => 'A keresett feladat nem található.']);
        }

        $this->jsonResponse(200, $jobState);
    }

    /**
     * POST /api/admin/diagnostics
     * Kizárólag X-CSRF-Token + X-Admin-Password fejléccel érhető el (brute-force zárolással védve).
     */
    private function handleAdminDiagnostics(): never
    {
        $auth = $this->security->authorizeAdminAction();
        if (!$auth['ok']) {
            $this->jsonResponse($auth['status_code'], ['status' => 'error', 'message' => $auth['message']]);
        }

        $this->security->releaseSessionLock();
        $diag = $this->garbageCollector->collectDiagnostics($this->converterService, $this->pdfToolkit);

        $this->jsonResponse(200, [
            'status' => 'success',
            'diagnostics' => $diag,
        ]);
    }

    /**
     * POST /api/admin/cleanup
     * Destruktív karbantartó művelet (lejárt / összes temp fájl törlése, cache ürítése, vagy install.php törlése).
     */
    private function handleAdminCleanup(): never
    {
        $auth = $this->security->authorizeAdminAction();
        if (!$auth['ok']) {
            $this->jsonResponse($auth['status_code'], ['status' => 'error', 'message' => $auth['message']]);
        }

        $body = $this->readRequestData();
        $target = (string) ($body['target'] ?? 'expired');
        $this->security->releaseSessionLock();

        if ($target === 'search_cache') {
            $removed = $this->garbageCollector->purgeSearchCache();
            $this->db->logAuditEvent('admin_purge_search_cache', ['removed' => $removed]);
            $this->jsonResponse(200, [
                'status' => 'success',
                'message' => sprintf('A keresési gyorsítótár ürítve (%d bejegyzés törölve).', $removed),
            ]);
        }

        if ($target === 'delete_installer') {
            $installerFile = $this->config->projectRoot . '/install.php';
            if (is_file($installerFile) && !@unlink($installerFile)) {
                $this->jsonResponse(500, [
                    'status' => 'error',
                    'message' => 'Nem sikerült törölni az install.php fájlt (ellenőrizd a jogosultságokat).',
                ]);
            }
            $this->db->logAuditEvent('admin_delete_installer');
            $this->jsonResponse(200, [
                'status' => 'success',
                'message' => 'Az install.php telepítőfájl véglegesen eltávolítva a szerverről!',
            ]);
        }

        $purgeAll = ($target === 'all_temp');
        $result = $this->garbageCollector->cleanUp($purgeAll);
        $this->db->logAuditEvent('admin_cleanup_storage', ['purge_all' => $purgeAll] + $result);

        $this->jsonResponse(200, [
            'status' => 'success',
            'message' => sprintf(
                'Takarítás kész: %d ideiglenes fájl, %d feladat és %d lejárt cache rekord törölve.',
                $result['deleted_files'],
                $result['deleted_jobs'],
                $result['deleted_cache']
            ),
            'stats' => $result,
        ]);
    }

    /**
     * Fogad egy tömbnyi PDF feltöltést, ellenőrzi a MIME típust és a %PDF- mágikus fejlécet,
     * majd visszaadja a generált belső fájlneveket (nem abszolút szerverútvonalat!).
     *
     * @return list<string>
     */
    private function receiveUploadedPdfArray(string $fieldName, int $minCount, int $maxCount): array
    {
        if (!isset($_FILES[$fieldName])) {
            throw new RuntimeException('Nem érkezett feltöltött PDF fájl (' . $fieldName . ').');
        }

        $files = $_FILES[$fieldName];
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        $tmpNames = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
        $errors = is_array($files['error']) ? $files['error'] : [$files['error']];

        $count = count($names);
        if ($count < $minCount) {
            throw new RuntimeException(sprintf('Ehhez a művelethez legalább %d PDF fájl szükséges!', $minCount));
        }
        if ($count > $maxCount) {
            throw new RuntimeException(sprintf('Egy kérésben legfeljebb %d fájl küldhető!', $maxCount));
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $savedNames = [];

        try {
            for ($i = 0; $i < $count; $i++) {
                $err = (int) ($errors[$i] ?? UPLOAD_ERR_NO_FILE);
                $origName = basename((string) ($names[$i] ?? 'ismeretlen.pdf'));

                if ($err !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Fájlfeltöltési hiba történt: ' . $origName);
                }

                $tmpPath = (string) ($tmpNames[$i] ?? '');
                if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                    throw new RuntimeException('Érvénytelen ideiglenes feltöltés: ' . $origName);
                }

                $mime = (string) $finfo->file($tmpPath);
                $fp = @fopen($tmpPath, 'rb');
                $header = $fp !== false ? (string) fread($fp, 5) : '';
                if ($fp !== false) {
                    fclose($fp);
                }

                if ($mime !== 'application/pdf' && !str_starts_with($header, '%PDF-')) {
                    throw new RuntimeException('A kiválasztott fájl nem érvényes PDF dokumentum: ' . $origName);
                }

                $safeInternal = 'upl_' . bin2hex(random_bytes(10)) . '.pdf';
                $destPath = $this->config->uploadsPath($safeInternal);

                if (!move_uploaded_file($tmpPath, $destPath)) {
                    throw new RuntimeException('Nem sikerült menteni a feltöltött fájlt a szerveren.');
                }

                $savedNames[] = $safeInternal;
            }
        } catch (Throwable $e) {
            foreach ($savedNames as $saved) {
                $p = $this->config->uploadsPath($saved);
                if (is_file($p)) {
                    @unlink($p);
                }
            }
            throw $e;
        }

        return $savedNames;
    }

    /**
     * Feloldja és Path-Traversal ellen védi az előfeltöltött tokenekhez tartozó fájlokat.
     *
     * @param array<int, mixed> $tokens
     * @return list<string>
     */
    private function resolvePreUploadedTokens(array $tokens): array
    {
        if (count($tokens) > AppConfig::MAX_MERGE_FILES) {
            throw new RuntimeException('Biztonsági korlát: legfeljebb ' . AppConfig::MAX_MERGE_FILES . ' fájl adható meg!');
        }

        $uploadsRoot = realpath($this->config->uploadsPath());
        if ($uploadsRoot === false) {
            throw new RuntimeException('Az átmeneti feltöltési mappa nem érhető el.');
        }
        $normalizedRoot = rtrim(str_replace('\\', '/', $uploadsRoot), '/') . '/';

        $resolved = [];
        foreach ($tokens as $tok) {
            $cleanFile = basename((string) $tok);
            if (preg_match('/^upl_[a-f0-9]{20}\.pdf$/', $cleanFile) !== 1) {
                throw new RuntimeException('Érvénytelen feltöltési fájl-azonosító.');
            }

            $candidate = $this->config->uploadsPath($cleanFile);
            $real = realpath($candidate);
            if ($real === false || !is_file($real)) {
                throw new RuntimeException('Az egyik feltöltött PDF fájl már nem található (lejárt). Kérlek, töltsd fel újra!');
            }

            $normalizedReal = str_replace('\\', '/', $real);
            if (!str_starts_with($normalizedReal, $normalizedRoot)) {
                throw new RuntimeException('Biztonsági hiba: érvénytelen fájlútvonal.');
            }

            $resolved[] = $real;
        }

        return $resolved;
    }

    private function assertCsrf(): void
    {
        if (!$this->security->verifyCsrfFromRequest()) {
            $this->jsonResponse(403, [
                'status' => 'error',
                'message' => Translations::get('err_csrf'),
            ]);
        }
    }

    /**
     * Kiolvassa a JSON törzset vagy a klasszikus POST mezőket.
     *
     * @return array<string, mixed>
     */
    private function readRequestData(): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $raw = (string) file_get_contents('php://input');
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return $_POST;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(int $statusCode, array $payload): never
    {
        if (!headers_sent()) {
            SecurityManager::applySecurityHeaders();
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }

        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit(0);
    }
}