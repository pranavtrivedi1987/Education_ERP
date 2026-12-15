<?php

declare(strict_types=1);

namespace EducationERP\Core\Security;

final class PasswordHasher
{
    /**
     * @return array<string, int>
     */
    private static function options(): array
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return [
                'memory_cost' => 65536,
                'time_cost' => 3,
                'threads' => 1,
            ];
        }

        return [];
    }

    public static function hash(string $plainTextPassword): string
    {
        if (strlen($plainTextPassword) < 1) {
            throw new \InvalidArgumentException('A password cannot be empty.');
        }

        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash = password_hash($plainTextPassword, $algorithm, self::options());

        if (!is_string($hash)) {
            throw new \RuntimeException('The password could not be securely hashed.');
        }

        return $hash;
    }

    public static function verify(string $plainTextPassword, string $storedHash): bool
    {
        return $storedHash !== '' && password_verify($plainTextPassword, $storedHash);
    }

    public static function needsRehash(string $storedHash): bool
    {
        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;

        return password_needs_rehash($storedHash, $algorithm, self::options());
    }
}
