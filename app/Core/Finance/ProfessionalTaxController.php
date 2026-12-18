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
use InvalidArgumentException;
use PDO;
use Throwable;

final class ProfessionalTaxController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r): Response
    {
        $scope=$this->scope($r,'finance.professional_tax.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $deductions=$this->rows("SELECT d.*,COALESCE((SELECT SUM(a.allocated_amount) FROM fin_professional_tax_allocations a WHERE a.tenant_id=d.tenant_id AND a.institution_id=d.institution_id AND a.professional_tax_deduction_id=d.professional_tax_deduction_id),0) paid FROM fin_professional_tax_deductions d WHERE d.tenant_id=? AND d.institution_id=? ORDER BY d.wage_month DESC,d.member_name LIMIT 500",[$tenant,$institution]);
        $challans=$this->rows("SELECT c.*,COALESCE((SELECT SUM(a.allocated_amount) FROM fin_professional_tax_allocations a WHERE a.tenant_id=c.tenant_id AND a.institution_id=c.institution_id AND a.professional_tax_challan_id=c.professional_tax_challan_id),0) allocated FROM fin_professional_tax_challans c WHERE c.tenant_id=? AND c.institution_id=? ORDER BY c.wage_month DESC LIMIT 200",[$tenant,$institution]);
        $returns=$this->rows('SELECT * FROM fin_professional_tax_returns WHERE tenant_id=? AND institution_id=? ORDER BY wage_month DESC,state_code',[$tenant,$institution]);
        $payroll=$this->rows("SELECT p.payroll_item_id,p.employee_number,p.staff_name,r.period_end FROM hr_payroll_items p JOIN hr_payroll_runs r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payroll_run_id=p.payroll_run_id WHERE p.tenant_id=? AND p.institution_id=? AND r.status='finalized' AND NOT EXISTS(SELECT 1 FROM fin_professional_tax_deductions d WHERE d.tenant_id=p.tenant_id AND d.institution_id=p.institution_id AND d.payroll_item_id=p.payroll_item_id) ORDER BY r.period_end DESC LIMIT 500",[$tenant,$institution]);
        $html='<h1>Professional tax compliance</h1><p>State-wise professional tax deductions, challan allocations and monthly return workpapers. State eligibility, slabs, exemptions and tax amounts must be determined and reviewed by qualified payroll staff. This register does not calculate statutory liability or submit to state portals.</p>';
        if($this->allows($user,$context,'finance.professional_tax.manage')){
            $html.='<section><h2>Record payroll deduction</h2><form method="post" action="/finance/professional-tax/deduction">'.$this->hidden($context).'<label>Finalized payroll item<select name="payroll_item_id" required><option value="">Select employee</option>';
            foreach($payroll as $p)$html.='<option value="'.(int)$p['payroll_item_id'].'">'.$this->e($p['employee_number'].' — '.$p['staff_name'].' · '.$p['period_end']).'</option>';
            $html.='</select></label><div class="grid"><label>State code (e.g. GJ)<input name="state_code" pattern="[A-Za-z]{2}" maxlength="2" required></label><label>Wage month<input type="month" name="wage_month" required></label><label>Gross salary<input type="number" name="gross_salary" min="0" step=".01" required></label><label>Professional tax deducted<input type="number" name="tax_amount" min=".01" step=".01" required></label></div><button>Save deduction</button></form></section>';
            $html.='<section><h2>Record state challan</h2><form method="post" action="/finance/professional-tax/challan">'.$this->hidden($context).'<div class="grid"><label>State code<input name="state_code" pattern="[A-Za-z]{2}" maxlength="2" required></label><label>Challan reference<input name="challan_reference" maxlength="60" required></label><label>Challan date<input type="date" name="challan_date" required></label><label>Wage month<input type="month" name="wage_month" required></label><label>Amount paid<input type="number" name="amount" min=".01" step=".01" required></label></div><button>Save challan</button></form></section>';
            $html.='<section><h2>Allocate challan</h2><form method="post" action="/finance/professional-tax/allocate">'.$this->hidden($context).'<label>Challan<select name="professional_tax_challan_id" required><option value="">Select</option>';
            foreach($challans as $c)$html.='<option value="'.(int)$c['professional_tax_challan_id'].'">'.$this->e($c['state_code'].' · '.$c['challan_reference'].' · '.$c['amount'].' · allocated '.$c['allocated']).'</option>';
            $html.='</select></label><label>Deduction<select name="professional_tax_deduction_id" required><option value="">Select</option>';
            foreach($deductions as $d)$html.='<option value="'.(int)$d['professional_tax_deduction_id'].'">'.$this->e($d['member_name'].' · '.$d['state_code'].' · '.$d['wage_month'].' · '.$d['tax_amount'].' · paid '.$d['paid']).'</option>';
            $html.='</select></label><label>Allocation amount<input type="number" name="allocated_amount" min=".01" step=".01" required></label><button>Allocate payment</button></form></section>';
            $html.='<section><h2>Create monthly return workpaper</h2><form method="post" action="/finance/professional-tax/return">'.$this->hidden($context).'<label>State code<input name="state_code" pattern="[A-Za-z]{2}" maxlength="2" required></label><label>Wage month<input type="month" name="wage_month" required></label><button>Create draft</button></form></section>';
        }
        $html.='<section><h2>Employee deductions</h2><table><tr><th>Employee</th><th>State</th><th>Month</th><th>Gross salary</th><th>Tax</th><th>Paid</th><th>Status</th></tr>';
        foreach($deductions as $d)$html.='<tr><td>'.$this->e($d['member_name']).'</td><td>'.$this->e($d['state_code']).'</td><td>'.$this->e($d['wage_month']).'</td><td>'.$this->money($d['gross_salary']).'</td><td>'.$this->money($d['tax_amount']).'</td><td>'.$this->money($d['paid']).'</td><td>'.$this->e($d['status']).'</td></tr>';
        if(!$deductions)$html.='<tr><td colspan="7">No deductions recorded.</td></tr>';
        $html.='</table></section><section><h2>Challans</h2><table><tr><th>State</th><th>Reference</th><th>Month</th><th>Date</th><th>Amount</th><th>Allocated</th><th>Status</th></tr>';
        foreach($challans as $c)$html.='<tr><td>'.$this->e($c['state_code']).'</td><td>'.$this->e($c['challan_reference']).'</td><td>'.$this->e($c['wage_month']).'</td><td>'.$this->e($c['challan_date']).'</td><td>'.$this->money($c['amount']).'</td><td>'.$this->money($c['allocated']).'</td><td>'.$this->e($c['status']).'</td></tr>';
        if(!$challans)$html.='<tr><td colspan="7">No challans recorded.</td></tr>';
        $html.='</table></section><section><h2>Monthly returns</h2><table><tr><th>State</th><th>Month</th><th>Employees</th><th>Salary</th><th>Tax</th><th>Status</th><th>Actions</th></tr>';
        foreach($returns as $x){$html.='<tr><td>'.$this->e($x['state_code']).'</td><td>'.$this->e($x['wage_month']).'</td><td>'.(int)$x['deduction_count'].'</td><td>'.$this->money($x['total_salary']).'</td><td>'.$this->money($x['total_tax']).'</td><td>'.$this->e($x['status']).'</td><td>';
            if($x['status']==='draft'&&$this->allows($user,$context,'finance.professional_tax.file'))$html.='<form method="post" action="/finance/professional-tax/review">'.$this->hidden($context).'<input type="hidden" name="professional_tax_return_id" value="'.(int)$x['professional_tax_return_id'].'"><button>Review</button></form>';
            if($x['status']==='reviewed'&&$this->allows($user,$context,'finance.professional_tax.file'))$html.='<form method="post" action="/finance/professional-tax/file">'.$this->hidden($context).'<input type="hidden" name="professional_tax_return_id" value="'.(int)$x['professional_tax_return_id'].'"><label>Filing acknowledgement<input name="filing_reference" maxlength="255" required></label><label>Filed on<input type="date" name="filed_on" required></label><button>Record filing</button></form>';
            $html.='</td></tr>';
        }
        if(!$returns)$html.='<tr><td colspan="7">No monthly returns.</td></tr>';
        $html.='</table></section>';
        return $this->page($html,$context);
    }

    public function deduction(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.professional_tax.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try{$payrollId=$this->id($r,'payroll_item_id');$state=strtoupper($this->input($r,'state_code'));$month=$this->month($r,'wage_month');$salary=$this->amount($r,'gross_salary');$tax=$this->amount($r,'tax_amount');
            if($payrollId<1||!preg_match('/^[A-Z]{2}$/',$state)||!$month||$this->cents($tax)<1)throw new InvalidArgumentException('Enter valid payroll, state code, wage month, gross salary and positive tax amount.');
            $this->db->beginTransaction();
            $p=$this->one("SELECT p.staff_name,r.status FROM hr_payroll_items p JOIN hr_payroll_runs r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payroll_run_id=p.payroll_run_id WHERE p.tenant_id=? AND p.institution_id=? AND p.payroll_item_id=? FOR UPDATE",[$user->tenantId,$context->institutionId,$payrollId]);
            if(!$p||$p['status']!=='finalized')throw new InvalidArgumentException('Only finalized payroll items in this institution may be used.');
            $this->db->prepare('INSERT INTO fin_professional_tax_deductions (tenant_id,institution_id,payroll_item_id,state_code,member_name,wage_month,financial_year,gross_salary,tax_amount,recorded_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$user->tenantId,$context->institutionId,$payrollId,$state,$p['staff_name'],$month,$this->fy($month),$salary,$tax,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.professional_tax.deduction_recorded',$id,['state_code'=>$state,'wage_month'=>$month,'tax_amount'=>$tax]);
            $this->db->commit();return Response::redirect('/finance/professional-tax?institution_id='.$context->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log($e->getMessage());return Response::html('Unable to record professional tax deduction.',409);}
    }

    public function challan(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.professional_tax.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try{$state=strtoupper($this->input($r,'state_code'));$ref=$this->input($r,'challan_reference');$date=$this->date($r,'challan_date');$month=$this->month($r,'wage_month');$amount=$this->amount($r,'amount');
            if(!preg_match('/^[A-Z]{2}$/',$state)||$ref===''||mb_strlen($ref)>60||!$date||$date>gmdate('Y-m-d')||!$month||$this->cents($amount)<1)throw new InvalidArgumentException('Enter valid state professional tax challan details.');
            $this->db->prepare('INSERT INTO fin_professional_tax_challans (tenant_id,institution_id,state_code,challan_reference,challan_date,wage_month,amount,recorded_by_user_id) VALUES (?,?,?,?,?,?,?,?)')->execute([$user->tenantId,$context->institutionId,$state,$ref,$date,$month,$amount,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.professional_tax.challan_recorded',$id,['state_code'=>$state,'reference'=>$ref,'amount'=>$amount]);
            return Response::redirect('/finance/professional-tax?institution_id='.$context->institutionId);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log($e->getMessage());return Response::html('Unable to record professional tax challan.',409);}
    }

    public function allocate(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.professional_tax.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try{$challanId=$this->id($r,'professional_tax_challan_id');$deductionId=$this->id($r,'professional_tax_deduction_id');$amount=$this->amount($r,'allocated_amount');$value=$this->cents($amount);
            if($challanId<1||$deductionId<1||$value<1)throw new InvalidArgumentException('Select a challan, deduction and positive allocation.');
            $this->db->beginTransaction();
            $challan=$this->one('SELECT amount,state_code,wage_month FROM fin_professional_tax_challans WHERE tenant_id=? AND institution_id=? AND professional_tax_challan_id=? FOR UPDATE',[$user->tenantId,$context->institutionId,$challanId]);
            $deduction=$this->one('SELECT tax_amount,state_code,wage_month FROM fin_professional_tax_deductions WHERE tenant_id=? AND institution_id=? AND professional_tax_deduction_id=? FOR UPDATE',[$user->tenantId,$context->institutionId,$deductionId]);
            if(!$challan||!$deduction||$challan['wage_month']!==$deduction['wage_month']||$challan['state_code']!==$deduction['state_code'])throw new InvalidArgumentException('Challan and deduction must match the same institution, state and wage month.');
            $a=$this->one('SELECT COALESCE(SUM(allocated_amount),0) total FROM fin_professional_tax_allocations WHERE tenant_id=? AND institution_id=? AND professional_tax_challan_id=?',[$user->tenantId,$context->institutionId,$challanId]);
            $p=$this->one('SELECT COALESCE(SUM(allocated_amount),0) total FROM fin_professional_tax_allocations WHERE tenant_id=? AND institution_id=? AND professional_tax_deduction_id=?',[$user->tenantId,$context->institutionId,$deductionId]);
            $allocated=$this->cents((string)$a['total']);$paid=$this->cents((string)$p['total']);
            if($allocated+$value>$this->cents($challan['amount'])||$paid+$value>$this->cents($deduction['tax_amount']))throw new InvalidArgumentException('Allocation exceeds the remaining challan or deduction balance.');
            $this->db->prepare('INSERT INTO fin_professional_tax_allocations (tenant_id,institution_id,professional_tax_challan_id,professional_tax_deduction_id,allocated_amount,allocated_by_user_id) VALUES (?,?,?,?,?,?)')->execute([$user->tenantId,$context->institutionId,$challanId,$deductionId,$amount,$user->userId]);
            $this->db->prepare("UPDATE fin_professional_tax_challans SET status=CASE WHEN ? >= amount THEN 'reconciled' WHEN ? > 0 THEN 'allocated' ELSE status END WHERE tenant_id=? AND institution_id=? AND professional_tax_challan_id=?")->execute([$this->fmt($allocated+$value),$this->fmt($allocated+$value),$user->tenantId,$context->institutionId,$challanId]);
            $this->db->prepare("UPDATE fin_professional_tax_deductions SET status=CASE WHEN ? >= tax_amount THEN 'paid' WHEN ? > 0 THEN 'partially_paid' ELSE status END WHERE tenant_id=? AND institution_id=? AND professional_tax_deduction_id=?")->execute([$this->fmt($paid+$value),$this->fmt($paid+$value),$user->tenantId,$context->institutionId,$deductionId]);
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.professional_tax.challan_allocated',$challanId,['deduction_id'=>$deductionId,'amount'=>$amount]);
            $this->db->commit();return Response::redirect('/finance/professional-tax?institution_id='.$context->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log($e->getMessage());return Response::html('Unable to allocate professional tax challan.',409);}
    }

    public function createReturn(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.professional_tax.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$state=strtoupper($this->input($r,'state_code'));$month=$this->month($r,'wage_month');
        if(!preg_match('/^[A-Z]{2}$/',$state)||!$month)return Response::html('Enter a valid state code and wage month.',422);
        $summary=$this->one('SELECT COUNT(*) deduction_count,COALESCE(SUM(gross_salary),0) total_salary,COALESCE(SUM(tax_amount),0) total_tax FROM fin_professional_tax_deductions WHERE tenant_id=? AND institution_id=? AND state_code=? AND wage_month=?',[$user->tenantId,$context->institutionId,$state,$month]);
        if((int)$summary['deduction_count']<1)return Response::html('Record at least one deduction for this state and month before creating a return.',422);
        try{$this->db->prepare('INSERT INTO fin_professional_tax_returns (tenant_id,institution_id,state_code,wage_month,financial_year,deduction_count,total_salary,total_tax,prepared_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$user->tenantId,$context->institutionId,$state,$month,$this->fy($month),(int)$summary['deduction_count'],$summary['total_salary'],$summary['total_tax'],$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.professional_tax.return_created',$id,['state_code'=>$state,'wage_month'=>$month,'deduction_count'=>(int)$summary['deduction_count']]);
            return Response::redirect('/finance/professional-tax?institution_id='.$context->institutionId);
        }catch(Throwable $e){error_log($e->getMessage());return Response::html('Unable to create return. A draft may already exist for this state and month.',409);}
    }

    public function review(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.professional_tax.file');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->id($r,'professional_tax_return_id');
        try{$this->db->beginTransaction();$row=$this->one("SELECT status FROM fin_professional_tax_returns WHERE tenant_id=? AND institution_id=? AND professional_tax_return_id=? FOR UPDATE",[$user->tenantId,$context->institutionId,$id]);
            if(!$row||$row['status']!=='draft')throw new InvalidArgumentException('Only draft returns can be reviewed.');
            $this->db->prepare("UPDATE fin_professional_tax_returns SET status='reviewed',reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND professional_tax_return_id=? AND status='draft'")->execute([$user->userId,$user->tenantId,$context->institutionId,$id]);
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.professional_tax.return_reviewed',$id);
            $this->db->commit();return Response::redirect('/finance/professional-tax?institution_id='.$context->institutionId);
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log($e->getMessage());return Response::html('Unable to review return.',409);}
    }

    public function fileReturn(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.professional_tax.file');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->id($r,'professional_tax_return_id');$reference=$this->input($r,'filing_reference');$date=$this->date($r,'filed_on');
        try{if($id<1||$reference===''||mb_strlen($reference)>255||!$date||$date>gmdate('Y-m-d'))throw new InvalidArgumentException('Enter valid filing reference and date.');
            $this->db->beginTransaction();$row=$this->one("SELECT status FROM fin_professional_tax_returns WHERE tenant_id=? AND institution_id=? AND professional_tax_return_id=? FOR UPDATE",[$user->tenantId,$context->institutionId,$id]);
            if(!$row||$row['status']!=='reviewed')throw new InvalidArgumentException('Only reviewed returns can be filed.');
            $this->db->prepare("UPDATE fin_professional_tax_returns SET status='filed',filing_reference=?,filed_on=?,filed_by_user_id=? WHERE tenant_id=? AND institution_id=? AND professional_tax_return_id=?")->execute([$reference,$date,$user->userId,$user->tenantId,$context->institutionId,$id]);
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.professional_tax.return_filed',$id,['filing_reference'=>$reference]);
            $this->db->commit();return Response::redirect('/finance/professional-tax?institution_id='.$context->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log($e->getMessage());return Response::html('Unable to record filing.',409);}
    }

    private function scope(Request $r,string $permission): array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');
        if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access professional tax compliance.',403);
        }catch(AuthorizationException){return Response::html('Not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($user,TenantContext $context,string $permission): bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function csrf(Request $r): bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function audit(Request $r,int $tenant,int $institution,int $actor,string $event,int $id,array $data=[]): void
    {
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$tenant,$institution,$actor,$event,'finance','fin_professional_tax',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $sql,array $params=[]): array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]): ?array{return $this->rows($sql,$params)[0]??null;}
    private function hidden(TenantContext $c): string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $key): string{$v=$r->input($key,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $key): int{$v=$r->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function date(Request $r,string $key): ?string{$v=$this->input($r,$key);$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $v!==''&&$d&&$d->format('Y-m-d')===$v?$v:null;}
    private function month(Request $r,string $key): ?string{$v=$this->input($r,$key);if(!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/',$v))return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v.'-01');return $d&&$d->format('Y-m-d')===$v.'-01'?$v.'-01':null;}
    private function amount(Request $r,string $key): string{$v=$this->input($r,$key);if(!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/',$v))throw new InvalidArgumentException('Enter a valid amount.');return number_format((float)$v,2,'.','');}
    private function cents(string $v): int{return (int)round((float)$v*100);}
    private function fmt(int $v): string{return number_format($v/100,2,'.','');}
    private function money(string|float $v): string{return '₹'.number_format((float)$v,2);}
    private function fy(string $month): string{$y=(int)substr($month,0,4);$m=(int)substr($month,5,2);$start=$m>=4?$y:$y-1;return sprintf('%04d-%02d',$start,($start+1)%100);}
    private function e(string $v): string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $html,TenantContext $c): Response
    {
        $i=(int)$c->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Professional tax</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1400px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:150px}input,select,button{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{background:#1d4ed8;color:white}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}nav{margin-bottom:1rem}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff/payroll?institution_id='.$i.'">Staff payroll</a> · <a href="/finance/pf?institution_id='.$i.'">PF</a> · <a href="/finance/esi?institution_id='.$i.'">ESI</a></nav>'.$html.'</main></body></html>');
    }
}
