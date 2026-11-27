<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: index.php
 * Funkció: Egyetlen központi belépési pont (Front Controller), PSR-4 autoloader, mappavédelem, REST API és főfelület renderelés.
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
        echo '<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Alkalmazás indítási hiba</title></head>'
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
    exit('<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Rendszerkövetelmény hiba</title></head><body style="font-family:system-ui,sans-serif;background:#0f172a;color:#f8fafc;padding:2rem;text-align:center;"><div style="max-width:540px;margin:4rem auto;padding:2rem;background:#1e293b;border-radius:1rem;border:1px solid #334155;"><h2 style="color:#fda4af;margin-top:0;">Nem megfelelő PHP futtatókörnyezet</h2><p style="color:#cbd5e1;">Az alkalmazás modern PHP 8.5 szintaxist használ. Kérlek, állítsd át a tárhelyen (ispmanager) a domain PHP verzióját <strong>PHP 8.5</strong>-re!</p></div></body></html>');
}

$projectRoot = __DIR__;

$rawRequestUri = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
if (preg_match('~/(config|storage|src|database|templates|bin|vendor)(/|$)~i', $rawRequestUri) === 1) {
    $earlyErrorHandled = true;
    http_response_code(403);
    exit('403 Forbidden');
}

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

    $baseFile = basename($relative) . '.php';
    foreach ([$projectRoot . '/src/' . $baseFile, $projectRoot . '/' . $baseFile] as $flatCandidate) {
        if (is_file($flatCandidate)) {
            require_once $flatCandidate;
            return;
        }
    }
});

use App\Config\AppConfig;
use App\Config\Translations;
use App\Database\DatabaseManager;
use App\Http\ApiController;
use App\Jobs\JobManager;
use App\Logging\DebugLogger;
use App\Modules\ModuleRegistry;
use App\Modules\ToolModuleInterface;
use App\Security\SecurityManager;
use App\Services\DiaSearchService;
use App\Services\DownloadService;
use App\Services\EbookConverterService;
use App\Services\GarbageCollectorService;
use App\Services\PdfToolkitService;
use App\View\PartialRenderer;

$requiredCoreClasses = [
    AppConfig::class => 'src/Config/AppConfig.php',
    Translations::class => 'src/Config/Translations.php',
    DebugLogger::class => 'src/Logging/DebugLogger.php',
    DatabaseManager::class => 'src/Database/DatabaseManager.php',
    SecurityManager::class => 'src/Security/SecurityManager.php',
    PartialRenderer::class => 'src/View/PartialRenderer.php',
    ToolModuleInterface::class => 'src/Modules/ToolModuleInterface.php',
    ModuleRegistry::class => 'src/Modules/ModuleRegistry.php',
    DiaSearchService::class => 'src/Services/DiaSearchService.php',
    EbookConverterService::class => 'src/Services/EbookConverterService.php',
    PdfToolkitService::class => 'src/Services/PdfToolkitService.php',
    DownloadService::class => 'src/Services/DownloadService.php',
    GarbageCollectorService::class => 'src/Services/GarbageCollectorService.php',
    JobManager::class => 'src/Jobs/JobManager.php',
    ApiController::class => 'src/Http/ApiController.php',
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

$routePath = $rawRequestUri;
if ($basePath !== '' && str_starts_with($routePath, $basePath)) {
    $routePath = substr($routePath, strlen($basePath));
}
$routePath = '/' . ltrim((string) $routePath, '/');
if ($routePath === '/index.php') {
    $routePath = '/';
}

if (!AppConfig::isInstalled($projectRoot)) {
    $earlyErrorHandled = true;
    if (str_starts_with($routePath, '/api/')) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => 'error',
            'message' => 'Az alkalmazás még nincs telepítve. Kérlek, futtasd az install.php varázslót!',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (is_file($projectRoot . '/install.php')) {
        $installTarget = ($basePath !== '' ? $basePath : '') . '/install.php';
        header('Location: ' . $installTarget);
        exit;
    }

    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    exit('Az alkalmazás még nincs telepítve, és az install.php nem található.');
}

$config = AppConfig::load($projectRoot, $basePath);
$isApiRoute = str_starts_with($routePath, '/api/');

$logger = new DebugLogger($config->logsPath());
$earlyErrorHandled = true;
$logger->registerGlobalHandlers($isApiRoute);

$db = new DatabaseManager($config, $logger);
$security = new SecurityManager($config, $logger, $db);
$security->startHardenedSession();

$searchService = new DiaSearchService($config, $db, $logger);
$converterService = new EbookConverterService($config, $logger);
$pdfToolkit = new PdfToolkitService($config, $logger);
$moduleRegistry = new ModuleRegistry($config, $logger);
$garbageCollector = new GarbageCollectorService($config, $db, $logger);

if (random_int(1, 100) <= 5) {
    $garbageCollector->cleanUp(false);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET' && ($routePath === '/download' || ($_GET['action'] ?? '') === 'download')) {
    (new DownloadService($config, $db, $security, $logger))->handleDownloadRequest();
}

if ($isApiRoute) {
    $jobManager = new JobManager(
        $config,
        $db,
        $logger,
        $searchService,
        $converterService,
        $pdfToolkit,
        $moduleRegistry
    );

    $api = new ApiController(
        $config,
        $db,
        $security,
        $logger,
        $searchService,
        $converterService,
        $pdfToolkit,
        $moduleRegistry,
        $jobManager,
        $garbageCollector
    );

    $api->dispatch($method, $routePath);
}

$renderer = new PartialRenderer($config);
$pdfModules = $moduleRegistry->exportClientDefinitions($pdfToolkit);

echo $renderer->render('layout', [
    'appName' => $config->appName,
    'basePath' => $config->basePath,
    'csrfToken' => $security->getCsrfToken(),
    'recaptchaSiteKey' => $config->hasRecaptcha() ? $config->recaptchaSiteKey : '',
    'pdfModules' => $pdfModules,
    'translations' => Translations::all(),
    'capabilities' => [
        'calibre' => $converterService->isCalibreAvailable(),
        'opendyslexic_local' => $converterService->hasLocalOpenDyslexicFonts(),
        'pdftk' => $pdfToolkit->isPdftkAvailable(),
        'imagick' => $pdfToolkit->isImagickAvailable(),
    ],
]);