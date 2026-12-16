<?php

declare(strict_types=1);

namespace EducationERP\Core\Transport;

use InvalidArgumentException;

final class StudentTransportAllocationPolicy
{
    public static function validateDates(string $startDate, ?string $endDate): void
    {
        if (!TransportPolicy::isValidIsoDate($startDate)) {
            throw new InvalidArgumentException('Enter a valid allocation start date.');
        }
        if ($endDate !== null && (!TransportPolicy::isValidIsoDate($endDate) || $endDate < $startDate)) {
            throw new InvalidArgumentException('Allocation end date must be valid and cannot precede its start date.');
        }
    }

    public static function validateTripType(string $tripType): void
    {
        if (!in_array($tripType, ['both', 'pickup_only', 'dropoff_only'], true)) {
            throw new InvalidArgumentException('Select a valid pickup/drop-off arrangement.');
        }
    }

    public static function validateStatus(string $status): void
    {
        if (!in_array($status, ['active', 'suspended', 'ended'], true)) {
            throw new InvalidArgumentException('Select a valid allocation status.');
        }
    }
}
