<?php
declare(strict_types=1);

namespace EducationERP\Core\Hostel;

use DateTimeImmutable;
use InvalidArgumentException;

final class HostelInspectionPolicy
{
    public const CHECKLIST = [
        'cleanliness' => 'Cleanliness and hygiene',
        'electrical' => 'Electrical fittings and lighting',
        'plumbing' => 'Water supply and plumbing',
        'furniture' => 'Furniture, fixtures and bed condition',
        'doors_windows' => 'Doors, windows and locks',
        'fire_safety' => 'Fire and emergency safety',
        'ventilation' => 'Ventilation and room environment',
    ];

    public static function validateInspection(string $locationType, int $locationId, string $date, string $type, string $condition, string $notes): void
    {
        if (!in_array($locationType, ['room', 'bed'], true) || $locationId < 1) throw new InvalidArgumentException('Choose a valid room or bed.');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) throw new InvalidArgumentException('Enter a valid inspection date.');
        if (!in_array($type, ['routine', 'arrival', 'departure', 'follow_up', 'safety'], true)) throw new InvalidArgumentException('Choose a valid inspection type.');
        if (!in_array($condition, ['good', 'fair', 'poor', 'unsafe'], true)) throw new InvalidArgumentException('Choose a valid overall condition.');
        if (mb_strlen($notes) > 10000) throw new InvalidArgumentException('Inspection notes cannot exceed 10,000 characters.');
    }

    public static function validateItem(string $result, string $notes): void
    {
        if (!in_array($result, ['pass', 'fail', 'not_applicable'], true)) throw new InvalidArgumentException('Choose pass, fail or not applicable.');
        if ($result === 'fail' && trim($notes) === '') throw new InvalidArgumentException('Describe the defect when an item fails.');
        if (mb_strlen($notes) > 1000) throw new InvalidArgumentException('Checklist notes cannot exceed 1,000 characters.');
    }

    public static function validateCompletion(int $total, int $pending): void
    {
        if ($total < 1) throw new InvalidArgumentException('An inspection must contain checklist items.');
        if ($pending > 0) throw new InvalidArgumentException('Complete every checklist item before finalizing the inspection.');
    }
}
