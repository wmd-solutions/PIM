<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: install.php
 * Funkció: Webes telepítő varázsló (követelményteszt, SQLite/MySQL tesztelő, Argon2ID jelszó, környezet-reset és önmegsemmisítés).
 */

@header_remove('X-Powered-By');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$earlyErrorHandled = false;
register_shutdown_function(static function () use (&$earlyErrorHandled): void {
    if ($earlyErrorHandled) {
        return;
    }
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }
        $safeFile = htmlspecialchars(basename((string) $err['file']), ENT_QUOTES, 'UTF-8');
        $safeLine = (int) $err['line'];
        $safeMsg = htmlspecialchars((string) $err['message'], ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Telepítő indítási hiba</title></head>'
            . '<body style="font-family:system-ui,sans-serif;background:#0f172a;color:#f8fafc;padding:2rem;">'
            . '<div style="max-width:620px;margin:3rem auto;padding:2rem;background:#1e293b;border-radius:1rem;border:1px solid #334155;">'
            . '<h2 style="color:#fda4af;margin-top:0;">Indítási hiba lépett fel</h2>'
            . '<p style="color:#cbd5e1;line-height:1.6;">Fájl: <code>' . $safeFile . '</code> (sor: ' . $safeLine . ')</p>'
            . '<pre style="background:#0f172a;padding:1rem;border-radius:0.5rem;overflow-x:auto;color:#fcd34d;font-size:0.85rem;">' . $safeMsg . '</pre>'
            . '</div></body></html>';
    }
});

if (PHP_VERSION_ID < 80300) {
    $earlyErrorHandled = true;
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Telepítő — PHP környezet</title></head><body style="font-family:system-ui,sans-serif;background:#0f172a;color:#f8fafc;padding:2rem;text-align:center;"><div style="max-width:540px;margin:4rem auto;padding:2rem;background:#1e293b;border-radius:1rem;border:1px solid #334155;"><h2 style="color:#fda4af;margin-top:0;">Nem megfelelő PHP futtatókörnyezet</h2><p style="color:#cbd5e1;">A telepítő elindításához állítsd át a domain PHP verzióját <strong>PHP 8.5</strong>-re a tárhelykezelőben (ispmanager)!</p></div></body></html>');
}

$projectRoot = __DIR__;
$vendorAutoload = $projectRoot . '/vendor/autoload.php';

if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

// Mindig regisztráljuk a beépített PSR-4 betöltőt (akkor is, ha van régi vendor/autoload.php!), Linux kis-/nagybetű tartalékkal
spl_autoload_register(static function (string $class) use ($projectRoot): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $exactFile = $projectRoot . '/src/' . $relative . '.php';
    if (is_file($exactFile)) {
        require_once $exactFile;
        return;
    }

    // Linux kis-/nagybetű érzéketlen feloldás a src/ mappán belül
    $segments = explode('/', $relative . '.php');
    $currentPath = $projectRoot . '/src';
    foreach ($segments as $segment) {
        if (!is_dir($currentPath)) {
            $currentPath = '';
            break;
        }
        $entries = @scandir($currentPath);
        if (!is_array($entries)) {
            $currentPath = '';
            break;
        }
        $matched = null;
        foreach ($entries as $entry) {
            if (strcasecmp($entry, $segment) === 0) {
                $matched = $currentPath . '/' . $entry;
                break;
            }
        }
        if ($matched === null) {
            $currentPath = '';
            break;
        }
        $currentPath = $matched;
    }

    if ($currentPath !== '' && is_file($currentPath)) {
        require_once $currentPath;
        return;
    }

    // Lapos feltöltés tartalék ellenőrzése
    $baseFile = basename($relative) . '.php';
    foreach ([$projectRoot . '/src/' . $baseFile, $projectRoot . '/' . $baseFile] as $flatCandidate) {
        if (is_file($flatCandidate)) {
            require_once $flatCandidate;
            return;
        }
    }
});

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Installer\SetupWizardManager;
use App\Logging\DebugLogger;
use App\Security\SecurityManager;

