<?php

declare(strict_types=1);

namespace EducationERP\Core\Admissions;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use PDO;

final class AdmissionFinanceReportController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        [$from, $to] = $this->dateRange($request);\n        if ($from === 'invalid') return Response::html('Enter a valid date range. The start date must not be after the end date, and future dates are not allowed.', 422);
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $params = [$tenant, $institution, $from . ' 00:00:00', $to . ' 23:59:59'];

        $summary = $this->row(
            'SELECT COUNT(*) AS payment_count,COALESCE(SUM(amount),0.00) AS collected '
            . 'FROM fin_payments WHERE tenant_id=? AND institution_id=? AND status=\'posted\' AND paid_at>=? AND paid_at<=?',
            $params
        );
        $methods = $this->rows(
            'SELECT m.method_name,COUNT(p.payment_id) AS payment_count,COALESCE(SUM(p.amount),0.00) AS collected '
            . 'FROM fin_payments p INNER JOIN fin_payment_methods m ON m.tenant_id=p.tenant_id AND m.institution_id=p.institution_id AND m.payment_method_id=p.payment_method_id '
            . 'WHERE p.tenant_id=? AND p.institution_id=? AND p.status=\'posted\' AND p.paid_at>=? AND p.paid_at<=? '
            . 'GROUP BY m.payment_method_id,m.method_name ORDER BY collected DESC,m.method_name',
            $params
        );
        $daily = $this->rows(
            'SELECT DATE(paid_at) AS collection_date,COUNT(*) AS payment_count,SUM(amount) AS collected '
            . 'FROM fin_payments WHERE tenant_id=? AND institution_id=? AND status=\'posted\' AND paid_at>=? AND paid_at<=? '
            . 'GROUP BY DATE(paid_at) ORDER BY collection_date',
            $params
        );
        $outstanding = $this->rows(
            'SELECT d.demand_number,d.demand_date,d.due_date,d.currency_code,d.net_amount,d.status,'
            . 'COALESCE(SUM(CASE WHEN p.status=\'posted\' THEN pa.allocated_amount ELSE 0 END),0.00) AS paid_amount '
            . 'FROM fin_fee_demands d LEFT JOIN fin_payment_allocations pa ON pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id '
            . 'LEFT JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id '
            . 'WHERE d.tenant_id=? AND d.institution_id=? AND d.status IN (\'issued\',\'partially_paid\',\'overdue\') '
            . 'GROUP BY d.fee_demand_id,d.demand_number,d.demand_date,d.due_date,d.currency_code,d.net_amount,d.status '
            . 'ORDER BY d.due_date IS NULL,d.due_date,d.demand_number LIMIT 1000',
            [$tenant, $institution]
        );
        $outstandingTotal = 0;
        foreach ($outstanding as &$item) {
            $item['balance'] = max(0, $this->cents((string) $item['net_amount']) - $this->cents((string) $item['paid_amount']));
            $outstandingTotal += $item['balance'];
        }
        unset($item);

        if ($this->input($request, 'format') === 'csv') {
            $csv = fopen('php://temp', 'r+');
            fputcsv($csv, ['Demand number', 'Demand date', 'Due date', 'Currency', 'Net amount', 'Paid amount', 'Outstanding', 'Status']);
            foreach ($outstanding as $item) {
                fputcsv($csv, [
                    $this->csvText((string) $item['demand_number']),
                    $item['demand_date'],
                    $item['due_date'] ?? '',
                    $item['currency_code'],
                    $item['net_amount'],
                    $item['paid_amount'],
                    $this->money((int) $item['balance']),
                    $item['status'],
                ]);
            }
            rewind($csv);
            $download = stream_get_contents($csv);
            fclose($csv);
            return Response::download($download === false ? '' : $download, 'admission-outstanding-' . $from . '-to-' . $to . '.csv', 'text/csv');
        }

        $body = '<h1>Admission finance reports</h1><p>Collection totals include posted payments only. Outstanding balances include issued, partially paid, and overdue demands.</p>'
            . '<form method="get" action="/admissions/finance/reports"><input type="hidden" name="institution_id" value="' . $institution . '">'
            . '<div class="grid"><label>From date<input type="date" name="from" value="' . $this->e($from) . '" required></label>'
            . '<label>To date<input type="date" name="to" value="' . $this->e($to) . '" required></label></div><button>Apply dates</button></form>'
            . '<p><a href="/admissions/finance/reports?institution_id=' . $institution . '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . '&format=csv">Download outstanding register CSV</a></p>'
            . '<section><h2>Collections (' . $this->e($from) . ' to ' . $this->e($to) . ')</h2>'
            . '<p><strong>Payments:</strong> ' . (int) $summary['payment_count'] . ' · <strong>Collected:</strong> INR ' . $this->e((string) $summary['collected']) . '</p>'
            . '<h3>By payment method</h3><table><tr><th>Method</th><th>Payments</th><th>Collected (INR)</th></tr>';
        foreach ($methods as $method) {
            $body .= '<tr><td>' . $this->e($method['method_name']) . '</td><td>' . (int) $method['payment_count'] . '</td><td>' . $this->e((string) $method['collected']) . '</td></tr>';
        }
        if ($methods === []) $body .= '<tr><td colspan="3">No posted payments in this date range.</td></tr>';
        $body .= '</table><h3>Daily collections</h3><table><tr><th>Date</th><th>Payments</th><th>Collected (INR)</th></tr>';
        foreach ($daily as $day) {
            $body .= '<tr><td>' . $this->e($day['collection_date']) . '</td><td>' . (int) $day['payment_count'] . '</td><td>' . $this->e((string) $day['collected']) . '</td></tr>';
        }
        if ($daily === []) $body .= '<tr><td colspan="3">No daily collection entries.</td></tr>';
        $body .= '</table></section><section><h2>Outstanding demand register</h2><p><strong>Total outstanding:</strong> INR ' . $this->e($this->money($outstandingTotal)) . '</p>'
            . '<table><tr><th>Demand</th><th>Demand date</th><th>Due date</th><th>Net (INR)</th><th>Paid (INR)</th><th>Balance (INR)</th><th>Status</th></tr>';
        foreach ($outstanding as $item) {
            $body .= '<tr><td>' . $this->e($item['demand_number']) . '</td><td>' . $this->e($item['demand_date']) . '</td><td>' . $this->e((string) ($item['due_date'] ?? '—')) . '</td><td>' . $this->e((string) $item['net_amount']) . '</td><td>' . $this->e((string) $item['paid_amount']) . '</td><td>' . $this->e($this->money((int) $item['balance'])) . '</td><td>' . $this->e($item['status']) . '</td></tr>';
        }
        if ($outstanding === []) $body .= '<tr><td colspan="7">No outstanding demands.</td></tr>';
        $body .= '</table></section>';
        return $this->page($body, $context);
    }

    private function scope(Request $request): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->id($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, 'admission.finance.view', $context)) {
                return Response::html('You do not have permission to view admission finance reports.', 403);
            }
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    private function dateRange(Request $request): array
    {
        $from = $this->input($request, 'from');
        $to = $this->input($request, 'to');
        $from = $from === '' ? gmdate('Y-m-01') : $from;
        $to = $to === '' ? gmdate('Y-m-d') : $to;
        foreach ([$from, $to] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) return ['invalid', 'invalid'];
        }
        if ($from > $to || $from < '2000-01-01' || $to > gmdate('Y-m-d')) return ['invalid', 'invalid'];
        return [$from, $to];
    }

    private function rows(string $sql, array $params): array
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function row(string $sql, array $params): array
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function page(string $body, TenantContext $context): Response
    {
        $institution = (int) $context->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admission finance reports</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/finance?institution_id=' . $institution . '">Admission finance</a><a href="/admissions/finance/installments?institution_id=' . $institution . '">Installments</a><a href="/admissions/refunds?institution_id=' . $institution . '">Refunds</a><a href="/admissions/finance/reports?institution_id=' . $institution . '">Reports</a></nav>' . $body . '</main></body></html>');
    }

    private function id(Request $request, string $key): int
    {
        $value = $request->input($key, 0);
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function cents(string $amount): int
    {
        if (!preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $amount, $matches)) throw new \InvalidArgumentException('Invalid stored amount.');
        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function csvText(string $value): string
    {
        return preg_match('/^[=+@\-]/', $value) ? "'" . $value : $value;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
