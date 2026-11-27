/**
 * Fájl mentési útvonala: assets/js/modules/search-module.js
 * Funkció: Aszinkron DIA katalógus keresés, ékezet-független gyorsszűrő és IntersectionObserver alapú szakaszos renderelés.
 */

import {
    apiFetch,
    getRecaptchaToken,
    normalizeForSearch,
    pollJobUntilFinished,
    shieldSearchInputAgainstAutofill,
    t,
} from '@app/modules/app-state.js';
import { showToast, switchTab } from '@app/modules/ui-kit.js';

const PAGE_CHUNK_SIZE = 24;

let allFetchedBooks = [];
let filteredBooks = [];
let renderedCount = 0;
let scrollObserver = null;
let searchInFlight = false;

/**
 * Keresőmodul eseménykezelőinek és IntersectionObserver figyelőjének inicializálása.
 */
export function initSearchModule() {
    const form = document.getElementById('diaSearchForm');
    const searchInput = document.getElementById('diaSearchInput');
    const clearBtn = document.getElementById('btnClearSearchInput');
    const filterInput = document.getElementById('diaResultFilterInput');

    shieldSearchInputAgainstAutofill(searchInput);
    shieldSearchInputAgainstAutofill(filterInput);

    searchInput?.addEventListener('input', () => {
        const hasVal = searchInput.value.trim().length > 0;
        clearBtn?.classList.toggle('hidden', !hasVal);
        clearBtn?.classList.toggle('flex', hasVal);
    });

    clearBtn?.addEventListener('click', () => {
        if (!searchInput) return;
        searchInput.value = '';
        clearBtn.classList.add('hidden');
        clearBtn.classList.remove('flex');
        searchInput.focus();
    });

    form?.addEventListener('submit', (ev) => {
        ev.preventDefault();
        executeCatalogSearch();
    });

    filterInput?.addEventListener('input', () => {
        applyLocalAccentInsensitiveFilter(filterInput.value);
    });

    document.querySelectorAll('.quick-query-chip').forEach((chip) => {
        chip.addEventListener('click', () => {
            const q = chip.getAttribute('data-quick-query') || '';
            if (searchInput && q) {
                searchInput.removeAttribute('readonly');
                searchInput.value = q;
                clearBtn?.classList.remove('hidden');
                clearBtn?.classList.add('flex');
                executeCatalogSearch();
            }
        });
    });

    setupInfiniteScrollObserver();
}

/**
 * Elindítja a keresést: gyorsítótár találatnál azonnal megjeleníti, élő lekérésnél 202 Accepted lépéses jobot futtat.
 */
async function executeCatalogSearch() {
    if (searchInFlight) return;

    const searchInput = document.getElementById('diaSearchInput');
    const submitBtn = document.getElementById('btnDiaSearchSubmit');
    const filterInput = document.getElementById('diaResultFilterInput');
    const query = String(searchInput?.value || '').trim();

    if (query.length < 3) {
        showToast(t('search_error_min_chars'), 'warning');
        searchInput?.focus();
        return;
    }

    searchInFlight = true;
    if (submitBtn) submitBtn.disabled = true;
    if (filterInput) filterInput.value = '';

    setSearchProgressVisible(true, 12, t('search_loading'));

    try {
        const recaptchaToken = await getRecaptchaToken('search');
        const res = await apiFetch('api/search', {
            method: 'POST',
            body: {
                query,
                recaptcha_token: recaptchaToken,
            },
        });

        if (!res.ok) {
            throw new Error(res.data?.message || 'Hiba a keresés indításakor.');
        }

        if (res.status === 200 && res.data?.status === 'completed') {
            setSearchProgressVisible(false);
            hydrateBookResults(res.data.data || [], Boolean(res.data.cached));
            return;
        }

        if (res.status === 202 && res.data?.job_id) {
            const completedJob = await pollJobUntilFinished(res.data.job_id, (job) => {
                setSearchProgressVisible(
                    true,
                    Number(job.progress || 35),
                    job.status_text || t('search_loading')
                );
            }, 900);

            setSearchProgressVisible(false);
            hydrateBookResults(completedJob.data || [], false);
        }
    } catch (err) {
        setSearchProgressVisible(false);
        showToast(err instanceof Error ? err.message : 'Váratlan keresési hiba történt.', 'error');
    } finally {
        searchInFlight = false;
        if (submitBtn) submitBtn.disabled = false;
    }
}

