<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Transport;

final class TransportPolicy
{
    public static function validateCapacity(int $capacity): void
    {
        if ($capacity < 1 || $capacity > 100) {
            throw new \\InvalidArgumentException('Seating capacity must be between 1 and 100.');
        }
    }

    public static function validateStopSequence(int $sequence): void
    {
        if ($sequence < 1 || $sequence > 500) {
            throw new \\InvalidArgumentException('Stop sequence must be between 1 and 500.');
        }
    }

    public static function isValidIsoDate(string $date): bool
    {
        $parsed = \\DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    public static function normalizeTime(string $time): ?string
    {
        return preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/', $time) === 1 ? $time . ':00' : null;
    }
}
