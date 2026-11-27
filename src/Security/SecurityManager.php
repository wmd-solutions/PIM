<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Security/SecurityManager.php
 * Funkció: Hardened PHP session, CSRF védelem, Argon2ID admin jelszó-ellenőrzés brute-force zárolással és natív cURL reCAPTCHA v3 validálás.
 */

namespace App\Security;

use App\Config\AppConfig;
use App\Database\DatabaseManager;
use App\Logging\DebugLogger;

final class SecurityManager
{
    public const string SESSION_NAME = 'PIMSESSID';
    public const int MAX_FAILED_ATTEMPTS = 5;
    public const int LOCKOUT_SECONDS = 300; // 5 perc

    public function __construct(
        private readonly AppConfig $config,
        private readonly DebugLogger $logger,
        private readonly ?DatabaseManager $db = null,
    ) {
    }

    /**
     * Elrejti a szerver PHP verzióját és beállítja az alapvető biztonsági HTTP fejléceket.
     */
    public static function applySecurityHeaders(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        @header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }

    /**
     * Elindítja a megerősített munkamenetet (HttpOnly, SameSite=Strict, HTTPS esetén Secure).
     */
    public function startHardenedSession(): void
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = self::isHttpsRequest();
        $cookiePath = $this->config->basePath !== '' ? $this->config->basePath . '/' : '/';

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');

        session_name(self::SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $cookiePath,
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);

        session_start();

        if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token']) || strlen($_SESSION['csrf_token']) < 64) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    /**
     * Visszaadja az aktuális munkamenet-azonosítót.
     */
    public function getSessionId(): string
    {
        $this->startHardenedSession();
        return (string) session_id();
    }

    /**
     * Feloldja a PHP session fájlzárolást hosszú futású műveletek vagy állapotlekérdezés előtt,
     * hogy a párhuzamos AJAX kérések ne akadjanak össze.
     */
    public function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * Lekéri a jelenlegi CSRF tokent.
     */
    public function getCsrfToken(): string
    {
        $this->startHardenedSession();
        return (string) ($_SESSION['csrf_token'] ?? '');
    }

