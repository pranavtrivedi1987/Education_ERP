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

final class PfComplianceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r): Response
    {
        $scope = $this->scope($r, 'finance.pf.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        $contributions = $this->rows(
            "SELECT c.*, COALESCE((SELECT SUM(a.allocated_amount) FROM fin_pf_challan_allocations a WHERE a.tenant_id=c.tenant_id AND a.institution_id=c.institution_id AND a.pf_contribution_id=c.pf_contribution_id),0) paid
             FROM fin_pf_contributions c WHERE c.tenant_id=? AND c.institution_id=? ORDER BY c.wage_month DESC,c.member_name LIMIT 500",
            [$tenant, $institution]
        );
        $challans = $this->rows(
            "SELECT c.*, COALESCE((SELECT SUM(a.allocated_amount) FROM fin_pf_challan_allocations a WHERE a.tenant_id=c.tenant_id AND a.institution_id=c.institution_id AND a.pf_challan_id=c.pf_challan_id),0) allocated
             FROM fin_pf_challans c WHERE c.tenant_id=? AND c.institution_id=? ORDER BY c.wage_month DESC LIMIT 200",
            [$tenant, $institution]
        );
        $returns = $this->rows(
            'SELECT * FROM fin_pf_ecr_returns WHERE tenant_id=? AND institution_id=? ORDER BY wage_month DESC',
            [$tenant, $institution]
        );
        $payroll = $this->rows(
            "SELECT p.payroll_item_id,p.employee_number,p.staff_name,r.period_end
             FROM hr_payroll_items p JOIN hr_payroll_runs r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payroll_run_id=p.payroll_run_id
             WHERE p.tenant_id=? AND p.institution_id=? AND r.status='finalized'
             AND NOT EXISTS (SELECT 1 FROM fin_pf_contributions c WHERE c.tenant_id=p.tenant_id AND c.institution_id=p.institution_id AND c.payroll_item_id=p.payroll_item_id)
             ORDER BY r.period_end DESC LIMIT 500",
            [$tenant, $institution]
        );

        $html = '<h1>Provident fund compliance</h1><p>Institution-scoped PF member contributions, EPFO challan evidence and monthly ECR workpapers. Contribution rates and statutory eligibility are entered and reviewed by payroll staff; this register does not calculate legal liability or submit data to EPFO.</p>';
        if ($this->allows($user, $context, 'finance.pf.manage')) {
            $html .= '<section><h2>Record payroll PF contribution</h2><form method="post" action="/finance/pf/contribution">'.$this->hidden($context).'<label>Finalized payroll item<select name="payroll_item_id" required><option value="">Select employee</option>';
            foreach ($payroll as $item) $html .= '<option value="'.(int)$item['payroll_item_id'].'">'.$this->e($item['employee_number'].' — '.$item['staff_name'].' · '.$item['period_end']).'</option>';
            $html .= '</select></label><div class="grid"><label>UAN (12 digits)<input name="uan" pattern="[0-9]{12}" maxlength="12" required></label><label>Wage month<input type="month" name="wage_month" required></label><label>Employee PF wages<input type="number" name="employee_wages" min="0" step=".01" required></label><label>Employer PF wages<input type="number" name="employer_wages" min="0" step=".01" required></label><label>Employee share<input type="number" name="employee_share" min="0" step=".01" required></label><label>Employer EPF share<input type="number" name="employer_epf_share" min="0" step=".01" required></label><label>Employer EPS share<input type="number" name="employer_eps_share" min="0" step=".01" value="0" required></label><label>Employer EDLI share<input type="number" name="employer_edli_share" min="0" step=".01" value="0" required></label><label>Admin charges<input type="number" name="admin_charges" min="0" step=".01" value="0" required></label></div><button>Save contribution</button></form></section>';
            $html .= '<section><h2>Record EPFO challan</h2><form method="post" action="/finance/pf/challan">'.$this->hidden($context).'<div class="grid"><label>Challan reference<input name="challan_reference" maxlength="50" required></label><label>TRRN (optional)<input name="trrn" maxlength="30"></label><label>Challan date<input type="date" name="challan_date" required></label><label>Wage month<input type="month" name="wage_month" required></label><label>Amount paid<input type="number" name="amount" min=".01" step=".01" required></label></div><button>Save challan</button></form></section>';
            $html .= '<section><h2>Allocate challan</h2><form method="post" action="/finance/pf/allocate">'.$this->hidden($context).'<label>Challan<select name="pf_challan_id" required><option value="">Select</option>';
            foreach ($challans as $challan) $html .= '<option value="'.(int)$challan['pf_challan_id'].'">'.$this->e($challan['challan_reference'].' · '.$challan['amount'].' · allocated '.$challan['allocated']).'</option>';
            $html .= '</select></label><label>Contribution<select name="pf_contribution_id" required><option value="">Select</option>';
            foreach ($contributions as $contribution) $html .= '<option value="'.(int)$contribution['pf_contribution_id'].'">'.$this->e($contribution['member_name'].' · '.$contribution['wage_month'].' · '.$contribution['total_contribution'].' · paid '.$contribution['paid']).'</option>';
            $html .= '</select></label><label>Allocation amount<input type="number" name="allocated_amount" min=".01" step=".01" required></label><button>Allocate payment</button></form></section>';
            $html .= '<section><h2>Create monthly ECR workpaper</h2><form method="post" action="/finance/pf/ecr">'.$this->hidden($context).'<label>Wage month<input type="month" name="wage_month" required></label><button>Create draft from recorded contributions</button></form></section>';
        }

        $html .= '<section><h2>Member contributions</h2><table><tr><th>Member</th><th>UAN</th><th>Month</th><th>Employee share</th><th>Employer total</th><th>Total</th><th>Paid</th><th>Status</th></tr>';
        foreach ($contributions as $row) $html .= '<tr><td>'.$this->e($row['member_name']).'</td><td>'.$this->e($row['uan']).'</td><td>'.$this->e($row['wage_month']).'</td><td>'.$this->money($row['employee_share']).'</td><td>'.$this->money((string)((float)$row['employer_epf_share']+(float)$row['employer_eps_share']+(float)$row['employer_edli_share']+(float)$row['admin_charges'])).'</td><td>'.$this->money($row['total_contribution']).'</td><td>'.$this->money($row['paid']).'</td><td>'.$this->e($row['status']).'</td></tr>';
        if (!$contributions) $html .= '<tr><td colspan="8">No PF contributions recorded.</td></tr>';
        $html .= '</table></section><section><h2>Challans</h2><table><tr><th>Reference</th><th>TRRN</th><th>Month</th><th>Date</th><th>Amount</th><th>Allocated</th><th>Status</th></tr>';
        foreach ($challans as $row) $html .= '<tr><td>'.$this->e($row['challan_reference']).'</td><td>'.$this->e((string)$row['trrn']).'</td><td>'.$this->e($row['wage_month']).'</td><td>'.$this->e($row['challan_date']).'</td><td>'.$this->money($row['amount']).'</td><td>'.$this->money($row['allocated']).'</td><td>'.$this->e($row['status']).'</td></tr>';
        if (!$challans) $html .= '<tr><td colspan="7">No challans recorded.</td></tr>';
        $html .= '</table></section><section><h2>Monthly ECR workpapers</h2><table><tr><th>Month</th><th>Members</th><th>Wages</th><th>Contribution</th><th>Status</th><th>Actions</th></tr>';
        foreach ($returns as $row) {
            $html .= '<tr><td>'.$this->e($row['wage_month']).'</td><td>'.(int)$row['member_count'].'</td><td>'.$this->money($row['total_wages']).'</td><td>'.$this->money($row['total_contribution']).'</td><td>'.$this->e($row['status']).'</td><td>';
            if ($row['status'] === 'draft' && $this->allows($user, $context, 'finance.pf.file')) $html .= '<form method="post" action="/finance/pf/review">'.$this->hidden($context).'<input type="hidden" name="pf_ecr_return_id" value="'.(int)$row['pf_ecr_return_id'].'"><button>Review</button></form>';
            if ($row['status'] === 'reviewed' && $this->allows($user, $context, 'finance.pf.file')) $html .= '<form method="post" action="/finance/pf/file">'.$this->hidden($context).'<input type="hidden" name="pf_ecr_return_id" value="'.(int)$row['pf_ecr_return_id'].'"><label>ECR file reference<input name="ecr_file_reference" maxlength="255" required></label><label>TRRN<input name="trrn" maxlength="30"></label><label>Filed on<input type="date" name="filed_on" required></label><button>Record EPFO filing</button></form>';
            $html .= '</td></tr>';
        }
        if (!$returns) $html .= '<tr><td colspan="6">No ECR workpapers.</td></tr>';
        $html .= '</table></section>';
        return $this->page($html, $context);
    }

    public function contribution(Request $r): Response
    {
        if (!$this->csrf($r)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($r, 'finance.pf.manage');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        try {
            $payrollItem = $this->id($r, 'payroll_item_id');
            $uan = $this->input($r, 'uan');
            $month = $this->month($r, 'wage_month');
            if ($payrollItem < 1 || !preg_match('/^[0-9]{12}$/', $uan) || !$month) throw new InvalidArgumentException('Enter a valid payroll item, 12-digit UAN and wage month.');
            $employeeWages = $this->amount($r, 'employee_wages');
            $employerWages = $this->amount($r, 'employer_wages');
            $employeeShare = $this->amount($r, 'employee_share');
            $epf = $this->amount($r, 'employer_epf_share');
            $eps = $this->amount($r, 'employer_eps_share');
            $edli = $this->amount($r, 'employer_edli_share');
            $admin = $this->amount($r, 'admin_charges');
            if ($this->cents($employeeWages) < 0 || $this->cents($employerWages) < 0 || $this->cents($employeeShare)+$this->cents($epf)+$this->cents($eps)+$this->cents($edli)+$this->cents($admin) < 1) throw new InvalidArgumentException('Wages cannot be negative and total PF contribution must be positive.');
            $total = $this->cents($employeeShare)+$this->cents($epf)+$this->cents($eps)+$this->cents($edli)+$this->cents($admin);
            $this->db->beginTransaction();
            $payroll = $this->one("SELECT p.staff_name,r.status FROM hr_payroll_items p JOIN hr_payroll_runs r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payroll_run_id=p.payroll_run_id WHERE p.tenant_id=? AND p.institution_id=? AND p.payroll_item_id=? FOR UPDATE", [$tenant,$institution,$payrollItem]);
            if (!$payroll || $payroll['status'] !== 'finalized') throw new InvalidArgumentException('Only finalized payroll items in this institution may be used.');
            $this->db->prepare('INSERT INTO fin_pf_contributions (tenant_id,institution_id,payroll_item_id,uan,member_name,wage_month,financial_year,employee_wages,employer_wages,employee_share,employer_epf_share,employer_eps_share,employer_edli_share,admin_charges,total_contribution,recorded_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$tenant,$institution,$payrollItem,$uan,$payroll['staff_name'],$month,$this->fy($month),$employeeWages,$employerWages,$employeeShare,$epf,$eps,$edli,$admin,$this->fmt($total),$user->userId]);
            $id = (int) $this->db->lastInsertId();
            $this->audit($r,$tenant,$institution,$user->userId,'finance.pf.contribution_recorded',$id,['wage_month'=>$month,'uan_suffix'=>substr($uan,-4),'total'=>$this->fmt($total)]);
            $this->db->commit();
            return Response::redirect('/finance/pf?institution_id='.$institution);
        } catch (InvalidArgumentException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return Response::html($this->e($e->getMessage()),422);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log($e->getMessage());
            return Response::html('Unable to record PF contribution.',409);
        }
    }

    public function challan(Request $r): Response
    {
        if (!$this->csrf($r)) return Response::html('Invalid session token.',419);
        $scope = $this->scope($r,'finance.pf.manage');
        if ($scope instanceof Response) return $scope;
        [$user,$context] = $scope;
        try {
            $reference = $this->input($r,'challan_reference');
            $trrn = $this->input($r,'trrn');
            $date = $this->date($r,'challan_date');
            $month = $this->month($r,'wage_month');
            $amount = $this->amount($r,'amount');
            if ($reference === '' || mb_strlen($reference)>50 || mb_strlen($trrn)>30 || !$date || !$month || $date>gmdate('Y-m-d') || $this->cents($amount)<1) throw new InvalidArgumentException('Enter valid challan details.');
            $this->db->prepare('INSERT INTO fin_pf_challans (tenant_id,institution_id,challan_reference,trrn,challan_date,wage_month,amount,recorded_by_user_id) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$user->tenantId,$context->institutionId,$reference,$trrn!==''?$trrn:null,$date,$month,$amount,$user->userId]);
            $id=(int)$this->db->lastInsertId();
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.pf.challan_recorded',$id,['wage_month'=>$month,'amount'=>$amount]);
            return Response::redirect('/finance/pf?institution_id='.$context->institutionId);
        } catch (InvalidArgumentException $e) { return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { error_log($e->getMessage()); return Response::html('Unable to record EPFO challan.',409); }
    }

    public function allocate(Request $r): Response
    {
        if (!$this->csrf($r)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.pf.manage');
        if ($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        try {
            $challanId=$this->id($r,'pf_challan_id'); $contributionId=$this->id($r,'pf_contribution_id'); $amount=$this->amount($r,'allocated_amount'); $value=$this->cents($amount);
            if ($challanId<1||$contributionId<1||$value<1) throw new InvalidArgumentException('Select a challan and contribution and enter a positive allocation.');
            $this->db->beginTransaction();
            $challan=$this->one('SELECT amount,wage_month FROM fin_pf_challans WHERE tenant_id=? AND institution_id=? AND pf_challan_id=? FOR UPDATE',[$user->tenantId,$context->institutionId,$challanId]);
            $contribution=$this->one('SELECT total_contribution,wage_month FROM fin_pf_contributions WHERE tenant_id=? AND institution_id=? AND pf_contribution_id=? FOR UPDATE',[$user->tenantId,$context->institutionId,$contributionId]);
            if (!$challan||!$contribution||$challan['wage_month']!==$contribution['wage_month']) throw new InvalidArgumentException('Challan and contribution must belong to this institution and the same wage month.');
            $allocated=(int)round((float)$this->one('SELECT COALESCE(SUM(allocated_amount),0) total FROM fin_pf_challan_allocations WHERE tenant_id=? AND institution_id=? AND pf_challan_id=?',[$user->tenantId,$context->institutionId,$challanId])['total']*100);
            $paid=(int)round((float)$this->one('SELECT COALESCE(SUM(allocated_amount),0) total FROM fin_pf_challan_allocations WHERE tenant_id=? AND institution_id=? AND pf_contribution_id=?',[$user->tenantId,$context->institutionId,$contributionId])['total']*100);
            if ($allocated+$value>$this->cents($challan['amount'])||$paid+$value>$this->cents($contribution['total_contribution'])) throw new InvalidArgumentException('Allocation exceeds the remaining challan or contribution balance.');
            $this->db->prepare('INSERT INTO fin_pf_challan_allocations (tenant_id,institution_id,pf_challan_id,pf_contribution_id,allocated_amount,allocated_by_user_id) VALUES (?,?,?,?,?,?)')->execute([$user->tenantId,$context->institutionId,$challanId,$contributionId,$amount,$user->userId]);
            $this->db->prepare("UPDATE fin_pf_challans SET status=CASE WHEN ? >= amount THEN 'reconciled' WHEN ? > 0 THEN 'allocated' ELSE status END WHERE tenant_id=? AND institution_id=? AND pf_challan_id=?")->execute([$this->fmt($allocated+$value),$this->fmt($allocated+$value),$user->tenantId,$context->institutionId,$challanId]);
            $this->db->prepare("UPDATE fin_pf_contributions SET status=CASE WHEN ? >= total_contribution THEN 'paid' WHEN ? > 0 THEN 'partially_paid' ELSE status END WHERE tenant_id=? AND institution_id=? AND pf_contribution_id=?")->execute([$this->fmt($paid+$value),$this->fmt($paid+$value),$user->tenantId,$context->institutionId,$contributionId]);
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.pf.challan_allocated',$challanId,['contribution_id'=>$contributionId,'amount'=>$amount]);
            $this->db->commit();
            return Response::redirect('/finance/pf?institution_id='.$context->institutionId);
        } catch (InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log($e->getMessage()); return Response::html('Unable to allocate EPFO challan.',409); }
    }

    public function createEcr(Request $r): Response
    {
        if (!$this->csrf($r)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.pf.manage');
        if ($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        $month=$this->month($r,'wage_month');
        if (!$month) return Response::html('Enter a valid wage month.',422);
        $summary=$this->one('SELECT COUNT(*) member_count,COALESCE(SUM(employee_wages),0)+COALESCE(SUM(employer_wages),0) total_wages,COALESCE(SUM(total_contribution),0) total_contribution FROM fin_pf_contributions WHERE tenant_id=? AND institution_id=? AND wage_month=?',[$user->tenantId,$context->institutionId,$month]);
        if ((int)$summary['member_count']<1) return Response::html('Record at least one PF contribution for this month before creating ECR.',422);
        try {
            $this->db->prepare('INSERT INTO fin_pf_ecr_returns (tenant_id,institution_id,wage_month,financial_year,member_count,total_wages,total_contribution,prepared_by_user_id) VALUES (?,?,?,?,?,?,?,?)')->execute([$user->tenantId,$context->institutionId,$month,$this->fy($month),(int)$summary['member_count'],$summary['total_wages'],$summary['total_contribution'],$user->userId]);
            $id=(int)$this->db->lastInsertId();
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.pf.ecr_created',$id,['wage_month'=>$month,'member_count'=>(int)$summary['member_count']]);
            return Response::redirect('/finance/pf?institution_id='.$context->institutionId);
        } catch (Throwable $e) { error_log($e->getMessage()); return Response::html('Unable to create ECR workpaper. A draft may already exist for this month.',409); }
    }

    public function review(Request $r): Response
    {
        return $this->transition($r,'review');
    }

    public function fileEcr(Request $r): Response
    {
        if (!$this->csrf($r)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.pf.file');
        if ($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        $id=$this->id($r,'pf_ecr_return_id'); $reference=$this->input($r,'ecr_file_reference'); $trrn=$this->input($r,'trrn'); $date=$this->date($r,'filed_on');
        try {
            if ($id<1||$reference===''||mb_strlen($reference)>255||mb_strlen($trrn)>30||!$date||$date>gmdate('Y-m-d')) throw new InvalidArgumentException('Enter valid ECR filing evidence and date.');
            $this->db->beginTransaction();
            $row=$this->one("SELECT status FROM fin_pf_ecr_returns WHERE tenant_id=? AND institution_id=? AND pf_ecr_return_id=? FOR UPDATE",[$user->tenantId,$context->institutionId,$id]);
            if (!$row||$row['status']!=='reviewed') throw new InvalidArgumentException('Only reviewed ECR workpapers can be filed.');
            $this->db->prepare("UPDATE fin_pf_ecr_returns SET status='filed',ecr_file_reference=?,trrn=?,filed_on=?,filed_by_user_id=? WHERE tenant_id=? AND institution_id=? AND pf_ecr_return_id=?")->execute([$reference,$trrn!==''?$trrn:null,$date,$user->userId,$user->tenantId,$context->institutionId,$id]);
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.pf.ecr_filed',$id,['ecr_file_reference'=>$reference,'trrn'=>$trrn]);
            $this->db->commit();
            return Response::redirect('/finance/pf?institution_id='.$context->institutionId);
        } catch (InvalidArgumentException $e) { if($this->db->inTransaction())$this->db->rollBack(); return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log($e->getMessage()); return Response::html('Unable to record ECR filing.',409); }
    }

    private function transition(Request $r,string $action): Response
    {
        if (!$this->csrf($r)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.pf.file');
        if ($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $id=$this->id($r,'pf_ecr_return_id');
        try {
            $this->db->beginTransaction();
            $row=$this->one("SELECT status FROM fin_pf_ecr_returns WHERE tenant_id=? AND institution_id=? AND pf_ecr_return_id=? FOR UPDATE",[$user->tenantId,$context->institutionId,$id]);
            if (!$row||$row['status']!=='draft') throw new InvalidArgumentException('Only draft ECR workpapers can be reviewed.');
            $this->db->prepare("UPDATE fin_pf_ecr_returns SET status='reviewed',reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND pf_ecr_return_id=? AND status='draft'")->execute([$user->userId,$user->tenantId,$context->institutionId,$id]);
            $this->audit($r,$user->tenantId,$context->institutionId,$user->userId,'finance.pf.ecr_reviewed',$id);
            $this->db->commit();
            return Response::redirect('/finance/pf?institution_id='.$context->institutionId);
        } catch (Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log($e->getMessage()); return Response::html('Unable to review ECR workpaper.',409); }
    }

    private function scope(Request $r,string $permission): array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');
        if ($institution<1) return Response::html('Choose an institution first.',400);
        try {
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if (!(new AuthorizationService($this->db))->allows($user,$permission,$context)) return Response::html('You do not have permission to access PF compliance.',403);
        } catch (AuthorizationException) { return Response::html('Not authorized for this institution.',403); }
        return [$user,$context];
    }

    private function allows($user,TenantContext $context,string $permission): bool { return (new AuthorizationService($this->db))->allows($user,$permission,$context); }
    private function csrf(Request $r): bool { return CsrfTokenManager::isValid($this->input($r,'csrf_token')); }
    private function audit(Request $r,int $tenant,int $institution,int $actor,string $event,int $id,array $data=[]): void
    {
        $ip=$r->server('REMOTE_ADDR'); if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent'); if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$tenant,$institution,$actor,$event,'finance','fin_pf_compliance',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $sql,array $params=[]): array { $q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC); }
    private function one(string $sql,array $params=[]): ?array { return $this->rows($sql,$params)[0]??null; }
    private function hidden(TenantContext $c): string { return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">'; }
    private function input(Request $r,string $key): string { $v=$r->input($key,'');return is_scalar($v)?trim((string)$v):''; }
    private function id(Request $r,string $key): int { $v=$r->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0; }
    private function date(Request $r,string $key): ?string { $v=$this->input($r,$key);$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $v!==''&&$d&&$d->format('Y-m-d')===$v?$v:null; }
    private function month(Request $r,string $key): ?string { $v=$this->input($r,$key);if(!preg_match('/^[0-9]{4}-[0-9]{2}$/',$v))return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v.'-01');return $d&&$d->format('Y-m-d')===$v.'-01'?$v.'-01':null; }
    private function amount(Request $r,string $key): string { $v=$this->input($r,$key);if(!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/',$v))throw new InvalidArgumentException('Enter a valid amount.');return number_format((float)$v,2,'.',''); }
    private function cents(string $v): int { return (int)round((float)$v*100); }
    private function fmt(int $v): string { return number_format($v/100,2,'.',''); }
    private function money(string|float $v): string { return '₹'.number_format((float)$v,2); }
    private function fy(string $month): string { $y=(int)substr($month,0,4);$m=(int)substr($month,5,2);$start=$m>=4?$y:$y-1;return sprintf('%04d-%02d',$start,($start+1)%100); }
    private function e(string $v): string { return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    private function page(string $html,TenantContext $c): Response
    {
        $i=(int)$c->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PF compliance</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1400px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:150px}input,select,button{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{background:#1d4ed8;color:white}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}nav{margin-bottom:1rem}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff/payroll?institution_id='.$i.'">Staff payroll</a> · <a href="/finance/tds?institution_id='.$i.'">TDS compliance</a></nav>'.$html.'</main></body></html>');
    }
}
