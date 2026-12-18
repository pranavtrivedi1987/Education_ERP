<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Hostel;

use InvalidArgumentException;

final class HostelOutpassPolicy
{
    public static function validateRequest(string $reason,string $destination,string $guardian,string $phone,string $departure,string $return):void
    {
        if(trim($reason)===''||mb_strlen($reason)>500)throw new InvalidArgumentException('Enter a reason up to 500 characters.');
        if(trim($destination)===''||mb_strlen($destination)>250)throw new InvalidArgumentException('Enter a destination up to 250 characters.');
        if(trim($guardian)===''||mb_strlen($guardian)>150)throw new InvalidArgumentException('Enter the responsible guardian name.');
        if(!preg_match('/^[0-9+() .-]{7,30}$/D',trim($phone)))throw new InvalidArgumentException('Enter a valid guardian phone number.');
        $from=self::parseDateTime($departure);$to=self::parseDateTime($return);
        if($from===null||$to===null||$to<=$from)throw new InvalidArgumentException('Return time must be later than departure time.');
    }

    public static function validateDecision(string $current,string $next):void
    {
        if($current!=='pending'||!in_array($next,['approved','rejected'],true))throw new InvalidArgumentException('Only pending outpass requests can be approved or rejected.');
    }

    public static function validateMovement(string $approval,string $current,string $next):void
    {
        if($approval!=='approved'||!in_array([$current,$next],[['not_departed','departed'],['departed','returned']],true))throw new InvalidArgumentException('Only approved outpasses can be used; departure must precede return.');
    }

    private static function parseDateTime(string $value):?\\DateTimeImmutable
    {
        $date=\\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i',$value);
        return $date&&$date->format('Y-m-d\\TH:i')===$value?$date:null;
    }
}