    /**
     * Kiolvassa az X-CSRF-Token fejlécet (vagy tartalékként a POST mezőt) és ellenőrzi.
     */
    public function verifyCsrfFromRequest(): bool
    {
        $headerToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '');
        return $this->verifyCsrfToken($headerToken);
    }

    public function verifyCsrfToken(string $providedToken): bool
    {
        $expected = $this->getCsrfToken();
        if ($expected === '' || $providedToken === '') {
            return false;
        }

        return hash_equals($expected, $providedToken);
    }

    /**
     * Destruktív vagy admin művelet teljes körű ellenőrzése:
     * POST metódus + X-CSRF-Token + X-Admin-Password + 5 hibás próbálkozás után 5 perces tiltás.
     *
     * @return array{ok: bool, status_code: int, message: string}
     */
    public function authorizeAdminAction(?string $explicitPassword = null): array
    {
        $this->startHardenedSession();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return [
                'ok' => false,
                'status_code' => 405,
                'message' => 'Adminisztratív művelet kizárólag POST kéréssel indítható.',
            ];
        }

        $lockUntil = (int) ($_SESSION['admin_lockout_until'] ?? 0);
        $now = time();
        if ($lockUntil > $now) {
            $remaining = $lockUntil - $now;
            return [
                'ok' => false,
                'status_code' => 429,
                'message' => sprintf('Túl sok hibás próbálkozás! A művelet zárolva még %d másodpercig.', $remaining),
            ];
        }

        if (!$this->verifyCsrfFromRequest()) {
            return [
                'ok' => false,
                'status_code' => 403,
                'message' => 'Érvénytelen vagy hiányzó CSRF token. Frissítsd az oldalt!',
            ];
        }

        $providedPassword = $explicitPassword ?? (string) ($_SERVER['HTTP_X_ADMIN_PASSWORD'] ?? '');
        $storedHash = $this->config->adminPasswordHash;

        if ($storedHash === '' || $providedPassword === '' || !password_verify($providedPassword, $storedHash)) {
            $failures = ((int) ($_SESSION['admin_failed_attempts'] ?? 0)) + 1;
            $_SESSION['admin_failed_attempts'] = $failures;

            if ($failures >= self::MAX_FAILED_ATTEMPTS) {
                $_SESSION['admin_lockout_until'] = $now + self::LOCKOUT_SECONDS;
                $_SESSION['admin_failed_attempts'] = 0;

                $this->logger->warning('Admin brute-force védelem aktiválódott (5 perc tiltás)');
                $this->db?->logAuditEvent('admin_lockout_triggered', ['failures' => $failures]);

                return [
                    'ok' => false,
                    'status_code' => 429,
                    'message' => '5 sikertelen jelszópróbálkozás miatt a munkamenet 5 percre zárolásra került!',
                ];
            }

            $remainingTries = self::MAX_FAILED_ATTEMPTS - $failures;
            $this->logger->warning('Sikertelen admin jelszó-ellenőrzés', ['remaining_tries' => $remainingTries]);
            $this->db?->logAuditEvent('admin_auth_failed', ['attempt' => $failures]);

            return [
                'ok' => false,
                'status_code' => 403,
                'message' => sprintf('Hibás adminisztrátori jelszó! Hátralévő próbálkozások: %d.', $remainingTries),
            ];
        }

        $_SESSION['admin_failed_attempts'] = 0;
        unset($_SESSION['admin_lockout_until']);

        return [
            'ok' => true,
            'status_code' => 200,
            'message' => 'Hitelesítve.',
        ];
    }

    /**
     * Jelszó hash generálása (Argon2ID elsőbbséggel, tartalékként PASSWORD_DEFAULT).
     */
    public static function hashAdminPassword(string $plainPassword): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($plainPassword, PASSWORD_ARGON2ID);
        }

        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }

    /**
     * Natív cURL alapú Google reCAPTCHA v3 ellenőrzés (Composer csomag nélkül).
     * Ha a konfigurációban nincs megadva reCAPTCHA kulcspár, automatikusan átengedi a kérést.
     */
    public function verifyRecaptcha(?string $token, string $expectedAction = ''): bool
    {
        if (!$this->config->hasRecaptcha()) {
            return true;
        }

        $cleanToken = trim((string) $token);
        if ($cleanToken === '') {
            return false;
        }

        $postFields = http_build_query([
            'secret' => $this->config->recaptchaSecretKey,
            'response' => $cleanToken,
            'remoteip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);

        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        if ($ch === false) {
            $this->logger->error('cURL inicializálási hiba reCAPTCHA ellenőrzéskor');
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $rawResponse = curl_exec($ch);
        $curlErr = curl_error($ch);

        if (!is_string($rawResponse) || $rawResponse === '') {
            $this->logger->warning('reCAPTCHA API hálózati hiba', ['error' => $curlErr]);
            return false;
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded) || empty($decoded['success'])) {
            $this->logger->warning('reCAPTCHA elutasítva', ['errors' => $decoded['error-codes'] ?? []]);
            return false;
        }

        if ($expectedAction !== '' && isset($decoded['action']) && $decoded['action'] !== $expectedAction) {
            $this->logger->warning('reCAPTCHA action eltérés', [
                'expected' => $expectedAction,
                'actual' => $decoded['action'],
            ]);
            return false;
        }

        if (isset($decoded['score']) && (float) $decoded['score'] < 0.3) {
            $this->logger->warning('reCAPTCHA alacsony pontszám', ['score' => $decoded['score']]);
            return false;
        }

        return true;
    }

    public static function isHttpsRequest(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443) {
            return true;
        }
        $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return $proto === 'https';
    }
}