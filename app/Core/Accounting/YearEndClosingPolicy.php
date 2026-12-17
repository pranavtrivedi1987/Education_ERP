<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Accounting;

use InvalidArgumentException;

final class YearEndClosingPolicy
{
    public static function validatePeriod(string $from, string $to): array
    {
        AccountingPolicy::validateDate($from);
        AccountingPolicy::validateDate($to);
        if ($to < $from) {
            throw new InvalidArgumentException('The closing period end date must be on or after its start date.');
        }
        if ($to >= gmdate('Y-m-d')) {
            throw new InvalidArgumentException('Only a completed accounting period can be closed.');
        }
        return ['from' => $from, 'to' => $to];
    }

    /** Income balances are credit-normal; expense balances are debit-normal. */
    public static function closingLines(array $balances, int $retainedEarningsAccountId): array
    {
        if ($retainedEarningsAccountId < 1) {
            throw new InvalidArgumentException('Select a retained-earnings equity account.');
        }
        $lines = [];
        $income = 0;
        $expense = 0;
        foreach ($balances as $balance) {
            if (!is_array($balance)) {
                throw new InvalidArgumentException('Invalid profit-and-loss account balance.');
            }
            $accountId = filter_var($balance['account_id'] ?? null, FILTER_VALIDATE_INT);
            $type = (string)($balance['account_type'] ?? '');
            if (!$accountId || $accountId < 1 || !in_array($type, ['income', 'expense'], true)) {
                throw new InvalidArgumentException('Closing balances must reference income or expense accounts.');
            }
            $raw = trim((string)($balance['net_amount'] ?? ''));
            if (!preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\\.[0-9]{1,2})?$/D', $raw) || $raw === '-0' || $raw === '-0.00') {
                throw new InvalidArgumentException('A closing balance contains an invalid monetary amount.');
            }
            $negative = str_starts_with($raw, '-');
            $cents = AccountingPolicy::moneyToCents($negative ? substr($raw, 1) : $raw);
            $signed = $negative ? -$cents : $cents;
            if ($type === 'income') {
                $income += $signed;
                if ($signed > 0) $lines[] = ['account_id'=>(int)$accountId,'description'=>'Close income account','debit'=>self::money($signed),'credit'=>'0.00'];
                elseif ($signed < 0) $lines[] = ['account_id'=>(int)$accountId,'description'=>'Close debit balance in income account','debit'=>'0.00','credit'=>self::money(-$signed)];
            } else {
                $expense += $signed;
                if ($signed > 0) $lines[] = ['account_id'=>(int)$accountId,'description'=>'Close expense account','debit'=>'0.00','credit'=>self::money($signed)];
                elseif ($signed < 0) $lines[] = ['account_id'=>(int)$accountId,'description'=>'Close credit balance in expense account','debit'=>self::money(-$signed),'credit'=>'0.00'];
            }
        }
        if ($lines === []) throw new InvalidArgumentException('There are no income or expense balances to close for this period.');
        $net = $income - $expense;
        if ($net > 0) $lines[] = ['account_id'=>$retainedEarningsAccountId,'description'=>'Transfer period net profit to retained earnings','debit'=>'0.00','credit'=>self::money($net)];
        elseif ($net < 0) $lines[] = ['account_id'=>$retainedEarningsAccountId,'description'=>'Transfer period net loss to retained earnings','debit'=>self::money(-$net),'credit'=>'0.00'];
        $debits = 0; $credits = 0;
        foreach ($lines as $line) {
            $debits += AccountingPolicy::moneyToCents($line['debit']);
            $credits += AccountingPolicy::moneyToCents($line['credit']);
        }
        if ($debits < 1 || $debits !== $credits) throw new InvalidArgumentException('The closing entries do not balance; review the income and expense balances.');
        return ['lines'=>$lines,'income_cents'=>$income,'expense_cents'=>$expense,'net_cents'=>$net,'total_cents'=>$debits];
    }

    private static function money(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
