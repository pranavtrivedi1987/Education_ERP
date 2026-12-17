<?php

declare(strict_types=1);

namespace EducationERP\Core\Finance;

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

final class StudentFinanceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'student.finance.view');
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $this->seedPaymentMethods($tenant,$institution);
        $enrollments=$this->rows(
            "SELECT e.enrollment_id,e.enrollment_number,e.academic_year_id,e.offering_id,e.status,
                    s.student_number,s.first_name,s.last_name,o.offering_name,y.year_name
             FROM stu_student_enrollments e
             INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id
             INNER JOIN acad_academic_offerings o ON o.tenant_id=e.tenant_id AND o.institution_id=e.institution_id AND o.academic_year_id=e.academic_year_id AND o.offering_id=e.offering_id
             INNER JOIN acad_academic_years y ON y.tenant_id=e.tenant_id AND y.institution_id=e.institution_id AND y.academic_year_id=e.academic_year_id
             WHERE e.tenant_id=? AND e.institution_id=? AND e.status='active' AND s.deleted_at IS NULL
             ORDER BY s.first_name,s.last_name,s.student_number LIMIT 500",[$tenant,$institution]);
        $body='<h1>Student fee management</h1><p>Issue recurring or one-time fee demands to active enrollments, collect payments, and review balances.</p>'
            .'<p><a href="/admissions/finance?institution_id='.$institution.'">Fee structure configuration</a> · <a href="/admissions/finance/reports?institution_id='.$institution.'">Admission finance reports</a></p>'
            .'<section><h2>Active student enrollments</h2><table><tr><th>Student</th><th>Enrollment</th><th>Offering</th><th>Academic year</th><th>Fee balance</th><th>Action</th></tr>';
        foreach($enrollments as $e) {
            $balance=$this->one("SELECT COALESCE(SUM(d.net_amount),0)-COALESCE(SUM(paid.paid_amount),0) AS balance FROM fin_fee_demands d LEFT JOIN (SELECT pa.tenant_id,pa.institution_id,pa.fee_demand_id,SUM(pa.allocated_amount) AS paid_amount FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id AND p.status='posted' GROUP BY pa.tenant_id,pa.institution_id,pa.fee_demand_id) paid ON paid.tenant_id=d.tenant_id AND paid.institution_id=d.institution_id AND paid.fee_demand_id=d.fee_demand_id WHERE d.tenant_id=? AND d.institution_id=? AND d.enrollment_id=?",[$tenant,$institution,(int)$e['enrollment_id']]);
            $body.='<tr><td>'.$this->e($e['student_number'].' — '.$e['first_name'].' '.$e['last_name']).'</td><td>'.$this->e($e['enrollment_number']).'</td><td>'.$this->e($e['offering_name']).'</td><td>'.$this->e($e['year_name']).'</td><td>INR '.$this->e(number_format((float)($balance['balance']??0),2,'.','')).'</td><td><a href="/students/fees/enrollment?institution_id='.$institution.'&enrollment_id='.(int)$e['enrollment_id'].'">Manage fees</a></td></tr>';
        }
        if($enrollments===[]) $body.='<tr><td colspan="6">No active enrollments found.</td></tr>';
        $body.='</table></section>';
        return $this->page($body,$context);
    }

    public function enrollment(Request $request): Response
    {
        $scope=$this->scope($request,'student.finance.view');
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $id=$this->queryId($request,'enrollment_id');
        $enrollment=$this->one("SELECT e.*,s.student_number,s.first_name,s.last_name,o.offering_name,y.year_name FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id INNER JOIN acad_academic_offerings o ON o.tenant_id=e.tenant_id AND o.institution_id=e.institution_id AND o.academic_year_id=e.academic_year_id AND o.offering_id=e.offering_id INNER JOIN acad_academic_years y ON y.tenant_id=e.tenant_id AND y.institution_id=e.institution_id AND y.academic_year_id=e.academic_year_id WHERE e.tenant_id=? AND e.institution_id=? AND e.enrollment_id=? AND e.status='active'",[$tenant,$institution,$id]);
        if(!$enrollment) return Response::html('Active enrollment not found.',404);
        $body='<h1>Student fees — '.$this->e($enrollment['student_number'].' '.$enrollment['first_name'].' '.$enrollment['last_name']).'</h1><p>'.$this->e($enrollment['offering_name'].' · '.$enrollment['year_name']).'</p><p><a href="/students/fees?institution_id='.$institution.'">Back to student fees</a></p>';
        $demands=$this->rows("SELECT d.*,COALESCE((SELECT SUM(pa.allocated_amount) FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id AND p.status='posted'),0) AS paid_amount FROM fin_fee_demands d WHERE d.tenant_id=? AND d.institution_id=? AND d.enrollment_id=? ORDER BY d.demand_date DESC,d.fee_demand_id DESC",[$tenant,$institution,$id]);
        if($demands===[] && $this->allows($user,$context,'student.finance.demand')) {
            $structures=$this->rows("SELECT fee_structure_id,structure_name,currency_code FROM fin_fee_structures WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND status='active' AND (effective_from IS NULL OR effective_from<=UTC_DATE()) AND (effective_to IS NULL OR effective_to>=UTC_DATE()) ORDER BY structure_name",[$tenant,$institution,(int)$enrollment['academic_year_id'],(int)$enrollment['offering_id']]);
            $body.='<section><h2>Issue first fee demand</h2>';
            if($structures!==[]) {
                $body.='<form method="post" action="/students/fees/demand">'.$this->hidden($context).'<input type="hidden" name="enrollment_id" value="'.$id.'"><label>Fee structure<select name="fee_structure_id" required><option value="">Select structure</option>';
                foreach($structures as $s) $body.='<option value="'.(int)$s['fee_structure_id'].'">'.$this->e($s['structure_name'].' ('.$s['currency_code'].')').'</option>';
                $body.='</select></label><label>Due date<input type="date" name="due_date"></label><button>Issue fee demand</button></form>';
            } else $body.='<p>No active fee structure is configured for this enrollment’s offering and academic year.</p>';
            $body.='</section>';
        }
        $body.='<section><h2>Demands and collections</h2>';
        foreach($demands as $d) {
            $paid=(int)round((float)$d['paid_amount']*100); $net=(int)round((float)$d['net_amount']*100); $out=max(0,$net-$paid);
            $body.='<h3>'.$this->e($d['demand_number']).' — '.$this->e($d['status']).'</h3><p>Demanded INR '.$this->e($d['net_amount']).' · Paid INR '.$this->e(number_format($paid/100,2,'.','')).' · Outstanding INR '.$this->e(number_format($out/100,2,'.','')).' · Due '.$this->e((string)($d['due_date']??'—')).'</p>';
            if($out>0 && $this->allows($user,$context,'student.finance.collect')) {
                $methods=$this->rows("SELECT payment_method_id,method_name FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY method_name",[$tenant,$institution]);
                $body.='<form method="post" action="/students/fees/payment">'.$this->hidden($context).'<input type="hidden" name="fee_demand_id" value="'.(int)$d['fee_demand_id'].'"><label>Amount (INR)<input type="number" name="amount" min="0.01" max="'.number_format($out/100,2,'.','').'" step="0.01" required></label><label>Payment method<select name="payment_method_id" required>';
                foreach($methods as $m) $body.='<option value="'.(int)$m['payment_method_id'].'">'.$this->e($m['method_name']).'</option>';
                $body.='</select></label><label>Transaction / receipt reference<input name="reference" maxlength="190" required></label><label>Payer name<input name="payer_name" maxlength="190"></label><button>Record payment and issue receipt</button></form>';
            }
        }
        if($demands===[]) $body.='<p>No fee demands have been issued yet.</p>';
        $body.='</section>';
        return $this->page($body,$context);
    }

    public function createDemand(Request $request): Response
    {
        if(!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'student.finance.demand'); if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        try {
            $enrollmentId=$this->inputId($request,'enrollment_id'); $structureId=$this->inputId($request,'fee_structure_id');
            if($enrollmentId<1||$structureId<1) throw new \InvalidArgumentException('Select a valid enrollment and fee structure.');
            $due=$this->date($request,'due_date');
            $this->db->beginTransaction();
            $e=$this->one("SELECT enrollment_id,academic_year_id,offering_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND status='active' FOR UPDATE",[$tenant,$institution,$enrollmentId]);
            if(!$e) throw new \InvalidArgumentException('Active enrollment not found.');
            $s=$this->one("SELECT fee_structure_id,currency_code FROM fin_fee_structures WHERE tenant_id=? AND institution_id=? AND fee_structure_id=? AND academic_year_id=? AND offering_id=? AND status='active' AND (effective_from IS NULL OR effective_from<=UTC_DATE()) AND (effective_to IS NULL OR effective_to>=UTC_DATE())",[$tenant,$institution,$structureId,(int)$e['academic_year_id'],(int)$e['offering_id']]);
            if(!$s) throw new \InvalidArgumentException('The selected fee structure is not active for this enrollment.');
            $exists=$this->one("SELECT fee_demand_id FROM fin_fee_demands WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND fee_structure_id=? AND status<>'cancelled' LIMIT 1",[$tenant,$institution,$enrollmentId,$structureId]);
            if($exists) throw new \InvalidArgumentException('A demand for this fee structure already exists for this enrollment.');
            $items=$this->rows("SELECT i.fee_category_id,i.item_name,i.amount FROM fin_fee_structure_items i INNER JOIN fin_fee_categories c ON c.tenant_id=i.tenant_id AND c.institution_id=i.institution_id AND c.fee_category_id=i.fee_category_id AND c.is_active=1 WHERE i.tenant_id=? AND i.institution_id=? AND i.fee_structure_id=? AND i.is_mandatory=1 ORDER BY i.sort_order,i.fee_structure_item_id",[$tenant,$institution,$structureId]);
            if($items===[]) throw new \InvalidArgumentException('The fee structure has no active mandatory fee items.');
            $total=0; foreach($items as $item) $total+=(int)round((float)$item['amount']*100);
            $number='STF-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $q=$this->db->prepare("INSERT INTO fin_fee_demands (tenant_id,institution_id,fee_structure_id,enrollment_id,demand_number,demand_date,due_date,currency_code,gross_amount,concession_amount,net_amount,status,created_by_user_id) VALUES (?,?,?,?,?,UTC_DATE(),?,?,?,0,?,'issued',?)");
            $money=number_format($total/100,2,'.',''); $q->execute([$tenant,$institution,$structureId,$enrollmentId,$number,$due,$s['currency_code'],$money,$money,$user->userId]);
            $demandId=(int)$this->db->lastInsertId();
            $insert=$this->db->prepare("INSERT INTO fin_fee_demand_items (tenant_id,institution_id,fee_demand_id,fee_category_id,item_description,quantity,unit_amount,line_amount) VALUES (?,?,?,?,?,1,?,?)");
            foreach($items as $item) $insert->execute([$tenant,$institution,$demandId,(int)$item['fee_category_id'],$item['item_name'],$item['amount'],$item['amount']]);
            $this->audit($request,$tenant,$institution,$user->userId,'student_fee.demand.issued','fin_fee_demands',$demandId,['demand_number'=>$number,'enrollment_id'=>$enrollmentId,'net_amount'=>$money]);
            $this->db->commit();
            return Response::redirect('/students/fees/enrollment?institution_id='.$institution.'&enrollment_id='.$enrollmentId);
        } catch(\InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch(Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log('Student fee demand failed: '.$e->getMessage()); return Response::html('Unable to issue this fee demand.',409); }
    }

    public function recordPayment(Request $request): Response
    {
        if(!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'student.finance.collect'); if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        try {
            $demandId=$this->inputId($request,'fee_demand_id'); $methodId=$this->inputId($request,'payment_method_id');
            $amount=$this->money($this->required($request,'amount',20)); $reference=$this->required($request,'reference',190);
            $payer=$this->optional($request,'payer_name',190);
            $this->db->beginTransaction();
            $d=$this->one("SELECT fee_demand_id,enrollment_id,net_amount,currency_code FROM fin_fee_demands WHERE tenant_id=? AND institution_id=? AND fee_demand_id=? AND enrollment_id IS NOT NULL AND status IN ('issued','partially_paid','overdue') FOR UPDATE",[$tenant,$institution,$demandId]);
            if(!$d) throw new \InvalidArgumentException('Open student fee demand not found.');
            $method=$this->one("SELECT payment_method_id,method_name FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND payment_method_id=? AND is_active=1",[$tenant,$institution,$methodId]);
            if(!$method) throw new \InvalidArgumentException('Select an active payment method.');
            $paid=$this->one("SELECT COALESCE(SUM(pa.allocated_amount),0) AS total FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=? AND pa.institution_id=? AND pa.fee_demand_id=? AND p.status='posted'",[$tenant,$institution,$demandId]);
            $out=max(0,(int)round((float)$d['net_amount']*100)-(int)round((float)$paid['total']*100));
            $cents=(int)round((float)$amount*100); if($cents<1||$cents>$out) throw new \InvalidArgumentException('Payment must be greater than zero and cannot exceed the outstanding balance.');
            $paymentNumber='STP-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $q=$this->db->prepare("INSERT INTO fin_payments (tenant_id,institution_id,payment_method_id,payment_number,external_transaction_reference,amount,currency_code,status,paid_at,received_by_user_id,payer_name,notes) VALUES (?,?,?,?,?,?,?,'posted',UTC_TIMESTAMP(6),?,?,?)");
            $q->execute([$tenant,$institution,$methodId,$paymentNumber,$reference,$amount,$d['currency_code'],$user->userId,$payer,'Student fee collection']);
            $paymentId=(int)$this->db->lastInsertId();
            $q=$this->db->prepare("INSERT INTO fin_payment_allocations (tenant_id,institution_id,payment_id,fee_demand_id,allocated_amount) VALUES (?,?,?,?,?)");
            $q->execute([$tenant,$institution,$paymentId,$demandId,$amount]);
            $receiptNumber='STR-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
            $q=$this->db->prepare("INSERT INTO fin_receipts (tenant_id,institution_id,payment_id,receipt_number,issued_by_user_id) VALUES (?,?,?,?,?)");
            $q->execute([$tenant,$institution,$paymentId,$receiptNumber,$user->userId]);
            $newPaid=(int)round((float)$paid['total']*100)+$cents;
            $status=$newPaid >= (int)round((float)$d['net_amount']*100) ? 'paid' : 'partially_paid';
            $q=$this->db->prepare("UPDATE fin_fee_demands SET status=? WHERE tenant_id=? AND institution_id=? AND fee_demand_id=?");
            $q->execute([$status,$tenant,$institution,$demandId]);
            $this->audit($request,$tenant,$institution,$user->userId,'student_fee.payment.posted','fin_payments',$paymentId,['payment_number'=>$paymentNumber,'receipt_number'=>$receiptNumber,'fee_demand_id'=>$demandId,'amount'=>$amount]);
            \\EducationERP\\Core\\Accounting\\AccountingSourcePoster::record($this->db,$tenant,$institution,$user->userId,'student_fee_collection',$paymentId,gmdate('Y-m-d'), 'Student fee collection '.$paymentNumber, number_format($cents/100,2,'.',''), (string)$d['currency_code']);
            $this->db->commit();
            return Response::redirect('/students/fees/enrollment?institution_id='.$institution.'&enrollment_id='.(int)$d['enrollment_id']);
        } catch(\InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch(Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log('Student fee payment failed: '.$e->getMessage()); return Response::html('Unable to record payment. Check the transaction reference and outstanding balance.',409); }
    }

    private function scope(Request $request,string $permission): array|Response {
        $user=(new AuthenticationGuard($this->db))->user(); if(!$user)return Response::redirect('/login');
        $institution=$this->queryId($request,'institution_id'); if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission or the admissions module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function seedPaymentMethods(int $tenant,int $institution):void {
        $q=$this->db->prepare('SELECT COUNT(*) FROM fin_payment_methods WHERE tenant_id=? AND institution_id=?');$q->execute([$tenant,$institution]);
        if((int)$q->fetchColumn()===0){$q=$this->db->prepare('INSERT IGNORE INTO fin_payment_methods (tenant_id,institution_id,method_code,method_name,requires_reference,is_active) VALUES (?,?,?,?,1,1)');foreach([['CASH','Cash'],['BANK','Bank transfer'],['CHEQUE','Cheque'],['CARD','Card'],['UPI','UPI']] as $m)$q->execute([$tenant,$institution,$m[0],$m[1]]);}
    }
    private function audit(Request $r,int $t,int $i,int $u,string $event,string $entity,int $id,array $data):void {
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'admissions',$entity,(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{return $this->rows($sql,$p)[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;$html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student fees</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/students">Students</a><a href="/students/fees?institution_id='.$i.'">Student fees</a><a href="/admissions/finance?institution_id='.$i.'">Fee setup</a></nav>'.$body.'</main></body></html>';return Response::html($html);}
    private function queryId(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function inputId(Request $r,string $k):int{$v=$r->input($k,'');return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?(string)$v:'';}
    private function required(Request $r,string $k,int $max):string{$v=trim($this->input($r,$k));if($v===''||mb_strlen($v)>$max)throw new \InvalidArgumentException('Complete all required fields.');return $v;}
    private function optional(Request $r,string $k,int $max):?string{$v=trim($this->input($r,$k));if(mb_strlen($v)>$max)throw new \InvalidArgumentException('A field exceeds its allowed length.');return $v===''?null:$v;}
    private function money(string $v):string{if(!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/',$v))throw new \InvalidArgumentException('Enter a valid amount.');return number_format((float)$v,2,'.','');}
    private function date(Request $r,string $k):?string{$v=trim($this->input($r,$k));if($v==='')return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$d||$d->format('Y-m-d')!==$v)throw new \InvalidArgumentException('Enter a valid due date.');return $v;}
    private function csrf(Request $r):bool{$t=$r->input('_csrf');return is_string($t)&&CsrfTokenManager::isValid($t);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
