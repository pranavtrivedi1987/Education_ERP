<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;

final class CashFlowStatementPolicy
{
    private const CATEGORIES = ['cash','operating','investing','financing','excluded'];

    public static function validateClassification(string $category): string
    {
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('Choose a valid cash-flow account classification.');
        }
        return $category;
    }

    /**
     * Allocate each journal's net cash movement to the classifications of its
     * non-cash counterpart lines. All arithmetic is integer cents.
     *
     * @param array<int,array<string,mixed>> $lines
     * @return array{operating:int,investing:int,financing:int,unclassified:int}
     */
    public static function classifyJournal(array $lines): array
    {
        $cashNet = 0;
        $weights = ['operating'=>0,'investing'=>0,'financing'=>0,'unclassified'=>0];
        foreach ($lines as $line) {
            $debit = self::cents((string)($line['debit_amount'] ?? '0'));
            $credit = self::cents((string)($line['credit_amount'] ?? '0'));
            if ((string)($line['flow_category'] ?? '') === 'cash') {
                $cashNet += $debit - $credit;
            }
        }
        if ($cashNet === 0) return ['operating'=>0,'investing'=>0,'financing'=>0,'unclassified'=>0];

        foreach ($lines as $line) {
            if ((string)($line['flow_category'] ?? '') === 'cash') continue;
            $category = (string)($line['flow_category'] ?? '');
            if ($category === 'excluded') $category = 'unclassified';
            $debit = self::cents((string)($line['debit_amount'] ?? '0'));
            $credit = self::cents((string)($line['credit_amount'] ?? '0'));
            $weight = $cashNet > 0 ? $credit : $debit;
            if ($weight < 1) continue;
            if (isset($weights[$category])) $weights[$category] += $weight;
            else $weights['unclassified'] += $weight;
        }
        $totalWeight = array_sum($weights);
        if ($totalWeight < 1) {
            $weights = ['operating'=>0,'investing'=>0,'financing'=>0,'unclassified'=>abs($cashNet)];
            $totalWeight = abs($cashNet);
        }
        if ($cashNet === PHP_INT_MIN) {
            throw new InvalidArgumentException('Cash movement exceeds the supported integer-cent range.');
        }
        $amount = abs($cashNet);
        $result = ['operating'=>0,'investing'=>0,'financing'=>0,'unclassified'=>0];
        $active = array_keys(array_filter($weights, static fn(int $weight): bool => $weight > 0));
        $remainders = [];
        $allocated = 0;
        foreach ($active as $position=>$category) {
            [$share,$remainder] = self::multiplyDivideFloor($amount,$weights[$category],$totalWeight);
            $result[$category] = $share;
            $allocated += $share;
            $remainders[$category] = ['remainder'=>$remainder,'position'=>$position];
        }
        $unallocated = $amount - $allocated;
        $ranked = $active;
        usort($ranked, static function (string $left,string $right) use ($remainders): int {
            $byRemainder = $remainders[$right]['remainder'] <=> $remainders[$left]['remainder'];
            return $byRemainder !== 0 ? $byRemainder : ($remainders[$left]['position'] <=> $remainders[$right]['position']);
        });
        for ($index=0;$index<$unallocated;$index++) {
            $result[$ranked[$index]]++;
        }
        if ($cashNet < 0) {
            foreach ($result as $category=>$share) $result[$category] = -$share;
        }
        return $result;
    }

    /**
     * Return floor(amount * weight / total) and its exact remainder without
     * multiplying two potentially large monetary integers directly.
     *
     * @return array{0:int,1:int}
     */
    private static function multiplyDivideFloor(int $amount,int $weight,int $total): array
    {
        if ($amount < 0 || $weight < 0 || $total < 1 || $weight > $total) {
            throw new InvalidArgumentException('Invalid cash-flow allocation ratio.');
        }
        $quotient = 0;
        $remainder = 0;
        $addQuotient = intdiv($amount,$total);
        $addRemainder = $amount % $total;
        while ($weight > 0) {
            if (($weight & 1) === 1) {
                $quotient += $addQuotient;
                if ($addRemainder > 0 && $remainder >= $total - $addRemainder) {
                    $remainder -= ($total - $addRemainder);
                    $quotient++;
                } else {
                    $remainder += $addRemainder;
                }
            }
            $weight = intdiv($weight,2);
            if ($weight > 0) {
                $addQuotient *= 2;
                if ($addRemainder > 0 && $addRemainder >= $total - $addRemainder) {
                    $addRemainder -= ($total - $addRemainder);
                    $addQuotient++;
                } else {
                    $addRemainder += $addRemainder;
                }
            }
        }
        return [$quotient,$remainder];
    }

    public static function signedAmountToCents(string $amount): int
    {
        $amount = trim($amount);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,15})(?:\\.[0-9]{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Cash balance exceeds the supported exact-cent range.');
        }
        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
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

    private static function cents(string $amount): int
    {
        $amount = trim($amount);
        if ($amount === '') return 0;
        if (str_starts_with($amount, '-')) return -AccountingPolicy::moneyToCents(substr($amount, 1));
        return AccountingPolicy::moneyToCents($amount);
    }
}
