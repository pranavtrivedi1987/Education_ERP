<?php
declare(strict_types=1);

use EducationERP\Core\Staff\StaffAttendancePayrollCalculator;

return static function (callable $assert): void {
    $result = StaffAttendancePayrollCalculator::calculate(
        10000,
        10000,
        30,
        ['absent'=>1,'half_day'=>1,'late'=>0,'excused'=>0],
        ['absent'=>'1.0000','half_day'=>'0.5000','late'=>'0.0000','excused'=>'0.0000'],
        0
    );
    $assert($result['attendance_deduction_cents'] === 500, 'One absent and one half-day must deduct exactly 1.5 daily rates.');
    $assert($result['net_cents'] === 9500, 'Attendance deduction must reduce net pay by exact cents.');
    $capped = StaffAttendancePayrollCalculator::calculate(
        1000,
        5000,
        30,
        ['absent'=>30,'half_day'=>0,'late'=>0,'excused'=>0],
        ['absent'=>'1.0000','half_day'=>'0.5000','late'=>'0.0000','excused'=>'0.0000'],
        200
    );
    $assert($capped['attendance_deduction_cents'] === 800 && $capped['net_cents'] === 0, 'Attendance and base deductions must never exceed gross pay.');
    $rejected = false;
    try {
        StaffAttendancePayrollCalculator::calculate(100,100,30,['absent'=>31],['absent'=>'1.0000'],0);
    } catch (InvalidArgumentException) { $rejected = true; }
    $assert($rejected, 'Attendance counts exceeding the payroll calendar must be rejected.');
};
