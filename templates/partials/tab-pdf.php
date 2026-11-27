<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: templates/partials/tab-pdf.php
 * Funkció: Automatikusan felderített Drop-in PDF eszközök kártyarácsa és dinamikus munkaterülete.
 *
 * @var callable $e
 * @var callable $t
 * @var list<array<string, mixed>> $pdfModules
 */

$colorStyles = [
    'indigo' => 'bg-indigo-500/15 text-indigo-600 dark:text-indigo-400 border-indigo-500/25',
    'rose' => 'bg-rose-500/15 text-rose-600 dark:text-rose-400 border-rose-500/25',
    'amber' => 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border-amber-500/25',
    'emerald' => 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border-emerald-500/25',
    'sky' => 'bg-sky-500/15 text-sky-600 dark:text-sky-400 border-sky-500/25',
    'slate' => 'bg-slate-500/15 text-slate-600 dark:text-slate-300 border-slate-500/25',
    'violet' => 'bg-violet-500/15 text-violet-600 dark:text-violet-400 border-violet-500/25',
];
?>
<div class="space-y-5 flex-1">
    <!-- 1. Nézet: Eszközkártyák rácsa (SSR renderelve az azonnali megjelenítésért) -->
    <div id="pdfMenuContainer" class="space-y-5">
        <div class="p-4 rounded-2xl bg-indigo-500/10 dark:bg-indigo-950/35 border border-indigo-500/25 flex items-start gap-3.5">
            <i class="fa-solid fa-screwdriver-wrench text-indigo-500 text-lg mt-0.5"></i>
            <div>
                <h2 class="text-sm font-bold text-indigo-900 dark:text-indigo-200"><?= $e($t('pdf_intro_title')) ?></h2>
                <p class="text-xs sm:text-sm text-slate-600 dark:text-slate-300 mt-0.5"><?= $e($t('pdf_intro_desc')) ?></p>
            </div>
        </div>

        <div id="pdfToolCardsGrid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
            <?php foreach ($pdfModules as $mod): ?>
                <?php
                    $colorKey = (string) ($mod['color'] ?? 'indigo');
                    $badgeStyle = $colorStyles[$colorKey] ?? $colorStyles['indigo'];
                    $isAvail = !empty($mod['available']);
                ?>
                <button type="button"
                        data-pdf-tool-key="<?= $e($mod['key']) ?>"
                        <?= !$isAvail ? 'disabled' : '' ?>
                        class="pdf-tool-card group text-left p-5 rounded-3xl bg-white/80 dark:bg-slate-900/80 border border-slate-200/90 dark:border-slate-800 hover:border-indigo-500 dark:hover:border-indigo-500 hover:-translate-y-1 hover:shadow-xl disabled:opacity-50 disabled:pointer-events-none transition-all duration-200 flex flex-col justify-between gap-4">
                    <div class="space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <span class="w-12 h-12 rounded-2xl border flex items-center justify-center <?= $e($badgeStyle) ?> group-hover:scale-110 transition-transform">
                                <i class="fa-solid <?= $e($mod['icon']) ?> text-xl"></i>
                            </span>
                            <?php if (!$isAvail): ?>
                                <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-amber-500/15 text-amber-600 dark:text-amber-300">
                                    Inaktív motor
                                </span>
                            <?php else: ?>
                                <i class="fa-solid fa-arrow-right text-xs text-slate-400 group-hover:text-indigo-500 group-hover:translate-x-1 transition-all"></i>
                            <?php endif; ?>
                        </div>

                        <div>
                            <h3 class="font-bold text-base text-slate-900 dark:text-white"><?= $e($mod['title']) ?></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 leading-relaxed"><?= $e($mod['subtitle']) ?></p>
                        </div>
                    </div>

                    <?php if (!$isAvail && !empty($mod['unavailable_reason'])): ?>
                        <div class="text-[11px] text-amber-600 dark:text-amber-400 pt-2 border-t border-slate-200 dark:border-slate-800">
                            <?= $e($mod['unavailable_reason']) ?>
                        </div>
                    <?php endif; ?>
                </button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- 2. Nézet: Kiválasztott Drop-in PDF Modul Dinamikus Munkaterülete -->
    <div id="pdfWorkspaceContainer" class="hidden space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 pb-3 border-b border-slate-200 dark:border-slate-800">
            <button type="button"
                    id="btnBackToPdfMenu"
                    class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-slate-200/80 dark:bg-slate-800 hover:bg-slate-300 dark:hover:bg-slate-700 text-xs sm:text-sm font-semibold transition">
                <i class="fa-solid fa-arrow-left"></i>
                <span><?= $e($t('pdf_back_to_menu')) ?></span>
            </button>

            <div class="flex items-center gap-2.5">
                <i id="pdfActiveToolIcon" class="fa-solid fa-file-pdf text-indigo-500 text-lg"></i>
                <h2 id="pdfActiveToolTitle" class="text-base sm:text-lg font-extrabold text-slate-900 dark:text-white"></h2>
            </div>
        </div>

        <!-- Dinamikusan felépített fájlbekérő zónák (slots) és beállító mezők (fields) -->
        <form id="pdfDynamicForm" class="space-y-5" autocomplete="off">
            <div id="pdfDynamicSlots" class="space-y-4"></div>
            <div id="pdfDynamicFields" class="space-y-4"></div>

            <button type="submit"
                    id="btnExecutePdfTool"
                    disabled
                    class="w-full py-4 px-6 rounded-2xl bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-500 hover:to-violet-500 disabled:opacity-40 disabled:pointer-events-none text-white font-bold text-base shadow-xl shadow-indigo-500/25 transition flex items-center justify-center gap-2.5">
                <i class="fa-solid fa-play"></i>
                <span id="btnExecutePdfToolLabel"><?= $e($t('pdf_execute_btn')) ?></span>
            </button>
        </form>

        <!-- Feltöltési és feldolgozási folyamatjelző -->
        <div id="pdfProgressBox" class="hidden p-5 rounded-2xl bg-indigo-500/10 border border-indigo-500/25 space-y-3">
            <div class="flex items-center justify-between gap-3 text-sm font-semibold text-indigo-700 dark:text-indigo-300">
                <span class="flex items-center gap-2.5">
                    <i class="fa-solid fa-spinner fa-spin text-indigo-500"></i>
                    <span id="pdfProgressText"><?= $e($t('pdf_uploading')) ?></span>
                </span>
                <span id="pdfProgressPercent" class="font-mono text-xs">0%</span>
            </div>
            <div class="w-full h-2.5 rounded-full bg-slate-200 dark:bg-slate-800 overflow-hidden">
                <div id="pdfProgressBar" class="h-full bg-gradient-to-r from-indigo-500 to-violet-500 rounded-full transition-all duration-300" style="width: 0%"></div>
            </div>
        </div>

        <!-- Eredménykártya önmegsemmisítő letöltéssel -->
        <div id="pdfResultBox" class="hidden p-5 sm:p-6 rounded-3xl bg-emerald-500/10 dark:bg-emerald-950/30 border border-emerald-500/30 space-y-4">
            <div class="flex items-center gap-3 text-emerald-700 dark:text-emerald-300 font-bold">
                <i class="fa-solid fa-circle-check text-xl text-emerald-500"></i>
                <span>A PDF művelet sikeresen elkészült!</span>
            </div>

            <div class="flex items-center justify-between gap-3 p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-amber-900 dark:text-amber-200 font-mono text-xs sm:text-sm break-all">
                <span id="pdfResultFilename" class="font-semibold"></span>
                <button type="button"
                        id="btnCopyPdfFilename"
                        title="Fájlnév másolása"
                        class="shrink-0 px-3 py-1.5 rounded-xl bg-amber-500/20 hover:bg-amber-500/30 text-amber-800 dark:text-amber-200 transition">
                    <i class="fa-regular fa-copy"></i>
                </button>
            </div>

            <a href="#"
               id="btnPdfDownload"
               class="w-full py-3.5 px-6 rounded-2xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-center shadow-lg shadow-emerald-600/25 transition flex items-center justify-center gap-2">
                <i class="fa-solid fa-download"></i>
                <span><?= $e($t('btn_download')) ?></span>
            </a>

            <p class="text-center text-xs font-bold text-rose-600 dark:text-rose-400">
                <i class="fa-solid fa-user-shield mr-1"></i>
                <?= $e($t('security_self_destruct_notice')) ?>
            </p>
        </div>
    </div>
</div>