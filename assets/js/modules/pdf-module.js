/**
 * Fájl mentési útvonala: assets/js/modules/pdf-module.js
 * Funkció: A szerveroldalon felderített Drop-in PDF modulok dinamikus felületépítője, rendezhető fájllistája és chunked feltöltője.
 */

import {
    apiFetch,
    appState,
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

const BATCH_UPLOAD_CHUNK_SIZE = 15;

/** @type {any|null} */
let activeModule = null;
/** @type {Record<string, File[]>} */
let slotFilesState = {};
let pdfJobRunning = false;

/**
 * PDF Stúdió kártyák és munkaterület események inicializálása.
 */
export function initPdfModule() {
    document.querySelectorAll('[data-pdf-tool-key]').forEach((cardBtn) => {
        cardBtn.addEventListener('click', () => {
            const key = cardBtn.getAttribute('data-pdf-tool-key') || '';
            openPdfToolWorkspace(key);
        });
    });

    document.getElementById('btnBackToPdfMenu')?.addEventListener('click', closePdfToolWorkspace);

    const copyBtn = document.getElementById('btnCopyPdfFilename');
    copyBtn?.addEventListener('click', () => {
        const name = document.getElementById('pdfResultFilename')?.textContent || '';
        copyToClipboard(name, copyBtn);
    });

    attachSelfDestructDownloadGuard(document.getElementById('btnPdfDownload'));

    document.getElementById('pdfDynamicForm')?.addEventListener('submit', (ev) => {
        ev.preventDefault();
        executeActivePdfTool();
    });
}

/**
 * Megnyitja a kiválasztott Drop-in PDF modul munkaterületét és felépíti a sémája szerinti mezőket.
 * @param {string} toolKey
 */
function openPdfToolWorkspace(toolKey) {
    const mod = appState.pdfModules.find((m) => m.key === toolKey);
    if (!mod) return;

    if (!mod.available) {
        showToast(mod.unavailable_reason || 'Ez a PDF modul jelenleg nem érhető el.', 'warning');
        return;
    }

    activeModule = mod;
    slotFilesState = {};

    const menuBox = document.getElementById('pdfMenuContainer');
    const wsBox = document.getElementById('pdfWorkspaceContainer');
    const titleEl = document.getElementById('pdfActiveToolTitle');
    const iconEl = document.getElementById('pdfActiveToolIcon');
    const submitLabel = document.getElementById('btnExecutePdfToolLabel');

    if (titleEl) titleEl.textContent = mod.title;
    if (iconEl) iconEl.className = `fa-solid ${mod.icon || 'fa-file-pdf'} text-indigo-500 text-lg`;
    if (submitLabel) submitLabel.textContent = mod.schema?.submit_label || t('pdf_execute_btn');

    document.getElementById('pdfProgressBox')?.classList.add('hidden');
    document.getElementById('pdfResultBox')?.classList.add('hidden');

    renderDynamicSlots(mod.schema?.slots || []);
    renderDynamicFields(mod.schema?.fields || []);
    refreshSubmitReadyState();

    menuBox?.classList.add('hidden');
    wsBox?.classList.remove('hidden');
}

function closePdfToolWorkspace() {
    if (pdfJobRunning) return;
    activeModule = null;
    slotFilesState = {};
    document.getElementById('pdfWorkspaceContainer')?.classList.add('hidden');
    document.getElementById('pdfMenuContainer')?.classList.remove('hidden');
}

/**
 * Felépíti a modul sémájában megadott fájl-bekérő (drag & drop) zónákat.
 * @param {Array<any>} slots
 */
function renderDynamicSlots(slots) {
    const container = document.getElementById('pdfDynamicSlots');
    if (!container) return;
    container.innerHTML = '';

    for (const slot of slots) {
        const slotName = String(slot.name || 'files');
        slotFilesState[slotName] = [];

        const wrapper = document.createElement('div');
        wrapper.className = 'space-y-2.5';

        const label = document.createElement('label');
        label.className = 'block text-xs sm:text-sm font-bold text-slate-700 dark:text-slate-200';
        label.textContent = slot.label || 'PDF fájlok';

        const dropzone = document.createElement('div');
        dropzone.className = 'pdf-dropzone-area rounded-2xl p-6 text-center cursor-pointer bg-white/60 dark:bg-slate-900/60';
        dropzone.innerHTML = `
            <i class="fa-solid fa-cloud-arrow-up text-3xl text-indigo-500 mb-2"></i>
            <p class="text-xs sm:text-sm font-semibold text-slate-700 dark:text-slate-200"></p>
            <p class="text-[11px] text-slate-400 mt-1">Kizárólag .pdf formátumú fájlok</p>
        `;
        dropzone.querySelector('p').textContent = slot.hint || t('pdf_dropzone');

        const fileInput = document.createElement('input');
        fileInput.type = 'file';
        fileInput.accept = '.pdf,application/pdf';
        fileInput.multiple = Boolean(slot.multiple);
        fileInput.className = 'hidden';

        const listBox = document.createElement('div');
        listBox.id = `pdfSlotList-${slotName}`;
        listBox.className = 'space-y-1.5 max-h-60 overflow-y-auto custom-scrollbar';

        dropzone.addEventListener('click', () => fileInput.click());
        dropzone.addEventListener('dragover', (ev) => {
            ev.preventDefault();
            dropzone.classList.add('is-dragover');
        });
        dropzone.addEventListener('dragleave', () => dropzone.classList.remove('is-dragover'));
        dropzone.addEventListener('drop', (ev) => {
            ev.preventDefault();
            dropzone.classList.remove('is-dragover');
            if (ev.dataTransfer?.files) {
                ingestFilesIntoSlot(slot, ev.dataTransfer.files);
            }
        });

        fileInput.addEventListener('change', () => {
            if (fileInput.files) {
                ingestFilesIntoSlot(slot, fileInput.files);
            }
            fileInput.value = '';
        });

        wrapper.append(label, dropzone, fileInput, listBox);
        container.appendChild(wrapper);
    }
}

/**
 * Validálja és hozzáadja a kiválasztott PDF fájlokat az adott slot állapotához.
 * @param {any} slotDef
 * @param {FileList} fileList
 */
function ingestFilesIntoSlot(slotDef, fileList) {
    const slotName = String(slotDef.name || 'files');
    const maxFiles = Number(slotDef.max_files || 1);
    const isMultiple = Boolean(slotDef.multiple);

    let rejectedNonPdf = false;
    let limitReached = false;

    for (const file of Array.from(fileList)) {
        const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
        if (!isPdf) {
            rejectedNonPdf = true;
            continue;
        }

        if (!isMultiple) {
            slotFilesState[slotName] = [file];
        } else if (slotFilesState[slotName].length < maxFiles) {
            slotFilesState[slotName].push(file);
        } else {
            limitReached = true;
        }
    }

    if (rejectedNonPdf) {
        showToast(t('err_pdf_only'), 'warning');
    }
    if (limitReached) {
        showToast(t('err_pdf_max_limit'), 'warning');
    }

    renderSlotFileList(slotDef);
    refreshSubmitReadyState();
}

/**
 * Kirajzolja a kiválasztott PDF fájlok listáját (többfájlos módban sorrend-mozgató gombokkal!).
 * @param {any} slotDef
 */
function renderSlotFileList(slotDef) {
    const slotName = String(slotDef.name || 'files');
    const listBox = document.getElementById(`pdfSlotList-${slotName}`);
    if (!listBox) return;

    listBox.innerHTML = '';
    const files = slotFilesState[slotName] || [];
    const sortable = Boolean(slotDef.sortable) && files.length > 1;

    files.forEach((file, idx) => {
        const row = document.createElement('div');
        row.className = 'flex items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 text-xs sm:text-sm';

        const left = document.createElement('div');
        left.className = 'flex items-center gap-2.5 min-w-0';
        const sizeKb = Math.max(1, Math.round(file.size / 1024));
        left.innerHTML = `<i class="fa-solid fa-file-pdf text-rose-500 shrink-0"></i><span class="truncate font-medium"></span><span class="text-[11px] text-slate-400 shrink-0">(${sizeKb} KB)</span>`;
        left.querySelector('span').textContent = `${sortable ? `${idx + 1}. ` : ''}${file.name}`;

        const actions = document.createElement('div');
        actions.className = 'flex items-center gap-1 shrink-0';

        if (sortable) {
            const upBtn = document.createElement('button');
            upBtn.type = 'button';
            upBtn.disabled = idx === 0;
            upBtn.className = 'w-7 h-7 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-800 disabled:opacity-30 text-slate-500';
            upBtn.innerHTML = '<i class="fa-solid fa-arrow-up text-xs"></i>';
            upBtn.addEventListener('click', () => {
                [files[idx - 1], files[idx]] = [files[idx], files[idx - 1]];
                renderSlotFileList(slotDef);
            });

            const downBtn = document.createElement('button');
            downBtn.type = 'button';
            downBtn.disabled = idx === files.length - 1;
            downBtn.className = 'w-7 h-7 rounded-lg hover:bg-slate-200 dark:hover:bg-slate-800 disabled:opacity-30 text-slate-500';
            downBtn.innerHTML = '<i class="fa-solid fa-arrow-down text-xs"></i>';
            downBtn.addEventListener('click', () => {
                [files[idx + 1], files[idx]] = [files[idx], files[idx + 1]];
                renderSlotFileList(slotDef);
            });

            actions.append(upBtn, downBtn);
        }

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'w-7 h-7 rounded-lg hover:bg-rose-500/15 text-rose-500';
        removeBtn.innerHTML = '<i class="fa-solid fa-xmark"></i>';
        removeBtn.addEventListener('click', () => {
            files.splice(idx, 1);
            renderSlotFileList(slotDef);
            refreshSubmitReadyState();
        });

        actions.appendChild(removeBtn);
        row.append(left, actions);
        listBox.appendChild(row);
    });
}

/**
 * Felépíti a modul sémájában megadott paramétermezőket (radio, select, text, password + visible_when).
 * @param {Array<any>} fields
 */
function renderDynamicFields(fields) {
    const container = document.getElementById('pdfDynamicFields');
    if (!container) return;
    container.innerHTML = '';

    for (const field of fields) {
        const wrap = document.createElement('div');
        wrap.className = 'p-4 rounded-2xl bg-slate-100/80 dark:bg-slate-900/70 border border-slate-200 dark:border-slate-800 space-y-2';
        wrap.dataset.fieldName = field.name;

        if (field.visible_when) {
            wrap.dataset.visibleWhenField = field.visible_when.field;
            wrap.dataset.visibleWhenEquals = field.visible_when.equals;
        }

        const label = document.createElement('label');
        label.className = 'block text-xs sm:text-sm font-bold text-slate-700 dark:text-slate-200';
        label.textContent = field.label || field.name;
        wrap.appendChild(label);

        if (field.type === 'radio' && Array.isArray(field.options)) {
            const group = document.createElement('div');
            group.className = 'space-y-2';
            for (const opt of field.options) {
                const row = document.createElement('label');
                row.className = 'flex items-center gap-2.5 text-xs sm:text-sm cursor-pointer';
                const radio = document.createElement('input');
                radio.type = 'radio';
                radio.name = field.name;
                radio.value = opt.value;
                radio.checked = opt.value === field.default;
                radio.className = 'accent-indigo-600';
                radio.addEventListener('change', () => {
                    syncConditionalFieldVisibility();
                    refreshSubmitReadyState();
                });

                const span = document.createElement('span');
                span.textContent = opt.label;
                row.append(radio, span);
                group.appendChild(row);
            }
            wrap.appendChild(group);
        } else if (field.type === 'select' && Array.isArray(field.options)) {
            const sel = document.createElement('select');
            sel.name = field.name;
            sel.className = 'w-full px-3.5 py-2.5 rounded-xl bg-white dark:bg-slate-950 border border-slate-300 dark:border-slate-700 text-sm focus:outline-none focus:border-indigo-500';
            for (const opt of field.options) {
                const o = document.createElement('option');
                o.value = opt.value;
                o.textContent = opt.label;
                o.selected = opt.value === field.default;
                sel.appendChild(o);
            }
            sel.addEventListener('change', () => {
                syncConditionalFieldVisibility();
                refreshSubmitReadyState();
            });
            wrap.appendChild(sel);
        } else {
            const inp = document.createElement('input');
            inp.type = field.type === 'password' ? 'password' : 'text';
            inp.name = field.name;
            inp.placeholder = field.placeholder || '';
            inp.autocomplete = field.type === 'password' ? 'new-password' : 'off';
            inp.setAttribute('data-lpignore', 'true');
            inp.className = 'w-full px-3.5 py-2.5 rounded-xl bg-white dark:bg-slate-950 border border-slate-300 dark:border-slate-700 text-sm focus:outline-none focus:border-indigo-500';
            inp.addEventListener('input', refreshSubmitReadyState);
            wrap.appendChild(inp);
        }

        container.appendChild(wrap);
    }

    syncConditionalFieldVisibility();
}

function syncConditionalFieldVisibility() {
    const values = collectFieldValues();
    document.querySelectorAll('#pdfDynamicFields [data-visible-when-field]').forEach((el) => {
        const depField = el.getAttribute('data-visible-when-field') || '';
        const expected = el.getAttribute('data-visible-when-equals') || '';
        const visible = String(values[depField] ?? '') === expected;
        el.classList.toggle('hidden', !visible);
    });
}

function collectFieldValues() {
    const form = document.getElementById('pdfDynamicForm');
    if (!form) return {};
    const fd = new FormData(form);
    const out = {};
    for (const [k, v] of fd.entries()) {
        if (typeof v === 'string') {
            out[k] = v;
        }
    }
    return out;
}

function refreshSubmitReadyState() {
    const btn = document.getElementById('btnExecutePdfTool');
    if (!btn || !activeModule) return;

    const slots = activeModule.schema?.slots || [];
    let ready = true;

    for (const slot of slots) {
        const count = (slotFilesState[slot.name] || []).length;
        const min = Number(slot.min_files || 1);
        if (count < min) {
            ready = false;
            break;
        }
    }

    const values = collectFieldValues();
    for (const field of activeModule.schema?.fields || []) {
        if (field.required && !String(values[field.name] || '').trim()) {
            ready = false;
        }
    }

    btn.disabled = !ready || pdfJobRunning;
}

/**
 * Elindítja a kiválasztott PDF modul végrehajtását (chunked vagy közvetlen feltöltéssel + 202 job pollinggal).
 */
async function executeActivePdfTool() {
    if (!activeModule || pdfJobRunning) return;

    pdfJobRunning = true;
    refreshSubmitReadyState();
    document.getElementById('pdfResultBox')?.classList.add('hidden');
    setPdfProgress(true, 5, t('pdf_uploading'));

    try {
        const schema = activeModule.schema || {};
        const params = collectFieldValues();
        let preUploadedTokens = null;

        // 1. Csoportos részfeltöltés (chunked upload), ha pl. több tíz/száz PDF-et fűzünk össze
        if (schema.chunked_upload) {
            const allFiles = slotFilesState.files || [];
            const chunks = [];
            for (let i = 0; i < allFiles.length; i += BATCH_UPLOAD_CHUNK_SIZE) {
                chunks.push(allFiles.slice(i, i + BATCH_UPLOAD_CHUNK_SIZE));
            }

            preUploadedTokens = [];
            for (let c = 0; c < chunks.length; c++) {
                const pct = Math.round(((c) / chunks.length) * 55) + 5;
                setPdfProgress(true, pct, `Fájlcsoport feltöltése: ${c + 1} / ${chunks.length}...`);

                const recaptchaToken = await getRecaptchaToken('pdf_tool');
                const batchForm = new FormData();
                batchForm.append('recaptcha_token', recaptchaToken);
                for (const f of chunks[c]) {
                    batchForm.append('pdf_files[]', f);
                }

                const batchRes = await apiFetch('api/pdf/upload-batch', {
                    method: 'POST',
                    body: batchForm,
                });

                if (!batchRes.ok || !Array.isArray(batchRes.data?.uploaded_tokens)) {
                    throw new Error(batchRes.data?.message || 'Hiba a fájlcsoport feltöltésekor.');
                }
                preUploadedTokens.push(...batchRes.data.uploaded_tokens);
            }
        }

        // 2. Végrehajtási parancs (202 Accepted) indítása
        setPdfProgress(true, 65, 'PDF feldolgozás elindítása a szerveren...');
        const execRecaptcha = await getRecaptchaToken('pdf_tool');
        const execForm = new FormData();
        execForm.append('tool_key', activeModule.key);
        execForm.append('recaptcha_token', execRecaptcha);
        execForm.append('params_json', JSON.stringify(params));

        if (preUploadedTokens !== null) {
            execForm.append('pre_uploaded_tokens', JSON.stringify(preUploadedTokens));
        } else {
            for (const slot of schema.slots || []) {
                const files = slotFilesState[slot.name] || [];
                for (const f of files) {
                    execForm.append(`slot_${slot.name}[]`, f);
                }
            }
        }

        const execRes = await apiFetch('api/pdf/execute', {
            method: 'POST',
            body: execForm,
        });

        if (!execRes.ok || !execRes.data?.job_id) {
            throw new Error(execRes.data?.message || 'Nem sikerült elindítani a PDF műveletet.');
        }

        const downloadToken = String(execRes.data.download_token || '');
        const completedJob = await pollJobUntilFinished(execRes.data.job_id, (job) => {
            const mappedPct = Math.max(68, Number(job.progress || 70));
            setPdfProgress(true, mappedPct, job.status_text || 'PDF feldolgozás folyamatban...');
        });

        setPdfProgress(false);
        renderPdfResult(
            completedJob.id,
            downloadToken,
            completedJob.download_name || execRes.data.download_name
        );

        // Fájllisták ürítése siker után
        for (const slot of schema.slots || []) {
            slotFilesState[slot.name] = [];
            renderSlotFileList(slot);
        }

        showToast('A PDF művelet sikeresen elkészült!', 'success');
    } catch (err) {
        setPdfProgress(false);
        showToast(err instanceof Error ? err.message : 'Hiba a PDF feldolgozásakor.', 'error');
    } finally {
        pdfJobRunning = false;
        refreshSubmitReadyState();
    }
}

function renderPdfResult(jobId, token, downloadName) {
    const resultBox = document.getElementById('pdfResultBox');
    const nameEl = document.getElementById('pdfResultFilename');
    const downloadBtn = document.getElementById('btnPdfDownload');

    if (nameEl) nameEl.textContent = downloadName;
    if (downloadBtn) {
        const href = resolveAppUrl(`download?job_id=${encodeURIComponent(jobId)}&token=${encodeURIComponent(token)}`);
        downloadBtn.setAttribute('href', href);
        downloadBtn.dataset.selfDestruct = '1';
        downloadBtn.className = 'w-full py-3.5 px-6 rounded-2xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-center shadow-lg shadow-emerald-600/25 transition flex items-center justify-center gap-2';
        downloadBtn.innerHTML = `<i class="fa-solid fa-download"></i><span>${t('btn_download')}</span>`;
    }

    resultBox?.classList.remove('hidden');
}

function setPdfProgress(visible, percent = 0, text = '') {
    const box = document.getElementById('pdfProgressBox');
    const bar = document.getElementById('pdfProgressBar');
    const pctEl = document.getElementById('pdfProgressPercent');
    const txtEl = document.getElementById('pdfProgressText');

    if (!box) return;
    box.classList.toggle('hidden', !visible);

    if (visible) {
        const clamped = Math.max(2, Math.min(100, percent));
        if (bar) bar.style.width = `${clamped}%`;
        if (pctEl) pctEl.textContent = `${clamped}%`;
        if (txtEl && text) txtEl.textContent = text;
    }
}