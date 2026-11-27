/**
 * Fájl mentési útvonala: assets/js/modules/converter-module.js
 * Funkció: DIA e-könyv link generálás, Calibre + OpenDyslexic háttérkonvertálás, QR-kód és önmegsemmisítő letöltés.
 */

import {
    apiFetch,
    getRecaptchaToken,
    pollJobUntilFinished,
    resolveAppUrl,
    t,
} from '@app/modules/app-state.js';
import {
    attachSelfDestructDownloadGuard,
    copyToClipboard,
    showToast,
} from '@app/modules/ui-kit.js';

let convertInFlight = false;

/**
 * E-könyv konvertáló űrlap és gombok inicializálása.
 */
export function initConverterModule() {
    const form = document.getElementById('ebookConvertForm');
    const copyBtn = document.getElementById('btnCopyConvertFilename');
    const downloadBtn = document.getElementById('btnConvertDownload');

    attachSelfDestructDownloadGuard(downloadBtn);

    copyBtn?.addEventListener('click', () => {
        const filename = document.getElementById('convertResultFilename')?.textContent || '';
        copyToClipboard(filename, copyBtn);
    });

    form?.addEventListener('submit', (ev) => {
        ev.preventDefault();
        startEbookConversion();
    });
}

async function startEbookConversion() {
    if (convertInFlight) return;

    const urlInput = document.getElementById('readerUrlInput');
    const formatSelect = document.getElementById('ebookFormatSelect');
    const dyslexicToggle = document.getElementById('useOpenDyslexicToggle');
    const submitBtn = document.getElementById('btnConvertSubmit');
    const resultBox = document.getElementById('convertResultBox');

    const readerUrl = String(urlInput?.value || '').trim();
    const format = String(formatSelect?.value || 'epub');
    const useDyslexic = Boolean(dyslexicToggle?.checked);

    if (!readerUrl) {
        showToast(t('err_missing_url'), 'warning');
        urlInput?.focus();
        return;
    }

    convertInFlight = true;
    if (submitBtn) submitBtn.disabled = true;
    resultBox?.classList.add('hidden');
    setConvertProgress(true, 10, t('text_processing'));

    try {
        const recaptchaToken = await getRecaptchaToken('generate');
        const res = await apiFetch('api/convert', {
            method: 'POST',
            body: {
                reader_url: readerUrl,
                format,
                use_opendyslexic: useDyslexic,
                recaptcha_token: recaptchaToken,
            },
        });

        if (!res.ok) {
            throw new Error(res.data?.message || 'Hiba a konvertálás indításakor.');
        }

        // 1. Eset: Azonnali nyilvános EPUB link (szerveroldali konvertálás nélkül)
        if (res.status === 200 && res.data?.status === 'ready') {
            setConvertProgress(false);
            renderConversionResult({
                downloadName: res.data.download_name,
                directUrl: res.data.direct_url,
                selfDestruct: false,
            });
            showToast('Az eredeti EPUB letöltési link elkészült!', 'success');
            return;
        }

        // 2. Eset: Aszinkron Calibre / OpenDyslexic háttérfeladat (202 Accepted)
        if (res.status === 202 && res.data?.job_id) {
            const downloadToken = String(res.data.download_token || '');
            const finishedJob = await pollJobUntilFinished(res.data.job_id, (job) => {
                setConvertProgress(
                    true,
                    Number(job.progress || 30),
                    job.status_text || t('text_processing')
                );
            });

            setConvertProgress(false);
            const secureUrl = resolveAppUrl(
                `download?job_id=${encodeURIComponent(finishedJob.id)}&token=${encodeURIComponent(downloadToken)}`
            );

            renderConversionResult({
                downloadName: finishedJob.download_name || res.data.download_name,
                directUrl: secureUrl,
                selfDestruct: true,
            });
            showToast('A konvertált e-könyv elkészült és letölthető!', 'success');
        }
    } catch (err) {
        setConvertProgress(false);
        showToast(err instanceof Error ? err.message : 'Konvertálási hiba történt.', 'error');
    } finally {
        convertInFlight = false;
        if (submitBtn) submitBtn.disabled = false;
    }
}

/**
 * Megjeleníti a kész könyv letöltőkártyáját és szükség esetén a mobil QR-kódot.
 * @param {{ downloadName: string, directUrl: string, selfDestruct: boolean }} opts
 */
function renderConversionResult({ downloadName, directUrl, selfDestruct }) {
    const resultBox = document.getElementById('convertResultBox');
    const filenameEl = document.getElementById('convertResultFilename');
    const downloadBtn = document.getElementById('btnConvertDownload');
    const noticeEl = document.getElementById('convertSelfDestructNotice');
    const qrWrapper = document.getElementById('convertQrWrapper');
    const qrContainer = document.getElementById('convertQrContainer');

    if (filenameEl) filenameEl.textContent = downloadName;

    if (downloadBtn) {
        downloadBtn.setAttribute('href', directUrl);
        downloadBtn.dataset.selfDestruct = selfDestruct ? '1' : '0';
        downloadBtn.className = 'w-full py-3.5 px-6 rounded-2xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-center shadow-lg shadow-emerald-600/25 transition flex items-center justify-center gap-2';
        downloadBtn.innerHTML = `<i class="fa-solid fa-download"></i><span>${t('btn_download')}</span>`;
    }

    noticeEl?.classList.toggle('hidden', !selfDestruct);

    if (!selfDestruct && qrWrapper && qrContainer && typeof window.QRCode === 'function') {
        qrContainer.innerHTML = '';
        new window.QRCode(qrContainer, {
            text: directUrl,
            width: 132,
            height: 132,
            colorDark: '#0f172a',
            colorLight: '#ffffff',
            correctLevel: window.QRCode.CorrectLevel.M,
        });
        qrWrapper.classList.remove('hidden');
    } else {
        qrWrapper?.classList.add('hidden');
    }

    resultBox?.classList.remove('hidden');
}

function setConvertProgress(visible, percent = 10, text = '') {
    const box = document.getElementById('convertProgressBox');
    const bar = document.getElementById('convertProgressBar');
    const pctEl = document.getElementById('convertProgressPercent');
    const txtEl = document.getElementById('convertProgressText');

    if (!box) return;
    box.classList.toggle('hidden', !visible);

    if (visible) {
        const clamped = Math.max(5, Math.min(100, percent));
        if (bar) bar.style.width = `${clamped}%`;
        if (pctEl) pctEl.textContent = `${clamped}%`;
        if (txtEl && text) txtEl.textContent = text;
    }
}