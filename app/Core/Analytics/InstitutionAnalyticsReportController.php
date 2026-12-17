<?php

declare(strict_types=1);

namespace EducationERP\Core\Analytics;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use PDO;

final class InstitutionAnalyticsReportController
{
    private const ROW_LIMIT = 1000;

    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) return $scope;
        [$user, $context, $permissions] = $scope;

        try {
            [$report, $from, $to] = $this->filters($request);
        } catch (\InvalidArgumentException $exception) {
            return Response::html($this->e($exception->getMessage()), 422);
        }

        if (!in_array($report, $permissions, true)) {
            return Response::html('You do not have permission to view this analytics report.', 403);
        }

        $rows = $this->reportRows($report, $user->tenantId, (int) $context->institutionId, $from, $to);
        if ($this->input($request, 'format') === 'csv') {
            return $this->csv($report, $rows, $from, $to);
        }

        $institutionName = $this->scalar(
            'SELECT institution_name FROM org_institutions WHERE tenant_id=? AND institution_id=?',
            [$user->tenantId, (int) $context->institutionId]
        );
        $options = '';
        foreach ($permissions as $key) {
            $selected = $key === $report ? ' selected' : '';
            $options .= '<option value="' . $this->e($key) . '"' . $selected . '>' . $this->e(AnalyticsReportPolicy::REPORTS[$key]['label']) . '</option>';
        }
        $institution = (int) $context->institutionId;
        $body = '<h1>' . $this->e($institutionName) . ' — Analytics reports</h1>'
            . '<p>Reports include finalized attendance, posted collections, and finalized payroll only. Each report is restricted to your institution and assigned permissions.</p>'
            . '<form method="get" action="/analytics/reports"><input type="hidden" name="institution_id" value="' . $institution . '">'
            . '<label>Report <select name="report">' . $options . '</select></label> '
            . '<label>From <input type="date" name="from" value="' . $this->e($from) . '" required></label> '
            . '<label>To <input type="date" name="to" value="' . $this->e($to) . '" required></label> '
            . '<button type="submit">View report</button></form>'
            . '<p><a href="/analytics/dashboard?institution_id=' . $institution . '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . '">Back to analytics dashboard</a> · '
            . '<a href="/analytics/reports?institution_id=' . $institution . '&report=' . rawurlencode($report) . '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . '&format=csv">Download CSV</a></p>'
            . '<h2>' . $this->e(AnalyticsReportPolicy::REPORTS[$report]['label']) . '</h2>'
            . '<p>' . $this->e($from) . ' to ' . $this->e($to) . ' · ' . count($rows) . ' row(s), maximum ' . self::ROW_LIMIT . '.</p>'
            . $this->table($report, $rows);

        return $this->page($body, $context);
    }

    private function scope(Request $request): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if ($user === null) return Response::redirect('/login');
        $institution = $this->id($request->input('institution_id'));
        if ($institution < 1) return Response::html('Choose an institution first.', 400);

        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }

        $auth = new AuthorizationService($this->db);
        $permissions = [];
        foreach (AnalyticsReportPolicy::REPORTS as $key => $definition) {
            if ($auth->allows($user, $definition['permission'], $context)) $permissions[] = $key;
        }
        if ($permissions === []) {
            return Response::html('You do not have permission to view analytics reports for this institution.', 403);
        }
        return [$user, $context, $permissions];
    }

    private function filters(Request $request): array
    {
        $report = $this->input($request, 'report');
        if ($report === '') $report = 'students';
        $report = AnalyticsReportPolicy::validateReport($report);
        $from = $this->input($request, 'from');
        $to = $this->input($request, 'to');
        $from = $from === '' ? gmdate('Y-m-01') : $from;
        $to = $to === '' ? gmdate('Y-m-d') : $to;
        AnalyticsReportPolicy::validateDateRange($from, $to);
        return [$report, $from, $to];
    }

    private function reportRows(string $report, int $tenant, int $institution, string $from, string $to): array
    {
        $range = [$tenant, $institution, $from, $to];
        $queries = [
            'students' => [
                'SELECT s.student_number, CONCAT_WS(\' \',s.first_name,s.middle_name,s.last_name) AS student_name, e.enrollment_number, e.enrollment_date, e.status '
                . 'FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id '
                . 'WHERE e.tenant_id=? AND e.institution_id=? AND e.enrollment_date BETWEEN ? AND ? AND s.deleted_at IS NULL '
                . 'ORDER BY e.enrollment_date DESC,e.enrollment_id DESC LIMIT ' . self::ROW_LIMIT,
                $range,
            ],
            'student_attendance' => [
                'SELECT s.attendance_date, COUNT(r.attendance_id) AS marked_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'present\' THEN 1 ELSE 0 END),0) AS present_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'absent\' THEN 1 ELSE 0 END),0) AS absent_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'late\' THEN 1 ELSE 0 END),0) AS late_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'excused\' THEN 1 ELSE 0 END),0) AS excused_count '
                . 'FROM att_attendance_sessions s LEFT JOIN att_student_attendance r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.attendance_session_id=s.attendance_session_id '
                . 'WHERE s.tenant_id=? AND s.institution_id=? AND s.status=\'finalized\' AND s.attendance_date BETWEEN ? AND ? '
                . 'GROUP BY s.attendance_date ORDER BY s.attendance_date DESC LIMIT ' . self::ROW_LIMIT,
                $range,
            ],
            'fee_collections' => [
                'SELECT DATE(p.paid_at) AS collection_date, p.currency_code, COUNT(*) AS payment_count, SUM(p.amount) AS collected '
                . 'FROM fin_payments p WHERE p.tenant_id=? AND p.institution_id=? AND p.status=\'posted\' AND DATE(p.paid_at) BETWEEN ? AND ? '
                . 'GROUP BY DATE(p.paid_at),p.currency_code ORDER BY collection_date DESC,p.currency_code LIMIT ' . self::ROW_LIMIT,
                $range,
            ],
            'staff_attendance' => [
                'SELECT s.attendance_date, COUNT(r.attendance_record_id) AS marked_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status IN (\'present\',\'late\') THEN 1 ELSE 0 END),0) AS present_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'absent\' THEN 1 ELSE 0 END),0) AS absent_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'half_day\' THEN 1 ELSE 0 END),0) AS half_day_count, '
                . 'COALESCE(SUM(CASE WHEN r.attendance_status=\'excused\' THEN 1 ELSE 0 END),0) AS excused_count '
                . 'FROM hr_staff_attendance_sessions s LEFT JOIN hr_staff_attendance_records r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.attendance_session_id=s.attendance_session_id '
                . 'WHERE s.tenant_id=? AND s.institution_id=? AND s.status=\'finalized\' AND s.attendance_date BETWEEN ? AND ? '
                . 'GROUP BY s.attendance_date ORDER BY s.attendance_date DESC LIMIT ' . self::ROW_LIMIT,
                $range,
            ],
            'payroll' => [
                'SELECT run_number, period_start, period_end, currency_code, staff_count, gross_total, deduction_total, net_total, finalized_at '
                . 'FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND status=\'finalized\' AND period_end>=? AND period_start<=? '
                . 'ORDER BY period_start DESC,payroll_run_id DESC LIMIT ' . self::ROW_LIMIT,
                $range,
            ],
        ];
        [$sql, $params] = $queries[$report];
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function columns(string $report): array
    {
        return match ($report) {
            'students' => ['student_number'=>'Student number','student_name'=>'Student name','enrollment_number'=>'Enrollment number','enrollment_date'=>'Enrollment date','status'=>'Status'],
            'student_attendance' => ['attendance_date'=>'Date','marked_count'=>'Marked','present_count'=>'Present','absent_count'=>'Absent','late_count'=>'Late','excused_count'=>'Excused'],
            'fee_collections' => ['collection_date'=>'Date','currency_code'=>'Currency','payment_count'=>'Payments','collected'=>'Collected'],
            'staff_attendance' => ['attendance_date'=>'Date','marked_count'=>'Marked','present_count'=>'Present / late','absent_count'=>'Absent','half_day_count'=>'Half day','excused_count'=>'Excused'],
            'payroll' => ['run_number'=>'Payroll run','period_start'=>'Period start','period_end'=>'Period end','currency_code'=>'Currency','staff_count'=>'Staff count','gross_total'=>'Gross','deduction_total'=>'Deductions','net_total'=>'Net','finalized_at'=>'Finalized at'],
            default => throw new \LogicException('Unsupported analytics report.'),
        };
    }

    private function table(string $report, array $rows): string
    {
        $columns = $this->columns($report);
        $html = '<div style="overflow-x:auto"><table><thead><tr>';
        foreach ($columns as $label) $html .= '<th>' . $this->e($label) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach (array_keys($columns) as $key) $html .= '<td>' . $this->e((string) ($row[$key] ?? '')) . '</td>';
            $html .= '</tr>';
        }
        if ($rows === []) $html .= '<tr><td colspan="' . count($columns) . '">No records found for this report and date range.</td></tr>';
        return $html . '</tbody></table></div>';
    }

    private function csv(string $report, array $rows, string $from, string $to): Response
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) return Response::html('Unable to prepare CSV export.', 500);
        fwrite($stream, "\xEF\xBB\xBF");
        $columns = $this->columns($report);
        fputcsv($stream, array_values($columns));
        foreach ($rows as $row) {
            $values = [];
            foreach (array_keys($columns) as $key) $values[] = $this->csvValue($row[$key] ?? '');
            fputcsv($stream, $values);
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        if (!is_string($content)) return Response::html('Unable to prepare CSV export.', 500);
        return Response::download($content, 'institution-' . $report . '-' . $from . '-to-' . $to . '.csv', 'text/csv');
    }

    private function csvValue(mixed $value): string|int|float
    {
        if (!is_string($value)) return is_numeric($value) ? $value : (string) $value;
        return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value;
    }

    private function rows(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scalar(string $sql, array $params): string
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return (string) $statement->fetchColumn();
    }

    private function page(string $body, TenantContext $context): Response
    {
        $institution = (int) $context->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Institution analytics reports</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}form{display:flex;gap:1rem;flex-wrap:wrap;align-items:end;padding:1rem;background:#f8fafc;border:1px solid #dbe2ea;border-radius:8px}label{display:flex;flex-direction:column;gap:.35rem}input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0;white-space:nowrap}th{background:#f1f5f9}</style></head><body><main><nav><a href="/dashboard">Institutions</a><a href="/analytics/dashboard?institution_id=' . $institution . '">Analytics dashboard</a></nav>' . $body . '</main></body></html>');
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function id(mixed $value): int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
