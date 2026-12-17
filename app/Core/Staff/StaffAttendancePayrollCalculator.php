<?php
declare(strict_types=1);
namespace EducationERP\Core\Staff;
final class StaffAttendancePayrollCalculator
{
    /** @return array{weighted_days:float,attendance_deduction_cents:int,total_deduction_cents:int,net_cents:int} */
    public static function calculate(int $payableGrossCents,int $dailyGrossCents,int $calendarDays,array $counts,array $factors,int $baseDeductionCents):array
    {
        if($payableGrossCents<0||$dailyGrossCents<0||$calendarDays<1||$baseDeductionCents<0||$baseDeductionCents>$payableGrossCents)throw new \InvalidArgumentException('Invalid payroll amounts or calendar days.');
        $weightedUnits=0;
        foreach(['absent','half_day','late','excused'] as $status){
            $count=$counts[$status]??0;$factor=$factors[$status]??0;
            if(!is_int($count)||$count<0||!is_numeric($factor))throw new \InvalidArgumentException('Invalid attendance counts or deduction factors.');
            $units=StaffPayrollMoneyPolicy::factorUnits((string)$factor);
            if($units<0||$units>10000)throw new \InvalidArgumentException('Attendance deduction factors must be between zero and one.');
            $weightedUnits+=$count*$units;
        }
        if($weightedUnits>$calendarDays*10000)throw new \InvalidArgumentException('Finalized attendance exceeds the payroll calendar period.');
        $raw=intdiv(($dailyGrossCents*$weightedUnits)+(5000*$calendarDays),10000*$calendarDays);
        $attendance=min($raw,$payableGrossCents-$baseDeductionCents);$total=$baseDeductionCents+$attendance;
        return ['weighted_days'=>$weightedUnits/10000,'attendance_deduction_cents'=>$attendance,'total_deduction_cents'=>$total,'net_cents'=>$payableGrossCents-$total];
    }
}
