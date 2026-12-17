<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Accounting;

use InvalidArgumentException;

/**
 * Calculates the accounting split from immutable payroll item snapshots.
 * Attendance reductions reduce earned salary expense; base deductions remain payable liabilities.
 */
final class PayrollAccrualPolicy
{
    /** @param array<int,array<string,mixed>> $items */
    public static function totals(array $items): array
    {
        if ($items === []) {
            throw new InvalidArgumentException('A payroll accrual requires at least one payroll item.');
        }

        $gross = 0;
        $baseDeductions = 0;
        $attendanceDeductions = 0;
        $net = 0;

        foreach ($items as $item) {
            $itemGross = self::cents($item['gross_amount'] ?? null);
            $itemBase = self::cents($item['base_deduction_amount'] ?? null);
            $itemAttendance = self::cents($item['attendance_deduction_amount'] ?? null);
            $itemNet = self::cents($item['net_amount'] ?? null);

            if ($itemBase + $itemAttendance > $itemGross || $itemNet !== $itemGross - $itemBase - $itemAttendance) {
                throw new InvalidArgumentException('Payroll item totals do not balance; the run cannot be accrued.');
            }

            $gross += $itemGross;
            $baseDeductions += $itemBase;
            $attendanceDeductions += $itemAttendance;
            $net += $itemNet;
        }

        $salaryExpense = $gross - $attendanceDeductions;
        if ($salaryExpense !== $baseDeductions + $net) {
            throw new InvalidArgumentException('Payroll accrual totals do not balance.');
        }

        return [
            'gross_earnings_cents' => $gross,
            'base_deduction_cents' => $baseDeductions,
            'attendance_reduction_cents' => $attendanceDeductions,
            'salary_expense_cents' => $salaryExpense,
            'deductions_payable_cents' => $baseDeductions,
            'net_payable_cents' => $net,
        ];
    }

    private static function cents(mixed $value): int
    {
        $amount = is_string($value) || is_int($value) ? (string) $value : '';
        if (!preg_match('/^\\d{1,13}(?:\\.\\d{1,2})?$/', $amount)) {
            throw new InvalidArgumentException('Payroll amounts must be non-negative values with up to two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
