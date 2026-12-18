<?php
declare(strict_types=1);

namespace EducationERP\Core\Hostel;

use InvalidArgumentException;

final class HostelMaintenancePolicy
{
    public static function validateRequest(string $locationType,int $locationId,string $category,string $title,string $description,string $priority):void
    {
        if(!in_array($locationType,['room','bed'],true)||$locationId<1)throw new InvalidArgumentException('Choose a valid room or bed.');
        if(trim($category)===''||mb_strlen($category)>80)throw new InvalidArgumentException('Enter a maintenance category up to 80 characters.');
        if(trim($title)===''||mb_strlen($title)>180)throw new InvalidArgumentException('Enter a maintenance title up to 180 characters.');
        if(trim($description)===''||mb_strlen($description)>10000)throw new InvalidArgumentException('Describe the maintenance issue in up to 10,000 characters.');
        if(!in_array($priority,['low','medium','high','urgent'],true))throw new InvalidArgumentException('Choose a valid maintenance priority.');
    }

    public static function validateTransition(string $current,string $next,string $notes):void
    {
        $allowed=['open'=>['in_progress'],'in_progress'=>['resolved'],'resolved'=>['closed'],'closed'=>[]];
        if(!in_array($next,$allowed[$current]??[],true))throw new InvalidArgumentException('This maintenance status transition is not allowed.');
        if(in_array($next,['resolved','closed'],true)&&trim($notes)==='')throw new InvalidArgumentException('Resolution or closure notes are required.');
        if(mb_strlen($notes)>10000)throw new InvalidArgumentException('Maintenance notes cannot exceed 10,000 characters.');
    }
}
