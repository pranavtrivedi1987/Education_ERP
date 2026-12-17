<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Inventory;

use InvalidArgumentException;

final class SupplierPaymentAllocationPolicy
{
    public static function validateAmount(string $amount, int $availableCents): string
    {
        $amount = trim($amount);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Enter a valid allocation amount with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($cents < 1 || $cents > $availableCents) {
            throw new InvalidArgumentException('Allocation must be positive and cannot exceed the remaining payment or invoice balance.');
        }
        return number_format($cents / 100, 2, '.', '');
    }
}
