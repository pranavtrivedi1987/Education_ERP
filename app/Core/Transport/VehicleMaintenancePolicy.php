<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Transport;

use InvalidArgumentException;

final class VehicleMaintenancePolicy
{
    private const SERVICE_TYPES = ['preventive','repair','inspection','tyre','other'];
    private const MAINTENANCE_STATUSES = ['scheduled','in_progress','completed','cancelled'];
    private const DOCUMENT_TYPES = ['vehicle_registration','insurance','fitness_certificate','route_permit','pollution_certificate','driver_license','other'];

    public static function validateServiceType(string $type): void
    {
        if (!in_array($type, self::SERVICE_TYPES, true)) throw new InvalidArgumentException('Choose a supported maintenance type.');
    }

    public static function validateMaintenanceStatus(string $status): void
    {
        if (!in_array($status, self::MAINTENANCE_STATUSES, true)) throw new InvalidArgumentException('Choose a supported maintenance status.');
    }

    public static function validateDocumentType(string $type): void
    {
        if (!in_array($type, self::DOCUMENT_TYPES, true)) throw new InvalidArgumentException('Choose a supported compliance document type.');
    }

    public static function validateOdometer(?string $value): ?int
    {
        if ($value === null || $value === '') return null;
        if (!preg_match('/^\\d{1,7}$/D', $value)) throw new InvalidArgumentException('Odometer must be a whole number from 0 to 9,999,999 km.');
        return (int) $value;
    }

    public static function validateCost(string $value): string
    {
        if (!preg_match('/^(\\d{1,11})(?:\\.(\\d{1,2}))?$/D', $value, $m)) throw new InvalidArgumentException('Enter a valid non-negative maintenance cost.');
        return $m[1] . '.' . str_pad($m[2] ?? '', 2, '0', STR_PAD_RIGHT);
    }

    public static function validateDates(string $scheduled, ?string $completed, ?string $nextDue): void
    {
        foreach ([$scheduled, $completed, $nextDue] as $date) {
            if ($date !== null && !TransportPolicy::isValidIsoDate($date)) throw new InvalidArgumentException('Enter valid maintenance dates.');
        }
        if ($completed !== null && $completed < $scheduled) throw new InvalidArgumentException('Completion date cannot precede the scheduled date.');
        if ($nextDue !== null && $nextDue < $scheduled) throw new InvalidArgumentException('Next service date cannot precede the scheduled date.');
    }

    public static function validateDocumentDates(?string $issued, ?string $expires): void
    {
        foreach ([$issued, $expires] as $date) {
            if ($date !== null && !TransportPolicy::isValidIsoDate($date)) throw new InvalidArgumentException('Enter valid compliance document dates.');
        }
        if ($issued !== null && $expires !== null && $expires < $issued) throw new InvalidArgumentException('Expiry date cannot precede issue date.');
    }
}
