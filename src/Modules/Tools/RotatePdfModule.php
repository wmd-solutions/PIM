<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/Tools/RotatePdfModule.php
 * Funkció: Drop-in PDF modul az összes oldal 90° jobbra, 90° balra vagy 180°-os elforgatásához.
 */

namespace App\Modules\Tools;

use App\Modules\ToolModuleInterface;
use App\Services\PdfToolkitService;
use RuntimeException;

final class RotatePdfModule implements ToolModuleInterface
{
    public function getKey(): string
    {
        return 'rotate';
    }

    public function getTitle(): string
    {
        return 'Forgatás';
    }

    public function getSubtitle(): string
    {
        return 'Oldalak elforgatása 90°-kal jobbra, balra vagy 180°-kal';
    }

    public function getIcon(): string
    {
        return 'fa-rotate-right';
    }

    public function getBadgeColor(): string
    {
        return 'emerald';
    }

    public function getOrder(): int
    {
        return 40;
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
            'submit_label' => 'Oldalak Elforgatása',
            'slots' => [
                [
                    'name' => 'files',
                    'label' => 'Forgatandó PDF dokumentum',
                    'hint' => 'Húzz ide EGY PDF fájlt vagy kattints a tallózáshoz',
                    'multiple' => false,
                    'min_files' => 1,
                    'max_files' => 1,
                ],
            ],
            'fields' => [
                [
                    'name' => 'rotation',
                    'type' => 'select',
                    'label' => 'Forgatás iránya',
                    'default' => 'east',
                    'options' => [
                        ['value' => 'east', 'label' => '90° Jobbra (óramutató járásával megegyező)'],
                        ['value' => 'west', 'label' => '90° Balra (óramutató járásával ellentétes)'],
                        ['value' => 'south', 'label' => '180° Fejjel lefelé'],
                    ],
                ],
            ],
        ];
    }

    public function validateAndPrepare(array $uploadedSlots, array $params): array
    {
        if (count($uploadedSlots['files'] ?? []) !== 1) {
            throw new RuntimeException('Kérlek, tölts fel egy PDF fájlt az elforgatáshoz!');
        }

        $rot = match ((string) ($params['rotation'] ?? 'east')) {
            'west' => 'west',
            'south' => 'south',
            default => 'east',
        };

        return [
            'output_ext' => 'pdf',
            'clean_params' => ['rotation' => $rot],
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
            $onProgress(45, 'Oldalak elforgatása...');
        }
        $toolkit->rotate(
            ($uploadedSlots['files'] ?? [])[0] ?? '',
            (string) ($params['rotation'] ?? 'east'),
            $outputPath
        );
    }
}