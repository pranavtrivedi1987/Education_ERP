<?php

declare(strict_types=1);

namespace EducationERP\Core\Security;

use RuntimeException;

final class SessionManager
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent()) {
            throw new RuntimeException('Session cannot start after response output has begun.');
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', (string) env('SESSION_SAME_SITE', 'Lax'));

        $secureCookie = self::secureCookieEnabled(
            env('SESSION_SECURE_COOKIE', env('APP_ENV', 'production') !== 'local'),
            env('APP_ENV', 'production') !== 'local'
        );
        $storagePath = storage_path();
        $sessionPath = storage_path('sessions');

        if (is_link($storagePath)) {
            throw new RuntimeException('The private storage directory must not be a symbolic link.');
        }

        if (!is_dir($sessionPath) && !mkdir($sessionPath, 0770, true) && !is_dir($sessionPath)) {
            throw new RuntimeException('The private session directory could not be created.');
        }

        if (is_link($sessionPath)) {
            throw new RuntimeException('The private session directory must not be a symbolic link.');
        }

        $realStoragePath = realpath($storagePath);
        $realSessionPath = realpath($sessionPath);

        if (
            $realStoragePath === false
            || $realSessionPath === false
            || dirname($realSessionPath) !== $realStoragePath
            || basename($realSessionPath) !== 'sessions'
        ) {
            throw new RuntimeException('The private session directory resolved outside protected storage.');
        }

        session_save_path($realSessionPath);

        if (session_save_path() !== $realSessionPath) {
            throw new RuntimeException('The private session directory could not be configured.');
        }
        $lifetimeMinutes = max(5, (int) env('SESSION_LIFETIME', 120));

        session_name('EDUERPSESSID');
        session_set_cookie_params([
            'lifetime' => $lifetimeMinutes * 60,
            'path' => \\EducationERP\\Core\\Http\\AppUrl::basePath() ?: '/',
            'secure' => $secureCookie,
            'httponly' => true,
            'samesite' => (string) env('SESSION_SAME_SITE', 'Lax'),
        ]);

        if (!session_start()) {
            throw new RuntimeException('The application session could not be started.');
        }
    }


    public static function secureCookieEnabled(mixed $configuredValue, bool $default): bool
    {
        if ($configuredValue === null) {
            return $default;
        }

        $parsed = filter_var($configuredValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    public static function regenerate(): void
    {
        self::start();

        if (!session_regenerate_id(true)) {
            throw new RuntimeException('The application session ID could not be rotated.');
        }
    }

    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $_SESSION = [];
        $params = session_get_cookie_params();

        if (ini_get('session.use_cookies')) {
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
    }
}
