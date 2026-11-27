<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Services/PdfToolkitService.php
 * Funkció: PDF műveletek (összefűzés, vágás, titkosítás, forgatás, vízjel, javítás pdftk-val + Imagick könyvgerinc-detektáló szétvágás).
 */

namespace App\Services;

use App\Config\AppConfig;
use App\Logging\DebugLogger;
use Imagick;
use RuntimeException;
use ZipArchive;

final class PdfToolkitService
{
    private string $resolvedPdftkBin;

    public function __construct(
        private readonly AppConfig $config,
        private readonly DebugLogger $logger,
    ) {
        $this->resolvedPdftkBin = $this->detectPdftkBinary($this->config->pdftkBin);
    }

    /**
     * Ellenőrzi, hogy a pdftk parancssori segédprogram futtatható-e a szerveren.
     */
    public function isPdftkAvailable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $output = [];
        $code = 1;
        @exec(escapeshellcmd($this->resolvedPdftkBin) . ' --version 2>&1', $output, $code);

        return $code === 0;
    }

    /**
     * Ellenőrzi, hogy az Imagick kiterjesztés elérhető-e a könyvgerinc-szétvágáshoz.
     */
    public function isImagickAvailable(): bool
    {
        return extension_loaded('imagick') && class_exists(Imagick::class);
    }

    public function getPdftkBinary(): string
    {
        return $this->resolvedPdftkBin;
    }

    /**
     * Több PDF fájl memóriabarát összefűzése egyetlen kimeneti PDF dokumentummá.
     *
     * @param list<string> $inputFiles
     */
    public function merge(array $inputFiles, string $outputFile): void
    {
        if (count($inputFiles) < 2) {
            throw new RuntimeException('Legalább 2 PDF fájl szükséges az összefűzéshez.');
        }
        if (count($inputFiles) > AppConfig::MAX_MERGE_FILES) {
            throw new RuntimeException('Legfeljebb ' . AppConfig::MAX_MERGE_FILES . ' PDF fájl fűzhető össze egyszerre.');
        }

        $escapedInputs = array_map(static fn(string $path): string => escapeshellarg($path), $inputFiles);
        $cmd = escapeshellcmd($this->resolvedPdftkBin)
            . ' ' . implode(' ', $escapedInputs)
            . ' cat output ' . escapeshellarg($outputFile);

        $this->runPdftkCommand($cmd);
        $this->assertNonEmptyFile($outputFile, 'Az összefűzött PDF fájl nem jött létre.');
    }

    /**
     * Megadott oldaltartományok (pl. "1-5, 8, 11-end") kivonása új PDF fájlba.
     */
    public function splitExtractPages(string $inputFile, string $rawPagesSpec, string $outputFile): void
    {
        $tokens = $this->parseAndValidatePageRanges($rawPagesSpec);
        if ($tokens === []) {
            throw new RuntimeException('Érvénytelen oldaltartomány! Példa helyes megadásra: 1-5, 8, 11-end');
        }

        $escapedRanges = array_map(static fn(string $token): string => escapeshellarg($token), $tokens);
        $cmd = escapeshellcmd($this->resolvedPdftkBin)
            . ' ' . escapeshellarg($inputFile)
            . ' cat ' . implode(' ', $escapedRanges)
            . ' output ' . escapeshellarg($outputFile);

        $this->runPdftkCommand($cmd);
        $this->assertNonEmptyFile($outputFile, 'A kivont oldalakból álló PDF nem jött létre.');
    }

    /**
     * PDF összes oldalának külön PDF fájlokra vágása (burst) és csomagolása egyetlen ZIP archívumba.
     */
    public function splitBurstToZip(string $inputFile, string $outputZipFile): void
    {
        $burstDir = $this->config->tempPath('burst_' . bin2hex(random_bytes(8)));
        if (!is_dir($burstDir) && !@mkdir($burstDir, 0775, true)) {
            throw new RuntimeException('Nem sikerült létrehozni az ideiglenes daraboló könyvtárat.');
        }

        try {
            $pattern = $burstDir . '/oldal_%04d.pdf';
            $cmd = escapeshellcmd($this->resolvedPdftkBin)
                . ' ' . escapeshellarg($inputFile)
                . ' burst output ' . escapeshellarg($pattern);

            $this->runPdftkCommand($cmd);

            $pageFiles = glob($burstDir . '/oldal_*.pdf') ?: [];
            sort($pageFiles, SORT_NATURAL);

            if ($pageFiles === []) {
                throw new RuntimeException('A PDF szétvágása során nem keletkeztek oldalfájlok.');
            }

            $zip = new ZipArchive();
            if ($zip->open($outputZipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Nem sikerült létrehozni a kimeneti ZIP archívumot.');
            }

            foreach ($pageFiles as $pageFile) {
                $zip->addFile($pageFile, basename($pageFile));
            }
            $zip->close();

            $this->assertNonEmptyFile($outputZipFile, 'A létrehozott ZIP archívum üres lett.');
        } finally {
            $this->removeDirectoryRecursive($burstDir);
        }
    }

    /**
     * PDF védelme megnyitási jelszóval (nyomtatás engedélyezése mellett).
     */
    public function encrypt(string $inputFile, string $password, string $outputFile): void
    {
        $cleanPw = trim($password);
        if ($cleanPw === '') {
            throw new RuntimeException('A PDF titkosításához nem üres jelszó megadása szükséges.');
        }

        $cmd = escapeshellcmd($this->resolvedPdftkBin)
            . ' ' . escapeshellarg($inputFile)
            . ' output ' . escapeshellarg($outputFile)
            . ' user_pw ' . escapeshellarg($cleanPw)
            . ' allow printing';

        $this->runPdftkCommand($cmd);
        $this->assertNonEmptyFile($outputFile, 'A titkosított PDF fájl nem jött létre.');
    }

    /**
     * PDF összes oldalának elforgatása (east = 90° jobbra, west = 90° balra, south = 180°).
     */
    public function rotate(string $inputFile, string $direction, string $outputFile): void
    {
        $dir = match ($direction) {
            'west' => 'west',
            'south' => 'south',
            default => 'east',
        };

        $cmd = escapeshellcmd($this->resolvedPdftkBin)
            . ' ' . escapeshellarg($inputFile)
            . ' cat ' . escapeshellarg('1-end' . $dir)
            . ' output ' . escapeshellarg($outputFile);

        $this->runPdftkCommand($cmd);
        $this->assertNonEmptyFile($outputFile, 'Az elforgatott PDF fájl nem jött létre.');
    }

    /**
     * Vízjel / bélyegző PDF rányomása (multistamp) a fő dokumentum összes oldalára.
     */
    public function watermark(string $mainPdf, string $stampPdf, string $outputFile): void
    {
        $cmd = escapeshellcmd($this->resolvedPdftkBin)
            . ' ' . escapeshellarg($mainPdf)
            . ' multistamp ' . escapeshellarg($stampPdf)
            . ' output ' . escapeshellarg($outputFile);

        $this->runPdftkCommand($cmd);
        $this->assertNonEmptyFile($outputFile, 'A vízjelezett PDF fájl nem jött létre.');
    }

    /**
     * Sérült XREF táblájú vagy szerkezetű PDF újraépítése.
     */
    public function repair(string $inputFile, string $outputFile): void
    {
        $cmd = escapeshellcmd($this->resolvedPdftkBin)
            . ' ' . escapeshellarg($inputFile)
            . ' output ' . escapeshellarg($outputFile);

        $this->runPdftkCommand($cmd);
        $this->assertNonEmptyFile($outputFile, 'A javított PDF fájl nem jött létre.');
    }

    /**
     * Kétoldalasra szkennelt könyvek PDF-jének automatikus könyvgerinc-detektálása (40%-60% sáv legsötétebb
     * függőleges tengelye) és félbevágása külön oldalakra (ZIP képek vagy újraépített egyoldalas PDF).
     *
     * @param null|callable(int, string): void $onProgress
     */
    public function splitBookSpine(
        string $inputFile,
        string $outputFile,
        int $dpi = 250,
        string $outputMode = 'zip_jpg',
        ?callable $onProgress = null,
    ): void {
        if (!$this->isImagickAvailable()) {
            throw new RuntimeException('A Könyvgerinc Szétvágó modulhoz a PHP Imagick kiterjesztés szükséges.');
        }

        $safeDpi = max(120, min(400, $dpi));
        $workDir = $this->config->tempPath('spine_' . bin2hex(random_bytes(8)));
        if (!is_dir($workDir) && !@mkdir($workDir, 0775, true)) {
            throw new RuntimeException('Nem sikerült létrehozni a képfeldolgozó munkakönyvtárat.');
        }

        // Memóriavédelem "cache resources exhausted" hiba ellen
        try {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 512 * 1024 * 1024);
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, 512 * 1024 * 1024);
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_THREAD, 1);
        } catch (\Throwable $e) {
            $this->logger->warning('Imagick erőforráskorlát beállítás nem kritikus figyelmeztetés', ['msg' => $e->getMessage()]);
        }

        try {
            $ping = new Imagick();
            $ping->pingImage($inputFile);
            $pageCount = $ping->getNumberImages();
            $ping->clear();
            $ping->destroy();

            if ($pageCount < 1) {
                throw new RuntimeException('A megadott PDF nem tartalmaz feldolgozható oldalakat.');
            }

            if ($onProgress !== null) {
                $onProgress(8, sprintf('PDF betöltve (%d dupla oldal), gerinc-detektálás indítása...', $pageCount));
            }

            $generatedImages = [];
            for ($i = 0; $i < $pageCount; $i++) {
                $pair = $this->processDoublePageWithSpineDetection($inputFile, $i, $safeDpi, $workDir);
                foreach ($pair as $imgPath) {
                    $generatedImages[] = $imgPath;
                }

                if ($onProgress !== null) {
                    $pct = 10 + (int) round((($i + 1) / $pageCount) * 75);
                    $onProgress($pct, sprintf('Oldalpár feldolgozva: %d / %d', $i + 1, $pageCount));
                }

                gc_collect_cycles();
            }

            if ($generatedImages === []) {
                throw new RuntimeException('Egyetlen oldal sem volt sikeresen szétvágható.');
            }

            if ($outputMode === 'single_pdf') {
                if ($onProgress !== null) {
                    $onProgress(90, 'Szétvágott oldalak összefűzése új egyoldalas PDF dokumentummá...');
                }

                $pdfDoc = new Imagick();
                try {
                    foreach ($generatedImages as $jpgFile) {
                        $pageImg = new Imagick($jpgFile);
                        $pageImg->setImageFormat('pdf');
                        $pdfDoc->addImage($pageImg);
                        $pageImg->clear();
                        $pageImg->destroy();
                    }
                    $pdfDoc->writeImages($outputFile, true);
                } finally {
                    $pdfDoc->clear();
                    $pdfDoc->destroy();
                }
            } else {
                if ($onProgress !== null) {
                    $onProgress(90, 'Szétvágott JPG oldalak csomagolása ZIP archívumba...');
                }

                $zip = new ZipArchive();
                if ($zip->open($outputFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new RuntimeException('Nem sikerült létrehozni a ZIP archívumot.');
                }
                foreach ($generatedImages as $jpgFile) {
                    $zip->addFile($jpgFile, basename($jpgFile));
                }
                $zip->close();
            }

            $this->assertNonEmptyFile($outputFile, 'A gerinc-szétvágás eredményfájlja nem jött létre.');
        } finally {
            $this->removeDirectoryRecursive($workDir);
        }
    }

    /**
     * @return list<string>
     */
    private function processDoublePageWithSpineDetection(
        string $pdfPath,
        int $pageIndex,
        int $dpi,
        string $outputDir,
    ): array {
        $img = new Imagick();
        try {
            $img->setResolution($dpi, $dpi);
            $img->readImage($pdfPath . '[' . $pageIndex . ']');
            $img->setImageBackgroundColor('white');
            $img->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
            $img->setImageFormat('jpg');
            $img->setImageCompressionQuality(86);

            $width = $img->getImageWidth();
            $height = $img->getImageHeight();

            // Gerinc keresése: szürkeárnyalatos 1px magas átlagolás (FILTER_BOX) a 40%–60% tartományban
            $analysis = clone $img;
            $analysis->transformImageColorspace(Imagick::COLORSPACE_GRAY);
            $analysis->resizeImage($width, 1, Imagick::FILTER_BOX, 1);

            $iterator = $analysis->getPixelIterator();
            $row = $iterator->current();

            $startX = (int) floor($width * 0.40);
            $endX = (int) ceil($width * 0.60);
            $minBrightness = 1.0;
            $spineX = (int) floor($width / 2);

            if (is_array($row)) {
                foreach ($row as $x => $pixel) {
                    if ($x >= $startX && $x <= $endX) {
                        $color = $pixel->getColor(true);
                        $brightness = (float) ($color['r'] ?? 1.0);
                        if ($brightness < $minBrightness) {
                            $minBrightness = $brightness;
                            $spineX = (int) $x;
                        }
                    }
                }
            }

            $analysis->clear();
            $analysis->destroy();

            $leftPath = sprintf('%s/page_%03d_1_bal.jpg', $outputDir, $pageIndex + 1);
            $rightPath = sprintf('%s/page_%03d_2_jobb.jpg', $outputDir, $pageIndex + 1);

            $leftPage = clone $img;
            $leftPage->cropImage(max(1, $spineX), $height, 0, 0);
            $leftPage->setImagePage(0, 0, 0, 0);
            $leftPage->writeImage($leftPath);
            $leftPage->clear();
            $leftPage->destroy();

            $rightPage = clone $img;
            $rightPage->cropImage(max(1, $width - $spineX), $height, $spineX, 0);
            $rightPage->setImagePage(0, 0, 0, 0);
            $rightPage->writeImage($rightPath);
            $rightPage->clear();
            $rightPage->destroy();

            return [$leftPath, $rightPath];
        } finally {
            $img->clear();
            $img->destroy();
        }
    }

    /**
     * Biztonságosan szétbontja és ellenőrzi az oldaltartomány kifejezést (pl. "1-5, 8, 11-end").
     *
     * @return list<string>
     */
    private function parseAndValidatePageRanges(string $raw): array
    {
        $normalized = str_replace(',', ' ', trim($raw));
        $parts = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $valid = [];

        foreach ($parts as $part) {
            $token = strtolower(trim($part));
            if (preg_match('/^(?:\d+|end)(?:-(?:\d+|end))?(?:even|odd)?$/', $token) === 1) {
                $valid[] = $token;
            } else {
                return [];
            }
        }

        return $valid;
    }

    private function runPdftkCommand(string $cmd): void
    {
        $envPrefix = 'export PATH=$PATH:/usr/local/bin:/usr/bin:/bin:/snap/bin; ';
        $this->logger->debug('PDFTK parancs indítása', ['cmd' => $cmd]);

        $output = [];
        $exitCode = 0;
        exec($envPrefix . $cmd . ' 2>&1', $output, $exitCode);

        if ($exitCode !== 0) {
            $tail = implode("\n", array_slice($output, -15));
            $this->logger->error('PDFTK végrehajtási hiba', ['exit_code' => $exitCode, 'output' => $tail]);
            throw new RuntimeException(sprintf('A PDF feldolgozás sikertelen lett (pdftk hibakód: %d). Ellenőrizd, hogy a PDF nem sérült vagy jelszóvédett-e!', $exitCode));
        }
    }

    private function assertNonEmptyFile(string $path, string $errorMessage): void
    {
        clearstatcache(true, $path);
        if (!is_file($path) || (int) @filesize($path) === 0) {
            throw new RuntimeException($errorMessage);
        }
    }

    private function detectPdftkBinary(string $configured): string
    {
        $clean = trim($configured);
        if ($clean !== '' && $clean !== 'pdftk' && is_file($clean)) {
            return $clean;
        }

        foreach (['/usr/bin/pdftk', '/usr/local/bin/pdftk', '/snap/bin/pdftk'] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return $clean !== '' ? $clean : 'pdftk';
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $target = $dir . '/' . $item;
                if (is_dir($target)) {
                    $this->removeDirectoryRecursive($target);
                } else {
                    @unlink($target);
                }
            }
        }
        @rmdir($dir);
    }
}