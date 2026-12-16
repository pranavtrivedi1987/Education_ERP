<?php

declare(strict_types=1);

namespace EducationERP\Core\Transport;

use InvalidArgumentException;

final class TransportReportPolicy
{
    public static function validateDateRange(?string $from, ?string $to): void
    {
        foreach ([$from, $to] as $date) {
            if ($date !== null && !TransportPolicy::isValidIsoDate($date)) {
                throw new InvalidArgumentException('Enter a valid report date.');
            }
        }
        if ($from !== null && $to !== null && $to < $from) {
            throw new InvalidArgumentException('The end date must be on or after the start date.');
        }
    }

    public static function csvValue(mixed $value): string
    {
        $value = (string) ($value ?? '');
        return preg_match('/^[\s]*[=+@\-]/u', $value) === 1 ? "'" . $value : $value;
    }
}
