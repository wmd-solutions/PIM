/**
 * Fájl mentési útvonala: assets/js/modules/ui-kit.js
 * Funkció: Sötét/világos téma, nem-blokkoló showToast(), egyedi modális megerősítő (confirm helyett!), fülkezelés és vágólap.
 */

import { appState, t } from '@app/modules/app-state.js';

/**
 * Téma inicializálása és gombesemény bekötése.
 */
export function initThemeControls() {
    const syncIcon = () => {
        const isDark = document.documentElement.classList.contains('dark');
        const icon = document.getElementById('themeToggleIcon');
        if (icon) {
            icon.className = isDark ? 'fa-solid fa-sun text-amber-300 text-base' : 'fa-solid fa-moon text-white text-base';
        }
    };

    syncIcon();

    document.getElementById('btnThemeToggle')?.addEventListener('click', () => {
        const nextDark = !document.documentElement.classList.contains('dark');
        document.documentElement.classList.toggle('dark', nextDark);
        try {
            localStorage.setItem('pim_theme', nextDark ? 'dark' : 'light');
        } catch {
            // Privát böngészési mód esetén nem kritikus
        }
        syncIcon();
    });
}

/**
 * Nem-blokkoló lebegő értesítés (alert() szigorú kiváltására).
 * @param {string} message
 * @param {'success'|'error'|'warning'|'info'} type
 * @param {number} durationMs
 */
export function showToast(message, type = 'info', durationMs = 4500) {
    const container = document.getElementById('toastContainer');
    if (!container) return;

    const palette = {
        success: {
            box: 'bg-emerald-950/95 border-emerald-500/40 text-emerald-100',
            icon: 'fa-circle-check text-emerald-400',
        },
        error: {
            box: 'bg-rose-950/95 border-rose-500/40 text-rose-100',
            icon: 'fa-circle-exclamation text-rose-400',
        },
        warning: {
            box: 'bg-amber-950/95 border-amber-500/40 text-amber-100',
            icon: 'fa-triangle-exclamation text-amber-400',
        },
        info: {
            box: 'bg-slate-900/95 border-indigo-500/40 text-slate-100',
            icon: 'fa-circle-info text-indigo-400',
        },
    }[type] || {
        box: 'bg-slate-900/95 border-indigo-500/40 text-slate-100',
        icon: 'fa-circle-info text-indigo-400',
    };

    const toast = document.createElement('div');
    toast.className = `pointer-events-auto p-4 rounded-2xl border shadow-2xl backdrop-blur-xl flex items-start gap-3 text-xs sm:text-sm font-medium transition-all duration-300 opacity-0 translate-y-2 ${palette.box}`;

    const iconEl = document.createElement('i');
    iconEl.className = `fa-solid ${palette.icon} text-base mt-0.5 shrink-0`;

    const textEl = document.createElement('span');
    textEl.className = 'flex-1 leading-snug';
    textEl.textContent = String(message || '');

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'text-white/60 hover:text-white shrink-0';
    closeBtn.innerHTML = '<i class="fa-solid fa-xmark"></i>';

    const dismiss = () => {
        toast.classList.add('opacity-0', 'translate-x-3');
        setTimeout(() => toast.remove(), 220);
    };

    closeBtn.addEventListener('click', dismiss);
    toast.append(iconEl, textEl, closeBtn);
    container.appendChild(toast);

    requestAnimationFrame(() => {
        toast.classList.remove('opacity-0', 'translate-y-2');
    });

    if (durationMs > 0) {
        setTimeout(dismiss, durationMs);
    }
}

/**
 * Egyedi Promise-alapú megerősítő modális ablak (confirm() szigorú kiváltására).
 * @param {{ title: string, message: string, confirmLabel?: string, danger?: boolean }} opts
 * @returns {Promise<boolean>}
 */
