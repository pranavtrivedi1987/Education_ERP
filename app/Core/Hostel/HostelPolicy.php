<?php
declare(strict_types=1);
namespace EducationERP\Core\Hostel;
use InvalidArgumentException;
final class HostelPolicy
{
    public static function validateGenderPolicy(string $policy,string $studentGender):void
    {
        if(!in_array($policy,['any','male','female'],true))throw new InvalidArgumentException('Invalid building occupancy policy.');
        if($policy!=='any'&&$studentGender!==$policy)throw new InvalidArgumentException('The student does not match this building occupancy policy.');
    }
    public static function validateStayTransition(string $current,string $next):void
    {
        $allowed=['reserved'=>['checked_in','cancelled'],'checked_in'=>['checked_out']];
        if(!in_array($next,$allowed[$current]??[],true))throw new InvalidArgumentException('Invalid hostel stay status transition.');
    }
    public static function validatePeriod(string $start,string $end,string $due):void
    {
        foreach([$start,$end,$due] as $date){$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$d||$d->format('Y-m-d')!==$date)throw new InvalidArgumentException('Invalid hostel fee date.');}
        if($end<$start)throw new InvalidArgumentException('Fee period end cannot precede its start.');
    }
    public static function validatePayment(string $amount,string $outstanding):string
    {
        foreach([$amount,$outstanding] as $value)if(!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D',$value))throw new InvalidArgumentException('Invalid hostel payment amount.');
        $cents=(int)round((float)$amount*100);$due=(int)round((float)$outstanding*100);
        if($cents<1||$cents>$due)throw new InvalidArgumentException('Payment must be positive and cannot exceed the outstanding hostel balance.');
        return number_format($cents/100,2,'.','');
    }
}
