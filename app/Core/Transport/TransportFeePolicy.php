<?php

declare(strict_types=1);

namespace EducationERP\Core\Transport;

use InvalidArgumentException;

final class TransportFeePolicy
{
    public static function validateMoney(string $amount): string
    {
        if (!preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $amount, $matches) || (int) $matches[1] < 1 && (int) ($matches[2] ?? '0') < 1) {
            throw new InvalidArgumentException('Enter a valid transport fee greater than zero.');
        }
        return $matches[1] . '.' . str_pad($matches[2] ?? '', 2, '0', STR_PAD_RIGHT);
    }

    public static function validateCycle(string $cycle): void
    {
        if (!in_array($cycle, ['monthly', 'term', 'annual', 'one_time'], true)) {
            throw new InvalidArgumentException('Select a supported billing cycle.');
        }
    }

    public static function validatePeriod(string $cycle, string $start, string $end): void
    {
        self::validateCycle($cycle);
        $from = self::parseDate($start);
        $to = self::parseDate($end);
        if ($to < $from) throw new InvalidArgumentException('The billing period end must not precede its start.');
        if ($cycle === 'monthly' && ($from->format('Y-m-01') !== $start || $to->format('Y-m-t') !== $end || $from->format('Y-m') !== $to->format('Y-m'))) {
            throw new InvalidArgumentException('A monthly demand must cover one complete calendar month.');
        }
        if ($cycle === 'annual' && ($from->format('Y-01-01') !== $start || $to->format('Y-12-31') !== $end || $from->format('Y') !== $to->format('Y'))) {
            throw new InvalidArgumentException('An annual demand must cover one complete calendar year.');
        }
        if ($cycle === 'one_time' && $start !== $end) {
            throw new InvalidArgumentException('A one-time demand must use the same start and end date.');
        }
    }

    private static function parseDate(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Enter valid billing period dates.');
        return $date;
    }
}
