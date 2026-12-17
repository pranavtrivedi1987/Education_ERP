<?php
declare(strict_types=1);

namespace EducationERP\Core\Inventory;

use InvalidArgumentException;

final class SupplierPayablesAgingPolicy
{
    public static function asOfDate(string $date, ?string $today = null): string
    {
        $today ??= gmdate('Y-m-d');
        foreach ([$date, $today] as $value) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                throw new InvalidArgumentException('Enter a valid as-of date.');
            }
        }
        if ($date < '2000-01-01' || $date > $today) {
            throw new InvalidArgumentException('The as-of date must be between 1 January 2000 and today.');
        }
        return $date;
    }
}
