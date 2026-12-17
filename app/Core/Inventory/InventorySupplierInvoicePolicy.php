<?php
declare(strict_types=1);

namespace EducationERP\Core\Inventory;

use InvalidArgumentException;

final class InventorySupplierInvoicePolicy
{
    private static function cents(string $amount, string $field): int
    {
        $amount = trim($amount);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Enter a valid '.$field.' with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private static function formatted(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public static function validateAmount(string $amount, int $availableCents): string
    {
        $cents = self::cents($amount, 'invoice amount');
        if ($cents < 1 || $cents > $availableCents) {
            throw new InvalidArgumentException('Invoice amount cannot exceed the value of received goods not yet invoiced.');
        }
        return self::formatted($cents);
    }

    public static function validateDates(string $invoiceDate, ?string $dueDate): array
    {
        foreach ([$invoiceDate, $dueDate] as $date) {
            if ($date === null) continue;
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new InvalidArgumentException('Enter valid invoice and due dates.');
            }
        }
        if ($dueDate !== null && $dueDate < $invoiceDate) {
            throw new InvalidArgumentException('The due date cannot be earlier than the invoice date.');
        }
        return ['invoice_date'=>$invoiceDate,'due_date'=>$dueDate];
    }

    public static function validateTaxBreakdown(
        string $invoiceAmount,
        string $taxableAmount,
        string $cgstAmount,
        string $sgstAmount,
        string $igstAmount,
        string $stateCode,
        ?string $supplierGstin
    ): array {
        $invoice = self::cents($invoiceAmount, 'invoice amount');
        $taxable = self::cents($taxableAmount, 'taxable amount');
        $cgst = self::cents($cgstAmount, 'CGST amount');
        $sgst = self::cents($sgstAmount, 'SGST/UTGST amount');
        $igst = self::cents($igstAmount, 'IGST amount');
        $stateCode = trim($stateCode);
        $gstin = $supplierGstin === null ? null : strtoupper(trim($supplierGstin));
        if (!preg_match('/^(0[1-9]|[1-2][0-9]|3[0-8]|97)$/D', $stateCode)) {
            throw new InvalidArgumentException('Select a valid GST place-of-supply state code.');
        }
        if ($gstin === '') $gstin = null;
        if ($gstin !== null && (!preg_match('/^[0-9A-Z]{15}$/D', $gstin) || substr($gstin, 0, 2) !== $stateCode)) {
            throw new InvalidArgumentException('Enter a valid 15-character supplier GSTIN matching the selected state code.');
        }
        if ($taxable < 1 || $invoice !== $taxable + $cgst + $sgst + $igst) {
            throw new InvalidArgumentException('Taxable value plus CGST, SGST/UTGST, and IGST must equal the invoice total.');
        }
        if (($igst > 0 && ($cgst > 0 || $sgst > 0)) || $cgst !== $sgst) {
            throw new InvalidArgumentException('Use either IGST or equal CGST and SGST/UTGST amounts, not a mixture.');
        }
        return [
            'supplier_gstin'=>$gstin,
            'place_of_supply_state_code'=>$stateCode,
            'taxable_amount'=>self::formatted($taxable),
            'cgst_amount'=>self::formatted($cgst),
            'sgst_amount'=>self::formatted($sgst),
            'igst_amount'=>self::formatted($igst),
        ];
    }
    public static function validateItcEligibility(string $status, string $eligibleAmount, string $cgstAmount, string $sgstAmount, string $igstAmount): array
    {
        if (!in_array($status, ['pending', 'eligible', 'ineligible'], true)) {
            throw new InvalidArgumentException('Select a valid input GST credit classification.');
        }
        $eligible = self::cents($eligibleAmount, 'eligible input GST credit');
        $available = self::cents($cgstAmount, 'CGST amount')
            + self::cents($sgstAmount, 'SGST/UTGST amount')
            + self::cents($igstAmount, 'IGST amount');
        if ($status === 'eligible') {
            if ($eligible < 1 || $eligible > $available) {
                throw new InvalidArgumentException('Eligible input GST credit must be positive and cannot exceed the invoice GST amount.');
            }
        } elseif ($eligible !== 0) {
            throw new InvalidArgumentException('Pending or ineligible invoices cannot carry an eligible input GST credit amount.');
        }
        return ['itc_status'=>$status, 'eligible_itc_amount'=>self::formatted($eligible)];
    }

}
