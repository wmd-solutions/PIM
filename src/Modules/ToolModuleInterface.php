<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Modules/ToolModuleInterface.php
 * Funkció: Egységes szerződés a src/Modules/Tools/ mappába másolható (drop-in) PDF eszközmodulokhoz.
 */

namespace App\Modules;

use App\Services\PdfToolkitService;

interface ToolModuleInterface
{
    /**
     * Egyedi azonosító kulcs (pl. 'merge', 'split', 'spine_split').
     */
    public function getKey(): string;

    /**
     * Megjelenített magyar cím.
     */
    public function getTitle(): string;

    /**
     * Kártyán megjelenő rövid leírás.
     */
    public function getSubtitle(): string;

    /**
     * Font Awesome ikon osztály (pl. 'fa-object-group').
     */
    public function getIcon(): string;

    /**
     * UI színséma kulcs ('indigo' | 'rose' | 'amber' | 'emerald' | 'sky' | 'slate' | 'violet').
     */
    public function getBadgeColor(): string;

    /**
     * Megjelenési sorrend a felületen.
     */
    public function getOrder(): int;

    /**
     * Elérhető-e a szükséges szerveroldali motor (pl. pdftk vagy Imagick).
     */
    public function isAvailable(PdfToolkitService $toolkit): bool;

    /**
     * Ha nem érhető el, a felhasználónak megjelenítendő magyarázat.
     */
    public function getUnavailableReason(PdfToolkitService $toolkit): ?string;

    /**
     * Kliensoldali űrlap- és fájlbekérő séma, amely alapján a frontend dinamikusan felépíti a munkaterületet.
     *
     * @return array<string, mixed>
     */
    public function getClientSchema(PdfToolkitService $toolkit): array;

    /**
     * Ellenőrzi a feltöltött fájl-slotokat és űrlapparamétereket a job indítása előtt.
     *
     * @param array<string, list<string>> $uploadedSlots
     * @param array<string, mixed> $params
     * @return array{output_ext: string, clean_params: array<string, mixed>}
     */
    public function validateAndPrepare(array $uploadedSlots, array $params): array;

    /**
     * Végrehajtja a PDF műveletet a háttérmunkásban vagy lépéses feldolgozóban.
     *
     * @param array<string, list<string>> $uploadedSlots
     * @param array<string, mixed> $params
     * @param null|callable(int, string): void $onProgress
     */
    public function execute(
        array $uploadedSlots,
        array $params,
        string $outputPath,
        PdfToolkitService $toolkit,
        ?callable $onProgress = null,
    ): void;
}