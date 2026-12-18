<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

/** Central account-type rules for operational journal source mappings. */
final class AccountingSourcePolicy
{
    public static function supports(string $sourceKey): bool
    {
        return in_array($sourceKey, [
            'student_fee_collection','transport_fee_collection','payroll_payment','fee_refund',
            'hostel_fee_collection','canteen_order_sale','canteen_order_payment','canteen_refund','inventory_receipt','inventory_issue','inventory_supplier_payment','inventory_input_gst_credit',
        ], true);
    }

    public static function validMapping(string $sourceKey, string $debitType, string $creditType): bool
    {
        return match ($sourceKey) {
            'student_fee_collection','transport_fee_collection','hostel_fee_collection','canteen_order_sale'
                => $debitType === 'asset' && $creditType === 'income',
            'canteen_order_payment' => $debitType === 'asset' && $creditType === 'asset',
            'inventory_receipt' => $debitType === 'asset' && $creditType === 'liability',
            'inventory_supplier_payment' => $debitType === 'liability' && $creditType === 'asset',
            'inventory_input_gst_credit' => $debitType === 'asset' && $creditType === 'asset',
            'inventory_issue' => $debitType === 'expense' && $creditType === 'asset',
            'payroll_payment' => $debitType === 'liability' && $creditType === 'asset',
            'fee_refund','canteen_refund' => in_array($debitType, ['income','expense'], true) && $creditType === 'asset',
            default => false,
        };
    }
}
