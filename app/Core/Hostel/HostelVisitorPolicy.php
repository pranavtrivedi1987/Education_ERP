<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Hostel;

use InvalidArgumentException;

final class HostelVisitorPolicy
{
    public static function validateRequest(string $name, string $phone, string $relationship, string $purpose): void
    {
        if (trim($name) === '' || mb_strlen($name) > 150) throw new InvalidArgumentException('Enter a visitor name up to 150 characters.');
        if (!preg_match('/^[0-9+() .-]{7,30}$/D', trim($phone))) throw new InvalidArgumentException('Enter a valid visitor phone number.');
        if (trim($relationship) === '' || mb_strlen($relationship) > 80) throw new InvalidArgumentException('Enter the visitor relationship to the student.');
        if (trim($purpose) === '' || mb_strlen($purpose) > 250) throw new InvalidArgumentException('Enter the visit purpose.');
    }

    public static function validateDecision(string $current, string $decision): void
    {
        if ($current !== 'pending' || !in_array($decision, ['approved','rejected'], true)) {
            throw new InvalidArgumentException('Only pending visitor requests can be approved or rejected.');
        }
    }

    public static function validateGateTransition(string $approval, string $current, string $next): void
    {
        if ($approval !== 'approved' || !in_array([$current,$next], [['not_arrived','checked_in'],['checked_in','checked_out']], true)) {
            throw new InvalidArgumentException('A visitor must be approved before check-in and can only check out after check-in.');
        }
    }

    public static function validateSchedule(string $arrival, ?string $until): void
    {
        foreach (array_filter([$arrival,$until]) as $value) {
            $date = \\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $value);
            if (!$date || $date->format('Y-m-d\\TH:i') !== $value) throw new InvalidArgumentException('Enter valid visitor arrival and departure times.');
        }
        if ($until !== null && $until < $arrival) throw new InvalidArgumentException('Expected departure cannot precede arrival.');
    }
}
