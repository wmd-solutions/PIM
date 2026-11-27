<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/SplitPdfModule.php
 * Funkció: Drop-in PDF modul oldalak egyenkénti ZIP-be darabolásához vagy megadott oldaltartományok kivonásához.
 */

namespace App\Modules\Tools;

use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class SplitPdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'split';
    }

    public function getTitle(): string
    {
        return 'Szétvágás / Kivonás';
    }

    public function getSubtitle(): string
    {
        return 'Minden oldal külön PDF-be (ZIP) vagy megadott oldalak kivonása';
    }

    public function getIcon(): string
    {
        return 'fa-scissors';
    }

    public function getBadgeColor(): string
    {
        return 'rose';
    }

    public function getOrder(): int
    {
        return 20;
    }

    public function isAvailable(PdfToolkitService $toolkit): bool
    {
        return $toolkit->isPdftkAvailable();
    }

    public function getUnavailableReason(PdfToolkitService $toolkit): ?string
    {
        return $toolkit->isPdftkAvailable() ? null : 'A pdftk parancssori eszköz nem érhető el a szerveren.';
    }

    public function getClientSchema(PdfToolkitService $toolkit): array
    {
        return [
            'chunked_upload' => false,
            'submit_label' => 'Szétvágás Indítása',
            'slots' => [
                [
                    'name' => 'files',
                    'label' => 'Forrás PDF dokumentum',
                    'hint' => 'Húzz ide EGY PDF fájlt vagy kattints a tallózáshoz',
                    'multiple' => false,
                    'min_files' => 1,
                    'max_files' => 1,
                ],
            ],
            'fields' => [
                [
                    'name' => 'split_mode',
                    'type' => 'radio',
                    'label' => 'Vágás módja',
                    'default' => 'burst_zip',
                    'options' => [
                        [
                            'value' => 'burst_zip',
                            'label' => 'Minden oldal külön PDF fájlba vágása (egyetlen ZIP csomagban)',
                        ],
                        [
                            'value' => 'extract_pages',
                            'label' => 'Megadott oldalak kivonása (egyetlen új PDF dokumentumba)',
                        ],
                    ],
                ],
                [
                    'name' => 'pages',
                    'type' => 'text',
                    'label' => 'Kivonandó oldalak tartománya',
                    'placeholder' => 'Példa: 1-5, 8, 11-end',
                    'visible_when' => ['field' => 'split_mode', 'equals' => 'extract_pages'],
                ],
            ],
        ];
    }

    public function validateAndPrepare(array $uploadedSlots, array $params): array
    {
        $files = $uploadedSlots['files'] ?? [];
        if (count($files) !== 1) {
            throw new RuntimeException('Kérlek, pontosan egy PDF fájlt tölts fel a szétvágáshoz!');
        }

        $mode = (string) ($params['split_mode'] ?? 'burst_zip');
        $pages = trim((string) ($params['pages'] ?? ''));

        if ($mode === 'extract_pages' && $pages === '') {
            throw new RuntimeException('Kérlek, add meg a kivonandó oldalak tartományát (pl. 1-5, 8)!');
        }

        return [
            'output_ext' => $mode === 'extract_pages' ? 'pdf' : 'zip',
            'clean_params' => [
                'split_mode' => $mode,
                'pages' => $pages,
            ],
        ];
    }

    public function execute(
        array $uploadedSlots,
        array $params,
        string $outputPath,
        PdfToolkitService $toolkit,
        ?callable $onProgress = null,
    ): void {
        $inputFile = ($uploadedSlots['files'] ?? [])[0] ?? '';
        $mode = (string) ($params['split_mode'] ?? 'burst_zip');
        $pages = (string) ($params['pages'] ?? '');

        if ($mode === 'extract_pages') {
            if ($onProgress !== null) {
                $onProgress(40, 'Kiválasztott oldalak kivonása új PDF-be...');
            }
            $toolkit->splitExtractPages($inputFile, $pages, $outputPath);
            return;
        }

        if ($onProgress !== null) {
            $onProgress(40, 'Oldalak szétvágása és ZIP csomag összeállítása...');
        }
        $toolkit->splitBurstToZip($inputFile, $outputPath);
    }
}