/**
 * Feltölti a memóriabeli könyvlistát normalizált keresőindexszel és elindítja az első köteg renderelését.
 * @param {Array<{id: string, title: string, url: string, slug: string}>} items
 * @param {boolean} fromCache
 */
function hydrateBookResults(items, fromCache) {
    allFetchedBooks = (Array.isArray(items) ? items : []).map((book) => ({
        id: String(book.id || ''),
        title: String(book.title || 'Cím nélkül'),
        url: String(book.url || ''),
        slug: String(book.slug || ''),
        searchIndex: normalizeForSearch(`${book.title || ''} ${book.slug || ''}`),
    }));

    const toolbar = document.getElementById('searchToolbar');
    const sourceBadge = document.getElementById('searchSourceBadge');
    const emptyState = document.getElementById('searchEmptyState');
    const grid = document.getElementById('searchResultsGrid');

    if (allFetchedBooks.length === 0) {
        toolbar?.classList.add('hidden');
        toolbar?.classList.remove('flex');
        grid?.classList.add('hidden');
        if (emptyState) {
            emptyState.classList.remove('hidden');
            const p = emptyState.querySelector('p');
            if (p) p.textContent = t('search_no_results');
        }
        return;
    }

    emptyState?.classList.add('hidden');
    toolbar?.classList.remove('hidden');
    toolbar?.classList.add('flex');

    if (sourceBadge) {
        sourceBadge.textContent = fromCache ? t('search_cached_badge') : t('search_live_badge');
    }

    applyLocalAccentInsensitiveFilter('');
}

/**
 * Kliensoldali ékezet-független gyorsszűrés a már letöltött találatok között.
 * @param {string} rawFilter
 */
function applyLocalAccentInsensitiveFilter(rawFilter) {
    const needle = normalizeForSearch(rawFilter);
    filteredBooks = needle
        ? allFetchedBooks.filter((b) => b.searchIndex.includes(needle))
        : allFetchedBooks;

    renderedCount = 0;

    const countBadge = document.getElementById('searchResultCountBadge');
    if (countBadge) {
        countBadge.textContent = `${filteredBooks.length} találat`;
    }

    const grid = document.getElementById('searchResultsGrid');
    const viewport = document.getElementById('searchScrollViewport');
    if (grid) {
        grid.innerHTML = '';
        grid.classList.remove('hidden');
    }
    if (viewport) {
        viewport.scrollTop = 0;
    }

    if (filteredBooks.length === 0 && grid) {
        const noMatch = document.createElement('div');
        noMatch.className = 'p-6 text-center text-sm text-slate-500 dark:text-slate-400 rounded-2xl border border-dashed border-slate-300 dark:border-slate-800';
        noMatch.textContent = 'Nincs a gyorsszűrőnek megfelelő találat.';
        grid.appendChild(noMatch);
        return;
    }

    renderNextBookBatch();
}

/**
 * Következő 24 könyvkártya DOM-hoz fűzése DocumentFragment használatával.
 */
