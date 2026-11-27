<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Services/EbookConverterService.php
 * Funkció: DIA e-könyvek letöltése cURL streammel, OpenDyslexic betűkészlet CSS beágyazása (fonts/OpenDyslexic/) és Calibre CLI konvertálás.
 */

namespace App\Services;

use App\Config\AppConfig;
use App\Logging\DebugLogger;
use RuntimeException;

final class EbookConverterService
{
    /** @var list<string> */
    public const array SUPPORTED_FORMATS = [
        'epub',
        'azw3',
        'mobi',
        'pdf',
        'docx',
        'fb2',
        'txt',
        'rtf',
    ];

    private string $resolvedCalibreBin;

    public function __construct(
        private readonly AppConfig $config,
        private readonly DebugLogger $logger,
    ) {
        $this->resolvedCalibreBin = $this->detectCalibreBinary($this->config->calibreBin);
    }

    /**
     * Ellenőrzi, hogy a Calibre (ebook-convert) parancssori konvertáló elérhető-e a szerveren.
     */
    public function isCalibreAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $out = [];
        $code = 1;
        $envPrefix = PHP_OS_FAMILY === 'Windows' ? '' : 'export PATH=$PATH:/usr/local/bin:/usr/bin:/bin:/opt/calibre; ';
        @exec($envPrefix . escapeshellcmd($this->resolvedCalibreBin) . ' --version 2>&1', $out, $code);

