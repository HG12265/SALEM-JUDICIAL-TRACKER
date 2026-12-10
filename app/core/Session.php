<?php
/**
 * Secure server-side PHP session lifecycle manager.
 */

declare(strict_types=1);

namespace JudicialTrack\Core;

use JudicialTrack\Config\AppConfig;

final class Session
{
    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        return false;
    }

    public static function start(): void
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $secureCookie = AppConfig::envBool('SESSION_SECURE_COOKIE', self::isHttps());

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        session_name(AppConfig::SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secureCookie,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    public static function regenerate(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function destroy(): void
    {
        if (PHP_SAPI === 'cli') {
            $_SESSION = [];
            return;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::start();
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params['path'] ?? '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool) ($params['secure'] ?? false),
                    'httponly' => (bool) ($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?? 'Lax',
                ]
            );
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * Check whether the authenticated session exceeded idle or absolute lifetime.
     *
     * @return 'idle'|'absolute'|null
     */
    public static function checkExpiration(?int $now = null): ?string
    {
        if (!isset($_SESSION['auth']) || !is_array($_SESSION['auth'])) {
            return null;
        }

        $currentTime = $now ?? time();
        $idleTimeout = max(60, AppConfig::envInt('SESSION_IDLE_TIMEOUT', AppConfig::DEFAULT_IDLE_TIMEOUT));
        $absoluteLifetime = max($idleTimeout, AppConfig::envInt('SESSION_ABSOLUTE_LIFETIME', AppConfig::DEFAULT_ABSOLUTE_LIFETIME));

        $authenticatedAt = (int) ($_SESSION['auth']['authenticated_at'] ?? 0);
        $lastActivityAt = (int) ($_SESSION['auth']['last_activity_at'] ?? 0);

        if ($authenticatedAt <= 0 || ($currentTime - $authenticatedAt) > $absoluteLifetime) {
            return 'absolute';
        }

        if ($lastActivityAt <= 0 || ($currentTime - $lastActivityAt) > $idleTimeout) {
            return 'idle';
        }

        return null;
    }

    public static function touchActivity(?int $now = null): void
    {
        if (isset($_SESSION['auth']) && is_array($_SESSION['auth'])) {
            $_SESSION['auth']['last_activity_at'] = $now ?? time();
        }
    }

    public static function sendNoCacheHeaders(): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
        }
    }

    public static function setFlash(string $key, string $message): void
    {
        self::start();
        $_SESSION['_flash'][$key] = $message;
    }

    public static function getFlash(string $key): ?string
    {
        self::start();
        if (!isset($_SESSION['_flash'][$key])) {
            return null;
        }
        $msg = (string) $_SESSION['_flash'][$key];
        unset($_SESSION['_flash'][$key]);
        return $msg;
    }
}
