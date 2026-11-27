/**
 * Fájl mentési útvonala: assets/js/app.js
 * Funkció: Build-mentes Vanilla ES Modul belépési pont — inicializálja a témát, füleket, keresőt, konvertert, PDF stúdiót és admin panelt.
 */

import { initAdminModule } from '@app/modules/admin-module.js';
import { initConverterModule } from '@app/modules/converter-module.js';
import { initPdfModule } from '@app/modules/pdf-module.js';
import { initSearchModule } from '@app/modules/search-module.js';
import { initTabs, initThemeControls, showToast } from '@app/modules/ui-kit.js';

function bootstrapApplication() {
    try {
        initThemeControls();
        initTabs();
        initSearchModule();
        initConverterModule();
        initPdfModule();
        initAdminModule();
    } catch (err) {
        console.error('Alkalmazás inicializálási hiba:', err);
        showToast('Hiba történt a felület betöltése közben. Kérlek, frissítsd az oldalt!', 'error');
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootstrapApplication, { once: true });
} else {
    bootstrapApplication();
}