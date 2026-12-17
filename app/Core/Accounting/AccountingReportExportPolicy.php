<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;

final class AccountingReportExportPolicy
{
    public static function report(string $value): string
    {
        if (!in_array($value, ['trial_balance', 'income_statement', 'balance_sheet'], true)) {
            throw new InvalidArgumentException('Choose a supported accounting report.');
        }

        return $value;
    }

    public static function safeText(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@\t\r]/u', $value) === 1
            ? "'" . $value
            : $value;
    }
}