$requiredCoreClasses = [
    AppConfig::class => 'src/Config/AppConfig.php',
    DebugLogger::class => 'src/Logging/DebugLogger.php',
    DatabaseManager::class => 'src/Database/DatabaseManager.php',
    SecurityManager::class => 'src/Security/SecurityManager.php',
    SetupWizardManager::class => 'src/Installer/SetupWizardManager.php',
];
$missingFiles = [];
foreach ($requiredCoreClasses as $fqcn => $expectedRelPath) {
    if (!class_exists($fqcn) && !interface_exists($fqcn)) {
        $missingFiles[] = $expectedRelPath;
    }
}
if ($missingFiles !== []) {
    $earlyErrorHandled = true;
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $listHtml = implode('', array_map(
        static fn(string $p): string => '<li style="margin-bottom:0.35rem;"><code>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</code></li>',
        $missingFiles
    ));
    exit('<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Hiányzó rendszerfájlok</title></head>'
        . '<body style="font-family:system-ui,sans-serif;background:#0f172a;color:#f8fafc;padding:2rem;">'
        . '<div style="max-width:640px;margin:3rem auto;padding:2rem;background:#1e293b;border-radius:1rem;border:1px solid #334155;">'
        . '<h2 style="color:#fda4af;margin-top:0;">Hiányzó vagy rossz helyre töltött rendszerfájlok</h2>'
        . '<p style="color:#cbd5e1;line-height:1.6;">Az alábbi fájlok nem találhatók a szerveren a <code>/tools/pim/</code> mappán belül:</p>'
        . '<ul style="color:#fcd34d;line-height:1.6;">' . $listHtml . '</ul>'
        . '</div></body></html>');
}

SecurityManager::applySecurityHeaders();

$basePath = AppConfig::detectBasePath();
$isInstalled = AppConfig::isInstalled($projectRoot);
$config = AppConfig::load($projectRoot, $basePath);
$logger = new DebugLogger($config->logsPath());
$earlyErrorHandled = true;
$logger->registerGlobalHandlers(false);

$db = $isInstalled ? new DatabaseManager($config, $logger) : null;
$security = new SecurityManager($config, $logger, $db);
$security->startHardenedSession();
$csrfToken = $security->getCsrfToken();

