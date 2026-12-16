<?php

declare(strict_types=1);

namespace EducationERP\Core\Security;

final class CsrfTokenManager
{
    private const SESSION_KEY = '_csrf_token';

    public static function token(): string
    {
        SessionManager::start();

        if (!isset($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    public static function isValid(?string $submittedToken): bool
    {
        if ($submittedToken === null || $submittedToken === '') {
            return false;
        }

        SessionManager::start();
        $knownToken = $_SESSION[self::SESSION_KEY] ?? null;

        return is_string($knownToken) && hash_equals($knownToken, $submittedToken);
    }

    public static function rotate(): string
    {
        SessionManager::start();
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));

        return $_SESSION[self::SESSION_KEY];
    }
}
