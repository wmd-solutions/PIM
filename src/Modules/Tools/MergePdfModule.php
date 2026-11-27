<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/MergePdfModule.php
 * Funkció: Drop-in PDF modul több PDF dokumentum (akár 300 db, chunked feltöltéssel) egyetlen fájlba fűzéséhez.
 */

namespace App\Modules\Tools;

use App\Config\AppConfig;
use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class MergePdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'merge';
    }

    public function getTitle(): string
    {
        return 'Összefűzés';
    }

    public function getSubtitle(): string
    {
        return 'Több PDF dokumentum egyesítése egyetlen fájlba (max. 300 db)';
    }

    public function getIcon(): string
    {
        return 'fa-object-group';
    }

    public function getBadgeColor(): string
    {
        return 'indigo';
    }

    public function getOrder(): int
    {
        return 10;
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
            'chunked_upload' => true,
            'submit_label' => 'Kiválasztott PDF-ek Összefűzése',
            'slots' => [
                [
                    'name' => 'files',
                    'label' => 'Összefűzendő PDF dokumentumok (a lista sorrendjében)',
                    'hint' => 'Húzd ide a PDF fájlokat vagy kattints a tallózáshoz (legalább 2, legfeljebb 300 fájl)',
                    'multiple' => true,
                    'min_files' => 2,
                    'max_files' => AppConfig::MAX_MERGE_FILES,
                    'sortable' => true,
                ],
            ],
            'fields' => [],
        ];
    }

    public function validateAndPrepare(array $uploadedSlots, array $params): array
    {
        $files = $uploadedSlots['files'] ?? [];
        if (count($files) < 2) {
            throw new RuntimeException('Legalább 2 PDF fájl szükséges az összefűzéshez!');
        }
        if (count($files) > AppConfig::MAX_MERGE_FILES) {
            throw new RuntimeException('Biztonsági korlát: legfeljebb ' . AppConfig::MAX_MERGE_FILES . ' fájl fűzhető össze!');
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
            $onProgress(35, 'PDF fájlok összefűzése folyamatban (pdftk)...');
        }
        $toolkit->merge($uploadedSlots['files'] ?? [], $outputPath);
    }
}