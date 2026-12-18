<?php
declare(strict_types=1);
namespace EducationERP\Core\Canteen;

use EducationERP\Core\Accounting\AccountingSourcePoster;
use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use InvalidArgumentException;
use PDO;
use Throwable;

final class CanteenRefundController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r): Response
    {
        $scope = $this->scope($r, 'canteen.refund.view');
        if ($scope instanceof Response) return $scope;
        [$u, $c] = $scope;
        $t = $u->tenantId; $i = (int) $c->institutionId;
        $payments = $this->rows("SELECT p.payment_id,p.payment_number,a.allocated_amount,p.currency_code,o.order_number,
            COALESCE((SELECT SUM(x.amount) FROM fin_refunds x WHERE x.tenant_id=p.tenant_id AND x.institution_id=p.institution_id AND x.payment_id=p.payment_id AND x.status IN ('requested','approved','processed')),0.00) reserved
            FROM fin_payments p INNER JOIN can_order_payment_allocations a ON a.tenant_id=p.tenant_id AND a.institution_id=p.institution_id AND a.payment_id=p.payment_id
            INNER JOIN can_orders o ON o.tenant_id=a.tenant_id AND o.institution_id=a.institution_id AND o.order_id=a.order_id
            WHERE p.tenant_id=? AND p.institution_id=? AND p.status='posted' ORDER BY p.paid_at DESC LIMIT 300", [$t,$i]);
        $refunds = $this->rows("SELECT r.refund_id,r.refund_number,r.amount,r.reason,r.status,r.requested_at,r.processed_at,r.external_reference,
            p.payment_number,p.currency_code,o.order_number FROM fin_refunds r
            INNER JOIN fin_payments p ON p.tenant_id=r.tenant_id AND p.institution_id=r.institution_id AND p.payment_id=r.payment_id
            INNER JOIN can_order_payment_allocations a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.payment_id=r.payment_id
            INNER JOIN can_orders o ON o.tenant_id=a.tenant_id AND o.institution_id=a.institution_id AND o.order_id=a.order_id
            WHERE r.tenant_id=? AND r.institution_id=? ORDER BY r.requested_at DESC LIMIT 300", [$t,$i]);
        $historyRows = $this->rows("SELECT h.refund_id,h.event_key,h.old_status,h.new_status,h.comments,h.external_reference,h.created_at,u.username
            FROM fin_refund_history h INNER JOIN auth_users u ON u.tenant_id=h.tenant_id AND u.user_id=h.actor_user_id
            INNER JOIN fin_refunds r ON r.tenant_id=h.tenant_id AND r.institution_id=h.institution_id AND r.refund_id=h.refund_id
            INNER JOIN can_order_payment_allocations a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.payment_id=r.payment_id
            WHERE h.tenant_id=? AND h.institution_id=? ORDER BY h.created_at DESC LIMIT 1000", [$t,$i]);
        $history=[]; foreach($historyRows as $event) $history[(int)$event['refund_id']][]=$event;
        $html='<h1>Canteen refunds</h1><p>Refunds are restricted to posted canteen order payments. Requests require approval; mark processed only after funds have actually been returned.</p>';
        if($this->allows($u,$c,'canteen.refund.request')){
            $html.='<h2>Request refund</h2><form method="post" action="/canteen/refunds/request">'.$this->hidden($c).'<label>Payment<select name="payment_id" required><option value="">Select payment</option>';
            foreach($payments as $p){$available=$this->cents((string)$p['allocated_amount'])-$this->cents((string)$p['reserved']);if($available<1)continue;$html.='<option value="'.(int)$p['payment_id'].'">'.$this->e($p['payment_number'].' / '.$p['order_number'].' / '.$p['currency_code'].' '.$this->money($available)).'</option>';}
            $html.='</select></label><label>Amount<input name="amount" type="number" min="0.01" step="0.01" required></label><label>Reason<textarea name="reason" maxlength="2000" required></textarea></label><button>Submit refund request</button></form>';
        }
        $html.='<h2>Refund register</h2><table><tr><th>Refund</th><th>Payment / order</th><th>Amount</th><th>Reason</th><th>Status</th><th>Actions</th><th>History</th></tr>';
        foreach($refunds as $f){$id=(int)$f['refund_id'];$html.='<tr><td>'.$this->e($f['refund_number']).'</td><td>'.$this->e($f['payment_number'].' / '.$f['order_number']).'</td><td>'.$this->e($f['currency_code'].' '.$f['amount']).'</td><td>'.$this->e($f['reason']).'</td><td>'.$this->e($f['status']).'</td><td>';
            if($f['status']==='requested'&&$this->allows($u,$c,'canteen.refund.approve'))$html.=$this->decisionForm($c,$id,'approved','Approve').$this->decisionForm($c,$id,'rejected','Reject');
            if($f['status']==='approved'&&$this->allows($u,$c,'canteen.refund.process'))$html.='<form method="post" action="/canteen/refunds/process">'.$this->hidden($c).'<input type="hidden" name="refund_id" value="'.$id.'"><label>Refund transaction reference<input name="external_reference" maxlength="190" required></label><button>Mark processed</button></form>';
            $html.='</td><td><details><summary>History</summary>';foreach($history[$id]??[] as $h)$html.='<p><strong>'.$this->e($h['event_key']).'</strong> — '.$this->e($h['username']).' — '.$this->e($h['created_at']).'<br>'.$this->e((string)($h['old_status']??'new').' → '.$h['new_status']).($h['comments']?'<br>'.$this->e($h['comments']):'').($h['external_reference']?'<br>Reference: '.$this->e($h['external_reference']):'').'</p>';$html.='</details></td></tr>';
        }
        if(!$refunds)$html.='<tr><td colspan="7">No canteen refunds yet.</td></tr>';
        $html.='</table><p><a href="/canteen?institution_id='.$i.'">Back to canteen</a></p>';
        return $this->page($html,$c);
    }

    public function request(Request $r): Response
    {
        return $this->mutate($r,'canteen.refund.request',function($u,$c)use($r):void{
            $paymentId=$this->positiveInt($r,'payment_id');$amount=$this->moneyInput($this->input($r,'amount'));if($this->cents($amount)<1)throw new InvalidArgumentException('Refund amount must be greater than zero.');$reason=$this->required($r,'reason',2000);
            $t=$u->tenantId;$i=(int)$c->institutionId;$this->db->beginTransaction();
            $p=$this->one("SELECT p.amount,p.status,a.allocated_amount FROM fin_payments p INNER JOIN can_order_payment_allocations a ON a.tenant_id=p.tenant_id AND a.institution_id=p.institution_id AND a.payment_id=p.payment_id WHERE p.tenant_id=? AND p.institution_id=? AND p.payment_id=? FOR UPDATE",[$t,$i,$paymentId]);
            if(!$p||$p['status']!=='posted')throw new InvalidArgumentException('Select a posted canteen order payment in this institution.');
            $reserved=$this->scalar("SELECT COALESCE(SUM(amount),0.00) FROM fin_refunds WHERE tenant_id=? AND institution_id=? AND payment_id=? AND status IN ('requested','approved','processed')",[$t,$i,$paymentId]);
            if($this->cents($amount)+$this->cents((string)$reserved)>$this->cents((string)$p['allocated_amount']))throw new InvalidArgumentException('Refund exceeds the remaining refundable canteen payment balance.');
            $q=$this->db->prepare("INSERT INTO fin_refunds(tenant_id,institution_id,payment_id,refund_number,amount,reason,status,requested_by_user_id) VALUES(?,?,?,?,?,?,'requested',?)");
            $q->execute([$t,$i,$paymentId,'TMP-'.bin2hex(random_bytes(12)),$amount,$reason,$u->userId]);$id=(int)$this->db->lastInsertId();
            $q=$this->db->prepare('UPDATE fin_refunds SET refund_number=? WHERE tenant_id=? AND institution_id=? AND refund_id=?');$q->execute(['CANREF-'.gmdate('Y').'-'.str_pad((string)$id,7,'0',STR_PAD_LEFT),$t,$i,$id]);
            $this->history($t,$i,$id,$u->userId,'requested',null,'requested',$reason,null);$this->db->commit();
        });
    }

    public function decision(Request $r): Response
    {
        return $this->mutate($r,'canteen.refund.approve',function($u,$c)use($r):void{
            $id=$this->positiveInt($r,'refund_id');$decision=$this->input($r,'decision');if(!in_array($decision,['approved','rejected'],true))throw new InvalidArgumentException('Choose approve or reject.');
            $notes=$this->optional($r,'decision_notes',2000);$t=$u->tenantId;$i=(int)$c->institutionId;$this->db->beginTransaction();
            $f=$this->one('SELECT r.status FROM fin_refunds r INNER JOIN can_order_payment_allocations a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.payment_id=r.payment_id WHERE r.tenant_id=? AND r.institution_id=? AND r.refund_id=? FOR UPDATE',[$t,$i,$id]);
            if(!$f||$f['status']!=='requested')throw new InvalidArgumentException('Only requested canteen refunds can be decided.');
            $q=$this->db->prepare("UPDATE fin_refunds SET status=?,approved_by_user_id=?,decision_notes=? WHERE tenant_id=? AND institution_id=? AND refund_id=? AND status='requested'");$q->execute([$decision,$u->userId,$notes,$t,$i,$id]);
            if($q->rowCount()!==1)throw new InvalidArgumentException('Refund decision was already recorded.');
            $this->history($t,$i,$id,$u->userId,$decision,'requested',$decision,$notes,null);$this->db->commit();
        });
    }

    public function process(Request $r): Response
    {
        return $this->mutate($r,'canteen.refund.process',function($u,$c)use($r):void{
            $id=$this->positiveInt($r,'refund_id');$reference=$this->required($r,'external_reference',190);$t=$u->tenantId;$i=(int)$c->institutionId;$this->db->beginTransaction();
            $candidate=$this->one('SELECT r.payment_id FROM fin_refunds r INNER JOIN can_order_payment_allocations a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.payment_id=r.payment_id WHERE r.tenant_id=? AND r.institution_id=? AND r.refund_id=?',[$t,$i,$id]);
            if(!$candidate)throw new InvalidArgumentException('Canteen refund not found in this institution.');
            $paymentId=(int)$candidate['payment_id'];
            $p=$this->one('SELECT status,currency_code FROM fin_payments WHERE tenant_id=? AND institution_id=? AND payment_id=? FOR UPDATE',[$t,$i,$paymentId]);
            $f=$this->one('SELECT r.status,r.amount,r.payment_id FROM fin_refunds r INNER JOIN can_order_payment_allocations a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.payment_id=r.payment_id WHERE r.tenant_id=? AND r.institution_id=? AND r.refund_id=? FOR UPDATE',[$t,$i,$id]);
            if(!$p||!$f||$f['status']!=='approved'||$p['status']!=='posted'||$p['currency_code']!=='INR')throw new InvalidArgumentException('Only approved refunds against posted INR canteen payments can be processed.');
            $allocated=$this->scalar('SELECT allocated_amount FROM can_order_payment_allocations WHERE tenant_id=? AND institution_id=? AND payment_id=?',[$t,$i,$paymentId]);
            $processed=$this->scalar("SELECT COALESCE(SUM(amount),0.00) FROM fin_refunds WHERE tenant_id=? AND institution_id=? AND payment_id=? AND status='processed'",[$t,$i,$paymentId]);
            if($this->cents((string)$processed)+$this->cents((string)$f['amount'])>$this->cents((string)$allocated))throw new InvalidArgumentException('Processed refunds exceed the original canteen payment allocation.');
            $q=$this->db->prepare("UPDATE fin_refunds SET status='processed',processed_by_user_id=?,processed_at=UTC_TIMESTAMP(6),external_reference=? WHERE tenant_id=? AND institution_id=? AND refund_id=? AND status='approved'");$q->execute([$u->userId,$reference,$t,$i,$id]);
            if($q->rowCount()!==1)throw new InvalidArgumentException('This refund was already processed.');
            $this->history($t,$i,$id,$u->userId,'processed','approved','processed',null,$reference);
            AccountingSourcePoster::record($this->db,$t,$i,$u->userId,'canteen_refund',$id,gmdate('Y-m-d'),'Processed canteen refund '.$reference,(string)$f['amount'],'INR');
            $q=$this->db->prepare('INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)');$q->execute([$t,$i,$u->userId,'canteen.refund.processed','canteen','fin_refunds',(string)$id]);
            $this->db->commit();
        });
    }

    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->queryId($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to perform this canteen refund operation.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function mutate(Request $r,string $permission,callable $action):Response
    {
        if(!CsrfTokenManager::isValid($this->input($r,'csrf_token')))return Response::html('Invalid session token.',419);$s=$this->scope($r,$permission);if($s instanceof Response)return $s;[$u,$c]=$s;
        try{$action($u,$c);}catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return $this->error($c,$e->getMessage(),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Canteen refund workflow failed: '.$e->getMessage());return $this->error($c,'The refund operation could not be completed. Verify its state and transaction reference.',409);}
        return Response::redirect('/canteen/refunds?institution_id='.(int)$c->institutionId);
    }
    private function history(int $t,int $i,int $id,int $actor,string $event,?string $old,string $new,?string $notes,?string $reference):void
    {$q=$this->db->prepare('INSERT INTO fin_refund_history(tenant_id,institution_id,refund_id,actor_user_id,event_key,old_status,new_status,comments,external_reference) VALUES(?,?,?,?,?,?,?,?,?)');$q->execute([$t,$i,$id,$actor,$event,$old,$new,$notes,$reference]);}
    private function rows(string $sql,array $p):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function scalar(string $sql,array $p):mixed{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchColumn();}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function decisionForm(TenantContext $c,int $id,string $decision,string $label):string{return '<form method="post" action="/canteen/refunds/decision">'.$this->hidden($c).'<input type="hidden" name="refund_id" value="'.$id.'"><input type="hidden" name="decision" value="'.$decision.'"><label>Decision notes<input name="decision_notes" maxlength="2000"></label><button>'.$label.'</button></form>';}
    private function error(TenantContext $c,string $message,int $status):Response{return Response::html('<h1>Unable to complete canteen refund operation</h1><p>'.$this->e($message).'</p><a href="/canteen/refunds?institution_id='.(int)$c->institutionId.'">Return to canteen refunds</a>',$status);}
    private function positiveInt(Request $r,string $k):int{$v=$r->input($k,'');return is_scalar($v)&&ctype_digit((string)$v)&&(int)$v>0?(int)$v:throw new InvalidArgumentException('Select a valid record.');}
    private function queryId(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('Complete all required fields within the allowed length.');return $v;}
    private function optional(Request $r,string $k,int $max):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('A field exceeds its allowed length.');return $v===''?null:$v;}
    private function moneyInput(string $v):string{$v=trim($v);if(!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/D',$v))throw new InvalidArgumentException('Enter a valid amount with up to two decimal places.');[$w,$f]=array_pad(explode('.',$v,2),2,'');return $w.'.'.str_pad($f,2,'0');}
    private function cents(string $v):int{if(!preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/D',$v,$m))throw new InvalidArgumentException('A stored financial amount is invalid.');return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');}
    private function money(int $c):string{return intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Canteen refunds</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/canteen?institution_id='.(int)$c->institutionId.'">Canteen</a></p>'.$body.'</main></body></html>');}
}
