/**
 * Fájl mentési útvonala: assets/js/modules/app-state.js
 * Funkció: Központi kliens állapot, alkönyvtár-tudatos resolveAppUrl(), CSRF-védett apiFetch(), reCAPTCHA és job polling.
 */

const rawBootstrap = document.getElementById('app-bootstrap-data')?.textContent || '{}';
let parsedBootstrap = {};
try {
    parsedBootstrap = JSON.parse(rawBootstrap);
} catch {
    parsedBootstrap = {};
}

export const appState = {
    basePath: String(parsedBootstrap.basePath || '').replace(/\/+$/, ''),
    csrfToken: String(parsedBootstrap.csrfToken || document.querySelector('meta[name="csrf-token"]')?.content || ''),
    recaptchaSiteKey: String(parsedBootstrap.recaptchaSiteKey || ''),
    pdfModules: Array.isArray(parsedBootstrap.pdfModules) ? parsedBootstrap.pdfModules : [],
    translations: parsedBootstrap.translations || {},
    capabilities: parsedBootstrap.capabilities || {},
    activeTab: 'search',
};

/**
 * Nyelvi szöveg lekérése kulcs alapján.
 * @param {string} key
 * @param {string} fallback
 * @returns {string}
 */
export function t(key, fallback = '') {
    return appState.translations[key] ?? (fallback || key);
}

/**
 * Alkönyvtár-kompatibilis alkalmazás URL feloldás.
 * @param {string} relativePath
 * @returns {string}
 */
export function resolveAppUrl(relativePath = '') {
    const clean = String(relativePath || '').replace(/^\/+/, '');
    const prefix = appState.basePath;

    if (!clean) {
        return prefix ? `${prefix}/` : '/';
    }

    return prefix ? `${prefix}/${clean}` : `/${clean}`;
}

/**
 * Ékezet-független kisbetűs szövegnormalizálás (magyar áéíóöőúüű támogatással).
 * @param {string} value
 * @returns {string}
 */
export function normalizeForSearch(value) {
    return String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

/**
 * Kéretlen böngésző automatikus kitöltés (autofill) feloldása interakciókor a keresőmezőkön.
 * @param {HTMLInputElement|null} inputEl
 */
export function shieldSearchInputAgainstAutofill(inputEl) {
    if (!inputEl) return;

    const unlock = () => {
        if (inputEl.hasAttribute('readonly')) {
            inputEl.removeAttribute('readonly');
        }
    };

    inputEl.addEventListener('pointerdown', unlock, { passive: true });
    inputEl.addEventListener('touchstart', unlock, { passive: true });
    inputEl.addEventListener('focus', unlock);
    setTimeout(unlock, 450);
}

/**
 * Opcionális Google reCAPTCHA v3 token lekérése (ha a szerveren be van állítva kulcs).
 * @param {string} actionName
 * @returns {Promise<string>}
 */
export async function getRecaptchaToken(actionName) {
    if (!appState.recaptchaSiteKey) {
        return '';
    }

    if (typeof window.grecaptcha === 'undefined' || typeof window.grecaptcha.ready !== 'function') {
        return '';
    }

    return new Promise((resolve) => {
        try {
            window.grecaptcha.ready(() => {
                window.grecaptcha
                    .execute(appState.recaptchaSiteKey, { action: actionName })
                    .then((token) => resolve(String(token || '')))
                    .catch(() => resolve(''));
            });
        } catch {
            resolve('');
        }
    });
}

/**
 * Központi HTTP kliens burkoló, amely minden módosító (POST/PUT/DELETE) kéréshez
 * automatikusan csatolja az X-CSRF-Token fejlécet és egységesen kezeli a JSON válaszokat.
 *
 * @param {string} endpoint
 * @param {RequestInit & { adminPassword?: string }} options
 * @returns {Promise<{ ok: boolean, status: number, data: any }>}
 */
export async function apiFetch(endpoint, options = {}) {
    const method = String(options.method || 'GET').toUpperCase();
    const headers = new Headers(options.headers || {});

    headers.set('Accept', 'application/json');

    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method) && appState.csrfToken) {
        headers.set('X-CSRF-Token', appState.csrfToken);
    }

    if (options.adminPassword) {
        headers.set('X-Admin-Password', options.adminPassword);
    }

    let body = options.body;
    if (body && !(body instanceof FormData) && typeof body === 'object') {
        headers.set('Content-Type', 'application/json');
        body = JSON.stringify(body);
    }

    const response = await fetch(resolveAppUrl(endpoint), {
        ...options,
        method,
        headers,
        body,
        credentials: 'same-origin',
    });

    let parsed = null;
    const rawText = await response.text();
    try {
        parsed = rawText ? JSON.parse(rawText) : {};
    } catch {
        parsed = {
            status: 'error',
            message: 'Érvénytelen válasz érkezett a szervertől.',
        };
    }

    return {
        ok: response.ok,
        status: response.status,
        data: parsed,
    };
}

/**
 * Aszinkron háttérfeladat (202 Accepted) állapotának ciklikus lekérdezése a lezárulásig.
 *
 * @param {string} jobId
 * @param {(job: any) => void} onProgress
 * @param {number} intervalMs
 * @returns {Promise<any>}
 */
export async function pollJobUntilFinished(jobId, onProgress = () => {}, intervalMs = 1400) {
    let consecutiveErrors = 0;

    while (true) {
        try {
            const res = await apiFetch(`api/jobs/status?job_id=${encodeURIComponent(jobId)}`, {
                method: 'GET',
            });

            if (!res.ok) {
                throw new Error(res.data?.message || 'Hiba a feladat állapotának lekérdezésekor.');
            }

            consecutiveErrors = 0;
            const job = res.data || {};
            onProgress(job);

            if (job.status === 'completed') {
                return job;
            }

            if (job.status === 'error') {
                throw new Error(job.error_message || job.message || 'A feldolgozás hibával leállt.');
            }
        } catch (err) {
            consecutiveErrors += 1;
            if (consecutiveErrors >= 4 || (err instanceof Error && !err.message.includes('Failed to fetch'))) {
                throw err;
            }
        }

        await new Promise((resolve) => setTimeout(resolve, intervalMs));
    }
}