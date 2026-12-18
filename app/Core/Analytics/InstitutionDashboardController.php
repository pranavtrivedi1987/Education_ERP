<?php

declare(strict_types=1);

namespace EducationERP\Core\Analytics;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use PDO;

final class InstitutionDashboardController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if ($user === null) return Response::redirect('/login');

        $institutionId = $this->positiveInt($request->input('institution_id'));
        if ($institutionId < 1) return Response::html('Choose an institution first.', 400);

        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institutionId);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }

        $auth = new AuthorizationService($this->db);
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        [$from, $to] = $this->dates($request);
        if ($from === null) return Response::html('Enter a valid date range. The start date must not be after the end date.', 422);

        $cards = [];
        $links = [];
        $trends = [];

        if ($auth->allows($user, 'student.records.view', $context)) {
            $cards[] = ['Active students', $this->count(
                "SELECT COUNT(DISTINCT e.student_id) FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL",
                [$tenant, $institution]
            )];
            $links[] = ['Student records', '/students?institution_id=' . $institution];
            $trends[] = ['Student enrolments', 'enrolments', $this->rows(
                "SELECT DATE_FORMAT(e.enrollment_date,'%Y-%m') AS period,COUNT(*) AS total FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.enrollment_date BETWEEN ? AND ? AND s.deleted_at IS NULL GROUP BY DATE_FORMAT(e.enrollment_date,'%Y-%m') ORDER BY period DESC LIMIT 24",
                [$tenant,$institution,$from,$to]
            )];
        }

        if ($auth->allows($user, 'attendance.view', $context)) {
            $attendance = $this->row(
                "SELECT COUNT(r.attendance_id) AS marked, SUM(CASE WHEN r.attendance_status='present' THEN 1 ELSE 0 END) AS present FROM att_attendance_sessions s LEFT JOIN att_student_attendance r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.attendance_session_id=s.attendance_session_id WHERE s.tenant_id=? AND s.institution_id=? AND s.status='finalized' AND s.attendance_date BETWEEN ? AND ?",
                [$tenant, $institution, $from, $to]
            );
            $rate = (int) $attendance['marked'] > 0 ? round(((int) $attendance['present'] / (int) $attendance['marked']) * 100, 1) . '%' : '—';
            $cards[] = ['Student attendance', $rate];
            $links[] = ['Attendance registers', '/attendance?institution_id=' . $institution];
            $trends[] = ['Student attendance rate', 'percentage', $this->rows(
                "SELECT DATE_FORMAT(s.attendance_date,'%Y-%m') AS period,COUNT(r.attendance_id) AS marked,SUM(CASE WHEN r.attendance_status='present' THEN 1 ELSE 0 END) AS present FROM att_attendance_sessions s LEFT JOIN att_student_attendance r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.attendance_session_id=s.attendance_session_id WHERE s.tenant_id=? AND s.institution_id=? AND s.status='finalized' AND s.attendance_date BETWEEN ? AND ? GROUP BY DATE_FORMAT(s.attendance_date,'%Y-%m') ORDER BY period DESC LIMIT 24",
                [$tenant,$institution,$from,$to]
            )];
        }

        if ($auth->allows($user, 'admission.finance.view', $context)) {
            $finance = $this->row(
                "SELECT COUNT(*) AS payment_count, COALESCE(SUM(amount),0) AS collected FROM fin_payments WHERE tenant_id=? AND institution_id=? AND status='posted' AND paid_at>=? AND paid_at<=?",
                [$tenant, $institution, $from . ' 00:00:00', $to . ' 23:59:59']
            );
            $cards[] = ['Fees collected', 'INR ' . number_format((float) $finance['collected'], 2)];
            $cards[] = ['Posted fee payments', (string) (int) $finance['payment_count']];
            $links[] = ['Fee reports', '/admissions/finance/reports?institution_id=' . $institution . '&from=' . $from . '&to=' . $to];
            $trends[] = ['Fee collections', 'currency', $this->rows(
                "SELECT DATE_FORMAT(p.paid_at,'%Y-%m') AS period,p.currency_code,SUM(p.amount) AS total FROM fin_payments p WHERE p.tenant_id=? AND p.institution_id=? AND p.status='posted' AND p.paid_at>=? AND p.paid_at<=? GROUP BY DATE_FORMAT(p.paid_at,'%Y-%m'),p.currency_code ORDER BY period DESC LIMIT 24",
                [$tenant,$institution,$from . ' 00:00:00',$to . ' 23:59:59']
            )];
        }

        if ($auth->allows($user, 'staff.records.view', $context)) {
            $cards[] = ['Active staff', $this->count(
                "SELECT COUNT(*) FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND status IN ('active','on_leave')",
                [$tenant, $institution]
            )];
            $links[] = ['Staff records', '/staff?institution_id=' . $institution];
        }

        if ($auth->allows($user, 'staff.attendance.view', $context)) {
            $staff = $this->row(
                "SELECT COUNT(r.attendance_record_id) AS marked, SUM(CASE WHEN r.attendance_status IN ('present','late') THEN 1 ELSE 0 END) AS present FROM hr_staff_attendance_sessions s LEFT JOIN hr_staff_attendance_records r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.attendance_session_id=s.attendance_session_id WHERE s.tenant_id=? AND s.institution_id=? AND s.status='finalized' AND s.attendance_date BETWEEN ? AND ?",
                [$tenant, $institution, $from, $to]
            );
            $rate = (int) $staff['marked'] > 0 ? round(((int) $staff['present'] / (int) $staff['marked']) * 100, 1) . '%' : '—';
            $cards[] = ['Staff attendance', $rate];
            $links[] = ['Staff attendance', '/staff/attendance?institution_id=' . $institution];
            $trends[] = ['Staff attendance rate', 'percentage', $this->rows(
                "SELECT DATE_FORMAT(s.attendance_date,'%Y-%m') AS period,COUNT(r.attendance_record_id) AS marked,SUM(CASE WHEN r.attendance_status IN ('present','late') THEN 1 ELSE 0 END) AS present FROM hr_staff_attendance_sessions s LEFT JOIN hr_staff_attendance_records r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.attendance_session_id=s.attendance_session_id WHERE s.tenant_id=? AND s.institution_id=? AND s.status='finalized' AND s.attendance_date BETWEEN ? AND ? GROUP BY DATE_FORMAT(s.attendance_date,'%Y-%m') ORDER BY period DESC LIMIT 24",
                [$tenant,$institution,$from,$to]
            )];
        }

        if ($auth->allows($user, 'staff.payroll.view', $context)) {
            $payroll = $this->row(
                "SELECT COUNT(*) AS run_count, COALESCE(SUM(net_total),0) AS net_total FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND status='finalized' AND period_end>=? AND period_start<=?",
                [$tenant, $institution, $from, $to]
            );
            $cards[] = ['Finalized payroll net', 'INR ' . number_format((float) $payroll['net_total'], 2)];
            $cards[] = ['Finalized payroll runs', (string) (int) $payroll['run_count']];
            $links[] = ['Payroll', '/staff/payroll?institution_id=' . $institution];
            $trends[] = ['Finalized payroll', 'currency', $this->rows(
                "SELECT DATE_FORMAT(period_end,'%Y-%m') AS period,currency_code,SUM(net_total) AS total FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND status='finalized' AND period_end>=? AND period_start<=? GROUP BY DATE_FORMAT(period_end,'%Y-%m'),currency_code ORDER BY period DESC LIMIT 24",
                [$tenant,$institution,$from,$to]
            )];
        }

        if ($cards === []) return Response::html('You do not have permission to view dashboard metrics for this institution.', 403);

        $institutionName = $this->scalar(
            'SELECT institution_name FROM org_institutions WHERE tenant_id=? AND institution_id=?',
            [$tenant, $institution]
        );
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Institution dashboard</title><style>body{font:16px system-ui;margin:2rem;color:#172033}main{max-width:1100px;margin:auto}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:1rem}.card{border:1px solid #d9dee8;border-radius:12px;padding:1rem}.value{font-size:1.7rem;font-weight:700;margin:.5rem 0}label{display:inline-block;margin:.5rem 1rem .5rem 0}a{margin-right:1rem;line-height:2}button{padding:.5rem 1rem}</style></head><body><main><p><a href="/dashboard">← All institutions</a></p><h1>' . $this->e($institutionName) . ' — Dashboard</h1><p>Metrics are limited to the permissions assigned to your account.</p><form method="get"><input type="hidden" name="institution_id" value="' . $institution . '"><label>From <input type="date" name="from" value="' . $this->e($from) . '" required></label><label>To <input type="date" name="to" value="' . $this->e($to) . '" required></label><button>Apply</button></form><section class="grid">';
        foreach ($cards as [$label, $value]) {
            $html .= '<article class="card"><div>' . $this->e($label) . '</div><div class="value">' . $this->e((string) $value) . '</div></article>';
        }
        $html .= '</section><h2>Reports and modules</h2><p>';
        foreach ($links as [$label, $url]) $html .= '<a href="' . $this->e($url) . '">' . $this->e($label) . '</a>';
        $html .= '<a href="/analytics/reports?institution_id=' . $institution . '&from=' . rawurlencode($from) . '&to=' . rawurlencode($to) . '">Analytics reports</a></p>';
        if ($trends !== []) {
            $html .= '<h2>Performance trends</h2><p>Monthly totals and rates for the selected period (up to 24 most recent months). Each series is shown only when you have permission to view its source module.</p><section class="grid">';
            foreach ($trends as [$title, $kind, $rows]) $html .= $this->trend($title, $kind, $rows);
            $html .= '</section>';
        }
        $html .= '</main></body></html>';
        return Response::html($html);
    }

    private function dates(Request $request): array
    {
        $from = $request->input('from');
        $to = $request->input('to');
        $from = is_string($from) && $from !== '' ? $from : gmdate('Y-m-01');
        $to = is_string($to) && $to !== '' ? $to : gmdate('Y-m-d');
        foreach ([$from, $to] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) return [null, null];
        }
        if ($from > $to) return [null, null];
        return [$from, $to];
    }


    private function rows(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return array_reverse($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    private function trend(string $title, string $kind, array $rows): string
    {
        $values = [];
        foreach ($rows as $row) {
            $value = $kind === 'percentage'
                ? ((int) ($row['marked'] ?? 0) > 0 ? round(((int) ($row['present'] ?? 0) / (int) $row['marked']) * 100, 1) : 0)
                : (float) ($row['total'] ?? 0);
            $values[] = ['period' => (string) ($row['period'] ?? ''), 'value' => $value, 'currency' => (string) ($row['currency_code'] ?? '')];
        }
        $maximum = 0.0;
        foreach ($values as $item) $maximum = max($maximum, (float) $item['value']);
        $html = '<article class="card trend"><h3>' . $this->e($title) . '</h3>';
        if ($values === []) return $html . '<p>No data in this date range.</p></article>';
        $html .= '<table><thead><tr><th>Month</th><th>Value</th><th>Trend</th></tr></thead><tbody>';
        foreach ($values as $item) {
            $width = $maximum > 0 ? max(1, (int) round(((float) $item['value'] / $maximum) * 100)) : 0;
            $label = $kind === 'percentage'
                ? number_format((float) $item['value'], 1) . '%'
                : ($kind === 'currency' ? $item['currency'] . ' ' . number_format((float) $item['value'], 2) : number_format((float) $item['value']));
            $html .= '<tr><td>' . $this->e($item['period']) . '</td><td>' . $this->e($label) . '</td><td><span class="bar" role="img" aria-label="' . $this->e($label) . '" style="display:block;width:' . $width . '%;min-width:' . ($width > 0 ? '2px' : '0') . ';height:10px;background:#2563eb;border-radius:4px"></span></td></tr>';
        }
        return $html . '</tbody></table></article>';
    }

    private function count(string $sql, array $params): int
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return (int) $statement->fetchColumn();
    }

    private function scalar(string $sql, array $params): string
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return (string) $statement->fetchColumn();
    }

    private function row(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : [];
    }

    private function positiveInt(mixed $value): int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
