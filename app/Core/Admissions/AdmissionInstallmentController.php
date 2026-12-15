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
use EducationERP\Core\Security\CsrfTokenManager;
use DateTimeImmutable;
use PDO;
use Throwable;

final class AdmissionInstallmentController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $institution = (int) $context->institutionId;
        $month = gmdate('Y-m');
        $result = $request->input('result', '');
        $methodCount = $this->rows('SELECT COUNT(*) AS total FROM fin_payment_methods WHERE tenant_id=? AND institution_id=?', [$user->tenantId, $institution]);
        if ((int) $methodCount[0]['total'] === 0) {
            $insertMethod = $this->db->prepare('INSERT IGNORE INTO fin_payment_methods (tenant_id,institution_id,method_code,method_name,requires_reference,is_active) VALUES (?,?,?,?,1,1)');
            foreach ([['CASH','Cash'],['BANK','Bank transfer'],['CHEQUE','Cheque'],['CARD','Card'],['UPI','UPI']] as [$code,$name]) $insertMethod->execute([$user->tenantId,$institution,$code,$name]);
        }
        $methods = $this->rows('SELECT payment_method_id,method_name FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY method_name', [$user->tenantId, $institution]);
        $body = '<h1>Recurring fee installments</h1>'
            . '<p>Generate monthly, quarterly, annual, and one-time mandatory fee demands for active enrollments. Re-running the same month is safe: an installment is generated only once.</p>'
            . (is_string($result) && $result !== '' ? '<p><strong>' . $this->e($result) . '</strong></p>' : '')
            . '<p>Term-based and custom-frequency items are left for manual scheduling because their dates are institution-specific.</p>'
            . '<form method="post" action="/admissions/finance/installments/generate">' . $this->hidden($context)
            . '<label>Billing month <input type="month" name="billing_month" value="' . $this->e($month) . '" required></label> '
            . '<button type="submit">Generate installments</button></form>'
            . '<p><a href="/admissions/finance?institution_id=' . $institution . '">Back to admission finance</a></p>';
        $recent = $this->rows(
            'SELECT s.period_start,s.period_end,s.due_date,s.frequency,d.fee_demand_id,d.status,d.currency_code,d.demand_number,d.net_amount,e.enrollment_number,'
            . '(SELECT COALESCE(SUM(pa.allocated_amount),0.00) FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id AND p.status=\\'posted\\') AS paid_amount '
            . 'FROM fin_fee_installment_schedule s '
            . 'INNER JOIN fin_fee_demands d ON d.tenant_id=s.tenant_id AND d.institution_id=s.institution_id AND d.fee_demand_id=s.fee_demand_id '
            . 'INNER JOIN stu_student_enrollments e ON e.tenant_id=s.tenant_id AND e.institution_id=s.institution_id AND e.enrollment_id=s.enrollment_id '
            . 'WHERE s.tenant_id=? AND s.institution_id=? ORDER BY s.created_at DESC LIMIT 100',
            [$user->tenantId, $institution]
        );
        $body .= '<section><h2>Recently generated installments</h2><table><tr><th>Enrollment</th><th>Frequency</th><th>Period</th><th>Due</th><th>Demand</th><th>Amount</th></tr>';
        foreach ($recent as $row) {
            $paid = $this->cents((string) $row['paid_amount']);
            $net = $this->cents((string) $row['net_amount']);
            $outstanding = max(0, $net - $paid);
            $body .= '<tr><td>' . $this->e($row['enrollment_number']) . '</td><td>' . $this->e($row['frequency']) . '</td><td>' . $this->e($row['period_start'] . ' – ' . $row['period_end']) . '</td><td>' . $this->e($row['due_date']) . '</td><td>' . $this->e($row['demand_number']) . '</td><td>' . $this->e($row['currency_code'] . ' ' . $row['net_amount'] . ' · outstanding ' . $this->money($outstanding)) . '</td></tr>';
            if ($outstanding > 0 && in_array($row['status'], ['issued','partially_paid','overdue'], true)) {
                $body .= '<tr><td colspan=\'6\'><form method=\'post\' action=\'/admissions/finance/payment\'>' . $this->hidden($context) . '<input type=\'hidden\' name=\'fee_demand_id\' value=\'' . (int) $row['fee_demand_id'] . '\'><label>Method <select name=\'payment_method_id\' required><option value=\'\'>Select</option>';
                foreach ($methods as $method) $body .= '<option value=\'' . (int) $method['payment_method_id'] . '\'>' . $this->e($method['method_name']) . '</option>';
                $body .= '</select></label> <label>Amount <input name=\'amount\' type=\'number\' min=\'0.01\' max=\'' . $this->money($outstanding) . '\' step=\'0.01\' required></label> <label>Reference <input name=\'external_transaction_reference\' maxlength=\'190\' required></label> <button>Record payment</button></form></td></tr>';
            }
        }
        if ($recent === []) $body .= '<tr><td colspan="6">No recurring installments have been generated yet.</td></tr>';
        $body .= '</table></section>';
        return $this->page($body, $context);
    }

    public function generate(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $rawMonth = $request->input('billing_month', '');
        if (!is_string($rawMonth) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $rawMonth)) {
            return Response::html('Choose a valid billing month.', 422);
        }
        $monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $rawMonth . '-01');
        if (!$monthStart || $monthStart->format('Y-m') !== $rawMonth) return Response::html('Choose a valid billing month.', 422);
        $monthEnd = $monthStart->modify('last day of this month');
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $generated = 0;
        $skipped = 0;
        try {
            $enrollments = $this->rows(
                'SELECT e.enrollment_id,e.enrollment_number,e.academic_year_id,e.offering_id,y.start_date,y.end_date,'
                . 'f.fee_structure_id,f.currency_code,i.fee_structure_item_id,i.fee_category_id,i.item_name,i.amount,i.frequency,i.due_day '
                . 'FROM stu_student_enrollments e '
                . 'INNER JOIN acad_academic_years y ON y.tenant_id=e.tenant_id AND y.institution_id=e.institution_id AND y.academic_year_id=e.academic_year_id '
                . 'INNER JOIN acad_academic_offerings o ON o.tenant_id=e.tenant_id AND o.institution_id=e.institution_id AND o.academic_year_id=e.academic_year_id AND o.offering_id=e.offering_id AND o.status=\'active\' '
                . 'INNER JOIN fin_fee_structures f ON f.tenant_id=e.tenant_id AND f.institution_id=e.institution_id AND f.academic_year_id=e.academic_year_id AND f.offering_id=e.offering_id AND f.status=\'active\' '
                . 'INNER JOIN fin_fee_structure_items i ON i.tenant_id=f.tenant_id AND i.institution_id=f.institution_id AND i.fee_structure_id=f.fee_structure_id AND i.is_mandatory=1 '
                . 'WHERE e.tenant_id=? AND e.institution_id=? AND e.status=\'active\' AND y.start_date<=? AND y.end_date>=? '
                . 'AND (f.effective_from IS NULL OR f.effective_from<=?) AND (f.effective_to IS NULL OR f.effective_to>=?) '
                . 'AND i.frequency IN (\'one_time\',\'monthly\',\'quarterly\',\'annual\') '
                . 'ORDER BY e.enrollment_id,i.fee_structure_item_id',
                [$tenant, $institution, $monthEnd->format('Y-m-d'), $monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d'), $monthStart->format('Y-m-d')]
            );
            foreach ($enrollments as $item) {
                $yearStart = new DateTimeImmutable($item['start_date']);
                $yearEnd = new DateTimeImmutable($item['end_date']);
                $frequency = $item['frequency'];
                $monthOffset = ((int) $monthStart->format('Y') - (int) $yearStart->format('Y')) * 12
                    + (int) $monthStart->format('n') - (int) $yearStart->format('n');
                $eligible = match ($frequency) {
                    'monthly' => true,
                    'quarterly' => $monthOffset >= 0 && $monthOffset % 3 === 0,
                    'annual', 'one_time' => $monthStart->format('Y-m') === $yearStart->format('Y-m'),
                    default => false,
                };
                if (!$eligible) { $skipped++; continue; }

                $periodStart = match ($frequency) {
                    'annual', 'one_time' => $yearStart,
                    default => ($monthStart < $yearStart ? $yearStart : $monthStart),
                };
                $periodEnd = match ($frequency) {
                    'monthly' => $monthEnd,
                    'quarterly' => $monthStart->modify('+2 months')->modify('last day of this month'),
                    'annual' => $yearEnd,
                    'one_time' => $yearStart,
                    default => $monthEnd,
                };
                if ($periodEnd > $yearEnd) $periodEnd = $yearEnd;
                $dueDay = max(1, min((int) ($item['due_day'] ?? 1), (int) $monthStart->modify('last day of this month')->format('j')));
                $dueDate = $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('n'), $dueDay);
                if ($dueDate < $periodStart) $dueDate = $periodStart;

                $this->db->beginTransaction();
                $lock = $this->db->prepare('SELECT enrollment_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND status=\'active\' FOR UPDATE');
                $lock->execute([$tenant, $institution, (int) $item['enrollment_id']]);
                if ($lock->fetchColumn() === false) {
                    $this->db->rollBack();
                    $skipped++;
                    continue;
                }
                $exists = $this->db->prepare('SELECT installment_schedule_id FROM fin_fee_installment_schedule WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND fee_structure_item_id=? AND period_start=? FOR UPDATE');
                $exists->execute([$tenant, $institution, (int) $item['enrollment_id'], (int) $item['fee_structure_item_id'], $periodStart->format('Y-m-d')]);
                if ($exists->fetchColumn() !== false) {
                    $this->db->commit();
                    $skipped++;
                    continue;
                }
                $amount = (string) $item['amount'];
                if (!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/', $amount) || (float) $amount <= 0) {
                    throw new \InvalidArgumentException('A mandatory fee item has an invalid or zero amount.');
                }
                $demandDate = $periodStart->format('Y-m-d');
                $q = $this->db->prepare('INSERT INTO fin_fee_demands (tenant_id,institution_id,fee_structure_id,enrollment_id,demand_number,demand_date,due_date,currency_code,gross_amount,concession_amount,net_amount,status,remarks,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,0.00,?,\'issued\',?,?)');
                $q->execute([$tenant, $institution, (int) $item['fee_structure_id'], (int) $item['enrollment_id'], 'TMP-' . bin2hex(random_bytes(12)), $demandDate, $dueDate->format('Y-m-d'), $item['currency_code'], $amount, $amount, 'Installment ' . $periodStart->format('Y-m-d') . ' to ' . $periodEnd->format('Y-m-d'), $user->userId]);
                $demandId = (int) $this->db->lastInsertId();
                $demandNumber = 'INS-' . gmdate('Y') . '-' . str_pad((string) $demandId, 8, '0', STR_PAD_LEFT);
                $q = $this->db->prepare('UPDATE fin_fee_demands SET demand_number=? WHERE tenant_id=? AND institution_id=? AND fee_demand_id=?');
                $q->execute([$demandNumber, $tenant, $institution, $demandId]);
                $q = $this->db->prepare('INSERT INTO fin_fee_demand_items (tenant_id,institution_id,fee_demand_id,fee_category_id,item_description,quantity,unit_amount,line_amount) VALUES (?,?,?,?,?,1.00,?,?)');
                $q->execute([$tenant, $institution, $demandId, (int) $item['fee_category_id'], $item['item_name'], $amount, $amount]);
                $q = $this->db->prepare('INSERT INTO fin_fee_installment_schedule (tenant_id,institution_id,enrollment_id,fee_structure_item_id,fee_demand_id,frequency,period_start,period_end,due_date) VALUES (?,?,?,?,?,?,?,?,?)');
                $q->execute([$tenant, $institution, (int) $item['enrollment_id'], (int) $item['fee_structure_item_id'], $demandId, $frequency, $periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d'), $dueDate->format('Y-m-d')]);
                $this->audit($request, $tenant, $institution, $user->userId, $demandId, $demandNumber, $amount, $frequency);
                $this->db->commit();
                $generated++;
            }
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Admission installment generation failed: ' . $exception->getMessage());
            return Response::html('Installment generation failed. Verify active enrollments and fee structure data.', 409);
        }
        $message = 'Generated ' . $generated . ' installment demand(s); skipped ' . $skipped . ' already-generated or non-due item(s) for ' . $rawMonth . '.';
        return Response::redirect('/admissions/finance/installments?institution_id=' . $institution . '&result=' . rawurlencode($message));
    }

    private function scope(Request $request): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->id($request->input('institution_id', 0));
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, 'admission.finance.installments', $context)) {
                return Response::html('You do not have permission to generate admission installments.', 403);
            }
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    private function rows(string $sql, array $params): array
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function csrf(Request $request): bool
    {
        $token = $request->input('_csrf');
        return is_string($token) && CsrfTokenManager::isValid($token);
    }

    private function id(mixed $value): int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function audit(Request $request, int $tenant, int $institution, int $userId, int $demandId, string $number, string $amount, string $frequency): void
    {
        $ip = $request->server('REMOTE_ADDR');
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) $ip = null;
        $agent = $request->header('user-agent');
        if ($agent !== null) $agent = mb_substr($agent, 0, 500);
        $q = $this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$tenant, $institution, $userId, 'admission.finance.installment_generated', 'admissions', 'fee_demand', (string) $demandId, $ip, $agent, json_encode(['demand_number' => $number, 'amount' => $amount, 'frequency' => $frequency], JSON_THROW_ON_ERROR)]);
    }

    private function cents(string $value): int
    {
        if (!preg_match('/^(\\d{1,11})(?:\\.(\\d{1,2}))?$/', $value, $matches)) throw new \\InvalidArgumentException('A stored financial amount is invalid.');
        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function page(string $body, TenantContext $context): Response
    {
        $institution = (int) $context->institutionId;
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Recurring fee installments</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1100px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}label{display:inline-flex;gap:.5rem;align-items:center}input{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/finance?institution_id=' . $institution . '">Admission finance</a><a href="/admissions/refunds?institution_id=' . $institution . '">Refunds</a><a href="/admissions/concessions?institution_id=' . $institution . '">Concessions</a></nav>' . $body . '</main></body></html>';
        return Response::html($html);
    }
}
