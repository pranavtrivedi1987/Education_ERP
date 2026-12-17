<?php
declare(strict_types=1);

namespace EducationERP\Core\Staff;

use InvalidArgumentException;

/** Exact-cent and fixed-point helpers for staff payroll calculations. */
final class StaffPayrollMoneyPolicy
{
    public static function toCents(string|int $value): int
    {
        $amount = trim((string)$value);
        if (!preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Payroll amounts must be non-negative values with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        return ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
    }

    public static function formatCents(int $cents, bool $groupThousands = false): string
    {
        if ($cents < 0) {
            throw new InvalidArgumentException('Payroll amounts cannot be negative.');
        }
        $whole = (string)intdiv($cents, 100);
        if ($groupThousands) {
            $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;
        }
        return $whole.'.'.str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function normalizeAmount(string $value): string
    {
        if (!preg_match('/^[0-9]{1,11}(?:\\.[0-9]{1,2})?$/D', trim($value))) {\n            throw new InvalidArgumentException('Payroll amounts must fit the salary assignment and payment limit.');\n        }\n        return self::formatCents(self::toCents($value));
    }

    public static function prorateCents(string|int $monthlyAmount, int $eligibleDays, int $calendarDays): int
    {
        if ($calendarDays < 1 || $eligibleDays < 0 || $eligibleDays > $calendarDays) {
            throw new InvalidArgumentException('Payroll proration days are invalid.');
        }
        $monthlyCents = self::toCents($monthlyAmount);
        return intdiv(($monthlyCents * $eligibleDays) + intdiv($calendarDays, 2), $calendarDays);
    }

    public static function factorUnits(string|int $factor): int
    {
        $value = trim((string)$factor);
        if (!preg_match('/^(?:0(?:\.[0-9]{1,4})?|1(?:\.0{1,4})?)$/D', $value)) {
            throw new InvalidArgumentException('Attendance deduction factors must be between zero and one with up to four decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
        return ((int)$whole * 10000) + (int)str_pad($fraction, 4, '0');
    }

    public static function formatFactor(int $units): string
    {
        if ($units < 0 || $units > 10000) {
            throw new InvalidArgumentException('Attendance deduction factors must be between zero and one.');
        }
        return intdiv($units, 10000).'.'.str_pad((string)($units % 10000), 4, '0', STR_PAD_LEFT);
    }
}
