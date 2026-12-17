<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;

final class AccountingLedgerStatementPolicy
{
    public static function filters(string $accountId, string $from, string $to): array
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $accountId)) {
            throw new InvalidArgumentException('Choose a valid ledger account.');
        }
        AccountingPolicy::validateReportDateRange($from, $to);
        return ['account_id'=>(int)$accountId,'from'=>$from,'to'=>$to];
    }

    public static function signedCents(string $amount): int
    {
        $amount = trim($amount);
        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
        $cents = AccountingPolicy::moneyToCents($absolute);
        return $negative ? -$cents : $cents;
    }

    public static function runningBalance(int $openingCents, string $accountType, int $debitCents, int $creditCents): int
    {
        if (!in_array($accountType, ['asset','liability','equity','income','expense'], true)) {
            throw new InvalidArgumentException('Invalid ledger account type.');
        }
        $debitNormal = in_array($accountType, ['asset','expense'], true);
        return $openingCents + ($debitNormal ? $debitCents-$creditCents : $creditCents-$debitCents);
    }

    public static function formatBalance(int $cents, string $accountType): string
    {
        $debitNormal = in_array($accountType, ['asset','expense'], true);
        $side = ($cents >= 0) === $debitNormal ? 'Dr' : 'Cr';
        $absolute = abs($cents);
        return sprintf('%d.%02d %s', intdiv($absolute,100), $absolute%100, $side);
    }

    public static function safeCsvText(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@\t\r]/u', $value) === 1 ? "'" . $value : $value;
    }
}
