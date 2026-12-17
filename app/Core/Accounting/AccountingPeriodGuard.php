<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Accounting;

use InvalidArgumentException;
use PDO;

/** Serializes ledger writers with year-end close and prevents back-dated postings. */
final class AccountingPeriodGuard
{
    public static function assertOpen(PDO $db, int $tenant, int $institution, string $date): void
    {
        $lock = $db->prepare('SELECT institution_id FROM org_institutions WHERE tenant_id=? AND institution_id=? FOR UPDATE');
        $lock->execute([$tenant, $institution]);
        if (!$lock->fetchColumn()) throw new InvalidArgumentException('The accounting institution could not be verified.');
        $query = $db->prepare('SELECT MAX(period_end) FROM acc_year_end_closings WHERE tenant_id=? AND institution_id=?');
        $query->execute([$tenant, $institution]);
        $closedThrough = $query->fetchColumn();
        if (is_string($closedThrough) && $closedThrough !== '' && $date <= $closedThrough) {
            throw new InvalidArgumentException('This accounting date is in a closed period. Record any adjustment in the current open period.');
        }
    }
}
