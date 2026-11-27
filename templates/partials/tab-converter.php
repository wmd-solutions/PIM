<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: templates/partials/tab-converter.php
 * Funkció: DIA olvasói URL alapú e-könyv letöltő, Calibre formátumválasztó, OpenDyslexic kapcsoló, QR-kód és önmegsemmisítő letöltés.
 *
 * @var callable $e
 * @var callable $t
 * @var array<string, bool> $capabilities
 */
?>
<div class="space-y-6">
    <!-- Összecsukható kézi útmutató -->
    <details class="group rounded-2xl bg-indigo-500/10 dark:bg-indigo-950/35 border border-indigo-500/25 p-4">
        <summary class="cursor-pointer list-none flex items-center justify-between gap-3 text-sm font-bold text-indigo-800 dark:text-indigo-200 select-none">
            <span class="flex items-center gap-2.5">
                <i class="fa-solid fa-circle-info text-indigo-500"></i>
                <span><?= $e($t('gen_manual_title')) ?></span>
            </span>
            <i class="fa-solid fa-chevron-down text-xs transition-transform group-open:rotate-180"></i>
        </summary>
        <ol class="mt-3 pt-3 border-t border-indigo-500/20 list-decimal list-inside space-y-1.5 text-xs sm:text-sm text-slate-700 dark:text-slate-300">
            <li><?= $e($t('gen_manual_step1')) ?></li>
            <li><?= $e($t('gen_manual_step2')) ?></li>
            <li><?= $e($t('gen_manual_step3')) ?></li>
        </ol>
    </details>

    <!-- Konvertáló űrlap -->
    <form id="ebookConvertForm" class="space-y-5" autocomplete="off">
        <div>
            <label for="readerUrlInput" class="block text-xs sm:text-sm font-bold uppercase tracking-wider text-slate-600 dark:text-slate-300 mb-2">
                <?= $e($t('label_reader_url')) ?>
            </label>
            <div class="relative">
                <i class="fa-solid fa-link absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none"></i>
                <input type="url"
                       id="readerUrlInput"
                       name="reader_url"
                       required
                       autocomplete="off"
                       data-lpignore="true"
                       placeholder="<?= $e($t('placeholder_reader_url')) ?>"
                       class="w-full pl-11 pr-4 py-3.5 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700/80 text-sm sm:text-base focus:outline-none focus:ring-2 focus:ring-indigo-500/60 focus:border-indigo-500 transition">
            </div>
        </div>

        <div class="grid sm:grid-cols-2 gap-4">
            <div>
                <label for="ebookFormatSelect" class="block text-xs sm:text-sm font-bold uppercase tracking-wider text-slate-600 dark:text-slate-300 mb-2">
                    <?= $e($t('label_format')) ?>
                </label>
                <select id="ebookFormatSelect"
                        name="format"
                        class="w-full px-4 py-3.5 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700/80 text-sm sm:text-base font-medium focus:outline-none focus:ring-2 focus:ring-indigo-500/60 focus:border-indigo-500 transition">
                    <option value="epub" selected><?= $e($t('format_epub')) ?></option>
                    <option value="azw3"><?= $e($t('format_azw3')) ?></option>
                    <option value="mobi"><?= $e($t('format_mobi')) ?></option>
                    <option value="pdf"><?= $e($t('format_pdf')) ?></option>
                    <option value="docx"><?= $e($t('format_docx')) ?></option>
                    <option value="fb2"><?= $e($t('format_fb2')) ?></option>
                    <option value="txt"><?= $e($t('format_txt')) ?></option>
                    <option value="rtf"><?= $e($t('format_rtf')) ?></option>
                </select>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
                    <?= $e($t('format_info')) ?>
                </p>
            </div>

            <!-- OpenDyslexic akadálymentesítő kapcsoló -->
            <div class="flex flex-col justify-between p-4 rounded-2xl bg-slate-100/90 dark:bg-slate-900/80 border border-slate-200 dark:border-slate-800">
                <label for="useOpenDyslexicToggle" class="flex items-start justify-between gap-3 cursor-pointer">
                    <div>
                        <span class="text-sm font-bold text-slate-800 dark:text-slate-100 block">
                            <?= $e($t('label_dyslexic')) ?>
                        </span>
                        <span class="text-xs text-slate-500 dark:text-slate-400 block mt-1">
                            <?= $e($t('info_dyslexic')) ?>
                        </span>
                    </div>
                    <input type="checkbox"
                           id="useOpenDyslexicToggle"
                           name="use_opendyslexic"
                           class="mt-1 w-5 h-5 rounded accent-indigo-600 shrink-0 cursor-pointer">
                </label>

                <?php if (!empty($capabilities['opendyslexic_local'])): ?>
                    <div class="mt-2 pt-2 border-t border-slate-200 dark:border-slate-800 text-[11px] text-emerald-600 dark:text-emerald-400 font-semibold flex items-center gap-1.5">
                        <i class="fa-solid fa-font"></i>
                        <span>Helyi fonts/OpenDyslexic/ betűkészlet aktív</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <button type="submit"
                id="btnConvertSubmit"
                class="w-full py-4 px-6 rounded-2xl bg-gradient-to-r from-indigo-600 to-violet-600 hover:from-indigo-500 hover:to-violet-500 active:scale-[0.99] disabled:opacity-50 text-white font-bold text-base shadow-xl shadow-indigo-500/25 transition flex items-center justify-center gap-2.5">
            <i class="fa-solid fa-bolt"></i>
            <span><?= $e($t('btn_generate')) ?></span>
        </button>
    </form>

    <!-- Konvertálási folyamatjelző -->
    <div id="convertProgressBox" class="hidden p-5 rounded-2xl bg-indigo-500/10 border border-indigo-500/25 space-y-3">
        <div class="flex items-center justify-between gap-3 text-sm font-semibold text-indigo-700 dark:text-indigo-300">
            <span class="flex items-center gap-2.5">
                <i class="fa-solid fa-gear fa-spin text-indigo-500"></i>
                <span id="convertProgressText"><?= $e($t('text_processing')) ?></span>
            </span>
            <span id="convertProgressPercent" class="font-mono text-xs">10%</span>
        </div>
        <div class="w-full h-2.5 rounded-full bg-slate-200 dark:bg-slate-800 overflow-hidden">
            <div id="convertProgressBar" class="h-full bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500 rounded-full transition-all duration-300" style="width: 10%"></div>
        </div>
    </div>

    <!-- Elkészült könyv letöltőkártya -->
    <div id="convertResultBox" class="hidden p-5 sm:p-6 rounded-3xl bg-emerald-500/10 dark:bg-emerald-950/30 border border-emerald-500/30 space-y-4">
        <div class="flex items-center gap-3 text-emerald-700 dark:text-emerald-300 font-bold">
            <i class="fa-solid fa-circle-check text-xl text-emerald-500"></i>
            <span><?= $e($t('res_filename_label')) ?></span>
        </div>

        <div class="flex items-center justify-between gap-3 p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-amber-900 dark:text-amber-200 font-mono text-xs sm:text-sm break-all">
            <span id="convertResultFilename" class="font-semibold"></span>
            <button type="button"
                    id="btnCopyConvertFilename"
                    title="Fájlnév másolása"
                    class="shrink-0 px-3 py-1.5 rounded-xl bg-amber-500/20 hover:bg-amber-500/30 text-amber-800 dark:text-amber-200 transition">
                <i class="fa-regular fa-copy"></i>
            </button>
        </div>

        <a href="#"
           id="btnConvertDownload"
           class="w-full py-3.5 px-6 rounded-2xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-center shadow-lg shadow-emerald-600/25 transition flex items-center justify-center gap-2">
            <i class="fa-solid fa-download"></i>
            <span><?= $e($t('btn_download')) ?></span>
        </a>

        <!-- 3 rétegű önmegsemmisítés figyelmeztetés (szerveroldali generált fájloknál) -->
        <p id="convertSelfDestructNotice" class="hidden text-center text-xs font-bold text-rose-600 dark:text-rose-400">
            <i class="fa-solid fa-user-shield mr-1"></i>
            <?= $e($t('security_self_destruct_notice')) ?>
        </p>

        <!-- QR-kód blokk (nyilvános direkt EPUB linkeknél mobil átküldéshez) -->
        <div id="convertQrWrapper" class="hidden pt-3 border-t border-emerald-500/20 flex flex-col items-center gap-2">
            <span class="text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                <?= $e($t('res_qr_label')) ?>
            </span>
            <div id="convertQrContainer" class="p-3 bg-white rounded-2xl shadow-md"></div>
        </div>
    </div>
</div>