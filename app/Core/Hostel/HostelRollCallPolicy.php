<?php
declare(strict_types=1);

namespace EducationERP\Core\Hostel;

use DateTimeImmutable;
use InvalidArgumentException;

final class HostelRollCallPolicy
{
    public static function validateSession(string $type,string $date,string $label,string $scheduledAt):void
    {
        if(!in_array($type,['roll_call','curfew'],true))throw new InvalidArgumentException('Choose roll-call or curfew check.');
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$d||$d->format('Y-m-d')!==$date)throw new InvalidArgumentException('Enter a valid session date.');
        if(trim($label)===''||mb_strlen($label)>100)throw new InvalidArgumentException('Enter a session label up to 100 characters.');
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$scheduledAt);
        if(!$dt||$dt->format('Y-m-d\TH:i')!==$scheduledAt||substr($scheduledAt,0,10)!==$date)throw new InvalidArgumentException('Enter a valid scheduled time on the session date.');
    }

    public static function validateMark(string $current,string $next,string $remarks):void
    {
        if($current==='pending'&&!in_array($next,['present','absent','late','excused'],true))throw new InvalidArgumentException('Choose a valid resident attendance status.');
        if($current!=='pending'&&$current!==$next)throw new InvalidArgumentException('A resident mark cannot be overwritten; contact an administrator to correct the register.');
        if(mb_strlen($remarks)>500)throw new InvalidArgumentException('Remarks cannot exceed 500 characters.');
        if($next==='excused'&&trim($remarks)==='')throw new InvalidArgumentException('An explanation is required for an excused resident.');
    }
}
