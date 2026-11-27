<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: templates/layout.php
 * Funkció: Fő HTML5 keretsablon (Tailwind v3 CDN, Font Awesome, dinamikus ES Importmap, glassmorphism 100dvh elrendezés).
 *
 * @var \App\View\PartialRenderer $renderer
 * @var callable $e
 * @var callable $url
 * @var callable $asset
 * @var callable $t
 * @var callable $partial
 * @var string $appName
 * @var string $basePath
 * @var string $csrfToken
 * @var string $recaptchaSiteKey
 * @var list<array<string, mixed>> $pdfModules
 * @var array<string, string> $translations
 * @var array<string, bool> $capabilities
 */

$bootstrapJson = json_encode([
    'basePath' => $basePath,
    'csrfToken' => $csrfToken,
    'recaptchaSiteKey' => $recaptchaSiteKey,
    'pdfModules' => $pdfModules,
    'translations' => $translations,
    'capabilities' => $capabilities,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<!DOCTYPE html>
<html lang="hu" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="<?= $e($csrfToken) ?>">
    <title><?= $e($appName) ?></title>

    <!-- Sötét/világos téma azonnali beállítása villanás (FOUC) nélkül -->
    <script>
        (function () {
            try {
                const stored = localStorage.getItem('pim_theme');
                if (stored === 'light') {
                    document.documentElement.classList.remove('dark');
                } else if (!stored && window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
                    document.documentElement.classList.remove('dark');
                }
            } catch (_) {}
        })();
    </script>

    <!-- Tailwind CSS v3 CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'sans-serif'],
                    }
                }
            }
        };
    </script>

    <!-- Font Awesome 6 CDN és QRCode segédkönyvtár -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" defer></script>

    <?php if ($recaptchaSiteKey !== ''): ?>
        <script src="https://www.google.com/recaptcha/api.js?render=<?= $e($recaptchaSiteKey) ?>" async defer></script>
    <?php endif; ?>

    <!-- Egyedi glassmorphism stíluslap filemtime cache-bustinggal -->
    <link rel="stylesheet" href="<?= $e($asset('assets/css/app.css')) ?>">

    <!-- Dinamikusan generált, ?v=<filemtime> verziózott ES Modul Importmap -->
    <?= $renderer->renderImportMap() ?>
</head>
<body class="min-h-[100dvh] bg-slate-100 dark:bg-slate-950 text-slate-800 dark:text-slate-100 antialiased selection:bg-indigo-500 selection:text-white flex flex-col relative overflow-x-hidden transition-colors duration-300">

    <!-- Háttér dekoratív fények -->
    <div class="pointer-events-none fixed inset-0 overflow-hidden -z-10" aria-hidden="true">
        <div class="ambient-orb ambient-orb-primary"></div>
        <div class="ambient-orb ambient-orb-secondary"></div>
    </div>

    <!-- Lebegő Toast értesítések konténere (alert() helyett!) -->
    <div id="toastContainer"
         aria-live="polite"
         class="fixed top-4 right-4 z-50 flex flex-col gap-2.5 max-w-sm w-[calc(100%-2rem)] pointer-events-none"></div>

    <!-- Fő alkalmazás tartalom -->
    <div class="w-full max-w-5xl mx-auto px-3 sm:px-6 py-4 sm:py-8 flex-1 flex flex-col gap-5">
        <?= $partial('header') ?>

        <main class="glass-panel rounded-3xl shadow-2xl border border-white/60 dark:border-slate-800/90 p-4 sm:p-7 flex-1 flex flex-col">
            <!-- 1. Fül: DIA Kereső -->
            <section id="tabPanel-search" role="tabpanel" aria-labelledby="tabBtn-search" class="tab-panel flex-1 flex flex-col">
                <?= $partial('tab-search') ?>
            </section>

            <!-- 2. Fül: E-könyv Konvertáló és Akadálymentesítő -->
            <section id="tabPanel-generator" role="tabpanel" aria-labelledby="tabBtn-generator" class="tab-panel hidden flex-1 flex flex-col">
                <?= $partial('tab-converter') ?>
            </section>

            <!-- 3. Fül: Moduláris Drop-in PDF Eszköztár -->
            <section id="tabPanel-pdf" role="tabpanel" aria-labelledby="tabBtn-pdf" class="tab-panel hidden flex-1 flex flex-col">
                <?= $partial('tab-pdf') ?>
            </section>
        </main>

        <footer class="text-center text-xs text-slate-500 dark:text-slate-400 py-2 flex flex-wrap items-center justify-center gap-2">
            <span>&copy; <?= date('Y') ?> <?= $e($appName) ?></span>
            <span>&bull;</span>
            <a href="https://opac.dia.hu/search" target="_blank" rel="noopener noreferrer"
               class="text-indigo-600 dark:text-indigo-400 hover:underline font-medium">
                <?= $e($t('footer_note')) ?>
            </a>
        </footer>
    </div>

    <!-- Egyedi megerősítő és Admin karbantartó modálok -->
    <?= $partial('modals') ?>

    <!-- Szerveroldali kezdeti állapot JSON adatcsomag -->
    <script id="app-bootstrap-data" type="application/json"><?= $bootstrapJson ?></script>

    <!-- Build-mentes ES Modul belépési pont -->
    <script type="module" src="<?= $e($asset('assets/js/app.js')) ?>"></script>
</body>
</html>