<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Services/DownloadService.php
 * Funkció: 3 rétegű biztonsági fájlkiszolgálás (SHA-256 token + munkamenet-azonosítás + azonnali fizikai önmegsemmisítés).
 */

namespace App\Services;

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Logging\DebugLogger;
use App\Security\SecurityManager;
use PDO;

final class DownloadService
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly DatabaseManager $db,
        private readonly SecurityManager $security,
        private readonly DebugLogger $logger,
    ) {
    }

    /**
     * Kezeli a GET /download?job_id=...&token=... kérést.
     */
    public function handleDownloadRequest(): never
    {
        $rawJobId = (string) ($_GET['job_id'] ?? '');
        $jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $rawJobId) ?? '';
        $token = trim((string) ($_GET['token'] ?? ''));

        if ($jobId === '' || $token === '') {
            $this->renderErrorPage(
                400,
                'Érvénytelen letöltési hivatkozás',
                'A letöltési link hiányos vagy hibás formátumú. Kérlek, indíts új műveletet a főoldalon!'
            );
        }

        $pdo = $this->db->connection();
        $stmt = $pdo->prepare('SELECT * FROM jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($job) || ($job['status'] ?? '') === 'downloaded') {
            $this->renderErrorPage(
                404,
                'A fájl már nem érhető el',
                'Ezt a dokumentumot már letöltötted (vagy lejárt az érvényessége). Biztonsági okokból minden generált fájl az első letöltés után azonnal és véglegesen törlődik a szerverről.'
            );
        }

        // 1. RÉTEG: Kriptográfiai SHA-256 token ellenőrzés
        $expectedHash = (string) ($job['download_token_hash'] ?? '');
        $providedHash = hash('sha256', $token);
        if ($expectedHash === '' || !hash_equals($expectedHash, $providedHash)) {
            $this->logger->warning('Érvénytelen letöltési token kísérlet', ['job_id' => $jobId]);
            $this->renderErrorPage(
                403,
                'Biztonsági hiba — Érvénytelen token',
                'A megadott biztonsági token nem egyezik. A fájlhoz való hozzáférés megtagadva.'
            );
        }

        // 2. RÉTEG: Munkamenet (Session ID) egyezőség ellenőrzése
        $currentSessionId = $this->security->getSessionId();
        $ownerSessionId = (string) ($job['session_id'] ?? '');
        if ($ownerSessionId === '' || !hash_equals($ownerSessionId, $currentSessionId)) {
            $this->logger->warning('Eltérő munkamenetből indított letöltési kísérlet', ['job_id' => $jobId]);
            $this->renderErrorPage(
                403,
                'Hozzáférés megtagadva',
                'Ezt a fájlt szigorú adatvédelmi okokból kizárólag abból a böngészőből és munkamenetből töltheted le, amellyel a feldolgozást elindítottad.'
            );
        }

        // Session zárolás feloldása a nagy fájl streamelése előtt
        $this->security->releaseSessionLock();

        $internalFile = basename((string) ($job['result_file'] ?? ''));
        $filePath = $this->config->tempPath($internalFile);

        if ($internalFile === '' || !is_file($filePath)) {
            $delStmt = $pdo->prepare('DELETE FROM jobs WHERE id = :id');
            $delStmt->execute([':id' => $jobId]);

            $this->renderErrorPage(
                404,
                'A fizikai fájl nem található',
                'A feladat állapota kész, de a kimeneti fájl már eltávolításra került az ideiglenes tárolóból.'
            );
        }

        $downloadName = trim((string) ($job['download_name'] ?? 'dokumentum.pdf'));
        $safeAsciiName = preg_replace('/[^\x20-\x7E]/', '_', str_replace(['"', '\\', '/'], '_', $downloadName)) ?: 'dokumentum';
        $encodedUtf8Name = rawurlencode($downloadName);
        $fileSize = (int) filesize($filePath);

        ignore_user_abort(true);

        if (!headers_sent()) {
            SecurityManager::applySecurityHeaders();
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header(sprintf('Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s', $safeAsciiName, $encodedUtf8Name));
            header('Content-Length: ' . $fileSize);
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        readfile($filePath);

        // 3. RÉTEG: Önmegsemmisítés — fizikai fájl és job rekord azonnali törlése
        @unlink($filePath);
        $deleteStmt = $pdo->prepare('DELETE FROM jobs WHERE id = :id');
        $deleteStmt->execute([':id' => $jobId]);

        $this->logger->info('Fájl kiszolgálva és önmegsemmisítéssel törölve', [
            'job_id' => $jobId,
            'download_name' => $downloadName,
            'bytes' => $fileSize,
        ]);

        exit(0);
    }

    /**
     * Reszponzív, sötét/világos témát támogató Tailwind v3 hibaoldal megjelenítése.
     */
    private function renderErrorPage(int $statusCode, string $title, string $message): never
    {
        if (!headers_sent()) {
            SecurityManager::applySecurityHeaders();
            http_response_code($statusCode);
            header('Content-Type: text/html; charset=utf-8');
        }

        $homeUrl = htmlspecialchars($this->config->basePath !== '' ? $this->config->basePath . '/' : '/', ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $iconClass = $statusCode === 404 ? 'fa-file-circle-xmark text-amber-500' : 'fa-shield-halved text-rose-500';

        echo <<<HTML
<!DOCTYPE html>
<html lang="hu" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$safeTitle}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <script>
        if (localStorage.getItem('pim_theme') === 'light') {
            document.documentElement.classList.remove('dark');
        }
    </script>
</head>
<body class="min-h-[100dvh] bg-slate-100 dark:bg-slate-950 text-slate-800 dark:text-slate-100 flex items-center justify-center p-6">
    <div class="max-w-md w-full bg-white/90 dark:bg-slate-900/90 backdrop-blur-xl border border-slate-200 dark:border-slate-800 rounded-3xl shadow-2xl p-8 text-center">
        <div class="w-20 h-20 mx-auto mb-6 rounded-2xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
            <i class="fa-solid {$iconClass} text-4xl"></i>
        </div>
        <span class="inline-block px-3 py-1 rounded-full text-xs font-semibold bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400 mb-3">
            HTTP {$statusCode}
        </span>
        <h1 class="text-2xl font-bold mb-3">{$safeTitle}</h1>
        <p class="text-sm text-slate-600 dark:text-slate-400 leading-relaxed mb-8">{$safeMsg}</p>
        <a href="{$homeUrl}" class="inline-flex items-center justify-center gap-2 w-full py-3.5 px-6 rounded-2xl bg-indigo-600 hover:bg-indigo-500 text-white font-semibold shadow-lg shadow-indigo-500/25 transition">
            <i class="fa-solid fa-arrow-left"></i>
            <span>Vissza az alkalmazáshoz</span>
        </a>
    </div>
</body>
</html>
HTML;
        exit(0);
    }
}