$wizard = new SetupWizardManager($projectRoot);
$installerUrl = ($basePath !== '' ? $basePath : '') . '/install.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_GET['installer_action'])) {
    header('Content-Type: application/json; charset=utf-8');

    if (!$security->verifyCsrfFromRequest()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Érvénytelen CSRF token. Frissítsd az oldalt!'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $rawBody = (string) file_get_contents('php://input');
    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $action = (string) $_GET['installer_action'];

    if ($action === 'test_db') {
        $driver = ((string) ($payload['db_driver'] ?? 'sqlite')) === 'mysql' ? 'mysql' : 'sqlite';
        $result = DatabaseManager::testConnection([
            'driver' => $driver,
            'sqlite_path' => $projectRoot . '/storage/database/app.sqlite',
            'host' => trim((string) ($payload['mysql_host'] ?? '127.0.0.1')),
            'port' => max(1, (int) ($payload['mysql_port'] ?? 3306)),
            'database' => trim((string) ($payload['mysql_database'] ?? '')),
            'username' => trim((string) ($payload['mysql_username'] ?? '')),
            'password' => (string) ($payload['mysql_password'] ?? ''),
        ]);

        http_response_code($result['ok'] ? 200 : 400);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'install') {
        try {
            $wizard->performInstallation($payload);
            echo json_encode([
                'ok' => true,
                'message' => 'A telepítés sikeresen befejeződött!',
                'redirect' => $installerUrl,
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    if ($action === 'reset_env' || $action === 'self_destruct') {
        if (!$isInstalled) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'Az alkalmazás még nincs telepítve.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $auth = $security->authorizeAdminAction();
        if (!$auth['ok']) {
            http_response_code($auth['status_code']);
            echo json_encode(['ok' => false, 'message' => $auth['message']], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'reset_env') {
            $db?->logAuditEvent('installer_environment_reset');
            $wizard->resetEnvironment();
            echo json_encode([
                'ok' => true,
                'message' => 'Környezet sikeresen visszaállítva! Most újratelepítheted a rendszert.',
                'redirect' => $installerUrl,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $db?->logAuditEvent('installer_self_destruct');
        if (!@unlink(__FILE__)) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'message' => 'Nem sikerült törölni az install.php fájlt a lemezről.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'message' => 'Az install.php önmegsemmisítése sikeres! Átirányítás a főalkalmazásba...',
            'redirect' => ($basePath !== '' ? $basePath . '/' : '/'),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Ismeretlen telepítő művelet.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$envReport = $wizard->runEnvironmentChecks();
$appHomeUrl = $basePath !== '' ? $basePath . '/' : '/';
$e = static fn(mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="hu" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= $e($csrfToken) ?>">
    <title>Telepítő Varázsló — PIM / DIA Könyv Letöltő &amp; PDF Stúdió</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
</head>
<body class="min-h-[100dvh] bg-gradient-to-br from-slate-950 via-indigo-950/60 to-slate-950 text-slate-100 p-4 sm:p-8 flex items-center justify-center">

<div id="toastArea" class="fixed top-4 right-4 z-50 flex flex-col gap-2 max-w-sm w-full pointer-events-none"></div>

<div class="max-w-3xl w-full bg-slate-900/85 backdrop-blur-xl border border-slate-800 rounded-3xl shadow-2xl overflow-hidden">
    <div class="bg-gradient-to-r from-indigo-600 via-violet-600 to-fuchsia-600 px-6 py-6 sm:px-8 flex items-center justify-between">
        <div>
            <div class="inline-flex items-center gap-2 text-xs font-semibold uppercase tracking-wider bg-white/15 px-3 py-1 rounded-full mb-2">
                <i class="fa-solid fa-wand-magic-sparkles"></i>
                <span>Rendszertelepítő és Védelmi Központ</span>
            </div>
            <h1 class="text-xl sm:text-2xl font-bold text-white">PIM / DIA Könyv Letöltő &amp; PDF Stúdió</h1>
        </div>
        <i class="fa-solid fa-book-open-reader text-3xl text-white/75 hidden sm:block"></i>
    </div>

    <div class="p-6 sm:p-8 space-y-8">
        <?php if ($isInstalled): ?>
            <div class="p-5 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 flex items-start gap-4">
                <i class="fa-solid fa-circle-check text-2xl text-emerald-400 mt-0.5"></i>
                <div>
                    <h2 class="font-bold text-emerald-300 text-lg">A rendszer már telepítve és zárolva van (`storage/installed.lock`)</h2>
                    <p class="text-sm text-slate-300 mt-1">
                        Éles környezetben javasolt az <code>install.php</code> önmegsemmisítő törlése az alábbi gombbal. Minden művelethez a telepítéskor megadott adminisztrátori jelszó szükséges.
                    </p>
                </div>
            </div>

            <div class="space-y-4">
                <div>
                    <label class="block text-sm font-semibold text-slate-300 mb-2" for="lockedAdminPw">
                        Adminisztrátori / Törlési jelszó megerősítése
                    </label>
                    <input type="password" id="lockedAdminPw" autocomplete="new-password"
                           placeholder="Add meg a telepítéskor beállított admin jelszót..."
                           class="w-full px-4 py-3 rounded-xl bg-slate-950 border border-slate-700 focus:border-indigo-500 focus:outline-none text-slate-100">
                </div>

                <div class="grid sm:grid-cols-3 gap-3 pt-2">
                    <a href="<?= $e($appHomeUrl) ?>"
                       class="inline-flex items-center justify-center gap-2 py-3 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-500 font-semibold text-white transition">
                        <i class="fa-solid fa-rocket"></i>
                        <span>Alkalmazás Megnyitása</span>
                    </a>

                    <button type="button" id="btnResetEnv"
                            class="inline-flex items-center justify-center gap-2 py-3 px-4 rounded-xl bg-amber-600/20 hover:bg-amber-600/30 border border-amber-500/40 text-amber-300 font-semibold transition">
                        <i class="fa-solid fa-rotate-left"></i>
                        <span>Környezet-Reset</span>
                    </button>

                    <button type="button" id="btnSelfDestruct"
                            class="inline-flex items-center justify-center gap-2 py-3 px-4 rounded-xl bg-rose-600 hover:bg-rose-500 text-white font-semibold transition">
                        <i class="fa-solid fa-bomb"></i>
                        <span>install.php Önmegsemmisítés</span>
                    </button>
                </div>
            </div>
        <?php else: ?>
            <section>
                <h2 class="text-lg font-bold text-white mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-microchip text-indigo-400"></i>
                    <span>1. Szerverkövetelmények és Segédprogramok</span>
                </h2>
                <div class="grid gap-2.5">
                    <?php foreach ($envReport['checks'] as $chk): ?>
                        <div class="flex items-center justify-between gap-3 p-3.5 rounded-xl bg-slate-950/70 border <?= $chk['ok'] ? 'border-slate-800' : ($chk['required'] ? 'border-rose-500/50 bg-rose-950/20' : 'border-amber-500/30') ?>">
                            <div>
                                <div class="text-sm font-semibold text-slate-200"><?= $e($chk['label']) ?></div>
                                <div class="text-xs text-slate-400 mt-0.5"><?= $e($chk['hint']) ?></div>
                            </div>
                            <?php if ($chk['ok']): ?>
                                <span class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                                    <i class="fa-solid fa-check"></i> Rendben
                                </span>
                            <?php elseif ($chk['required']): ?>
                                <span class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-rose-500/15 text-rose-400 border border-rose-500/30">
                                    <i class="fa-solid fa-xmark"></i> Kötelező
                                </span>
                            <?php else: ?>
                                <span class="shrink-0 inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-amber-500/15 text-amber-300 border border-amber-500/30">
                                    <i class="fa-solid fa-triangle-exclamation"></i> Opcionális
                                </span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <form id="setupForm" class="space-y-6" autocomplete="off">
                <section class="space-y-4">
                    <h2 class="text-lg font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-database text-indigo-400"></i>
                        <span>2. Adatbázis Kapcsolat Kiválasztása</span>
                    </h2>

                    <div>
                        <label class="block text-xs font-semibold uppercase tracking-wider text-slate-400 mb-1.5">Alkalmazás megjelenített neve</label>
                        <input type="text" name="app_name" value="PIM / DIA Könyv Letöltő &amp; PDF Stúdió" required
                               class="w-full px-4 py-2.5 rounded-xl bg-slate-950 border border-slate-800 focus:border-indigo-500 focus:outline-none">
                    </div>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <label class="flex items-start gap-3 p-4 rounded-2xl bg-slate-950 border border-slate-800 cursor-pointer hover:border-indigo-500/60 transition">
                            <input type="radio" name="db_driver" value="sqlite" checked class="mt-1 accent-indigo-500">
                            <div>
                                <div class="font-semibold text-sm text-white">SQLite 3 (WAL mód)</div>
                                <div class="text-xs text-slate-400 mt-0.5">Nulla konfiguráció, automatikus védett fájl a <code>storage/database/</code> mappában.</div>
                            </div>
                        </label>
                        <label class="flex items-start gap-3 p-4 rounded-2xl bg-slate-950 border border-slate-800 cursor-pointer hover:border-indigo-500/60 transition">
                            <input type="radio" name="db_driver" value="mysql" class="mt-1 accent-indigo-500">
                            <div>
                                <div class="font-semibold text-sm text-white">MariaDB / MySQL (utf8mb4)</div>
                                <div class="text-xs text-slate-400 mt-0.5">Ajánlott ispmanager és nagy forgalmú tárhelyekhez.</div>
                            </div>
                        </label>
                    </div>

                    <div id="mysqlFields" class="hidden grid sm:grid-cols-2 gap-3 p-4 rounded-2xl bg-slate-950/70 border border-slate-800">
                        <div>
                            <label class="block text-xs text-slate-400 mb-1">MySQL Szerver (Host)</label>
                            <input type="text" name="mysql_host" value="127.0.0.1" class="w-full px-3.5 py-2 rounded-xl bg-slate-900 border border-slate-700 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-slate-400 mb-1">Port</label>
                            <input type="number" name="mysql_port" value="3306" class="w-full px-3.5 py-2 rounded-xl bg-slate-900 border border-slate-700 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-slate-400 mb-1">Adatbázis neve</label>
                            <input type="text" name="mysql_database" placeholder="pim_ebook" class="w-full px-3.5 py-2 rounded-xl bg-slate-900 border border-slate-700 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs text-slate-400 mb-1">Felhasználónév</label>
                            <input type="text" name="mysql_username" placeholder="db_user" class="w-full px-3.5 py-2 rounded-xl bg-slate-900 border border-slate-700 text-sm">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs text-slate-400 mb-1">Adatbázis jelszó</label>
                            <input type="password" name="mysql_password" autocomplete="new-password" class="w-full px-3.5 py-2 rounded-xl bg-slate-900 border border-slate-700 text-sm">
                        </div>
                    </div>

                    <div>
                        <button type="button" id="btnTestDb"
                                class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-sm font-semibold border border-slate-700 transition">
                            <i class="fa-solid fa-plug-circle-check text-indigo-400"></i>
                            <span>Kapcsolat tesztelése</span>
                        </button>
                    </div>
                </section>

                <section class="space-y-4">
                    <h2 class="text-lg font-bold text-white flex items-center gap-2">
                        <i class="fa-solid fa-shield-halved text-indigo-400"></i>
                        <span>3. Kötelező Admin Jelszó és Opcionális Integrációk</span>
                    </h2>

                    <div class="grid sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold uppercase tracking-wider text-slate-400 mb-1">Admin / Törlési jelszó (min. 8 karakter)</label>
                            <input type="password" name="admin_password" required minlength="8" autocomplete="new-password"
                                   placeholder="Erős adminisztrátori jelszó..."
                                   class="w-full px-4 py-2.5 rounded-xl bg-slate-950 border border-slate-800 focus:border-indigo-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-semibold uppercase tracking-wider text-slate-400 mb-1">Admin jelszó megerősítése</label>
                            <input type="password" name="admin_password_confirm" required minlength="8" autocomplete="new-password"
                                   placeholder="Jelszó ismét..."
                                   class="w-full px-4 py-2.5 rounded-xl bg-slate-950 border border-slate-800 focus:border-indigo-500 focus:outline-none">
                        </div>
                    </div>

                    <details class="rounded-2xl bg-slate-950/60 border border-slate-800 p-4">
                        <summary class="cursor-pointer text-sm font-semibold text-slate-300 select-none">
                            Haladó beállítások (Calibre / PDFTK útvonalak és opcionális Google reCAPTCHA v3)
                        </summary>
                        <div class="grid sm:grid-cols-3 gap-3 mt-4">
                            <div>
                                <label class="block text-xs text-slate-400 mb-1">Calibre parancs</label>
                                <input type="text" name="calibre_bin" value="ebook-convert" class="w-full px-3 py-2 rounded-xl bg-slate-900 border border-slate-700 text-xs">
                            </div>
                            <div>
                                <label class="block text-xs text-slate-400 mb-1">PDFTK parancs</label>
                                <input type="text" name="pdftk_bin" value="pdftk" class="w-full px-3 py-2 rounded-xl bg-slate-900 border border-slate-700 text-xs">
                            </div>
                            <div>
                                <label class="block text-xs text-slate-400 mb-1">PHP CLI bináris</label>
                                <input type="text" name="php_bin" value="php" class="w-full px-3 py-2 rounded-xl bg-slate-900 border border-slate-700 text-xs">
                            </div>
                            <div class="sm:col-span-3 grid sm:grid-cols-2 gap-3 pt-2">
                                <div>
                                    <label class="block text-xs text-slate-400 mb-1">reCAPTCHA v3 Site Key (üresen hagyható)</label>
                                    <input type="text" name="recaptcha_site_key" class="w-full px-3 py-2 rounded-xl bg-slate-900 border border-slate-700 text-xs">
                                </div>
                                <div>
                                    <label class="block text-xs text-slate-400 mb-1">reCAPTCHA v3 Secret Key (üresen hagyható)</label>
                                    <input type="text" name="recaptcha_secret_key" class="w-full px-3 py-2 rounded-xl bg-slate-900 border border-slate-700 text-xs">
                                </div>
                            </div>
                        </div>
                    </details>
                </section>

                <button type="submit" id="btnInstallSubmit" <?= !$envReport['all_critical_ok'] ? 'disabled' : '' ?>
                        class="w-full py-4 px-6 rounded-2xl bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-500 hover:to-violet-500 disabled:opacity-40 font-bold text-white shadow-xl shadow-indigo-600/25 transition flex items-center justify-center gap-2">
                    <i class="fa-solid fa-check-double"></i>
                    <span>Rendszer Telepítése és Zárolása</span>
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div id="confirmModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/80 backdrop-blur-sm p-4">
    <div class="max-w-md w-full bg-slate-900 border border-slate-700 rounded-3xl p-6 shadow-2xl">
        <h3 id="confirmTitle" class="text-lg font-bold text-white mb-2">Művelet megerősítése</h3>
        <p id="confirmBody" class="text-sm text-slate-300 mb-6"></p>
        <div class="flex justify-end gap-3">
            <button type="button" id="confirmCancel" class="px-4 py-2.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-sm font-semibold">Mégsem</button>
            <button type="button" id="confirmAccept" class="px-4 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-sm font-semibold">Végrehajtás</button>
        </div>
    </div>
</div>

<script type="module">
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
const installerEndpoint = <?= json_encode($installerUrl, JSON_UNESCAPED_SLASHES) ?>;

function notify(message, ok = true) {
    const area = document.getElementById('toastArea');
    const card = document.createElement('div');
    card.className = `pointer-events-auto p-4 rounded-2xl border shadow-xl text-sm font-medium flex items-start gap-3 ${
        ok ? 'bg-emerald-950/95 border-emerald-500/40 text-emerald-200' : 'bg-rose-950/95 border-rose-500/40 text-rose-200'
    }`;
    card.innerHTML = `<i class="fa-solid ${ok ? 'fa-circle-check text-emerald-400' : 'fa-circle-exclamation text-rose-400'} mt-0.5"></i><span></span>`;
    card.querySelector('span').textContent = message;
    area.appendChild(card);
    setTimeout(() => card.remove(), 5000);
}

function askConfirm(title, bodyText) {
    return new Promise((resolve) => {
        const modal = document.getElementById('confirmModal');
        document.getElementById('confirmTitle').textContent = title;
        document.getElementById('confirmBody').textContent = bodyText;
        modal.classList.remove('hidden');
        modal.classList.add('flex');

        const finish = (val) => {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            resolve(val);
        };

        document.getElementById('confirmCancel').onclick = () => finish(false);
        document.getElementById('confirmAccept').onclick = () => finish(true);
    });
}

async function postInstaller(action, data = {}, adminPw = '') {
    const headers = {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrf,
    };
    if (adminPw) {
        headers['X-Admin-Password'] = adminPw;
    }
    const res = await fetch(`${installerEndpoint}?installer_action=${encodeURIComponent(action)}`, {
        method: 'POST',
        headers,
        body: JSON.stringify(data),
        credentials: 'same-origin',
    });
    const json = await res.json();
    return { status: res.status, ...json };
}

document.querySelectorAll('input[name="db_driver"]').forEach((radio) => {
    radio.addEventListener('change', () => {
        const mysqlBox = document.getElementById('mysqlFields');
        if (mysqlBox) {
            mysqlBox.classList.toggle('hidden', radio.value !== 'mysql' || !radio.checked);
        }
    });
});

document.getElementById('btnTestDb')?.addEventListener('click', async () => {
    const form = document.getElementById('setupForm');
    const data = Object.fromEntries(new FormData(form).entries());
    const res = await postInstaller('test_db', data);
    notify(res.message || 'Teszt lefutott.', Boolean(res.ok));
});

document.getElementById('setupForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('btnInstallSubmit');
    btn.disabled = true;
    const data = Object.fromEntries(new FormData(e.target).entries());
    try {
        const res = await postInstaller('install', data);
        notify(res.message, Boolean(res.ok));
        if (res.ok && res.redirect) {
            setTimeout(() => { window.location.href = res.redirect; }, 900);
        } else {
            btn.disabled = false;
        }
    } catch {
        notify('Hálózati hiba történt a telepítés során.', false);
        btn.disabled = false;
    }
});

document.getElementById('btnResetEnv')?.addEventListener('click', async () => {
    const pw = document.getElementById('lockedAdminPw')?.value || '';
    if (!pw) {
        notify('Add meg az adminisztrátori jelszót a környezet visszaállításához!', false);
        return;
    }
    const confirmed = await askConfirm(
        'Környezet visszaállítása (Reset)',
        'Biztosan törlöd a jelenlegi konfigurációt, az ideiglenes fájlokat és a telepítési zárolást?'
    );
    if (!confirmed) return;

    const res = await postInstaller('reset_env', {}, pw);
    notify(res.message, Boolean(res.ok));
    if (res.ok && res.redirect) {
        setTimeout(() => { window.location.href = res.redirect; }, 900);
    }
});

document.getElementById('btnSelfDestruct')?.addEventListener('click', async () => {
    const pw = document.getElementById('lockedAdminPw')?.value || '';
    if (!pw) {
        notify('Add meg az adminisztrátori jelszót az önmegsemmisítéshez!', false);
        return;
    }
    const confirmed = await askConfirm(
        'install.php végleges törlése',
        'Az install.php fájl véglegesen törlődni fog a szerverről. Biztosan folytatod?'
    );
    if (!confirmed) return;

    const res = await postInstaller('self_destruct', {}, pw);
    notify(res.message, Boolean(res.ok));
    if (res.ok && res.redirect) {
        setTimeout(() => { window.location.href = res.redirect; }, 900);
    }
});
</script>
</body>
</html>