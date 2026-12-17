<?php
declare(strict_types=1);

use EducationERP\Core\Staff\StaffPayrollMoneyPolicy;

return static function (callable $assert): void {
    $assert(StaffPayrollMoneyPolicy::toCents('99999999999.99') === 9999999999999, 'Maximum salary assignment values must retain exact cents.');
    $assert(StaffPayrollMoneyPolicy::normalizeAmount('12.5') === '12.50', 'Amount normalization must retain exact paise.');
    $assert(StaffPayrollMoneyPolicy::formatCents(123456789) === '1234567.89', 'Formatting must preserve cents.');
    $assert(StaffPayrollMoneyPolicy::formatCents(123456789, true) === '1,234,567.89', 'Display formatting must group thousands without floats.');
    $assert(StaffPayrollMoneyPolicy::prorateCents('100.00', 15, 30) === 5000, 'Half-month salary proration must be exact.');
    $assert(StaffPayrollMoneyPolicy::prorateCents('0.01', 1, 2) === 1, 'Half-cent proration must round half up.');
    $assert(StaffPayrollMoneyPolicy::prorateCents('99999999999.99', 31, 31) === 9999999999999, 'Maximum salary proration must not overflow.');
    $assert(StaffPayrollMoneyPolicy::factorUnits('0.125') === 1250, 'Attendance factors must convert to exact basis points.');
    $assert(StaffPayrollMoneyPolicy::factorUnits('1.0000') === 10000, 'Full attendance factor must convert exactly.');
    $assert(StaffPayrollMoneyPolicy::formatFactor(1250) === '0.1250', 'Attendance factors must serialize with four decimal places.');
    foreach (['1.001','1.0001','-0.1','1.1','1e-2','abc'] as $invalid) {
        $rejected = false;
        try { StaffPayrollMoneyPolicy::factorUnits($invalid); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid attendance factor must be rejected: '.$invalid);
    }
    foreach (['1.001','-1','1e3','10000000000000.00'] as $invalid) {
        $rejected = false;
        try { StaffPayrollMoneyPolicy::toCents($invalid); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid or out-of-range payroll amount must be rejected: '.$invalid);
    }
};
