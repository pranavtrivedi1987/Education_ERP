<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Accounting;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class YearEndClosingPoster
{
    /** Must be called inside the caller's database transaction. */
    public static function close(PDO $db, int $tenant, int $institution, int $actor, string $from, string $to, int $retainedAccountId): array
    {
        $period = YearEndClosingPolicy::validatePeriod($from, $to);
        AccountingPeriodGuard::assertOpen($db, $tenant, $institution, $period['from']);

        $overlap = $db->prepare('SELECT closing_id FROM acc_year_end_closings WHERE tenant_id=? AND institution_id=? AND period_start<=? AND period_end>=? LIMIT 1 FOR UPDATE');
        $overlap->execute([$tenant, $institution, $period['to'], $period['from']]);
        if ($overlap->fetchColumn()) throw new InvalidArgumentException('This period overlaps an accounting period that has already been closed.');

        $account = $db->prepare("SELECT account_id FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND account_id=? AND account_type='equity' AND status='active' FOR UPDATE");
        $account->execute([$tenant, $institution, $retainedAccountId]);
        if (!$account->fetchColumn()) throw new InvalidArgumentException('Choose an active retained-earnings equity account from this institution.');

        $drafts = $db->prepare("SELECT COUNT(*) FROM acc_journals WHERE tenant_id=? AND institution_id=? AND status='draft' AND journal_date BETWEEN ? AND ?");
        $drafts->execute([$tenant,$institution,$period['from'],$period['to']]);
        if ((int)$drafts->fetchColumn() > 0) throw new InvalidArgumentException('Post or discard all draft journal vouchers in this period before closing it.');

        $pending = $db->prepare("SELECT COUNT(*) FROM acc_source_events WHERE tenant_id=? AND institution_id=? AND status='pending' AND event_date BETWEEN ? AND ?");
        $pending->execute([$tenant,$institution,$period['from'],$period['to']]);
        if ((int)$pending->fetchColumn() > 0) throw new InvalidArgumentException('Resolve all pending operational accounting entries in this period before closing it.');

        $unreconciled = $db->prepare("SELECT COUNT(*) FROM acc_bank_reconciliations WHERE tenant_id=? AND institution_id=? AND status='draft' AND period_start<=? AND period_end>=?");
        $unreconciled->execute([$tenant,$institution,$period['to'],$period['from']]);
        if ((int)$unreconciled->fetchColumn() > 0) throw new InvalidArgumentException('Complete or remove draft bank reconciliations overlapping this period before closing it.');

        $balancesQuery = $db->prepare("SELECT a.account_id,a.account_type,CAST(SUM(CASE WHEN a.account_type='income' THEN l.credit_amount-l.debit_amount ELSE l.debit_amount-l.credit_amount END) AS CHAR) AS net_amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type IN ('income','expense') AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date BETWEEN ? AND ? AND COALESCE(j.source_key,'')<>'year_end_closing' GROUP BY a.account_id,a.account_type HAVING ABS(SUM(CASE WHEN a.account_type='income' THEN l.credit_amount-l.debit_amount ELSE l.debit_amount-l.credit_amount END))>0.0001 ORDER BY a.account_type,a.account_id");
        $balancesQuery->execute([$tenant, $institution, $period['to'], $period['from'], $period['to']]);
        $balances = $balancesQuery->fetchAll(PDO::FETCH_ASSOC);
        $closing = YearEndClosingPolicy::closingLines($balances, $retainedAccountId);

        $income = self::money($closing['income_cents']);
        $expense = self::money($closing['expense_cents']);
        $net = self::money($closing['net_cents']);
        $record = $db->prepare('INSERT INTO acc_year_end_closings (tenant_id,institution_id,period_start,period_end,retained_earnings_account_id,journal_id,income_total,expense_total,net_result,created_by_user_id) VALUES (?,?,?,?,?,NULL,?,?,?,?)');
        $record->execute([$tenant,$institution,$period['from'],$period['to'],$retainedAccountId,$income,$expense,$net,$actor]);
        $closingId = (int)$db->lastInsertId();

        $voucher = 'CLOSE-' . str_replace('-', '', $period['to']) . '-' . $closingId;
        $journal = $db->prepare("INSERT INTO acc_journals (tenant_id,institution_id,voucher_number,journal_date,narration,source_key,source_id,status,created_by_user_id,posted_by_user_id,posted_at) VALUES (?,?,?,?,?,'year_end_closing',?,'posted',?,?,UTC_TIMESTAMP(6))");
        $journal->execute([$tenant,$institution,$voucher,$period['to'],'Year-end closing '.$period['from'].' to '.$period['to'],$closingId,$actor,$actor]);
        $journalId = (int)$db->lastInsertId();

        $line = $db->prepare('INSERT INTO acc_journal_lines (tenant_id,institution_id,journal_id,account_id,line_description,debit_amount,credit_amount) VALUES (?,?,?,?,?,?,?)');
        foreach ($closing['lines'] as $entry) {
            $line->execute([$tenant,$institution,$journalId,$entry['account_id'],$entry['description'],$entry['debit'],$entry['credit']]);
        }
        $update = $db->prepare('UPDATE acc_year_end_closings SET journal_id=? WHERE tenant_id=? AND institution_id=? AND closing_id=? AND journal_id IS NULL');
        $update->execute([$journalId,$tenant,$institution,$closingId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Year-end closing record could not be finalized.');

        $audit = $db->prepare("INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,'accounting.year_end.closed','accounting','acc_year_end_closings',?)");
        $audit->execute([$tenant,$institution,$actor,(string)$closingId]);

        return ['closing_id'=>$closingId,'journal_id'=>$journalId,'voucher'=>$voucher,'income_total'=>$income,'expense_total'=>$expense,'net_result'=>$net,'line_count'=>count($closing['lines'])];
    }

    private static function money(int $cents): string
    {
        $negative = $cents < 0;
        $absolute = abs($cents);
        return ($negative ? '-' : '') . sprintf('%d.%02d', intdiv($absolute,100), $absolute%100);
    }
}
