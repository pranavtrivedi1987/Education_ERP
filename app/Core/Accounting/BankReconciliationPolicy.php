<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;

final class BankReconciliationPolicy
{
    public static function validatePeriod(string $from, string $to): array
    {
        AccountingPolicy::validateDate($from);
        AccountingPolicy::validateDate($to);
        if ($to < $from) {
            throw new InvalidArgumentException('The statement end date must be on or after its start date.');
        }
        return ['from'=>$from,'to'=>$to];
    }

    public static function validateBalance(string $value): string
    {
        $cents = AccountingPolicy::moneyToCents($value);
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    public static function signedAmountToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,15})(?:\\.[0-9]{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a signed amount with up to two decimal places.');
        }
        $negative = str_starts_with($value, '-');
        [$whole, $fraction] = array_pad(explode('.', $negative ? substr($value, 1) : $value, 2), 2, '0');
        $cents = ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
        return $negative ? -$cents : $cents;
    }

    public static function formatCents(int $cents): string
    {
        $negative = $cents < 0;
        $absolute = abs($cents);
        return ($negative ? '-' : '').sprintf('%d.%02d', intdiv($absolute, 100), $absolute % 100);
    }

    public static function validateStatementLine(string $date, string $description, string $amount, string $reference): array
    {
        AccountingPolicy::validateDate($date);
        $description = trim($description);
        $reference = trim($reference);
        if ($description === '' || mb_strlen($description) > 255) {
            throw new InvalidArgumentException('Enter a statement description up to 255 characters.');
        }
        if (mb_strlen($reference) > 100) {
            throw new InvalidArgumentException('The bank reference must not exceed 100 characters.');
        }
        $amount = trim($amount);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Enter a signed amount with up to two decimal places.');
        }
        $negative = str_starts_with($amount, '-');
        $cents = AccountingPolicy::moneyToCents($negative ? substr($amount, 1) : $amount);
        if ($cents < 1) {
            throw new InvalidArgumentException('Statement amount must be non-zero.');
        }
        return [
            'date'=>$date,
            'description'=>$description,
            'reference'=>$reference === '' ? null : $reference,
            'amount'=>($negative ? '-' : '').sprintf('%d.%02d', intdiv($cents, 100), $cents % 100),
        ];
    }

    /** @return array{cents:int,signed_amount:string} */
    public static function validateAllocation(string $amount, int $statementRemainingCents, int $ledgerRemainingCents): array
    {
        $cents = AccountingPolicy::moneyToCents($amount);
        if ($cents < 1) {
            throw new InvalidArgumentException('Enter a positive allocation amount.');
        }
        if ($statementRemainingCents === 0 || $ledgerRemainingCents === 0
            || ($statementRemainingCents > 0) !== ($ledgerRemainingCents > 0)) {
            throw new InvalidArgumentException('The statement line or ledger entry has no remaining amount in the same direction.');
        }
        if ($cents > abs($statementRemainingCents) || $cents > abs($ledgerRemainingCents)) {
            throw new InvalidArgumentException('The allocation exceeds the remaining statement or ledger amount.');
        }
        return [
            'cents' => $cents,
            'signed_amount' => ($statementRemainingCents < 0 ? '-' : '').sprintf('%d.%02d', intdiv($cents, 100), $cents % 100),
        ];
    }

    public static function canComplete(int $unmatchedStatementLines, int $unmatchedLedgerLines, int $openingCents, int $closingCents, int $statementNetCents): bool
    {
        return $unmatchedStatementLines === 0
            && $unmatchedLedgerLines === 0
            && $closingCents === $openingCents + $statementNetCents;
    }
}
