/**
 * Fájl mentési útvonala: assets/js/modules/admin-module.js
 * Funkció: Jelszóval védett (X-Admin-Password + X-CSRF-Token) szerverdiagnosztika, tárhelytakarítás és install.php önmegsemmisítés.
 */

import { apiFetch } from '@app/modules/app-state.js';
import { showConfirmModal, showToast } from '@app/modules/ui-kit.js';

/**
 * Karbantartó modál eseményeinek bekötése.
 */
export function initAdminModule() {
    const modal = document.getElementById('adminModal');
    const openBtn = document.getElementById('btnOpenAdminModal');
    const closeBtn = document.getElementById('btnCloseAdminModal');
    const unlockForm = document.getElementById('adminUnlockForm');

    const close = () => {
        modal?.classList.add('hidden');
        modal?.classList.remove('flex');
    };

    openBtn?.addEventListener('click', () => {
        modal?.classList.remove('hidden');
        modal?.classList.add('flex');
        document.getElementById('adminPasswordInput')?.focus();
    });

    closeBtn?.addEventListener('click', close);
    modal?.addEventListener('click', (ev) => {
        if (ev.target === modal) close();
    });

    unlockForm?.addEventListener('submit', (ev) => {
        ev.preventDefault();
        loadAdminDiagnostics();
    });

    document.querySelectorAll('[data-admin-cleanup]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = btn.getAttribute('data-admin-cleanup') || 'expired';
            triggerAdminCleanup(target);
        });
    });
}

function getEnteredAdminPassword() {
    const inp = document.getElementById('adminPasswordInput');
    return String(inp?.value || '');
}

async function loadAdminDiagnostics() {
    const password = getEnteredAdminPassword();
    if (!password) {
        showToast('Add meg az adminisztrátori jelszót!', 'warning');
        return;
    }

    try {
        const res = await apiFetch('api/admin/diagnostics', {
            method: 'POST',
            adminPassword: password,
            body: {},
        });

        if (!res.ok) {
            showToast(res.data?.message || 'Sikertelen hitelesítés.', 'error');
            return;
        }

        renderDiagnosticsView(res.data.diagnostics || {});
    } catch {
        showToast('Hálózati hiba a diagnosztika lekérésekor.', 'error');
    }
}

/**
 * @param {any} diag
 */
function renderDiagnosticsView(diag) {
    const content = document.getElementById('adminDiagnosticsContent');
    const grid = document.getElementById('adminMetricsGrid');
    const logsPre = document.getElementById('adminRecentLogs');
    const deleteInstallerBtn = document.getElementById('btnAdminDeleteInstaller');

    if (grid) {
        const metrics = [
            { label: 'Adatbázis motor', val: diag.db_driver || 'SQLITE' },
            { label: 'Aktív / Össz job', val: `${diag.jobs_active ?? 0} / ${diag.jobs_total ?? 0}` },
            { label: 'Keresési cache', val: `${diag.cache_entries ?? 0} db (${diag.cache_total_hits ?? 0} találat)` },
            { label: 'Temp + Upload', val: `${(Number(diag.temp_size_mb || 0) + Number(diag.upload_size_mb || 0)).toFixed(2)} MB` },
        ];

        grid.innerHTML = '';
        for (const m of metrics) {
            const card = document.createElement('div');
            card.className = 'p-3 rounded-2xl bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-800';
            card.innerHTML = `<div class="text-[11px] text-slate-500 dark:text-slate-400"></div><div class="text-sm font-extrabold text-slate-900 dark:text-white mt-0.5"></div>`;
            const divs = card.querySelectorAll('div');
            divs[0].textContent = m.label;
            divs[1].textContent = m.val;
            grid.appendChild(card);
        }
    }

    if (deleteInstallerBtn) {
        deleteInstallerBtn.classList.toggle('hidden', !diag.capabilities?.install_file_present);
    }

    if (logsPre) {
        const lines = Array.isArray(diag.recent_logs) ? diag.recent_logs : [];
        logsPre.textContent = lines.length > 0 ? lines.join('\n') : 'A naplófájl jelenleg üres.';
    }

    content?.classList.remove('hidden');
}

/**
 * @param {string} target
 */
async function triggerAdminCleanup(target) {
    const password = getEnteredAdminPassword();
    if (!password) {
        showToast('Add meg az adminisztrátori jelszót a művelethez!', 'warning');
        return;
    }

    const descriptions = {
        expired: {
            title: 'Lejárt fájlok takarítása',
            message: 'Biztosan törlöd az elévült ideiglenes állományokat és lejárt feladatokat?',
            danger: false,
        },
        search_cache: {
            title: 'Keresési gyorsítótár ürítése',
            message: 'Biztosan törlöd az összes gyorsítótárazott DIA katalógustalálatot?',
            danger: false,
        },
        all_temp: {
            title: 'Teljes ideiglenes tárhely ürítése',
            message: 'Minden jelenlegi ideiglenes fájl, feltöltés és feladat törlődni fog. Folytatod?',
            danger: true,
        },
        delete_installer: {
            title: 'install.php végleges törlése',
            message: 'Az install.php fájl véglegesen törlődik a szerverről. Biztosan végrehajtod?',
            danger: true,
        },
    };

    const promptCfg = descriptions[target] || descriptions.expired;
    const confirmed = await showConfirmModal({
        title: promptCfg.title,
        message: promptCfg.message,
        confirmLabel: 'Végrehajtás',
        danger: promptCfg.danger,
    });

    if (!confirmed) return;

    try {
        const res = await apiFetch('api/admin/cleanup', {
            method: 'POST',
            adminPassword: password,
            body: { target },
        });

        if (!res.ok) {
            showToast(res.data?.message || 'Hiba a karbantartás során.', 'error');
            return;
        }

        showToast(res.data?.message || 'A művelet sikeresen lefutott.', 'success');
        await loadAdminDiagnostics();
    } catch {
        showToast('Hálózati hiba történt a karbantartó kérés közben.', 'error');
    }
}