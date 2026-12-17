<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Posts one balanced, immutable payroll accrual in the caller's payroll-finalization transaction.
 */
final class PayrollAccrualPoster
{
    public static function post(PDO $db, int $tenant, int $institution, int $payrollRunId, int $actor): array
    {
        $runQuery = $db->prepare('SELECT run_number,period_end,currency_code FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND payroll_run_id=? FOR UPDATE');
        $runQuery->execute([$tenant, $institution, $payrollRunId]);
        $run = $runQuery->fetch(PDO::FETCH_ASSOC);
        if (!$run) {
            throw new InvalidArgumentException('Payroll run was not found for accrual posting.');
        }
        AccountingPeriodGuard::assertOpen($db,$tenant,$institution,(string)$run['period_end']);

        if ($run['currency_code'] !== 'INR') {
            throw new InvalidArgumentException('Payroll accrual posting currently supports INR runs only. Finalize this run after INR accounting is configured or wait for multi-currency accounting support.');
        }

        $itemQuery = $db->prepare('SELECT gross_amount,base_deduction_amount,attendance_deduction_amount,net_amount FROM hr_payroll_items WHERE tenant_id=? AND institution_id=? AND payroll_run_id=? ORDER BY payroll_item_id FOR UPDATE');
        $itemQuery->execute([$tenant, $institution, $payrollRunId]);
        $items = $itemQuery->fetchAll(PDO::FETCH_ASSOC);
        $totals = PayrollAccrualPolicy::totals($items);
        $expense = $totals['salary_expense_cents'];
        $deductions = $totals['deductions_payable_cents'];
        $net = $totals['net_payable_cents'];

        if ($expense === 0) {
            $insert = $db->prepare("INSERT INTO acc_payroll_accruals (tenant_id,institution_id,payroll_run_id,journal_id,status,salary_expense_amount,deductions_payable_amount,net_payable_amount,currency_code,created_by_user_id) VALUES (?,?,?,NULL,'not_required','0.00','0.00','0.00',?,?)");
            $insert->execute([$tenant, $institution, $payrollRunId, $run['currency_code'], $actor]);
            return ['status' => 'not_required', 'journal_id' => null, 'totals' => $totals];
        }

        $mappingQuery = $db->prepare('SELECT salary_expense_account_id,salary_payable_account_id,deductions_payable_account_id FROM acc_payroll_accrual_mappings WHERE tenant_id=? AND institution_id=? FOR UPDATE');
        $mappingQuery->execute([$tenant, $institution]);
        $mapping = $mappingQuery->fetch(PDO::FETCH_ASSOC);
        if (!$mapping) {
            throw new InvalidArgumentException('Configure payroll accrual accounts in Accounting before finalizing this payroll run.');
        }

        $accountIds = [
            (int) $mapping['salary_expense_account_id'],
            (int) $mapping['salary_payable_account_id'],
            (int) $mapping['deductions_payable_account_id'],
        ];
        if (count(array_unique($accountIds)) !== 3) {
            throw new RuntimeException('Payroll accrual account mapping is invalid.');
        }

        $accountQuery = $db->prepare("SELECT account_id,account_type,status FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND account_id IN (?,?,?) FOR UPDATE");
        $accountQuery->execute([$tenant, $institution, ...$accountIds]);
        $accounts = [];
        foreach ($accountQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
            $accounts[(int) $account['account_id']] = $account;
        }
        if (count($accounts) !== 3
            || $accounts[$accountIds[0]]['account_type'] !== 'expense'
            || $accounts[$accountIds[1]]['account_type'] !== 'liability'
            || $accounts[$accountIds[2]]['account_type'] !== 'liability'
            || array_filter($accounts, static fn (array $account): bool => $account['status'] !== 'active') !== []) {
            throw new InvalidArgumentException('Payroll accrual mapping must use active expense and liability accounts from this institution.');
        }

        $voucher = 'PAYACC-' . $run['run_number'];
        $narration = 'Payroll accrual ' . $run['run_number'];
        $journal = $db->prepare("INSERT INTO acc_journals (tenant_id,institution_id,voucher_number,journal_date,narration,source_key,source_id,status,created_by_user_id,posted_by_user_id,posted_at) VALUES (?,?,?,?,?,'payroll_accrual',?,'posted',?,?,UTC_TIMESTAMP(6))");
        $journal->execute([$tenant, $institution, $voucher, $run['period_end'], $narration, $payrollRunId, $actor, $actor]);
        $journalId = (int) $db->lastInsertId();

        $line = $db->prepare('INSERT INTO acc_journal_lines (tenant_id,institution_id,journal_id,account_id,line_description,debit_amount,credit_amount) VALUES (?,?,?,?,?,?,?)');
        $line->execute([$tenant, $institution, $journalId, $accountIds[0], 'Salary expense earned for payroll period', self::money($expense), '0.00']);
        if ($net > 0) {
            $line->execute([$tenant, $institution, $journalId, $accountIds[1], 'Net salaries payable', '0.00', self::money($net)]);
        }
        if ($deductions > 0) {
            $line->execute([$tenant, $institution, $journalId, $accountIds[2], 'Payroll deductions payable', '0.00', self::money($deductions)]);
        }

        $accrual = $db->prepare("INSERT INTO acc_payroll_accruals (tenant_id,institution_id,payroll_run_id,journal_id,status,salary_expense_amount,deductions_payable_amount,net_payable_amount,currency_code,created_by_user_id) VALUES (?,?,?,?,'posted',?,?,?,?,?)");
        $accrual->execute([$tenant, $institution, $payrollRunId, $journalId, self::money($expense), self::money($deductions), self::money($net), $run['currency_code'], $actor]);

        $audit = $db->prepare("INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,'accounting.payroll_accrual.posted','accounting','acc_journals',?)");
        $audit->execute([$tenant, $institution, $actor, (string) $journalId]);

        return ['status' => 'posted', 'journal_id' => $journalId, 'totals' => $totals];
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
