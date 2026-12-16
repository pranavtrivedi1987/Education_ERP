<?php
declare(strict_types=1);
namespace EducationERP\Core\Library;
final class LibraryCirculationPolicy
{
    public static function validateDates(string $issueDate,string $dueDate):void
    {
        foreach([$issueDate,$dueDate] as $date){
            $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new \InvalidArgumentException('Dates must be valid ISO calendar dates.');
        }
        if($dueDate<$issueDate)throw new \InvalidArgumentException('Due date cannot precede issue date.');
        $start=new \DateTimeImmutable($issueDate);$end=new \DateTimeImmutable($dueDate);
        if((int)$start->diff($end)->days>365)throw new \InvalidArgumentException('A library loan cannot exceed 365 days.');
    }
}
