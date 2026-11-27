<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/EncryptPdfModule.php
 * Funkció: Drop-in PDF modul PDF dokumentum megnyitási jelszóval való védelméhez.
 */

namespace App\Modules\Tools;

use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class EncryptPdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'encrypt';
    }

    public function getTitle(): string
    {
        return 'Titkosítás';
    }

    public function getSubtitle(): string
    {
        return 'Megnyitási jelszavas védelem hozzáadása a PDF fájlhoz';
    }

    public function getIcon(): string
    {
        return 'fa-lock';
    }

    public function getBadgeColor(): string
    {
        return 'amber';
    }

    public function getOrder(): int
    {
        return 30;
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
            'submit_label' => 'PDF Titkosítása',
            'slots' => [
                [
                    'name' => 'files',
                    'label' => 'Titkosítandó PDF dokumentum',
                    'hint' => 'Húzz ide EGY PDF fájlt vagy kattints a tallózáshoz',
                    'multiple' => false,
                    'min_files' => 1,
                    'max_files' => 1,
                ],
            ],
            'fields' => [
                [
                    'name' => 'pdf_open_password',
                    'type' => 'password',
                    'label' => 'Jelszó a PDF megnyitásához',
                    'placeholder' => 'Adj meg egy biztonságos megnyitási jelszót...',
                    'required' => true,
                ],
            ],
        ];
    }

    public function validateAndPrepare(array $uploadedSlots, array $params): array
    {
        if (count($uploadedSlots['files'] ?? []) !== 1) {
            throw new RuntimeException('Kérlek, tölts fel egy PDF fájlt a titkosításhoz!');
        }

        $pw = trim((string) ($params['pdf_open_password'] ?? ''));
        if ($pw === '') {
            throw new RuntimeException('A PDF titkosításához kötelező megadni a megnyitási jelszót!');
        }

        return [
            'output_ext' => 'pdf',
            'clean_params' => ['pdf_open_password' => $pw],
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
            $onProgress(45, 'PDF titkosítása jelszóval...');
        }
        $toolkit->encrypt(
            ($uploadedSlots['files'] ?? [])[0] ?? '',
            (string) ($params['pdf_open_password'] ?? ''),
            $outputPath
        );
    }
}