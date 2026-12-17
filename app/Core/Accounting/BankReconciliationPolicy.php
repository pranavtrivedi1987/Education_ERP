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

    public static function canComplete(int $unmatchedStatementLines, int $unmatchedLedgerLines, int $openingCents, int $closingCents, int $statementNetCents): bool
    {
        return $unmatchedStatementLines === 0
            && $unmatchedLedgerLines === 0
            && $closingCents === $openingCents + $statementNetCents;
    }
}
