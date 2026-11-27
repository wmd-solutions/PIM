<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/WatermarkPdfModule.php
 * Funkció: Drop-in PDF modul vízjel / bélyegző PDF rányomásához (multistamp) a fő dokumentum összes oldalára.
 */

namespace App\Modules\Tools;

use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class WatermarkPdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'watermark';
    }

    public function getTitle(): string
    {
        return 'Vízjelezés';
    }

    public function getSubtitle(): string
    {
        return 'Bélyegző / vízjel PDF rányomása a dokumentum összes lapjára';
    }

    public function getIcon(): string
    {
        return 'fa-stamp';
    }

    public function getBadgeColor(): string
    {
        return 'sky';
    }

    public function getOrder(): int
    {
        return 50;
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
            'submit_label' => 'Vízjel Alkalmazása',
            'slots' => [
                [
                    'name' => 'main',
                    'label' => '1. Fő PDF dokumentum',
                    'hint' => 'Válaszd ki vagy húzd ide a vízjelezendő fő PDF fájlt',
                    'multiple' => false,
                    'min_files' => 1,
                    'max_files' => 1,
                ],
                [
                    'name' => 'stamp',
                    'label' => '2. Vízjel / Bélyegző PDF fájl',
                    'hint' => 'Válaszd ki vagy húzd ide az egyoldalas vízjel PDF fájlt',
                    'multiple' => false,
                    'min_files' => 1,
                    'max_files' => 1,
                ],
            ],
            'fields' => [],
        ];
    }

    public function validateAndPrepare(array $uploadedSlots, array $params): array
    {
        if (count($uploadedSlots['main'] ?? []) !== 1 || count($uploadedSlots['stamp'] ?? []) !== 1) {
            throw new RuntimeException('Mind a fő PDF dokumentum, mind a vízjel PDF feltöltése kötelező!');
        }

        return [
            'output_ext' => 'pdf',
            'clean_params' => [],
        ];
    }

    public function execute(
        array $uploadedSlots,
        array $params,
        string $outputPath,
        PdfToolkitService $toolkit,
        ?callable $onProgress = null,
    ): void {
        if ($onProgress !== null) {
            $onProgress(45, 'Vízjel rányomása az oldalakra...');
        }
        $toolkit->watermark(
            ($uploadedSlots['main'] ?? [])[0] ?? '',
            ($uploadedSlots['stamp'] ?? [])[0] ?? '',
            $outputPath
        );
    }
}