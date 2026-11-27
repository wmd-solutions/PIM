<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: templates/partials/tab-search.php
 * Funkció: PIM / DIA katalógus keresőmező (autofill elleni védelemmel), ékezet-független gyorsszűrő és IntersectionObserver lista.
 *
 * @var callable $e
 * @var callable $t
 */
?>
<div class="flex flex-col gap-5 flex-1 min-h-0">
    <!-- Fő kereső űrlap kéretlen böngésző autofill elleni védelemmel -->
    <form id="diaSearchForm" class="space-y-3" autocomplete="off" novalidate>
        <div class="flex flex-col sm:flex-row gap-2.5">
            <div class="relative flex-1">
                <i class="fa-solid fa-magnifying-glass absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none"></i>
                <input type="search"
                       id="diaSearchInput"
                       name="dia_catalog_q_search"
                       readonly
                       autocomplete="off"
                       autocorrect="off"
                       autocapitalize="off"
                       spellcheck="false"
                       data-lpignore="true"
                       data-1p-ignore="true"
                       data-bwignore="true"
                       data-form-type="other"
                       placeholder="<?= $e($t('search_placeholder')) ?>"
                       class="w-full pl-11 pr-10 py-3.5 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700/80 text-sm sm:text-base text-slate-900 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/60 focus:border-indigo-500 transition shadow-sm">
                <button type="button"
                        id="btnClearSearchInput"
                        title="Mező törlése"
                        class="hidden absolute right-3 top-1/2 -translate-y-1/2 w-7 h-7 rounded-full text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 items-center justify-center transition">
                    <i class="fa-solid fa-xmark text-sm"></i>
                </button>
            </div>

            <button type="submit"
                    id="btnDiaSearchSubmit"
                    class="inline-flex items-center justify-center gap-2 px-6 py-3.5 rounded-2xl bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-500 hover:to-violet-500 active:scale-[0.99] disabled:opacity-50 text-white font-bold text-sm sm:text-base shadow-lg shadow-indigo-500/25 transition shrink-0">
                <i class="fa-solid fa-magnifying-glass"></i>
                <span><?= $e($t('search_btn')) ?></span>
            </button>
        </div>
    </form>

    <!-- Aszinkron lekérdezés folyamatjelző -->
    <div id="searchProgressBox" class="hidden p-4 rounded-2xl bg-indigo-500/10 border border-indigo-500/25 space-y-2.5">
        <div class="flex items-center justify-between gap-3 text-xs sm:text-sm font-semibold text-indigo-700 dark:text-indigo-300">
            <span class="flex items-center gap-2.5">
                <i class="fa-solid fa-circle-notch fa-spin text-indigo-500"></i>
                <span id="searchProgressText"><?= $e($t('search_loading')) ?></span>
            </span>
            <span id="searchProgressPercent" class="font-mono text-xs">10%</span>
        </div>
        <div class="w-full h-2 rounded-full bg-slate-200 dark:bg-slate-800 overflow-hidden">
            <div id="searchProgressBar" class="h-full bg-gradient-to-r from-indigo-500 to-violet-500 rounded-full transition-all duration-300" style="width: 10%"></div>
        </div>
    </div>

    <!-- Másodlagos kliensoldali ékezet-független gyorsszűrő + találatszámláló -->
    <div id="searchToolbar" class="hidden flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 p-3 rounded-2xl bg-slate-100/90 dark:bg-slate-900/70 border border-slate-200/80 dark:border-slate-800">
        <div class="flex items-center gap-2 text-xs font-semibold text-slate-600 dark:text-slate-300">
            <span id="searchResultCountBadge" class="px-2.5 py-1 rounded-lg bg-indigo-500/15 text-indigo-700 dark:text-indigo-300">0 találat</span>
            <span id="searchSourceBadge" class="px-2.5 py-1 rounded-lg bg-emerald-500/15 text-emerald-700 dark:text-emerald-300"></span>
        </div>

        <div class="relative sm:w-80">
            <i class="fa-solid fa-filter absolute left-3.5 top-1/2 -translate-y-1/2 text-xs text-slate-400 pointer-events-none"></i>
            <input type="search"
                   id="diaResultFilterInput"
                   name="dia_instant_local_filter"
                   readonly
                   autocomplete="off"
                   autocorrect="off"
                   autocapitalize="off"
                   spellcheck="false"
                   data-lpignore="true"
                   data-1p-ignore="true"
                   data-form-type="other"
                   placeholder="<?= $e($t('search_filter_placeholder')) ?>"
                   class="w-full pl-9 pr-3 py-2 rounded-xl bg-white dark:bg-slate-950 border border-slate-200 dark:border-slate-700 text-xs sm:text-sm focus:outline-none focus:border-indigo-500 transition">
        </div>
    </div>

    <!-- Találati lista (szakaszos betöltéssel és IntersectionObserver végtelen görgetéssel) -->
    <div id="searchScrollViewport" class="flex-1 min-h-[18rem] max-h-[58dvh] overflow-y-auto pr-1 custom-scrollbar">
        <!-- Üres alapállapot -->
        <div id="searchEmptyState" class="h-full min-h-[16rem] flex flex-col items-center justify-center text-center p-6 text-slate-500 dark:text-slate-400">
            <div class="w-16 h-16 rounded-2xl bg-indigo-500/10 text-indigo-500 flex items-center justify-center mb-4">
                <i class="fa-solid fa-book-bookmark text-2xl"></i>
            </div>
            <p class="text-sm sm:text-base font-medium max-w-md"><?= $e($t('search_no_input')) ?></p>
            <div class="flex flex-wrap justify-center gap-2 mt-4">
                <button type="button" data-quick-query="Kosztolányi" class="quick-query-chip px-3 py-1.5 rounded-full text-xs font-semibold bg-slate-200/80 dark:bg-slate-800 hover:bg-indigo-500 hover:text-white transition">Kosztolányi</button>
                <button type="button" data-quick-query="Szabó Magda" class="quick-query-chip px-3 py-1.5 rounded-full text-xs font-semibold bg-slate-200/80 dark:bg-slate-800 hover:bg-indigo-500 hover:text-white transition">Szabó Magda</button>
                <button type="button" data-quick-query="Örkény István" class="quick-query-chip px-3 py-1.5 rounded-full text-xs font-semibold bg-slate-200/80 dark:bg-slate-800 hover:bg-indigo-500 hover:text-white transition">Örkény István</button>
                <button type="button" data-quick-query="Karinthy" class="quick-query-chip px-3 py-1.5 rounded-full text-xs font-semibold bg-slate-200/80 dark:bg-slate-800 hover:bg-indigo-500 hover:text-white transition">Karinthy</button>
            </div>
        </div>

        <!-- Könyvkártyák konténere -->
        <div id="searchResultsGrid" class="hidden grid grid-cols-1 gap-2.5"></div>

        <!-- IntersectionObserver figyelőpont végtelen görgetéshez -->
        <div id="searchScrollSentinel" class="h-6 w-full"></div>
    </div>
</div>