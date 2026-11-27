<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: templates/partials/header.php
 * Funkció: Glassmorphism fejléc, téma- és karbantartás gombok, szerver-képesség jelzők és reszponzív fülváltó sáv.
 *
 * @var callable $e
 * @var callable $t
 * @var string $appName
 * @var list<array<string, mixed>> $pdfModules
 * @var array<string, bool> $capabilities
 */

$availablePdfCount = count(array_filter(
    $pdfModules,
    static fn(array $m): bool => !empty($m['available'])
));
?>
<header class="glass-panel rounded-3xl shadow-xl border border-white/60 dark:border-slate-800/90 overflow-hidden">
    <div class="bg-gradient-to-r from-indigo-600 via-violet-600 to-purple-700 px-5 py-5 sm:px-7 sm:py-6 text-white relative">
        <div class="flex items-start sm:items-center justify-between gap-4">
            <div class="flex items-center gap-3.5 min-w-0">
                <div class="w-12 h-12 rounded-2xl bg-white/15 backdrop-blur-md flex items-center justify-center shrink-0 shadow-inner border border-white/20">
                    <i class="fa-solid fa-book-open-reader text-2xl text-white"></i>
                </div>
                <div class="min-w-0">
                    <h1 class="text-lg sm:text-2xl font-extrabold tracking-tight truncate">
                        <?= $e($appName) ?>
                    </h1>
                    <p class="text-xs sm:text-sm text-indigo-100/90 line-clamp-2 mt-0.5">
                        <?= $e($t('app_subtitle')) ?>
                    </p>
                </div>
            </div>

            <!-- Gyorsműveletek: Karbantartás + Sötét/Világos téma -->
            <div class="flex items-center gap-2 shrink-0">
                <button type="button"
                        id="btnOpenAdminModal"
                        title="<?= $e($t('admin_button')) ?>"
                        class="inline-flex items-center gap-2 px-3 py-2.5 rounded-xl bg-white/15 hover:bg-white/25 active:scale-95 border border-white/20 text-xs font-semibold text-white transition">
                    <i class="fa-solid fa-shield-halved"></i>
                    <span class="hidden md:inline"><?= $e($t('admin_button')) ?></span>
                </button>

                <button type="button"
                        id="btnThemeToggle"
                        title="<?= $e($t('toggle_dark_mode')) ?>"
                        aria-label="<?= $e($t('toggle_dark_mode')) ?>"
                        class="w-10 h-10 rounded-xl bg-white/15 hover:bg-white/25 active:scale-95 border border-white/20 flex items-center justify-center text-white transition">
                    <i id="themeToggleIcon" class="fa-solid fa-sun text-base"></i>
                </button>
            </div>
        </div>

        <!-- Állapotjelző sáv -->
        <div class="flex flex-wrap items-center gap-2 mt-4 pt-3 border-t border-white/15 text-[11px] font-medium text-indigo-100">
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white/10">
                <span class="w-2 h-2 rounded-full <?= !empty($capabilities['calibre']) ? 'bg-emerald-400' : 'bg-amber-400' ?>"></span>
                <span>Calibre konverter</span>
            </span>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white/10">
                <span class="w-2 h-2 rounded-full <?= !empty($capabilities['opendyslexic_local']) ? 'bg-emerald-400' : 'bg-sky-300' ?>"></span>
                <span>OpenDyslexic betűkészlet</span>
            </span>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white/10">
                <span class="w-2 h-2 rounded-full <?= !empty($capabilities['pdftk']) ? 'bg-emerald-400' : 'bg-amber-400' ?>"></span>
                <span>PDFTK motor</span>
            </span>
            <?php if (!empty($capabilities['imagick'])): ?>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white/10">
                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                    <span>Imagick gerinc-szétvágó</span>
                </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Fő navigációs fülek -->
    <nav class="p-2 sm:p-2.5 bg-white/50 dark:bg-slate-900/60 grid grid-cols-3 gap-1.5 sm:gap-2" role="tablist" aria-label="Fő funkciók">
        <button type="button"
                id="tabBtn-search"
                data-tab-target="search"
                role="tab"
                aria-selected="true"
                aria-controls="tabPanel-search"
                class="app-tab-btn is-active flex items-center justify-center gap-2 py-2.5 sm:py-3 px-3 rounded-2xl text-xs sm:text-sm font-bold transition">
            <i class="fa-solid fa-magnifying-glass"></i>
            <span class="truncate"><?= $e($t('tab_search')) ?></span>
        </button>

        <button type="button"
                id="tabBtn-generator"
                data-tab-target="generator"
                role="tab"
                aria-selected="false"
                aria-controls="tabPanel-generator"
                class="app-tab-btn flex items-center justify-center gap-2 py-2.5 sm:py-3 px-3 rounded-2xl text-xs sm:text-sm font-bold transition">
            <i class="fa-solid fa-book-sparkles fa-wand-magic-sparkles"></i>
            <span class="truncate"><?= $e($t('tab_generator')) ?></span>
        </button>

        <button type="button"
                id="tabBtn-pdf"
                data-tab-target="pdf"
                role="tab"
                aria-selected="false"
                aria-controls="tabPanel-pdf"
                class="app-tab-btn flex items-center justify-center gap-2 py-2.5 sm:py-3 px-3 rounded-2xl text-xs sm:text-sm font-bold transition">
            <i class="fa-solid fa-file-pdf"></i>
            <span class="truncate"><?= $e($t('tab_pdf')) ?></span>
            <span class="hidden sm:inline-flex items-center justify-center px-2 py-0.5 text-[11px] rounded-full bg-indigo-500/15 text-indigo-600 dark:text-indigo-300 font-semibold">
                <?= (int) $availablePdfCount ?>
            </span>
        </button>
    </nav>
</header>