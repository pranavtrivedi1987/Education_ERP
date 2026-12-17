<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Inventory;

use InvalidArgumentException;

final class InventorySupplierInvoicePolicy
{
    public static function validateAmount(string $amount, int $availableCents): string
    {
        $amount = trim($amount);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Enter a positive invoice amount with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($cents < 1 || $cents > $availableCents) {
            throw new InvalidArgumentException('Invoice amount cannot exceed the value of received goods not yet invoiced.');
        }
        return number_format($cents / 100, 2, '.', '');
    }

    public static function validateDates(string $invoiceDate, ?string $dueDate): array
    {
        foreach ([$invoiceDate, $dueDate] as $date) {
            if ($date === null) continue;
            if (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException('Enter valid invoice and due dates.');
            }
        }
        if ($dueDate !== null && $dueDate < $invoiceDate) {
            throw new InvalidArgumentException('The due date cannot be earlier than the invoice date.');
        }
        return ['invoice_date'=>$invoiceDate,'due_date'=>$dueDate];
    }
}