        return $code === 0;
    }

    /**
     * Ellenőrzi, hogy a helyi fonts/OpenDyslexic/ mappában megtalálhatók-e az OpenDyslexic betűfájlok.
     */
    public function hasLocalOpenDyslexicFonts(): bool
    {
        $dir = $this->config->fontsDir();
        if (!is_dir($dir)) {
            return false;
        }

        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (in_array($ext, ['otf', 'ttf'], true) && is_file($dir . '/' . $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Feldolgozza és validálja a DIA olvasói vagy resolver URL-t, majd visszaadja a közvetlen EPUB forrásadatokat.
     *
     * @return array{book_id: string, direct_epub_url: string, filename_base: string}
     */
    public function parseReaderUrl(string $rawUrl, bool $useDyslexic = false): array
    {
        $cleanUrl = trim($rawUrl);
        if ($cleanUrl === '') {
            throw new RuntimeException('Kérlek, add meg a DIA olvasói URL-t!');
        }

        $pathOnly = (string) (parse_url($cleanUrl, PHP_URL_PATH) ?? $cleanUrl);
        $pathOnly = rtrim($pathOnly, '/');

        $bookId = null;
        $slugPart = null;

        if (preg_match('/-(\d+)$/', $pathOnly, $idMatch) === 1) {
            $bookId = $idMatch[1];
            if (preg_match('~/document/([^/?#]+)$~i', $pathOnly, $slugMatch) === 1) {
                $slugPart = $slugMatch[1];
            }
        } elseif (str_contains($cleanUrl, 'resolver.pim.hu') && preg_match('/dia\.pim\.hu_(\d+)_/i', $cleanUrl, $resMatch) === 1) {
            $bookId = $resMatch[1];
        }

        if ($bookId === null || $bookId === '') {
            throw new RuntimeException('Érvénytelen DIA olvasói URL formátum! Nem található könyv-azonosító a link végén.');
        }

        $paddedId = str_pad($bookId, 10, '0', STR_PAD_LEFT);
        $directEpubUrl = 'http://dia.jadox.pim.hu/ebook/' . $paddedId . '/doc.epub';

        if ($slugPart !== null && $slugPart !== '') {
            $cleanBase = preg_replace('/-\d+$/', '', $slugPart) ?? $slugPart;
            $filenameBase = DiaSearchService::slugify($cleanBase) . '_' . $bookId;
        } else {
            $filenameBase = 'pim_dia_konyv_' . $bookId;
        }

        if ($useDyslexic) {
            $filenameBase .= '_opendyslexic';
        }

        return [
            'book_id' => $bookId,
            'direct_epub_url' => $directEpubUrl,
            'filename_base' => $filenameBase,
        ];
    }

    /**
     * Letölti a forrás EPUB fájlt a PIM szerveréről, és végrehajtja a kért formátum- vagy OpenDyslexic konvertálást.
     *
     * @param null|callable(int, string): void $onProgress
     */
    public function downloadAndConvert(
        string $sourceEpubUrl,
        string $targetFormat,
        bool $useDyslexic = false,
        ?callable $onProgress = null,
    ): string {
        $format = strtolower(trim($targetFormat));
        if (!in_array($format, self::SUPPORTED_FORMATS, true)) {
            throw new RuntimeException('Nem támogatott kimeneti e-könyv formátum: ' . $format);
        }

        $tokenSuffix = bin2hex(random_bytes(8));
        $sourceEpubFile = $this->config->tempPath('pim_src_' . $tokenSuffix . '.epub');
        $outputInternalName = 'pim_out_' . $tokenSuffix . '.' . $format;
        $outputFilePath = $this->config->tempPath($outputInternalName);

        try {
            if ($onProgress !== null) {
                $onProgress(15, 'Forrás EPUB letöltése a PIM / DIA szerveréről...');
            }

            $this->downloadRemoteEpubToFile($sourceEpubUrl, $sourceEpubFile);

            $requiresCalibre = $useDyslexic || $format !== 'epub';

            if ($requiresCalibre) {
                if ($onProgress !== null) {
                    $label = $useDyslexic
                        ? sprintf('OpenDyslexic betűkészlet beágyazása és %s konvertálás (Calibre)...', strtoupper($format))
                        : sprintf('Konvertálás %s formátumba (Calibre)...', strtoupper($format));
                    $onProgress(45, $label);
                }

                $this->runCalibreConversion($sourceEpubFile, $outputFilePath, $format, $useDyslexic);
            } else {
                if (!@rename($sourceEpubFile, $outputFilePath)) {
                    throw new RuntimeException('Nem sikerült előkészíteni a letöltött EPUB fájlt.');
                }
            }

            clearstatcache(true, $outputFilePath);
            if (!is_file($outputFilePath) || (int) @filesize($outputFilePath) === 0) {
                throw new RuntimeException('A konvertált kimeneti fájl nem jött létre vagy üres maradt.');
            }

            if ($onProgress !== null) {
                $onProgress(95, 'Konvertálás sikeresen lezárult, letöltés előkészítése...');
            }

            return $outputInternalName;
        } catch (\Throwable $e) {
            if (is_file($outputFilePath)) {
                @unlink($outputFilePath);
            }
            throw $e;
        } finally {
            if (is_file($sourceEpubFile)) {
                @unlink($sourceEpubFile);
            }
        }
    }

    private function downloadRemoteEpubToFile(string $url, string $destPath): void
    {
        $fp = @fopen($destPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Nem írható az ideiglenes munkakönyvtár (storage/temp).');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fp);
            throw new RuntimeException('cURL inicializálási hiba az e-könyv letöltésekor.');
        }

        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; PIM-DIA-Converter/2.0)',
        ]);

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        fclose($fp);

        if ($ok === false || $httpCode >= 400) {
            @unlink($destPath);
            $this->logger->error('PIM EPUB letöltési hiba', [
                'url' => $url,
                'http_code' => $httpCode,
                'error' => $curlErr,
            ]);
            throw new RuntimeException(sprintf('A könyv nem tölthető le a PIM szerveréről (HTTP %d). Ellenőrizd az olvasói linket!', $httpCode));
        }

        clearstatcache(true, $destPath);
        $size = (int) @filesize($destPath);
        if ($size < 128) {
            @unlink($destPath);
            throw new RuntimeException('A PIM szerveréről üres vagy érvénytelen dokumentum érkezett.');
        }

        $checkFp = @fopen($destPath, 'rb');
        if ($checkFp !== false) {
            $magic = (string) fread($checkFp, 4);
            fclose($checkFp);
            if (!str_starts_with($magic, 'PK')) {
                @unlink($destPath);
                throw new RuntimeException('A kért azonosítóhoz nem tartozik letölthető EPUB e-könyv a DIA tárhelyén.');
            }
        }
    }

    private function runCalibreConversion(string $sourceFile, string $destFile, string $format, bool $useDyslexic): void
    {
        if (!function_exists('exec')) {
            throw new RuntimeException('A szerveren le van tiltva az exec() függvény, így a Calibre nem indítható.');
        }

        $cmdParts = [
            escapeshellcmd($this->resolvedCalibreBin),
            escapeshellarg($sourceFile),
            escapeshellarg($destFile),
        ];

        $tempCssFile = null;

        try {
            if ($useDyslexic) {
                $tempCssFile = $this->config->tempPath('dyslexic_' . bin2hex(random_bytes(6)) . '.css');
                file_put_contents($tempCssFile, $this->buildOpenDyslexicCss());
                $cmdParts[] = '--extra-css ' . escapeshellarg($tempCssFile);
                $cmdParts[] = '--embed-all-fonts';
            } elseif ($format === 'azw3') {
                $cmdParts[] = '--embed-all-fonts';
            }

            if ($format === 'txt') {
                $cmdParts[] = '--input-encoding utf-8';
            }

            $envPrefix = PHP_OS_FAMILY === 'Windows' ? '' : 'export PATH=$PATH:/usr/local/bin:/usr/bin:/bin:/opt/calibre; ';
            $fullCommand = $envPrefix . implode(' ', $cmdParts) . ' 2>&1';

            $this->logger->debug('Calibre parancs futtatása', ['cmd' => implode(' ', $cmdParts)]);

            $output = [];
            $exitCode = 0;
            exec($fullCommand, $output, $exitCode);

            if ($exitCode !== 0) {
                $tail = implode("\n", array_slice($output, -20));
                $this->logger->error('Calibre konvertálási hiba', [
                    'exit_code' => $exitCode,
                    'output' => $tail,
                ]);
                throw new RuntimeException(sprintf('Calibre konvertálási hiba (kód: %d). Ellenőrizd, hogy a Calibre telepítve van-e a szerveren!', $exitCode));
            }
        } finally {
            if ($tempCssFile !== null && is_file($tempCssFile)) {
                @unlink($tempCssFile);
            }
        }
    }

    private function buildOpenDyslexicCss(): string
    {
        $regular = $this->resolveVariantSource('OpenDyslexic-Regular');
        $bold = $this->resolveVariantSource('OpenDyslexic-Bold');
        $italic = $this->resolveVariantSource('OpenDyslexic-Italic');
        $boldItalic = $this->resolveVariantSource('OpenDyslexic-BoldItalic');

        return <<<CSS
@font-face {
    font-family: 'OpenDyslexic';
    src: url('{$regular['url']}') format('{$regular['format']}');
    font-weight: normal;
    font-style: normal;
}
@font-face {
    font-family: 'OpenDyslexic';
    src: url('{$bold['url']}') format('{$bold['format']}');
    font-weight: bold;
    font-style: normal;
}
@font-face {
    font-family: 'OpenDyslexic';
    src: url('{$italic['url']}') format('{$italic['format']}');
    font-weight: normal;
    font-style: italic;
}
@font-face {
    font-family: 'OpenDyslexic';
    src: url('{$boldItalic['url']}') format('{$boldItalic['format']}');
    font-weight: bold;
    font-style: italic;
}
body, p, div, span, h1, h2, h3, h4, h5, h6, td, li, a, blockquote {
    font-family: 'OpenDyslexic', sans-serif !important;
    line-height: 1.55 !important;
    letter-spacing: 0.02em;
}
CSS;
    }

    /**
     * @return array{url: string, format: string}
     */
    private function resolveVariantSource(string $baseVariantName): array
    {
        $ttfCandidate = $this->config->fontsDir() . '/' . $baseVariantName . '.ttf';
        if (is_file($ttfCandidate)) {
            $real = realpath($ttfCandidate);
            if ($real !== false) {
                return [
                    'url' => str_replace('\\', '/', $real),
                    'format' => 'truetype',
                ];
            }
        }

        return [
            'url' => $this->config->resolveOpenDyslexicFontSource($baseVariantName . '.otf'),
            'format' => 'opentype',
        ];
    }

    private function detectCalibreBinary(string $configured): string
    {
        $clean = trim($configured);
        if ($clean !== '' && $clean !== 'ebook-convert' && is_file($clean)) {
            return $clean;
        }

        foreach (['/usr/bin/ebook-convert', '/usr/local/bin/ebook-convert', '/opt/calibre/ebook-convert'] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return $clean !== '' ? $clean : 'ebook-convert';
    }
}