export function showConfirmModal({ title, message, confirmLabel = 'Megerősítés', danger = true }) {
    return new Promise((resolve) => {
        const modal = document.getElementById('appConfirmModal');
        const titleEl = document.getElementById('appConfirmTitle');
        const msgEl = document.getElementById('appConfirmMessage');
        const acceptBtn = document.getElementById('btnConfirmAccept');
        const cancelBtn = document.getElementById('btnConfirmCancel');
        const iconWrap = document.getElementById('appConfirmIconWrap');

        if (!modal || !titleEl || !msgEl || !acceptBtn || !cancelBtn) {
            resolve(false);
            return;
        }

        titleEl.textContent = title;
        msgEl.textContent = message;
        acceptBtn.textContent = confirmLabel;

        acceptBtn.className = danger
            ? 'px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-sm font-semibold shadow-lg shadow-rose-600/20 transition'
            : 'px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-sm font-semibold shadow-lg shadow-indigo-600/20 transition';

        if (iconWrap) {
            iconWrap.className = danger
                ? 'w-11 h-11 rounded-2xl bg-rose-500/15 text-rose-500 flex items-center justify-center shrink-0'
                : 'w-11 h-11 rounded-2xl bg-indigo-500/15 text-indigo-500 flex items-center justify-center shrink-0';
        }

        modal.classList.remove('hidden');
        modal.classList.add('flex');

        const cleanup = (result) => {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            acceptBtn.onclick = null;
            cancelBtn.onclick = null;
            modal.onclick = null;
            resolve(result);
        };

        acceptBtn.onclick = () => cleanup(true);
        cancelBtn.onclick = () => cleanup(false);
        modal.onclick = (ev) => {
            if (ev.target === modal) cleanup(false);
        };
    });
}

/**
 * Navigációs fülek inicializálása.
 */
export function initTabs() {
    document.querySelectorAll('[data-tab-target]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = btn.getAttribute('data-tab-target');
            if (target) {
                switchTab(target);
            }
        });
    });
}

/**
 * Programozott fülváltás ('search' | 'generator' | 'pdf').
 * @param {string} tabName
 */
export function switchTab(tabName) {
    appState.activeTab = tabName;

    document.querySelectorAll('[data-tab-target]').forEach((btn) => {
        const isCurrent = btn.getAttribute('data-tab-target') === tabName;
        btn.classList.toggle('is-active', isCurrent);
        btn.setAttribute('aria-selected', isCurrent ? 'true' : 'false');
    });

    document.querySelectorAll('.tab-panel').forEach((panel) => {
        const isCurrent = panel.id === `tabPanel-${tabName}`;
        panel.classList.toggle('hidden', !isCurrent);
    });
}

/**
 * Szöveg másolása a vágólapra vizuális ikon-visszajelzéssel és toast üzenettel.
 * @param {string} text
 * @param {HTMLElement|null} triggerBtn
 */
export async function copyToClipboard(text, triggerBtn = null) {
    if (!text) return;

    try {
        await navigator.clipboard.writeText(text);
        showToast(t('toast_copied', 'A vágólapra másolva!'), 'success', 2500);

        if (triggerBtn) {
            const icon = triggerBtn.querySelector('i');
            if (icon) {
                const original = icon.className;
                icon.className = 'fa-solid fa-check text-emerald-500';
                setTimeout(() => {
                    icon.className = original;
                }, 1800);
            }
        }
    } catch {
        showToast('A vágólap elérése nem sikerült a böngészőben.', 'warning');
    }
}

/**
 * Önmegsemmisítő letöltés gomb automatikus vizuális zárolása kattintás után 1 másodperccel,
 * hogy a felhasználó ne kattintson újra a már törölt szerverfájlra.
 *
 * @param {HTMLAnchorElement|null} anchorEl
 */
export function attachSelfDestructDownloadGuard(anchorEl) {
    if (!anchorEl) return;

    anchorEl.addEventListener('click', () => {
        const href = anchorEl.getAttribute('href') || '';
        const isSelfDestruct = anchorEl.dataset.selfDestruct === '1' && href && href !== '#';
        if (!isSelfDestruct) return;

        setTimeout(() => {
            anchorEl.dataset.selfDestruct = '0';
            anchorEl.removeAttribute('href');
            anchorEl.className = 'w-full py-3.5 px-6 rounded-2xl bg-slate-500/30 text-slate-500 dark:text-slate-400 font-bold text-center pointer-events-none select-none flex items-center justify-center gap-2';
            anchorEl.innerHTML = `<i class="fa-solid fa-check-double"></i><span>${t('btn_downloaded_locked', 'Letöltve (Törölve a szerverről)')}</span>`;
        }, 950);
    });
}