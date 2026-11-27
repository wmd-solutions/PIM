<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: bin/worker.php
 * Funkció: Parancssori (CLI) aszinkron háttérmunkás e-könyv konvertáláshoz és moduláris PDF feldolgozáshoz.
 * Indítás: php bin/worker.php {JOB_ID}
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('403 Forbidden');
}

set_time_limit(600);
ini_set('memory_limit', '1024M');

$projectRoot = dirname(__DIR__);
$vendorAutoload = $projectRoot . '/vendor/autoload.php';

if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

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
    }
});

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Jobs\JobManager;
use App\Logging\DebugLogger;
use App\Modules\ModuleRegistry;
use App\Services\DiaSearchService;
use App\Services\EbookConverterService;
use App\Services\PdfToolkitService;

$jobId = isset($argv[1]) ? (preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $argv[1]) ?? '') : '';
if ($jobId === '') {
    fwrite(STDERR, "Hiba: Hianyzo Job ID parameter.\n");
    exit(1);
}

$config = AppConfig::load($projectRoot, '');
$logger = new DebugLogger($config->logsPath());
$logger->registerGlobalHandlers(false);

$db = new DatabaseManager($config, $logger);
$searchService = new DiaSearchService($config, $db, $logger);
$converterService = new EbookConverterService($config, $logger);
$pdfToolkit = new PdfToolkitService($config, $logger);
$moduleRegistry = new ModuleRegistry($config, $logger);

$jobManager = new JobManager(
    $config,
    $db,
    $logger,
    $searchService,
    $converterService,
    $pdfToolkit,
    $moduleRegistry
);

$logger->info('CLI Worker elindult', ['job_id' => $jobId]);
$jobManager->runJobSynchronously($jobId);
$logger->info('CLI Worker lefutott', ['job_id' => $jobId]);

exit(0);