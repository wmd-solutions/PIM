<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/SpineSplitPdfModule.php
 * Funkció: Drop-in PDF modul kétoldalasra szkennelt könyvek automatikus gerinc-detektálással történő félbevágásához (Imagick alapú).
 */

namespace App\Modules\Tools;

use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class SpineSplitPdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'spine_split';
    }

    public function getTitle(): string
    {
        return 'Könyvgerinc Szétvágó';
    }

    public function getSubtitle(): string
    {
        return 'Kétoldalasra szkennelt könyv félbevágása automatikus gerinc-felismeréssel';
    }

    public function getIcon(): string
    {
        return 'fa-book-open';
    }

    public function getBadgeColor(): string
    {
        return 'violet';
    }

    public function getOrder(): int
    {
        return 70;
    }

    public function isAvailable(PdfToolkitService $toolkit): bool
    {
        return $toolkit->isImagickAvailable();
    }

    public function getUnavailableReason(PdfToolkitService $toolkit): ?string
    {
        return $toolkit->isImagickAvailable() ? null : 'A PHP Imagick kiterjesztés nem aktív a szerveren.';
    }

    public function getClientSchema(PdfToolkitService $toolkit): array
    {
        return [
            'chunked_upload' => false,
            'submit_label' => 'Könyvgerinc Felismerése és Szétvágása',
            'slots' => [
                [
                    'name' => 'files',
                    'label' => 'Kétoldalasra szkennelt PDF könyv',
                    'hint' => 'Húzz ide EGY szkennelt PDF-et — az algoritmus megkeresi a gerinc árnyékát és külön bal/jobb oldalakra vágja',
                    'multiple' => false,
                    'min_files' => 1,
                    'max_files' => 1,
                ],
            ],
            'fields' => [
                [
                    'name' => 'output_mode',
                    'type' => 'radio',
                    'label' => 'Kimeneti formátum',
                    'default' => 'single_pdf',
                    'options' => [
                        ['value' => 'single_pdf', 'label' => 'Új, egyoldalasra fűzött PDF dokumentum (.pdf)'],
                        ['value' => 'zip_jpg', 'label' => 'Szétvágott JPG oldalképek ZIP archívumban (.zip)'],
                    ],
                ],
                [
                    'name' => 'dpi',
                    'type' => 'select',
                    'label' => 'Feldolgozási felbontás (DPI)',
                    'default' => '250',
                    'options' => [
                        ['value' => '150', 'label' => '150 DPI — Gyors feldolgozás, kisebb fájlméret'],
                        ['value' => '250', 'label' => '250 DPI — Ajánlott egyensúly (éles szöveg)'],
                        ['value' => '300', 'label' => '300 DPI — Archív / OCR minőség (lassabb)'],
                    ],
                ],
            ],
        ];
    }

    public function validateAndPrepare(array $uploadedSlots, array $params): array
    {
        if (count($uploadedSlots['files'] ?? []) !== 1) {
            throw new RuntimeException('Kérlek, tölts fel egy szkennelt PDF fájlt a könyvgerinc-szétvágáshoz!');
        }

        $outputMode = ((string) ($params['output_mode'] ?? 'single_pdf')) === 'zip_jpg' ? 'zip_jpg' : 'single_pdf';
        $dpi = match ((int) ($params['dpi'] ?? 250)) {
            150 => 150,
            300 => 300,
            default => 250,
        };

        return [
            'output_ext' => $outputMode === 'single_pdf' ? 'pdf' : 'zip',
            'clean_params' => [
                'output_mode' => $outputMode,
                'dpi' => $dpi,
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
        $toolkit->splitBookSpine(
            ($uploadedSlots['files'] ?? [])[0] ?? '',
            $outputPath,
            (int) ($params['dpi'] ?? 250),
            (string) ($params['output_mode'] ?? 'single_pdf'),
            $onProgress
        );
    }
}