<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;

final class AccountingPolicy
{
    private const ACCOUNT_TYPES = ['asset','liability','equity','income','expense'];

    public static function validateAccount(string $code, string $name, string $type): array
    {
        $code = strtoupper(trim($code));
        $name = trim($name);
        if ($code === '' || strlen($code) > 30 || !preg_match('/^[A-Z0-9][A-Z0-9._-]*$/D', $code)) {
            throw new InvalidArgumentException('Enter an account code using letters, numbers, dots, dashes or underscores (max 30 characters).');
        }
        if ($name === '' || mb_strlen($name) > 160) {
            throw new InvalidArgumentException('Enter an account name up to 160 characters.');
        }
        if (!in_array($type, self::ACCOUNT_TYPES, true)) {
            throw new InvalidArgumentException('Choose a valid account type.');
        }
        return ['account_code'=>$code,'account_name'=>$name,'account_type'=>$type];
    }

    public static function validateDate(string $date): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Enter a valid journal date.');
        }
        return $date;
    }

    public static function validateReportDateRange(string $from, string $to): array
    {
        self::validateDate($from);
        self::validateDate($to);
        if ($to < $from) {
            throw new InvalidArgumentException('The report end date must be on or after its start date.');
        }
        return ['from'=>$from,'to'=>$to];
    }

    public static function moneyToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a non-negative amount with up to two decimal places.');
        }
        [$whole,$fraction] = array_pad(explode('.', $value, 2), 2, '0');
        return ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
    }

    public static function signedAmountToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D', $value)) {
            throw new InvalidArgumentException('Enter a signed amount with up to two decimal places within the supported range.');
        }
        $negative = str_starts_with($value, '-');
        $absolute = $negative ? substr($value, 1) : $value;
        [$whole,$fraction] = array_pad(explode('.', $absolute, 2), 2, '0');
        $cents = ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
        return $negative ? -$cents : $cents;
    }

    public static function formatCents(int $cents): string
    {
        $negative = $cents < 0;
        $absolute = abs($cents);
        return ($negative ? '-' : '').intdiv($absolute,100).'.'.str_pad((string)($absolute % 100),2,'0',STR_PAD_LEFT);
    }

    public static function validateJournal(array $lines): array
    {
        if (count($lines) < 2 || count($lines) > 20) {
            throw new InvalidArgumentException('A journal voucher must contain between 2 and 20 lines.');
        }
        $normalized = [];
        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            if (!is_array($line)) throw new InvalidArgumentException('Invalid journal line.');
            $accountId = filter_var($line['account_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$accountId || $accountId < 1) throw new InvalidArgumentException('Select an account for every journal line.');
            $debitInput = trim((string)($line['debit'] ?? '0'));
            $creditInput = trim((string)($line['credit'] ?? '0'));
            $debit = self::moneyToCents($debitInput === '' ? '0' : $debitInput);
            $credit = self::moneyToCents($creditInput === '' ? '0' : $creditInput);
            if (($debit > 0) === ($credit > 0)) {
                throw new InvalidArgumentException('Each journal line must contain either a debit or a credit amount, not both.');
            }
            $description = trim((string)($line['description'] ?? ''));
            if (mb_strlen($description) > 255) throw new InvalidArgumentException('Journal line descriptions must not exceed 255 characters.');
            $debits += $debit;
            $credits += $credit;
            $normalized[] = [
                'account_id'=>(int)$accountId,
                'description'=>$description === '' ? null : $description,
                'debit'=>self::formatCents($debit),
                'credit'=>self::formatCents($credit),
            ];
        }
        if ($debits < 1 || $debits !== $credits) {
            throw new InvalidArgumentException('Total debits and credits must be equal and greater than zero.');
        }
        return ['lines'=>$normalized,'total'=>self::formatCents($debits)];
    }

    /**
     * Payroll journals are linked to operational payroll records. Reversing only
     * the ledger entry would leave payroll payment/accrual state inconsistent.
     * Until a coordinated payroll correction workflow exists, block generic reversal.
     */
    public static function assertGenericReversalAllowed(?string $sourceKey): void
    {
        if (in_array($sourceKey, ['payroll_payment', 'payroll_accrual', 'payroll_payment_reversal'], true)) {
            throw new InvalidArgumentException('Payroll journals must be corrected through the payroll workflow; generic journal reversal is not permitted.');
        }
    }

    public static function validateTransition(string $current, string $next): void
    {
        $allowed = ['draft'=>['posted'], 'posted'=>['reversed']];
        if (!in_array($next, $allowed[$current] ?? [], true)) {
            throw new InvalidArgumentException('This journal voucher status transition is not permitted.');
        }
    }
}
