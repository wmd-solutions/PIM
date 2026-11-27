<?php
declare(strict_types=1);

/**
 * Fájl mentési útvonala: src/Logging/DebugLogger.php
 * Funkció: Globális hiba-, kivétel- és shutdown-naplózás kérés-azonosítóval, futási idővel, memóriahasználattal és 5 MB rotációval.
 */

namespace App\Logging;

use Throwable;

final class DebugLogger
{
    public const int MAX_LOG_BYTES = 5_242_880; // 5 MB

    private string $requestId;
    private float $startedAt;
    private string $logFile;
    private bool $handlersRegistered = false;

    public function __construct(string $logsDir)
    {
        $cleanDir = rtrim(str_replace('\\', '/', $logsDir), '/');
        if (!is_dir($cleanDir)) {
            @mkdir($cleanDir, 0775, true);
        }

        $this->logFile = $cleanDir . '/debug.log';
        $this->startedAt = microtime(true);
        $this->requestId = bin2hex(random_bytes(6));
    }

    public function getRequestId(): string
    {
        return $this->requestId;
    }

    /**
     * Regisztrálja a globális PHP hiba-, kivétel- és végzetes leállás-kezelőket.
     * API kérés esetén tiszta JSON hibaválaszt ad vissza érzékeny szerveradatok nélkül.
     */
    public function registerGlobalHandlers(bool $expectJsonResponse = false): void
    {
        if ($this->handlersRegistered) {
            return;
        }
        $this->handlersRegistered = true;

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            $level = match ($severity) {
                E_WARNING, E_USER_WARNING, E_COMPILE_WARNING => 'WARN',
                E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED => 'NOTICE',
                default => 'ERROR',
            };

            $this->log($level, $message, [
                'file' => basename($file),
                'line' => $line,
            ]);

            return true;
        });

        set_exception_handler(function (Throwable $exception) use ($expectJsonResponse): void {
            $this->critical('Nem kezelt kivétel történt', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => substr($exception->getTraceAsString(), 0, 2000),
            ]);

            if (!headers_sent()) {
                http_response_code(500);
                if ($expectJsonResponse || self::isApiRequest()) {
                    header('Content-Type: application/json; charset=utf-8');
                } else {
                    header('Content-Type: text/html; charset=utf-8');
                }
            }

            if ($expectJsonResponse || self::isApiRequest()) {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Szerveroldali hiba történt a kérés feldolgozásakor.',
                    'request_id' => $this->requestId,
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo '<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Hiba</title></head>'
                    . '<body style="font-family:sans-serif;padding:2rem;text-align:center;">'
                    . '<h2>Váratlan szerveroldali hiba történt</h2>'
                    . '<p>Kérés-azonosító: <code>' . htmlspecialchars($this->requestId, ENT_QUOTES, 'UTF-8') . '</code></p>'
                    . '</body></html>';
            }
            exit(1);
        });

        register_shutdown_function(function () use ($expectJsonResponse): void {
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                $this->critical('Végzetes PHP leállási hiba (Fatal Error)', [
                    'message' => $error['message'],
                    'file' => $error['file'],
                    'line' => $error['line'],
                ]);

                if (!headers_sent()) {
                    http_response_code(500);
                    if ($expectJsonResponse || self::isApiRequest()) {
                        header('Content-Type: application/json; charset=utf-8');
                        echo json_encode([
                            'status' => 'error',
                            'message' => 'Kritikus szerveroldali hiba lépett fel.',
                            'request_id' => $this->requestId,
                        ], JSON_UNESCAPED_UNICODE);
                    } else {
                        header('Content-Type: text/html; charset=utf-8');
                        echo '<!DOCTYPE html><html lang="hu"><head><meta charset="utf-8"><title>Szerverhiba</title></head>'
                            . '<body style="font-family:system-ui,sans-serif;background:#0f172a;color:#f8fafc;padding:2rem;text-align:center;">'
                            . '<div style="max-width:520px;margin:4rem auto;padding:2rem;background:#1e293b;border-radius:1rem;border:1px solid #334155;">'
                            . '<h2 style="margin-top:0;color:#fda4af;">Kritikus szerveroldali hiba történt</h2>'
                            . '<p style="color:#cbd5e1;font-size:0.95rem;">A részletek rögzítésre kerültek a <code>storage/logs/debug.log</code> fájlban.</p>'
                            . '<p style="color:#94a3b8;font-size:0.85rem;">Kérés-azonosító: <code>' . htmlspecialchars($this->requestId, ENT_QUOTES, 'UTF-8') . '</code></p>'
                            . '</div></body></html>';
                    }
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log('DEBUG', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log('WARN', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function critical(string $message, array $context = []): void
    {
        $this->log('CRITICAL', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        $this->rotateIfNeeded();

        $elapsedMs = round((microtime(true) - $this->startedAt) * 1000, 2);
        $peakMemMb = round(memory_get_peak_usage(true) / 1_048_576, 2);
        $timestamp = date('Y-m-d H:i:s');

        $contextJson = '';
        if ($context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $contextJson = ' ' . $encoded;
            }
        }

        $line = sprintf(
            "[%s] [req:%s] [%s] [%0.2fms | %0.2fMB] %s%s%s",
            $timestamp,
            $this->requestId,
            strtoupper($level),
            $elapsedMs,
            $peakMemMb,
            $message,
            $contextJson,
            PHP_EOL
        );

        @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }

    private function rotateIfNeeded(): void
    {
        clearstatcache(true, $this->logFile);
        if (!is_file($this->logFile)) {
            return;
        }

        $size = @filesize($this->logFile);
        if ($size !== false && $size >= self::MAX_LOG_BYTES) {
            $backup = $this->logFile . '.1';
            if (is_file($backup)) {
                @unlink($backup);
            }
            @rename($this->logFile, $backup);
        }
    }

    private static function isApiRequest(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        return str_contains($uri, '/api/') || str_contains($accept, 'application/json');
    }
}