<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Accounting;

use InvalidArgumentException;
use PDO;

/**
 * Keeps completed bank statements immutable with respect to the cash/bank ledger.
 * Call inside the journal/source transaction; reconciliation rows are locked so a
 * concurrent completion cannot race a posting or reversal.
 */
final class BankReconciliationGuard
{
    /**
     * @param list<int> $accountIds
     */
    public static function lockAndAssertPostingAllowed(PDO $db, int $tenant, int $institution, string $date, array $accountIds): void
    {
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds), static fn (int $id): bool => $id > 0)));
        if ($accountIds === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
        $sql = "SELECT reconciliation_id,status FROM acc_bank_reconciliations
                WHERE tenant_id=? AND institution_id=? AND account_id IN ($placeholders)
                  AND period_start<=? AND period_end>=?
                ORDER BY reconciliation_id FOR UPDATE";
        $query = $db->prepare($sql);
        $query->execute(array_merge([$tenant, $institution], $accountIds, [$date, $date]));
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $reconciliation) {
            if ($reconciliation['status'] === 'completed') {
                throw new InvalidArgumentException('This journal affects a bank account and date already covered by a completed bank reconciliation. Reopen or correct the reconciliation before posting.');
            }
        }
    }

    public static function lockAndAssertReversalAllowed(PDO $db, int $tenant, int $institution, int $journalId): void
    {
        $query = $db->prepare(
            "SELECT r.reconciliation_id
             FROM acc_bank_reconciliations r
             WHERE r.tenant_id=? AND r.institution_id=? AND r.status='completed'
               AND EXISTS (
                   SELECT 1
                   FROM acc_bank_match_allocations a
                   INNER JOIN acc_journal_lines l
                     ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id
                    AND l.journal_line_id=a.journal_line_id
                   WHERE a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id
                     AND a.match_id IN (
                         SELECT m.match_id FROM acc_bank_matches m
                         WHERE m.tenant_id=r.tenant_id AND m.institution_id=r.institution_id
                           AND m.reconciliation_id=r.reconciliation_id
                     )
                     AND l.journal_id=?
               )
             ORDER BY r.reconciliation_id FOR UPDATE"
        );
        $query->execute([$tenant, $institution, $journalId]);
        if ($query->fetchColumn() !== false) {
            throw new InvalidArgumentException('This journal entry is part of a completed bank reconciliation and cannot be reversed. Use an approved correcting entry in an open period.');
        }
    }
}
