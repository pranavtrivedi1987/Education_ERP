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
        $remaining = abs($cashNet);
        $result = ['operating'=>0,'investing'=>0,'financing'=>0,'unclassified'=>0];
        $active = array_keys(array_filter($weights, static fn(int $weight): bool => $weight > 0));
        foreach ($active as $index=>$category) {
            $share = $index === count($active)-1
                ? $remaining
                : (int)round((float)abs($cashNet) * ($weights[$category] / $totalWeight));
            $remaining -= $share;
            $result[$category] = $cashNet > 0 ? $share : -$share;
        }
        return $result;
    }

    private static function cents(string $amount): int
    {
        $amount = trim($amount);
        if ($amount === '') return 0;
        if (str_starts_with($amount, '-')) return -AccountingPolicy::moneyToCents(substr($amount, 1));
        return AccountingPolicy::moneyToCents($amount);
    }
}
