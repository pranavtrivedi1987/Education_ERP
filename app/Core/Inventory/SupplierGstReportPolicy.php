<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Inventory;

use InvalidArgumentException;

final class SupplierGstReportPolicy
{
    public static function dateRange(string $from, string $to, ?string $today = null): array
    {
        $today ??= gmdate('Y-m-d');
        foreach ([$from, $to, $today] as $date) {
            if (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException('Enter valid report dates.');
            }
        }
        if ($from < '2000-01-01' || $to < $from || $to > $today) {
            throw new InvalidArgumentException('The report date range is invalid.');
        }
        return ['from' => $from, 'to' => $to];
    }

    public static function status(string $status): string
    {
        if (!in_array($status, ['all', 'pending', 'eligible', 'ineligible'], true)) {
            throw new InvalidArgumentException('Select a valid input GST credit status.');
        }
        return $status;
    }
}
