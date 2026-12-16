<?php

declare(strict_types=1);

namespace EducationERP\Core;

use InvalidArgumentException;

final class Config
{
    /** @var array<string, mixed> */
    private static array $items = [];

    /**
     * @param array<string, mixed> $items
     */
    public static function load(array $items): void
    {
        self::$items = $items;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return self::$items;
        }

        $value = self::$items;

        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public static function requireString(string $key): string
    {
        $value = self::get($key);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Required configuration "%s" is missing.', $key));
        }

        return $value;
    }
}
