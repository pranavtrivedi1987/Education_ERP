<?php

declare(strict_types=1);

namespace EducationERP\Core\Transport;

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

final class TransportFinanceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'transport.fees.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId; $institution = (int) $context->institutionId;
        $this->seedPaymentMethods($tenant, $institution);
        $plans = $this->rows("SELECT * FROM trn_transport_fee_plans WHERE tenant_id=? AND institution_id=? ORDER BY status,plan_name", [$tenant,$institution]);
        $allocations = $this->rows("SELECT a.allocation_id,a.start_date,a.end_date,a.status,s.student_number,s.first_name,s.last_name,e.enrollment_number,r.route_name,st.stop_name FROM trn_student_allocations a INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id INNER JOIN stu_student_enrollments e ON e.tenant_id=a.tenant_id AND e.institution_id=a.institution_id AND e.enrollment_id=a.enrollment_id INNER JOIN trn_routes r ON r.tenant_id=a.tenant_id AND r.institution_id=a.institution_id AND r.route_id=a.route_id INNER JOIN trn_route_stops st ON st.tenant_id=a.tenant_id AND st.institution_id=a.institution_id AND st.route_id=a.route_id AND st.route_stop_id=a.route_stop_id WHERE a.tenant_id=? AND a.institution_id=? AND a.status='active' AND e.status='active' ORDER BY s.first_name,s.last_name,s.student_number LIMIT 500", [$tenant,$institution]);
        $demands = $this->rows("SELECT d.*,s.student_number,s.first_name,s.last_name,p.plan_name,COALESCE(SUM(CASE WHEN fp.status='posted' THEN pa.allocated_amount ELSE 0 END),0) AS paid_amount,GROUP_CONCAT(DISTINCT fr.receipt_number ORDER BY fr.issued_at SEPARATOR ', ') AS receipt_numbers FROM trn_transport_fee_demands d INNER JOIN trn_student_allocations a ON a.tenant_id=d.tenant_id AND a.institution_id=d.institution_id AND a.allocation_id=d.allocation_id INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id INNER JOIN trn_transport_fee_plans p ON p.tenant_id=d.tenant_id AND p.institution_id=d.institution_id AND p.fee_plan_id=d.fee_plan_id LEFT JOIN trn_transport_fee_payment_allocations pa ON pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id LEFT JOIN fin_payments fp ON fp.tenant_id=pa.tenant_id AND fp.institution_id=pa.institution_id AND fp.payment_id=pa.payment_id LEFT JOIN fin_receipts fr ON fr.tenant_id=fp.tenant_id AND fr.institution_id=fp.institution_id AND fr.payment_id=fp.payment_id WHERE d.tenant_id=? AND d.institution_id=? AND d.status<>'cancelled' GROUP BY d.fee_demand_id,s.student_number,s.first_name,s.last_name,p.plan_name ORDER BY d.due_date DESC,d.fee_demand_id DESC LIMIT 500", [$tenant,$institution]);
        $body = '<h1>Transport fees</h1><p>Configure transport fee plans, issue demands against active student allocations, and record collections with shared ERP receipts.</p><p><a href="/transport/allocations?institution_id='.$institution.'">Student allocations</a> · <a href="/students/fees?institution_id='.$institution.'">Academic student fees</a></p>';
        if ($this->allows($user,$context,'transport.fees.manage')) {
            $body .= '<section><h2>Create fee plan</h2><form method="post" action="/transport/fees/plans/create">'.$this->hidden($context).'<label>Plan code<input name="plan_code" maxlength="40" required></label><label>Plan name<input name="plan_name" maxlength="150" required></label><label>Billing cycle<select name="billing_cycle" required><option value="monthly">Monthly</option><option value="term">Term</option><option value="annual">Annual</option><option value="one_time">One-time</option></select></label><label>Amount (INR)<input type="number" name="amount" min="0.01" step="0.01" required></label><label>Effective from<input type="date" name="effective_from"></label><label>Effective to<input type="date" name="effective_to"></label><label>Notes<input name="notes" maxlength="500"></label><button>Create plan</button></form><h3>Fee plans</h3><table><tr><th>Plan</th><th>Cycle</th><th>Amount</th><th>Effective</th><th>Status</th></tr>';
            foreach ($plans as $p) $body .= '<tr><td>'.$this->e($p['plan_code'].' — '.$p['plan_name']).'</td><td>'.$this->e($p['billing_cycle']).'</td><td>'.$this->e($p['currency_code'].' '.$p['amount']).'</td><td>'.$this->e(($p['effective_from']??'—').' to '.($p['effective_to']??'—')).'</td><td>'.$this->e($p['status']).'</td></tr>';
            $body .= '</table></section>';
        }
        if ($this->allows($user,$context,'transport.fees.manage')) {
            $body .= '<section><h2>Issue transport demands</h2>';
            foreach ($allocations as $a) {
                $body .= '<form method="post" action="/transport/fees/demands/create">'.$this->hidden($context).'<input type="hidden" name="allocation_id" value="'.(int)$a['allocation_id'].'"><strong>'.$this->e($a['student_number'].' — '.$a['first_name'].' '.$a['last_name'].' · '.$a['route_name'].' / '.$a['stop_name']).'</strong><label>Fee plan<select name="fee_plan_id" required><option value="">Select plan</option>';
                foreach ($plans as $p) if ($p['status']==='active') $body .= '<option value="'.(int)$p['fee_plan_id'].'">'.$this->e($p['plan_name'].' ('.$p['billing_cycle'].' — '.$p['currency_code'].' '.$p['amount'].')').'</option>';
                $body .= '</select></label><label>Period start<input type="date" name="period_start" required></label><label>Period end<input type="date" name="period_end" required></label><label>Due date<input type="date" name="due_date" required></label><button>Issue demand</button></form>';
            }
            if ($allocations===[]) $body .= '<p>No active student transport allocations found.</p>';
            $body .= '</section>';
        }
        $body .= '<section><h2>Demands and collections</h2><table><tr><th>Student</th><th>Plan / period</th><th>Demand</th><th>Paid</th><th>Outstanding</th><th>Status</th><th>Receipts</th><th>Collect</th></tr>';
        $methods = $this->rows("SELECT payment_method_id,method_name FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY method_name",[$tenant,$institution]);
        foreach ($demands as $d) {
            $paid = (int) round((float)$d['paid_amount']*100); $amount=(int) round((float)$d['amount']*100); $out=max(0,$amount-$paid);
            $body .= '<tr><td>'.$this->e($d['student_number'].' — '.$d['first_name'].' '.$d['last_name']).'</td><td>'.$this->e($d['plan_name'].' · '.$d['period_start'].' to '.$d['period_end']).'</td><td>'.$this->e($d['currency_code'].' '.$d['amount']).'</td><td>'.$this->e(number_format($paid/100,2,'.','')).'</td><td>'.$this->e(number_format($out/100,2,'.','')).'</td><td>'.$this->e($d['status']).'</td><td>'.$this->e((string)($d['receipt_numbers']??'—')).'</td><td>';
            if ($out>0 && $this->allows($user,$context,'transport.fees.collect')) {
                $body .= '<form method="post" action="/transport/fees/payments">'.$this->hidden($context).'<input type="hidden" name="fee_demand_id" value="'.(int)$d['fee_demand_id'].'"><label>Amount<input type="number" name="amount" min="0.01" max="'.number_format($out/100,2,'.','').'" step="0.01" required></label><label>Method<select name="payment_method_id" required>';
                foreach ($methods as $m) $body .= '<option value="'.(int)$m['payment_method_id'].'">'.$this->e($m['method_name']).'</option>';
                $body .= '</select></label><label>Transaction / receipt reference<input name="reference" maxlength="190" required></label><label>Payer name<input name="payer_name" maxlength="190"></label><button>Collect and issue receipt</button></form>';
            } else $body .= '—';
            $body .= '</td></tr>';
        }
        if ($demands===[]) $body .= '<tr><td colspan="8">No transport demands yet.</td></tr>';
        $body .= '</table></section>';
        return $this->page($body,$context);
    }

    public function createPlan(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.fees.manage'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope; $t=$user->tenantId; $i=(int)$context->institutionId;
        try {
            $code=strtoupper($this->required($request,'plan_code',40)); $name=$this->required($request,'plan_name',150);
            $cycle=$this->input($request,'billing_cycle'); TransportFeePolicy::validateCycle($cycle);
            $amount=TransportFeePolicy::validateMoney($this->required($request,'amount',30));
            $from=$this->date($request,'effective_from'); $to=$this->date($request,'effective_to');
            if($from!==null&&$to!==null&&$to<$from)throw new \InvalidArgumentException('Effective end date must not precede the start date.');
            $notes=$this->optional($request,'notes',500);
            $this->db->beginTransaction();
            $q=$this->db->prepare("INSERT INTO trn_transport_fee_plans (tenant_id,institution_id,plan_code,plan_name,billing_cycle,amount,currency_code,effective_from,effective_to,status,notes,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,'INR',?,?,'active',?,?,?)");
            $q->execute([$t,$i,$code,$name,$cycle,$amount,$from,$to,$notes,$user->userId,$user->userId]);
            $id=(int)$this->db->lastInsertId(); $this->audit($request,$t,$i,$user->userId,'transport_fee.plan.created','trn_transport_fee_plans',$id,['plan_code'=>$code,'billing_cycle'=>$cycle,'amount'=>$amount]); $this->db->commit();
            return Response::redirect('/transport/fees?institution_id='.$i);
        } catch (\InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log('Transport fee plan failed: '.$e->getMessage()); return Response::html('Unable to create transport fee plan. The plan code may already exist.',409); }
    }

    public function createDemand(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.fees.manage'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope; $t=$user->tenantId; $i=(int)$context->institutionId;
        try {
            $allocationId=$this->inputId($request,'allocation_id'); $planId=$this->inputId($request,'fee_plan_id');
            $start=$this->required($request,'period_start',10); $end=$this->required($request,'period_end',10); $due=$this->required($request,'due_date',10);
            $plan=$this->one("SELECT * FROM trn_transport_fee_plans WHERE tenant_id=? AND institution_id=? AND fee_plan_id=? AND status='active' AND (effective_from IS NULL OR effective_from<=?) AND (effective_to IS NULL OR effective_to>=?)",[$t,$i,$planId,$start,$end]);
            if(!$plan)throw new \InvalidArgumentException('Select an active fee plan effective for this billing period.');
            TransportFeePolicy::validatePeriod($plan['billing_cycle'],$start,$end);
            $dueDate=\DateTimeImmutable::createFromFormat('!Y-m-d',$due);
            if(!$dueDate||$dueDate->format('Y-m-d')!==$due||$due<gmdate('Y-m-d'))throw new \InvalidArgumentException('Enter a valid due date that is not before today.');
            $this->db->beginTransaction();
            $allocation=$this->one("SELECT a.allocation_id FROM trn_student_allocations a INNER JOIN stu_student_enrollments e ON e.tenant_id=a.tenant_id AND e.institution_id=a.institution_id AND e.enrollment_id=a.enrollment_id WHERE a.tenant_id=? AND a.institution_id=? AND a.allocation_id=? AND a.status='active' AND e.status='active' AND a.start_date<=? AND (a.end_date IS NULL OR a.end_date>=?) FOR UPDATE",[$t,$i,$allocationId,$start,$end]);
            if(!$allocation)throw new \InvalidArgumentException('Active student transport allocation not found for the billing period.');
            $duplicate=$this->one("SELECT fee_demand_id FROM trn_transport_fee_demands WHERE tenant_id=? AND institution_id=? AND allocation_id=? AND fee_plan_id=? AND period_start=? AND period_end=? LIMIT 1",[$t,$i,$allocationId,$planId,$start,$end]);
            if($duplicate)throw new \InvalidArgumentException('A transport fee demand already exists for this allocation and period.');
            $number='TRN-FEE-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $q=$this->db->prepare("INSERT INTO trn_transport_fee_demands (tenant_id,institution_id,allocation_id,fee_plan_id,demand_number,period_start,period_end,demand_date,due_date,amount,currency_code,status,created_by_user_id) VALUES (?,?,?,?,?,?,?,UTC_DATE(),?,?,?,'issued',?)");
            $q->execute([$t,$i,$allocationId,$planId,$number,$start,$end,$due,$plan['amount'],$plan['currency_code'],$user->userId]);
            $id=(int)$this->db->lastInsertId(); $this->audit($request,$t,$i,$user->userId,'transport_fee.demand.issued','trn_transport_fee_demands',$id,['demand_number'=>$number,'allocation_id'=>$allocationId,'amount'=>$plan['amount'],'period_start'=>$start,'period_end'=>$end]);
            $this->db->commit();
            return Response::redirect('/transport/fees?institution_id='.$i);
        } catch (\InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log('Transport demand failed: '.$e->getMessage()); return Response::html('Unable to issue transport fee demand. A demand may already exist for this period.',409); }
    }

    public function recordPayment(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.fees.collect'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope; $t=$user->tenantId; $i=(int)$context->institutionId;
        try {
            $demandId=$this->inputId($request,'fee_demand_id'); $methodId=$this->inputId($request,'payment_method_id');
            $amount=TransportFeePolicy::validateMoney($this->required($request,'amount',30)); $reference=$this->required($request,'reference',190); $payer=$this->optional($request,'payer_name',190);
            $this->db->beginTransaction();
            $d=$this->one("SELECT fee_demand_id,amount,currency_code FROM trn_transport_fee_demands WHERE tenant_id=? AND institution_id=? AND fee_demand_id=? AND status IN ('issued','partially_paid','overdue') FOR UPDATE",[$t,$i,$demandId]);
            if(!$d)throw new \InvalidArgumentException('Open transport fee demand not found.');
            $method=$this->one("SELECT payment_method_id FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND payment_method_id=? AND is_active=1",[$t,$i,$methodId]);
            if(!$method)throw new \InvalidArgumentException('Select an active payment method.');
            $paid=$this->one("SELECT COALESCE(SUM(pa.allocated_amount),0) AS total FROM trn_transport_fee_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=? AND pa.institution_id=? AND pa.fee_demand_id=? AND p.status='posted'",[$t,$i,$demandId]);
            $outstanding=(int)round((float)$d['amount']*100)-(int)round((float)$paid['total']*100); $cents=(int)round((float)$amount*100);
            if($cents<1||$cents>$outstanding)throw new \InvalidArgumentException('Payment must be positive and cannot exceed the outstanding transport balance.');
            $paymentNumber='TRNP-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $q=$this->db->prepare("INSERT INTO fin_payments (tenant_id,institution_id,payment_method_id,payment_number,external_transaction_reference,amount,currency_code,status,paid_at,received_by_user_id,payer_name,notes) VALUES (?,?,?,?,?,?,?,'posted',UTC_TIMESTAMP(6),?,?,?)");
            $q->execute([$t,$i,$methodId,$paymentNumber,$reference,$amount,$d['currency_code'],$user->userId,$payer,'Transport fee collection']);
            $paymentId=(int)$this->db->lastInsertId();
            $q=$this->db->prepare("INSERT INTO trn_transport_fee_payment_allocations (tenant_id,institution_id,payment_id,fee_demand_id,allocated_amount) VALUES (?,?,?,?,?)");
            $q->execute([$t,$i,$paymentId,$demandId,$amount]);
            $receipt='TRNR-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $q=$this->db->prepare("INSERT INTO fin_receipts (tenant_id,institution_id,payment_id,receipt_number,issued_by_user_id) VALUES (?,?,?,?,?)");
            $q->execute([$t,$i,$paymentId,$receipt,$user->userId]);
            $newPaid=(int)round((float)$paid['total']*100)+$cents; $status=$newPaid >= (int)round((float)$d['amount']*100)?'paid':'partially_paid';
            $q=$this->db->prepare("UPDATE trn_transport_fee_demands SET status=? WHERE tenant_id=? AND institution_id=? AND fee_demand_id=?");
            $q->execute([$status,$t,$i,$demandId]);
            $this->audit($request,$t,$i,$user->userId,'transport_fee.payment.posted','fin_payments',$paymentId,['payment_number'=>$paymentNumber,'receipt_number'=>$receipt,'fee_demand_id'=>$demandId,'amount'=>$amount]);
            \\EducationERP\\Core\\Accounting\\AccountingSourcePoster::record($this->db,$t,$i,$user->userId,'transport_fee_collection',$paymentId,gmdate('Y-m-d'),'Transport fee collection '.$paymentNumber,number_format($cents/100,2,'.',''),(string)$d['currency_code']);
            $this->db->commit();
            return Response::redirect('/transport/fees?institution_id='.$i);
        } catch (\InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log('Transport payment failed: '.$e->getMessage()); return Response::html('Unable to record transport payment. Check the reference and outstanding balance.',409); }
    }

    private function scope(Request $request,string $permission): array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user(); if(!$user)return Response::redirect('/login');
        $institution=$this->queryId($request,'institution_id'); if($institution<1)return Response::html('Choose an institution first.',400);
        try { $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution); $authorization=new AuthorizationService($this->db); $allowed=$authorization->allows($user,$permission,$context); if($permission==='transport.fees.view') $allowed=$allowed||$authorization->allows($user,'transport.fees.manage',$context)||$authorization->allows($user,'transport.fees.collect',$context); if(!$allowed)return Response::html('You do not have permission for transport fees.',403); }
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function seedPaymentMethods(int $t,int $i):void
    {
        $q=$this->db->prepare('SELECT COUNT(*) FROM fin_payment_methods WHERE tenant_id=? AND institution_id=?');$q->execute([$t,$i]);
        if((int)$q->fetchColumn()===0){$q=$this->db->prepare('INSERT IGNORE INTO fin_payment_methods (tenant_id,institution_id,method_code,method_name,requires_reference,is_active) VALUES (?,?,?,?,1,1)');foreach([['CASH','Cash'],['BANK','Bank transfer'],['CHEQUE','Cheque'],['CARD','Card'],['UPI','UPI']] as $m)$q->execute([$t,$i,$m[0],$m[1]]);}
    }
    private function audit(Request $r,int $t,int $i,int $u,string $event,string $entity,int $id,array $data):void
    {
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'transport',$entity,(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{return $this->rows($sql,$p)[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response
    {
        $i=(int)$c->institutionId;$html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Transport fees</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.4rem 0}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.6rem .9rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/transport?institution_id='.$i.'">Transport</a><a href="/transport/allocations?institution_id='.$i.'">Student allocations</a><a href="/transport/fees?institution_id='.$i.'">Transport fees</a><a href="/transport/maintenance?institution_id='.$i.'">Maintenance & compliance</a><a href="/transport/reports?institution_id='.$i.'">Registers & reports</a></nav>'.$body.'</main></body></html>';
        return Response::html($html);
    }
    private function queryId(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function inputId(Request $r,string $k):int{$v=$r->input($k,'');return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?(string)$v:'';}
    private function required(Request $r,string $k,int $max):string{$v=trim($this->input($r,$k));if($v===''||mb_strlen($v)>$max)throw new \InvalidArgumentException('Complete all required fields.');return $v;}
    private function optional(Request $r,string $k,int $max):?string{$v=trim($this->input($r,$k));if(mb_strlen($v)>$max)throw new \InvalidArgumentException('A field exceeds its allowed length.');return $v===''?null:$v;}
    private function date(Request $r,string $k):?string{$v=trim($this->input($r,$k));if($v==='')return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$d||$d->format('Y-m-d')!==$v)throw new \InvalidArgumentException('Enter a valid date.');return $v;}
    private function csrf(Request $r):bool{$t=$r->input('_csrf');return is_string($t)&&CsrfTokenManager::isValid($t);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
