<?php

declare(strict_types=1);

namespace EducationERP\Core\Inventory;

use InvalidArgumentException;

final class InventoryPolicy
{
    private const MOVEMENT_TYPES = ['opening','adjustment_in','adjustment_out','issue','return'];

    public static function validateQuantity(string $value): string
    {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,3})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a positive quantity with up to three decimal places.');
        }
        $quantity = (float) $value;
        if ($quantity <= 0 || $quantity > 9999999999.999) {
            throw new InvalidArgumentException('Quantity must be greater than zero and within the supported limit.');
        }
        return number_format($quantity, 3, '.', '');
    }

    public static function validateQuantityOrZero(string $value): string
    {
        if ($value === '0' || $value === '0.0' || $value === '0.00' || $value === '0.000') return '0.000';
        return self::validateQuantity($value);
    }

    public static function validateMoney(string $value): string
    {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a non-negative amount with up to two decimal places.');
        }
        return number_format((float) $value, 2, '.', '');
    }

    public static function validateDateRange(string $date, ?string $expected): void
    {
        foreach ([$date, $expected] as $value) {
            if ($value === null) continue;
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$parsed || $parsed->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException('Enter valid purchase order dates.');
            }
        }
        if ($expected !== null && $expected < $date) {
            throw new InvalidArgumentException('Expected delivery date cannot precede the order date.');
        }
    }

    public static function validateMovementType(string $type): void
    {
        if (!in_array($type, self::MOVEMENT_TYPES, true)) {
            throw new InvalidArgumentException('Choose a supported inventory movement type.');
        }
    }

    public static function validateReceiptQuantity(string $quantity, string $outstanding): string
    {
        $received = self::validateQuantity($quantity);
        if ((float) $received > (float) $outstanding + 0.000001) {
            throw new InvalidArgumentException('Received quantity cannot exceed the outstanding purchase quantity.');
        }
        return $received;
    }

    public static function validateReturnQuantity(string $quantity, string $outstanding): string
    {
        $returned = self::validateQuantity($quantity);
        if ((float) $returned > (float) $outstanding + 0.000001) {
            throw new InvalidArgumentException('Returned quantity cannot exceed the quantity previously issued.');
        }
        return $returned;
    }
}
