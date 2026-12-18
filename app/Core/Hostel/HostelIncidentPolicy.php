<?php
declare(strict_types=1);

namespace EducationERP\Core\Hostel;

use DateTimeImmutable;
use InvalidArgumentException;

final class HostelIncidentPolicy
{
    public static function validateReport(string $category,string $title,string $description,string $severity,string $occurredAt):void
    {
        if(trim($category)===''||mb_strlen($category)>80)throw new InvalidArgumentException('Enter an incident category up to 80 characters.');
        if(trim($title)===''||mb_strlen($title)>180)throw new InvalidArgumentException('Enter an incident title up to 180 characters.');
        if(trim($description)===''||mb_strlen($description)>10000)throw new InvalidArgumentException('Enter an incident description up to 10,000 characters.');
        if(!in_array($severity,['low','medium','high','critical'],true))throw new InvalidArgumentException('Choose a valid incident severity.');
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$occurredAt);
        if(!$date||$date->format('Y-m-d\TH:i')!==$occurredAt)throw new InvalidArgumentException('Enter a valid incident date and time.');
    }

    public static function validateTransition(string $current,string $next,string $notes):void
    {
        $allowed=['open'=>['investigating','resolved'],'investigating'=>['resolved'],'resolved'=>['closed'],'closed'=>[]];
        if(!in_array($next,$allowed[$current]??[],true))throw new InvalidArgumentException('This incident status transition is not allowed.');
        if(in_array($next,['resolved','closed'],true)&&trim($notes)==='')throw new InvalidArgumentException('Resolution or closure notes are required.');
        if(mb_strlen($notes)>10000)throw new InvalidArgumentException('Resolution notes cannot exceed 10,000 characters.');
    }
}
