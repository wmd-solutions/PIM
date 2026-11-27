<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/View/PartialRenderer.php
 * Funkció: Sablonrenderelő ($e, $url, $asset, $t helperekkel) és automatikus, cache-busting ES Modul <script type="importmap"> generátor.
 */

namespace App\View;

use App\Config\AppConfig;
use App\Config\Translations;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class PartialRenderer
{
    private string $templatesDir;

    public function __construct(
        private AppConfig $config,
    ) {
        $this->templatesDir = $this->config->projectRoot . '/templates';
    }

    /**
     * Fő sablon (pl. 'layout') renderelése.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $templateName, array $data = []): string
    {
        $file = $this->templatesDir . '/' . ltrim($templateName, '/') . '.php';
        return $this->evaluateTemplateFile($file, $data);
    }

    /**
     * Részsablon (templates/partials/*.php) renderelése.
     *
     * @param array<string, mixed> $data
     */
    public function partial(string $partialName, array $data = []): string
    {
        $file = $this->templatesDir . '/partials/' . ltrim($partialName, '/') . '.php';
        return $this->evaluateTemplateFile($file, $data);
    }

    /**
     * Biztonságos HTML escape segéd.
     */
    public function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Alkönyvtár-tudatos alkalmazás URL generáló.
     */
    public function url(string $path = ''): string
    {
        $clean = ltrim($path, '/');
        $prefix = $this->config->basePath;

        if ($clean === '') {
            return $prefix !== '' ? $prefix . '/' : '/';
        }

        return ($prefix !== '' ? $prefix : '') . '/' . $clean;
    }

    /**
     * Statikus asset URL generáló automatikus filemtime verziózással (?v=...).
     */
    public function asset(string $relativePath): string
    {
        $clean = ltrim(str_replace('\\', '/', $relativePath), '/');
        $diskPath = $this->config->projectRoot . '/' . $clean;
        $version = is_file($diskPath) ? (string) filemtime($diskPath) : '1';

        return $this->url($clean) . '?v=' . $version;
    }

    /**
     * Automatikusan feltérképezi az assets/js/ alatti összes .js fájlt,
     * és ?v=<filemtime> verziózással előállítja a <script type="importmap"> blokkot.
     */
    public function renderImportMap(): string
    {
        $jsRoot = $this->config->projectRoot . '/assets/js';
        $imports = [];

        if (is_dir($jsRoot)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($jsRoot, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            $relativeFiles = [];
            /** @var SplFileInfo $fileInfo */
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'js') {
                    continue;
                }

                $fullPath = str_replace('\\', '/', $fileInfo->getPathname());
                $relFromJs = ltrim(substr($fullPath, strlen(str_replace('\\', '/', $jsRoot))), '/');
                $relativeFiles[] = [
                    'rel' => $relFromJs,
                    'mtime' => (string) $fileInfo->getMTime(),
                ];
            }

            usort($relativeFiles, static fn(array $a, array $b): int => strcmp($a['rel'], $b['rel']));

            foreach ($relativeFiles as $item) {
                $relAssetPath = 'assets/js/' . $item['rel'];
                $publicUrlWithoutVer = $this->url($relAssetPath);
                $versionedUrl = $publicUrlWithoutVer . '?v=' . $item['mtime'];

                // 1. Bare specifier névtérrel (@app/...)
                $imports['@app/' . $item['rel']] = $versionedUrl;
                // 2. Relatív import feloldások automatikus átirányítása verziózott URL-re
                $imports[$publicUrlWithoutVer] = $versionedUrl;
            }
        }

        $json = json_encode(
            ['imports' => $imports],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );

        return '<script type="importmap">' . PHP_EOL . $json . PHP_EOL . '</script>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function evaluateTemplateFile(string $templateFile, array $data): string
    {
        if (!is_file($templateFile)) {
            throw new RuntimeException('A sablonfájl nem található: ' . basename($templateFile));
        }

        $renderer = $this;
        $e = fn(mixed $val): string => $this->escape($val);
        $url = fn(string $path = ''): string => $this->url($path);
        $asset = fn(string $path): string => $this->asset($path);
        $t = static fn(string $key, array $rep = []): string => Translations::get($key, $rep);
        $partial = fn(string $name, array $vars = []): string => $this->partial($name, array_merge($data, $vars));

        extract($data, EXTR_SKIP);

        ob_start();
        try {
            require $templateFile;
            return (string) ob_get_clean();
        } catch (\Throwable $ex) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $ex;
        }
    }
}