function renderNextBookBatch() {
    if (renderedCount >= filteredBooks.length) return;

    const grid = document.getElementById('searchResultsGrid');
    if (!grid) return;

    const slice = filteredBooks.slice(renderedCount, renderedCount + PAGE_CHUNK_SIZE);
    renderedCount += slice.length;

    const fragment = document.createDocumentFragment();

    for (const book of slice) {
        const card = document.createElement('article');
        card.className = 'group p-4 rounded-2xl bg-white/85 dark:bg-slate-900/85 border border-slate-200/90 dark:border-slate-800 hover:border-indigo-500 dark:hover:border-indigo-500 hover:shadow-md transition cursor-pointer flex flex-col sm:flex-row sm:items-center justify-between gap-3';

        const infoDiv = document.createElement('div');
        infoDiv.className = 'min-w-0 flex items-start gap-3';

        const iconBadge = document.createElement('div');
        iconBadge.className = 'w-10 h-10 rounded-xl bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 flex items-center justify-center shrink-0 mt-0.5';
        iconBadge.innerHTML = '<i class="fa-solid fa-book"></i>';

        const textWrap = document.createElement('div');
        textWrap.className = 'min-w-0';

        const titleEl = document.createElement('h3');
        titleEl.className = 'font-bold text-sm sm:text-base text-slate-900 dark:text-white group-hover:text-indigo-600 dark:group-hover:text-indigo-400 transition break-words';
        titleEl.textContent = book.title;

        const urlEl = document.createElement('p');
        urlEl.className = 'text-xs text-slate-500 dark:text-slate-400 truncate mt-0.5 font-mono';
        urlEl.textContent = book.url;

        textWrap.append(titleEl, urlEl);
        infoDiv.append(iconBadge, textWrap);

        const selectBtn = document.createElement('button');
        selectBtn.type = 'button';
        selectBtn.className = 'shrink-0 inline-flex items-center justify-center gap-2 px-4 py-2 rounded-xl bg-indigo-500/10 group-hover:bg-indigo-600 text-indigo-700 dark:text-indigo-300 group-hover:text-white text-xs font-bold transition';
        selectBtn.innerHTML = `<span>${t('search_select_book')}</span><i class="fa-solid fa-arrow-right"></i>`;

        card.addEventListener('click', () => selectBookForConversion(book));
        card.append(infoDiv, selectBtn);
        fragment.appendChild(card);
    }

    grid.appendChild(fragment);
}

/**
 * IntersectionObserver a gördülékeny szakaszos betöltéshez.
 */
function setupInfiniteScrollObserver() {
    const sentinel = document.getElementById('searchScrollSentinel');
    const viewport = document.getElementById('searchScrollViewport');
    if (!sentinel || !('IntersectionObserver' in window)) return;

    scrollObserver = new IntersectionObserver(
        (entries) => {
            for (const entry of entries) {
                if (entry.isIntersecting && renderedCount < filteredBooks.length) {
                    renderNextBookBatch();
                }
            }
        },
        {
            root: viewport,
            rootMargin: '180px',
        }
    );

    scrollObserver.observe(sentinel);
}

/**
 * Kiválasztott könyv átadása az E-könyv Konvertáló fülnek.
 * @param {{ title: string, url: string }} book
 */
function selectBookForConversion(book) {
    switchTab('generator');
    const urlInput = document.getElementById('readerUrlInput');
    if (urlInput) {
        urlInput.value = book.url;
        urlInput.classList.add('ring-2', 'ring-amber-400');
        setTimeout(() => urlInput.classList.remove('ring-2', 'ring-amber-400'), 900);
    }
    showToast(`Kiválasztva: ${book.title}`, 'info', 3000);
}

function setSearchProgressVisible(visible, percent = 10, label = '') {
    const box = document.getElementById('searchProgressBox');
    const bar = document.getElementById('searchProgressBar');
    const pctText = document.getElementById('searchProgressPercent');
    const statusText = document.getElementById('searchProgressText');

    if (!box) return;
    box.classList.toggle('hidden', !visible);

    if (visible) {
        const clamped = Math.max(5, Math.min(100, percent));
        if (bar) bar.style.width = `${clamped}%`;
        if (pctText) pctText.textContent = `${clamped}%`;
        if (statusText && label) statusText.textContent = label;
    }
}