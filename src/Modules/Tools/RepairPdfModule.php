<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/RepairPdfModule.php
 * Funkció: Drop-in PDF modul sérült XREF táblájú vagy belső struktúrájú PDF fájlok helyreállításához.
 */

namespace App\Modules\Tools;

use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class RepairPdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'repair';
    }

    public function getTitle(): string
    {
        return 'Struktúra Javítás';
    }

    public function getSubtitle(): string
    {
        return 'Sérült XREF táblájú vagy hibás PDF dokumentum helyreállítása';
    }

    public function getIcon(): string
    {
        return 'fa-screwdriver-wrench';
    }

    public function getBadgeColor(): string
    {
        return 'slate';
    }

    public function getOrder(): int
    {
        return 60;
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
            'submit_label' => 'PDF Helyreállítása',
            'slots' => [
                [
                    'name' => 'files',
                    'label' => 'Sérült PDF dokumentum',
                    'hint' => 'Húzd ide a javítandó PDF fájlt vagy kattints a tallózáshoz',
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
        if (count($uploadedSlots['files'] ?? []) !== 1) {
            throw new RuntimeException('Kérlek, tölts fel egy PDF fájlt a helyreállításhoz!');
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
            $onProgress(45, 'PDF XREF tábla és belső szerkezet újraépítése...');
        }
        $toolkit->repair(($uploadedSlots['files'] ?? [])[0] ?? '', $outputPath);
    }
}