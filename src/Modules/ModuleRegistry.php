<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/ModuleRegistry.php
 * Funkció: Automatikusan felderíti és betölti a src/Modules/Tools/*Module.php fájlokat kódmódosítás nélkül.
 */

namespace App\Modules;

use App\Config\AppConfig;
use App\Logging\DebugLogger;
use App\Services\PdfToolkitService;
use ReflectionClass;
use Throwable;

final class ModuleRegistry
{
    /** @var array<string, ToolModuleInterface>|null */
    private ?array $modules = null;

    public function __construct(
        private readonly AppConfig $config,
        private readonly DebugLogger $logger,
    ) {
    }

    /**
     * Felderíti az összes érvényes drop-in PDF modult a src/Modules/Tools/ mappából.
     *
     * @return array<string, ToolModuleInterface>
     */
    public function all(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }

        $toolsDir = $this->config->projectRoot . '/src/Modules/Tools';
        $discovered = [];

        if (is_dir($toolsDir)) {
            $files = glob($toolsDir . '/*Module.php') ?: [];
            sort($files, SORT_NATURAL);

            foreach ($files as $file) {
                $shortName = basename($file, '.php');
                $fqcn = 'App\\Modules\\Tools\\' . $shortName;

                try {
                    if (!class_exists($fqcn)) {
                        require_once $file;
                    }

                    if (!class_exists($fqcn)) {
                        continue;
                    }

                    $ref = new ReflectionClass($fqcn);
                    if ($ref->isAbstract() || $ref->isInterface() || !$ref->implementsInterface(ToolModuleInterface::class)) {
                        continue;
                    }

                    /** @var ToolModuleInterface $instance */
                    $instance = $ref->newInstance();
                    $discovered[$instance->getKey()] = $instance;
                } catch (Throwable $e) {
                    $this->logger->error('Drop-in modul betöltési hiba', [
                        'file' => basename($file),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        uasort(
            $discovered,
            static fn(ToolModuleInterface $a, ToolModuleInterface $b): int => $a->getOrder() <=> $b->getOrder()
        );

        $this->modules = $discovered;
        return $this->modules;
    }

    public function get(string $key): ?ToolModuleInterface
    {
        $all = $this->all();
        return $all[$key] ?? null;
    }

    /**
     * Előállítja a kliensoldali UI számára az összes felderített modul metaadatait és űrlapsémáját.
     *
     * @return list<array<string, mixed>>
     */
    public function exportClientDefinitions(PdfToolkitService $toolkit): array
    {
        $list = [];
        foreach ($this->all() as $module) {
            $available = $module->isAvailable($toolkit);
            $list[] = [
                'key' => $module->getKey(),
                'title' => $module->getTitle(),
                'subtitle' => $module->getSubtitle(),
                'icon' => $module->getIcon(),
                'color' => $module->getBadgeColor(),
                'available' => $available,
                'unavailable_reason' => $available ? null : $module->getUnavailableReason($toolkit),
                'schema' => $module->getClientSchema($toolkit),
            ];
        }

        return $list;
    }
}