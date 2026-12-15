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
use PDO;
use Throwable;

final class AdmissionConcessionController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.concession.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        $demands = $this->rows(
            'SELECT d.fee_demand_id,d.demand_number,d.currency_code,d.gross_amount,d.concession_amount,d.net_amount,d.status,'
            . '(SELECT COUNT(*) FROM fin_concession_requests cr WHERE cr.tenant_id=d.tenant_id AND cr.institution_id=d.institution_id AND cr.fee_demand_id=d.fee_demand_id AND cr.status=\\'requested\\') AS pending_concession_count,'
            . '(SELECT COALESCE(SUM(pa.allocated_amount),0.00) FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id AND p.status=\'posted\') AS paid_amount '
            . 'FROM fin_fee_demands d WHERE d.tenant_id=? AND d.institution_id=? ORDER BY d.created_at DESC LIMIT 300',
            [$tenant, $institution]
        );
        $requests = $this->rows(
            'SELECT c.concession_request_id,c.request_number,c.calculation_type,c.requested_value,c.approved_amount,c.reason,c.status,c.decision_notes,c.requested_at,c.decided_at,d.demand_number,d.currency_code,u.username AS requester,du.username AS decider '
            . 'FROM fin_concession_requests c INNER JOIN fin_fee_demands d ON d.tenant_id=c.tenant_id AND d.institution_id=c.institution_id AND d.fee_demand_id=c.fee_demand_id '
            . 'INNER JOIN auth_users u ON u.tenant_id=c.tenant_id AND u.user_id=c.requested_by_user_id '
            . 'LEFT JOIN auth_users du ON du.tenant_id=c.tenant_id AND du.user_id=c.decided_by_user_id '
            . 'WHERE c.tenant_id=? AND c.institution_id=? ORDER BY c.requested_at DESC LIMIT 500',
            [$tenant, $institution]
        );
        $history = $this->rows(
            'SELECT h.concession_request_id,h.event_key,h.old_status,h.new_status,h.comments,h.approved_amount,h.created_at,u.username '
            . 'FROM fin_concession_history h INNER JOIN auth_users u ON u.tenant_id=h.tenant_id AND u.user_id=h.actor_user_id '
            . 'WHERE h.tenant_id=? AND h.institution_id=? ORDER BY h.created_at DESC LIMIT 1000',
            [$tenant, $institution]
        );
        $historyByRequest = [];
        foreach ($history as $event) $historyByRequest[(int) $event['concession_request_id']][] = $event;

        $body = '<h1>Admission fee concessions</h1><p>Concessions are requested against unpaid admission demands. An authorized approver must approve or reject each request. Approval updates the demand total and is recorded in the audit history.</p>';
        if ($this->allows($user, $context, 'admission.concession.request')) {
            $body .= '<section><h2>Request a concession</h2><p>Requests are available only for open demands with no posted payments and no pending concession request.</p><table><tr><th>Demand</th><th>Gross</th><th>Current concession</th><th>Net</th><th>Paid</th><th>Request</th></tr>';
            foreach ($demands as $demand) {
                $paid = $this->cents((string) $demand['paid_amount']);
                $eligible = in_array($demand['status'], ['issued','overdue'], true) && $paid === 0 && (int) $demand['pending_concession_count'] === 0;
                $body .= '<tr><td>' . $this->e($demand['demand_number']) . '</td><td>' . $this->e($demand['currency_code'] . ' ' . $demand['gross_amount']) . '</td><td>' . $this->e((string) $demand['concession_amount']) . '</td><td>' . $this->e((string) $demand['net_amount']) . '</td><td>' . $this->e($this->money($paid)) . '</td><td>';
                if ($eligible) {
                    $body .= '<form method="post" action="/admissions/concessions/request">' . $this->hidden($context)
                        . '<input type="hidden" name="fee_demand_id" value="' . (int) $demand['fee_demand_id'] . '">'
                        . '<label>Type<select name="calculation_type"><option value="fixed">Fixed amount</option><option value="percentage">Percentage of gross</option></select></label>'
                        . '<label>Value<input name="requested_value" type="number" min="0.01" step="0.01" required></label>'
                        . '<label>Reason<textarea name="reason" maxlength="2000" required></textarea></label><button>Submit request</button></form>';
                } else $body .= 'Not eligible';
                $body .= '</td></tr>';
            }
            $body .= '</table></section>';
        }

        $body .= '<section><h2>Concession register</h2><table><tr><th>Request</th><th>Demand</th><th>Requested</th><th>Reason</th><th>Status</th><th>Decision</th><th>History</th></tr>';
        foreach ($requests as $item) {
            $id = (int) $item['concession_request_id'];
            $requested = $item['calculation_type'] === 'percentage' ? $item['requested_value'] . '%' : $item['currency_code'] . ' ' . $item['requested_value'];
            $body .= '<tr><td>' . $this->e($item['request_number']) . '</td><td>' . $this->e($item['demand_number']) . '</td><td>' . $this->e($requested) . '</td><td>' . $this->e($item['reason']) . '</td><td>' . $this->e($item['status']) . '</td><td>';
            if ($item['status'] === 'requested' && $this->allows($user, $context, 'admission.concession.approve')) {
                $body .= $this->decisionForm($context, $id, 'approved', 'Approve') . $this->decisionForm($context, $id, 'rejected', 'Reject');
            } elseif ($item['status'] === 'approved') {
                $body .= $this->e($item['currency_code'] . ' ' . (string) $item['approved_amount']) . ' by ' . $this->e((string) ($item['decider'] ?? '—'));
            } else $body .= $this->e((string) ($item['decider'] ?? '—'));
            $body .= '</td><td><details><summary>History</summary>';
            foreach ($historyByRequest[$id] ?? [] as $event) {
                $body .= '<p><strong>' . $this->e($event['event_key']) . '</strong> — ' . $this->e($event['username']) . ' — ' . $this->e($event['created_at'])
                    . '<br>' . $this->e((string) ($event['old_status'] ?? 'new') . ' → ' . $event['new_status'])
                    . ($event['comments'] ? '<br>' . $this->e($event['comments']) : '')
                    . ($event['approved_amount'] !== null ? '<br>Approved amount: ' . $this->e((string) $event['approved_amount']) : '') . '</p>';
            }
            $body .= '</details></td></tr>';
        }
        if ($requests === []) $body .= '<tr><td colspan="7">No concession requests yet.</td></tr>';
        $body .= '</table></section>';
        return $this->page($body, $context);
    }

    public function request(Request $request): Response
    {
        return $this->mutate($request, 'admission.concession.request', function (array $actor, TenantContext $context) use ($request): void {
            $tenant = $actor['tenant'];
            $institution = (int) $context->institutionId;
            $demandId = $this->positiveInt($request, 'fee_demand_id');
            $type = $this->input($request, 'calculation_type');
            if (!in_array($type, ['fixed','percentage'], true)) throw new \InvalidArgumentException('Choose a valid concession type.');
            $value = $this->decimalInput($request, 'requested_value');
            $reason = $this->required($request, 'reason', 2000);
            if ($type === 'percentage' && (float) $value > 100) throw new \InvalidArgumentException('A concession percentage cannot exceed 100.');
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT gross_amount,concession_amount,status FROM fin_fee_demands WHERE tenant_id=? AND institution_id=? AND fee_demand_id=? FOR UPDATE');
            $q->execute([$tenant, $institution, $demandId]);
            $demand = $q->fetch(PDO::FETCH_ASSOC);
            if (!$demand || !in_array($demand['status'], ['issued','overdue'], true)) throw new \InvalidArgumentException('Only open admission demands can receive concession requests.');
            if ($this->hasPostedPayments($tenant, $institution, $demandId)) throw new \InvalidArgumentException('A demand with posted payments cannot be changed by a concession.');
            $q = $this->db->prepare('SELECT COUNT(*) FROM fin_concession_requests WHERE tenant_id=? AND institution_id=? AND fee_demand_id=? AND status=\'requested\'');
            $q->execute([$tenant, $institution, $demandId]);
            if ((int) $q->fetchColumn() > 0) throw new \InvalidArgumentException('A concession request is already awaiting a decision for this demand.');
            $base = $this->cents((string) $demand['gross_amount']);
            $current = $this->cents((string) $demand['concession_amount']);
            $requested = $type === 'percentage' ? (int) round($base * (float) $value / 100) : $this->cents($value);
            if ($requested < 1 || $current + $requested > $base) throw new \InvalidArgumentException('The requested concession must be positive and cannot exceed the remaining gross amount.');
            $q = $this->db->prepare('INSERT INTO fin_concession_requests (tenant_id,institution_id,fee_demand_id,request_number,calculation_type,requested_value,reason,status,requested_by_user_id) VALUES (?,?,?,?,?,?,?,\'requested\',?)');
            $q->execute([$tenant, $institution, $demandId, 'TMP-' . bin2hex(random_bytes(12)), $type, $value, $reason, $actor['id']]);
            $id = (int) $this->db->lastInsertId();
            $number = 'CON-' . gmdate('Y') . '-' . str_pad((string) $id, 7, '0', STR_PAD_LEFT);
            $q = $this->db->prepare('UPDATE fin_concession_requests SET request_number=? WHERE tenant_id=? AND institution_id=? AND concession_request_id=?');
            $q->execute([$number, $tenant, $institution, $id]);
            $this->history($tenant, $institution, $id, $actor['id'], 'requested', null, 'requested', $reason, null);
            $this->db->commit();
        });
    }

    public function decision(Request $request): Response
    {
        return $this->mutate($request, 'admission.concession.approve', function (array $actor, TenantContext $context) use ($request): void {
            $tenant = $actor['tenant'];
            $institution = (int) $context->institutionId;
            $id = $this->positiveInt($request, 'concession_request_id');
            $decision = $this->input($request, 'decision');
            if (!in_array($decision, ['approved','rejected'], true)) throw new \InvalidArgumentException('Choose approve or reject.');
            $notes = $this->optional($request, 'decision_notes', 2000);
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT c.*,d.fee_demand_id FROM fin_concession_requests c INNER JOIN fin_fee_demands d ON d.tenant_id=c.tenant_id AND d.institution_id=c.institution_id AND d.fee_demand_id=c.fee_demand_id WHERE c.tenant_id=? AND c.institution_id=? AND c.concession_request_id=? FOR UPDATE');
            $q->execute([$tenant, $institution, $id]);
            $item = $q->fetch(PDO::FETCH_ASSOC);
            if (!$item || $item['status'] !== 'requested') throw new \InvalidArgumentException('Only pending concession requests can receive a decision.');
            $approved = null;
            if ($decision === 'approved') {
                $q = $this->db->prepare('SELECT gross_amount,concession_amount,status FROM fin_fee_demands WHERE tenant_id=? AND institution_id=? AND fee_demand_id=? FOR UPDATE');
                $q->execute([$tenant, $institution, (int) $item['fee_demand_id']]);
                $demand = $q->fetch(PDO::FETCH_ASSOC);
                if (!$demand || !in_array($demand['status'], ['issued','overdue'], true) || $this->hasPostedPayments($tenant, $institution, (int) $item['fee_demand_id'])) {
                    throw new \InvalidArgumentException('The demand is no longer eligible for concession approval.');
                }
                $gross = $this->cents((string) $demand['gross_amount']);
                $current = $this->cents((string) $demand['concession_amount']);
                $approved = $item['calculation_type'] === 'percentage'
                    ? (int) round($gross * (float) $item['requested_value'] / 100)
                    : $this->cents((string) $item['requested_value']);
                if ($approved < 1 || $current + $approved > $gross) throw new \InvalidArgumentException('The approved concession exceeds the remaining gross amount.');
                $newConcession = $current + $approved;
                $newNet = $gross - $newConcession;
                $q = $this->db->prepare('UPDATE fin_fee_demands SET concession_amount=?,net_amount=? WHERE tenant_id=? AND institution_id=? AND fee_demand_id=?');
                $q->execute([$this->money($newConcession), $this->money($newNet), $tenant, $institution, (int) $item['fee_demand_id']]);
            }
            $q = $this->db->prepare('UPDATE fin_concession_requests SET status=?,approved_amount=?,decided_by_user_id=?,decision_notes=?,decided_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND concession_request_id=? AND status=\'requested\'');
            $q->execute([$decision, $approved === null ? null : $this->money($approved), $actor['id'], $notes, $tenant, $institution, $id]);
            if ($q->rowCount() !== 1) throw new \InvalidArgumentException('This concession request was already decided.');
            $this->history($tenant, $institution, $id, $actor['id'], $decision, 'requested', $decision, $notes, $approved === null ? null : $this->money($approved));
            $this->db->commit();
        });
    }

    private function hasPostedPayments(int $tenant, int $institution, int $demandId): bool
    {
        $q = $this->db->prepare('SELECT COUNT(*) FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=? AND pa.institution_id=? AND pa.fee_demand_id=? AND p.status=\'posted\'');
        $q->execute([$tenant, $institution, $demandId]);
        return (int) $q->fetchColumn() > 0;
    }

    private function history(int $tenant, int $institution, int $id, int $actor, string $event, ?string $old, string $new, ?string $comments, ?string $amount): void
    {
        $q = $this->db->prepare('INSERT INTO fin_concession_history (tenant_id,institution_id,concession_request_id,actor_user_id,event_key,old_status,new_status,comments,approved_amount) VALUES (?,?,?,?,?,?,?,?,?)');
        $q->execute([$tenant, $institution, $id, $actor, $event, $old, $new, $comments, $amount]);
    }

    private function rows(string $sql, array $params): array
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scope(Request $request, string $permission): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->queryId($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, $permission, $context)) return Response::html('You do not have permission to perform this concession operation.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    private function allows($user, TenantContext $context, string $permission): bool
    {
        return (new AuthorizationService($this->db))->allows($user, $permission, $context);
    }

    private function mutate(Request $request, string $permission, callable $action): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, $permission);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        try {
            $action(['tenant' => $user->tenantId, 'id' => $user->userId], $context);
        } catch (\InvalidArgumentException $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->error($context, $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Admission concession workflow failed: ' . $exception->getMessage());
            return $this->error($context, 'The concession operation could not be completed. Verify the request and demand state.', 409);
        }
        return Response::redirect('/admissions/concessions?institution_id=' . $context->institutionId);
    }

    private function page(string $body, TenantContext $context): Response
    {
        $institution = (int) $context->institutionId;
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admission concessions</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.4rem 0}input,select,textarea{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;vertical-align:top;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/finance?institution_id=' . $institution . '">Admission finance</a><a href="/admissions/refunds?institution_id=' . $institution . '">Refunds</a><a href="/admissions/concessions?institution_id=' . $institution . '">Concessions</a></nav>' . $body . '</main></body></html>';
        return Response::html($html);
    }

    private function decisionForm(TenantContext $context, int $id, string $decision, string $label): string
    {
        return '<form method="post" action="/admissions/concessions/decision">' . $this->hidden($context)
            . '<input type="hidden" name="concession_request_id" value="' . $id . '"><input type="hidden" name="decision" value="' . $decision . '">'
            . '<label>Decision notes<input name="decision_notes" maxlength="2000"></label><button>' . $label . '</button></form>';
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function positiveInt(Request $request, string $key): int
    {
        $value = $request->input($key, '');
        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : throw new \InvalidArgumentException('Select a valid record.');
    }

    private function queryId(Request $request, string $key): int
    {
        $value = $request->input($key, 0);
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? (string) $value : '';
    }

    private function required(Request $request, string $key, int $max): string
    {
        $value = trim($this->input($request, $key));
        if ($value === '' || mb_strlen($value) > $max) throw new \InvalidArgumentException('Complete all required fields within the allowed length.');
        return $value;
    }

    private function optional(Request $request, string $key, int $max): ?string
    {
        $value = trim($this->input($request, $key));
        if (mb_strlen($value) > $max) throw new \InvalidArgumentException('A field exceeds its allowed length.');
        return $value === '' ? null : $value;
    }

    private function decimalInput(Request $request, string $key): string
    {
        $value = trim($this->input($request, $key));
        if (!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/', $value)) throw new \InvalidArgumentException('Enter a positive amount or percentage with up to two decimal places.');
        preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $parts);
        $normalized = $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
        if ($this->cents($normalized) < 1) throw new \InvalidArgumentException('The concession value must be greater than zero.');
        return $normalized;
    }

    private function cents(string $value): int
    {
        if (!preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $matches)) throw new \InvalidArgumentException('A stored financial amount is invalid.');
        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function csrf(Request $request): bool
    {
        $token = $request->input('_csrf');
        return is_string($token) && CsrfTokenManager::isValid($token);
    }

    private function error(TenantContext $context, string $message, int $status): Response
    {
        return Response::html('<h1>Unable to complete concession operation</h1><p>' . $this->e($message) . '</p><a href="/admissions/concessions?institution_id=' . (int) $context->institutionId . '">Return to concessions</a>', $status);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
