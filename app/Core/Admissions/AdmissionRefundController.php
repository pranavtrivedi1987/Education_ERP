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

final class AdmissionRefundController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.refund.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        $payments = $this->rows(
            'SELECT p.payment_id,p.payment_number,p.amount,p.currency_code,p.paid_at,m.method_name,'
            . 'COALESCE((SELECT SUM(r.amount) FROM fin_refunds r WHERE r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payment_id=p.payment_id AND r.status IN (\'requested\',\'approved\',\'processed\')),0.00) AS reserved_refunds '
            . 'FROM fin_payments p INNER JOIN fin_payment_methods m ON m.tenant_id=p.tenant_id AND m.institution_id=p.institution_id AND m.payment_method_id=p.payment_method_id '
            . 'WHERE p.tenant_id=? AND p.institution_id=? AND p.status=\'posted\' AND EXISTS (SELECT 1 FROM fin_payment_allocations fa WHERE fa.tenant_id=p.tenant_id AND fa.institution_id=p.institution_id AND fa.payment_id=p.payment_id) ORDER BY p.paid_at DESC LIMIT 300',
            [$tenant, $institution]
        );
        $refunds = $this->rows(
            'SELECT r.refund_id,r.refund_number,r.amount,r.reason,r.status,r.requested_at,r.processed_at,r.external_reference,p.payment_number,p.currency_code '
            . 'FROM fin_refunds r INNER JOIN fin_payments p ON p.tenant_id=r.tenant_id AND p.institution_id=r.institution_id AND p.payment_id=r.payment_id '
            . 'WHERE r.tenant_id=? AND r.institution_id=? AND EXISTS (SELECT 1 FROM fin_payment_allocations fa WHERE fa.tenant_id=r.tenant_id AND fa.institution_id=r.institution_id AND fa.payment_id=r.payment_id) ORDER BY r.requested_at DESC LIMIT 300',
            [$tenant, $institution]
        );

        $historyRows = $this->rows(
            'SELECT h.refund_id,h.event_key,h.old_status,h.new_status,h.comments,h.external_reference,h.created_at,u.username '
            . 'FROM fin_refund_history h INNER JOIN auth_users u ON u.tenant_id=h.tenant_id AND u.user_id=h.actor_user_id '
            . 'WHERE h.tenant_id=? AND h.institution_id=? ORDER BY h.created_at DESC LIMIT 1000',
            [$tenant, $institution]
        );
        $historyByRefund = [];
        foreach ($historyRows as $event) $historyByRefund[(int) $event['refund_id']][] = $event;

        $body = '<h1>Admission refunds</h1><p>Refunds are requested against posted payments, approved separately, and marked processed only after the funds have actually been returned.</p>';
        if ($this->allows($user, $context, 'admission.refund.request')) {
            $body .= '<section><h2>Request a refund</h2><form method="post" action="/admissions/refunds/request">' . $this->hidden($context)
                . '<div class="grid"><label>Original posted payment<select name="payment_id" required><option value="">Select payment</option>';
            foreach ($payments as $payment) {
                $available = $this->cents((string) $payment['amount']) - $this->cents((string) $payment['reserved_refunds']);
                if ($available < 1) continue;
                $body .= '<option value="' . (int) $payment['payment_id'] . '">' . $this->e($payment['payment_number'] . ' — ' . $payment['currency_code'] . ' ' . $this->money($available) . ' available') . '</option>';
            }
            $body .= '</select></label><label>Refund amount<input name="amount" type="number" min="0.01" step="0.01" required></label><label>Reason<textarea name="reason" maxlength="2000" required></textarea></label></div><button>Submit refund request</button></form></section>';
        }

        $body .= '<section><h2>Refund register</h2><table><thead><tr><th>Refund</th><th>Payment</th><th>Amount</th><th>Reason</th><th>Status</th><th>Actions</th><th>History</th></tr></thead><tbody>';
        foreach ($refunds as $refund) {
            $id = (int) $refund['refund_id'];
            $body .= '<tr><td>' . $this->e($refund['refund_number']) . '</td><td>' . $this->e($refund['payment_number']) . '</td><td>' . $this->e($refund['currency_code'] . ' ' . $refund['amount']) . '</td><td>' . $this->e($refund['reason']) . '</td><td>' . $this->e($refund['status']) . '</td><td>';
            if ($refund['status'] === 'requested' && $this->allows($user, $context, 'admission.refund.approve')) {
                $body .= $this->actionForm($context, '/admissions/refunds/decision', $id, 'approved', 'Approve')
                    . $this->actionForm($context, '/admissions/refunds/decision', $id, 'rejected', 'Reject');
            }
            if ($refund['status'] === 'approved' && $this->allows($user, $context, 'admission.refund.process')) {
                $body .= '<form method="post" action="/admissions/refunds/process">' . $this->hidden($context) . '<input type="hidden" name="refund_id" value="' . $id . '"><label>Refund transaction reference<input name="external_reference" maxlength="190" required></label><button>Mark processed</button></form>';
            }
            $body .= '</td><td><details><summary>History</summary>';
            foreach ($historyByRefund[$id] ?? [] as $event) {
                $body .= '<p><strong>' . $this->e($event['event_key']) . '</strong> — ' . $this->e($event['username']) . ' — ' . $this->e($event['created_at']) . '<br>'
                    . $this->e((string) ($event['old_status'] ?? 'new') . ' → ' . $event['new_status'])
                    . ($event['comments'] ? '<br>' . $this->e($event['comments']) : '')
                    . ($event['external_reference'] ? '<br>Reference: ' . $this->e($event['external_reference']) : '') . '</p>';
            }
            $body .= '</details></td></tr>';
        }
        if ($refunds === []) $body .= '<tr><td colspan="7">No refund requests yet.</td></tr>';
        $body .= '</tbody></table></section><p><a href="/admissions/finance?institution_id=' . $institution . '">Back to admission finance</a></p>';
        return $this->page($body, $context);
    }

    public function request(Request $request): Response
    {
        return $this->mutate($request, 'admission.refund.request', function (array $actor, TenantContext $context) use ($request): void {
            $tenant = $actor['tenant'];
            $institution = (int) $context->institutionId;
            $paymentId = $this->positiveInt($request, 'payment_id');
            $amount = $this->moneyInput($request, 'amount');
            $reason = $this->required($request, 'reason', 2000);
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT p.amount,p.status FROM fin_payments p WHERE p.tenant_id=? AND p.institution_id=? AND p.payment_id=? AND EXISTS (SELECT 1 FROM fin_payment_allocations fa WHERE fa.tenant_id=p.tenant_id AND fa.institution_id=p.institution_id AND fa.payment_id=p.payment_id) FOR UPDATE');
            $q->execute([$tenant, $institution, $paymentId]);
            $payment = $q->fetch(PDO::FETCH_ASSOC);
            if (!$payment || $payment['status'] !== 'posted') throw new \InvalidArgumentException('Refunds can be requested only against a posted payment in this institution.');
            $q = $this->db->prepare('SELECT COALESCE(SUM(amount),0.00) FROM fin_refunds WHERE tenant_id=? AND institution_id=? AND payment_id=? AND status IN (\'requested\',\'approved\',\'processed\')');
            $q->execute([$tenant, $institution, $paymentId]);
            $reserved = $this->cents((string) $q->fetchColumn());
            if ($this->cents($amount) + $reserved > $this->cents((string) $payment['amount'])) throw new \InvalidArgumentException('The requested refund exceeds the remaining refundable payment balance.');
            $q = $this->db->prepare('INSERT INTO fin_refunds (tenant_id,institution_id,payment_id,refund_number,amount,reason,status,requested_by_user_id) VALUES (?,?,?,?,?,?,\'requested\',?)');
            $q->execute([$tenant, $institution, $paymentId, 'TMP-' . bin2hex(random_bytes(12)), $amount, $reason, $actor['id']]);
            $id = (int) $this->db->lastInsertId();
            $number = 'REF-' . gmdate('Y') . '-' . str_pad((string) $id, 7, '0', STR_PAD_LEFT);
            $q = $this->db->prepare('UPDATE fin_refunds SET refund_number=? WHERE tenant_id=? AND institution_id=? AND refund_id=?');
            $q->execute([$number, $tenant, $institution, $id]);
            $this->history($tenant, $institution, $id, $actor['id'], 'requested', null, 'requested', $reason, null);
            $this->db->commit();
        });
    }

    public function decision(Request $request): Response
    {
        return $this->mutate($request, 'admission.refund.approve', function (array $actor, TenantContext $context) use ($request): void {
            $id = $this->positiveInt($request, 'refund_id');
            $decision = $this->input($request, 'decision');
            if (!in_array($decision, ['approved', 'rejected'], true)) throw new \InvalidArgumentException('Choose approve or reject.');
            $notes = $this->optional($request, 'decision_notes', 2000);
            $tenant = $actor['tenant'];
            $institution = (int) $context->institutionId;
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT status FROM fin_refunds WHERE tenant_id=? AND institution_id=? AND refund_id=? FOR UPDATE');
            $q->execute([$tenant, $institution, $id]);
            $old = $q->fetchColumn();
            if ($old !== 'requested') throw new \InvalidArgumentException('Only requested refunds can be approved or rejected.');
            $q = $this->db->prepare('UPDATE fin_refunds SET status=?,approved_by_user_id=?,decision_notes=? WHERE tenant_id=? AND institution_id=? AND refund_id=?');
            $q->execute([$decision, $actor['id'], $notes, $tenant, $institution, $id]);
            $this->history($tenant, $institution, $id, $actor['id'], $decision, 'requested', $decision, $notes, null);
            $this->db->commit();
        });
    }

    public function process(Request $request): Response
    {
        return $this->mutate($request, 'admission.refund.process', function (array $actor, TenantContext $context) use ($request): void {
            $id = $this->positiveInt($request, 'refund_id');
            $reference = $this->required($request, 'external_reference', 190);
            $tenant = $actor['tenant'];
            $institution = (int) $context->institutionId;
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT r.status,r.payment_id,r.amount,p.status AS payment_status,p.currency_code FROM fin_refunds r INNER JOIN fin_payments p ON p.tenant_id=r.tenant_id AND p.institution_id=r.institution_id AND p.payment_id=r.payment_id WHERE r.tenant_id=? AND r.institution_id=? AND r.refund_id=? AND EXISTS (SELECT 1 FROM fin_payment_allocations fa WHERE fa.tenant_id=r.tenant_id AND fa.institution_id=r.institution_id AND fa.payment_id=r.payment_id) FOR UPDATE');
            $q->execute([$tenant, $institution, $id]);
            $refund = $q->fetch(PDO::FETCH_ASSOC);
            if (!$refund || $refund['status'] !== 'approved' || $refund['payment_status'] !== 'posted') throw new \InvalidArgumentException('Only approved refunds against posted payments can be processed.');
            $q = $this->db->prepare('SELECT COALESCE(SUM(amount),0.00) FROM fin_refunds WHERE tenant_id=? AND institution_id=? AND payment_id=? AND status=\'processed\'');
            $q->execute([$tenant, $institution, (int) $refund['payment_id']]);
            if ($this->cents((string) $q->fetchColumn()) + $this->cents((string) $refund['amount']) > $this->cents((string) $this->scalar('SELECT amount FROM fin_payments WHERE tenant_id=? AND institution_id=? AND payment_id=?', [$tenant, $institution, (int) $refund['payment_id']]))) {
                throw new \InvalidArgumentException('Processed refunds cannot exceed the original payment amount.');
            }
            $q = $this->db->prepare('UPDATE fin_refunds SET status=\'processed\',processed_by_user_id=?,processed_at=UTC_TIMESTAMP(6),external_reference=? WHERE tenant_id=? AND institution_id=? AND refund_id=? AND status=\'approved\'');
            $q->execute([$actor['id'], $reference, $tenant, $institution, $id]);
            if ($q->rowCount() !== 1) throw new \InvalidArgumentException('This refund was already processed.');
            $this->history($tenant, $institution, $id, $actor['id'], 'processed', 'approved', 'processed', null, $reference);
            \EducationERP\Core\Accounting\AccountingSourcePoster::record($this->db,$tenant,$institution,$actor['id'],'fee_refund',$id,gmdate('Y-m-d'),'Processed fee refund '.$reference,(string)$refund['amount'],(string)$refund['currency_code']);
            $this->db->commit();
        });
    }

    private function scope(Request $request, string $permission): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->queryId($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, $permission, $context)) return Response::html('You do not have permission to perform this refund operation.', 403);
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
            error_log('Admission refund workflow failed: ' . $exception->getMessage());
            return $this->error($context, 'The refund operation could not be completed. Verify the refund state and transaction reference.', 409);
        }
        return Response::redirect('/admissions/refunds?institution_id=' . $context->institutionId);
    }

    private function history(int $tenant, int $institution, int $id, int $actor, string $event, ?string $old, string $new, ?string $comments, ?string $reference): void
    {
        $q = $this->db->prepare('INSERT INTO fin_refund_history (tenant_id,institution_id,refund_id,actor_user_id,event_key,old_status,new_status,comments,external_reference) VALUES (?,?,?,?,?,?,?,?,?)');
        $q->execute([$tenant, $institution, $id, $actor, $event, $old, $new, $comments, $reference]);
    }

    private function rows(string $sql, array $params): array
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scalar(string $sql, array $params): mixed
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchColumn();
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function actionForm(TenantContext $context, string $action, int $id, string $decision, string $label): string
    {
        return '<form method="post" action="' . $action . '">' . $this->hidden($context) . '<input type="hidden" name="refund_id" value="' . $id . '"><input type="hidden" name="decision" value="' . $decision . '"><label>Decision notes<input name="decision_notes" maxlength="2000"></label><button>' . $label . '</button></form>';
    }

    private function page(string $body, TenantContext $context): Response
    {
        $institution = (int) $context->institutionId;
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admission refunds</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,textarea{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/finance?institution_id=' . $institution . '">Admission finance</a><a href="/admissions/refunds?institution_id=' . $institution . '">Refunds</a></nav>' . $body . '</main></body></html>';
        return Response::html($html);
    }

    private function error(TenantContext $context, string $message, int $status): Response
    {
        return Response::html('<h1>Unable to complete refund operation</h1><p>' . $this->e($message) . '</p><a href="/admissions/refunds?institution_id=' . (int) $context->institutionId . '">Return to refunds</a>', $status);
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

    private function moneyInput(Request $request, string $key): string
    {
        $value = trim($this->input($request, $key));
        if (!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/', $value)) throw new \InvalidArgumentException('Enter a valid amount with up to two decimal places.');
        preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $parts);
        return $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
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

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
