<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: templates/partials/modals.php
 * Funkció: Egyedi modális megerősítő ablak (confirm() kiváltására) és jelszóval védett Adminisztrátori Karbantartó Központ.
 *
 * @var callable $e
 */
?>
<!-- 1. Egyedi Megerősítő Modál (natív confirm() szigorú kiváltása) -->
<div id="appConfirmModal"
     role="dialog"
     aria-modal="true"
     aria-labelledby="appConfirmTitle"
     class="fixed inset-0 z-50 hidden items-center justify-center bg-slate-950/75 backdrop-blur-sm p-4">
    <div class="glass-panel max-w-md w-full rounded-3xl border border-slate-200 dark:border-slate-700 p-6 shadow-2xl space-y-5">
        <div class="flex items-start gap-3.5">
            <div id="appConfirmIconWrap" class="w-11 h-11 rounded-2xl bg-rose-500/15 text-rose-500 flex items-center justify-center shrink-0">
                <i class="fa-solid fa-triangle-exclamation text-lg"></i>
            </div>
            <div>
                <h3 id="appConfirmTitle" class="text-lg font-bold text-slate-900 dark:text-white">Művelet megerősítése</h3>
                <p id="appConfirmMessage" class="text-sm text-slate-600 dark:text-slate-300 mt-1 leading-relaxed"></p>
            </div>
        </div>

        <div class="flex items-center justify-end gap-2.5 pt-2">
            <button type="button"
                    id="btnConfirmCancel"
                    class="px-4 py-2.5 rounded-xl bg-slate-200 dark:bg-slate-800 hover:bg-slate-300 dark:hover:bg-slate-700 text-sm font-semibold transition">
                Mégsem
            </button>
            <button type="button"
                    id="btnConfirmAccept"
                    class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-sm font-semibold shadow-lg shadow-rose-600/20 transition">
                Megerősítés
            </button>
        </div>
    </div>
</div>

<!-- 2. Adminisztrátori Diagnosztikai és Karbantartó Modál (X-Admin-Password + Brute-force védelem) -->
<div id="adminModal"
     role="dialog"
     aria-modal="true"
     aria-labelledby="adminModalTitle"
     class="fixed inset-0 z-40 hidden items-center justify-center bg-slate-950/75 backdrop-blur-sm p-3 sm:p-6">
    <div class="glass-panel max-w-2xl w-full max-h-[90dvh] flex flex-col rounded-3xl border border-slate-200 dark:border-slate-700 shadow-2xl overflow-hidden">
        <div class="px-6 py-4 bg-gradient-to-r from-slate-900 to-indigo-950 text-white flex items-center justify-between">
            <div class="flex items-center gap-2.5">
                <i class="fa-solid fa-shield-halved text-indigo-400"></i>
                <h3 id="adminModalTitle" class="font-bold text-base sm:text-lg">Rendszerdiagnosztika és Karbantartás</h3>
            </div>
            <button type="button"
                    id="btnCloseAdminModal"
                    class="w-8 h-8 rounded-xl bg-white/10 hover:bg-white/20 flex items-center justify-center text-white transition">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="p-5 sm:p-6 overflow-y-auto custom-scrollbar space-y-5">
            <!-- Admin jelszó hitelesítő sáv -->
            <form id="adminUnlockForm" class="flex flex-col sm:flex-row gap-2.5" autocomplete="off">
                <input type="password"
                       id="adminPasswordInput"
                       autocomplete="new-password"
                       data-lpignore="true"
                       placeholder="Add meg az adminisztrátori / törlési jelszót..."
                       class="flex-1 px-4 py-2.5 rounded-xl bg-white dark:bg-slate-950 border border-slate-300 dark:border-slate-700 text-sm focus:outline-none focus:border-indigo-500">
                <button type="submit"
                        id="btnLoadDiagnostics"
                        class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-sm font-semibold transition shrink-0">
                    <i class="fa-solid fa-unlock-keyhole mr-1.5"></i>Állapot Lekérése
                </button>
            </form>

            <!-- Diagnosztikai mutatók (sikeres hitelesítés után jelenik meg) -->
            <div id="adminDiagnosticsContent" class="hidden space-y-5">
                <div id="adminMetricsGrid" class="grid grid-cols-2 sm:grid-cols-4 gap-2.5"></div>

                <!-- Karbantartó gombok -->
                <div class="grid sm:grid-cols-2 gap-2.5">
                    <button type="button"
                            data-admin-cleanup="expired"
                            class="p-3 rounded-2xl bg-indigo-500/10 hover:bg-indigo-500/20 border border-indigo-500/25 text-left transition">
                        <div class="text-xs font-bold text-indigo-700 dark:text-indigo-300">
                            <i class="fa-solid fa-broom mr-1.5"></i>Lejárt fájlok takarítása
                        </div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">1 óránál régebbi ideiglenes fájlok és jobok törlése</div>
                    </button>

                    <button type="button"
                            data-admin-cleanup="search_cache"
                            class="p-3 rounded-2xl bg-amber-500/10 hover:bg-amber-500/20 border border-amber-500/25 text-left transition">
                        <div class="text-xs font-bold text-amber-700 dark:text-amber-300">
                            <i class="fa-solid fa-database mr-1.5"></i>DIA keresési cache ürítése
                        </div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">Összes gyorsítótárazott katalógustalálat törlése</div>
                    </button>

                    <button type="button"
                            data-admin-cleanup="all_temp"
                            class="p-3 rounded-2xl bg-rose-500/10 hover:bg-rose-500/20 border border-rose-500/25 text-left transition">
                        <div class="text-xs font-bold text-rose-700 dark:text-rose-300">
                            <i class="fa-solid fa-trash-can mr-1.5"></i>Teljes temp tárhely ürítése
                        </div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">Minden ideiglenes konvertálás és feltöltés azonnali törlése</div>
                    </button>

                    <button type="button"
                            id="btnAdminDeleteInstaller"
                            data-admin-cleanup="delete_installer"
                            class="hidden p-3 rounded-2xl bg-rose-600 hover:bg-rose-500 text-white text-left transition">
                        <div class="text-xs font-bold">
                            <i class="fa-solid fa-bomb mr-1.5"></i>install.php önmegsemmisítés
                        </div>
                        <div class="text-[11px] text-rose-100 mt-0.5">A telepítőfájl végleges eltávolítása a szerverről</div>
                    </button>
                </div>

                <!-- Utolsó naplósorok (storage/logs/debug.log) -->
                <div>
                    <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-2">
                        Legutóbbi naplóbejegyzések (debug.log)
                    </h4>
                    <pre id="adminRecentLogs"
                         class="p-3.5 rounded-2xl bg-slate-950 text-slate-300 text-[11px] font-mono overflow-x-auto max-h-48 custom-scrollbar leading-relaxed"></pre>
                </div>
            </div>
        </div>
    </div>
</div>