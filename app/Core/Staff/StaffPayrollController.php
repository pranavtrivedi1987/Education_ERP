<?php

declare(strict_types=1);

namespace EducationERP\Core\Staff;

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

final class StaffPayrollController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'staff.payroll.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $staff=$this->rows("SELECT staff_id,employee_number,first_name,last_name,designation FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND status IN ('active','on_leave') ORDER BY first_name,last_name,employee_number",[$tenant,$institution]);
        $assignments=$this->rows("SELECT a.*,s.employee_number,s.first_name,s.last_name FROM hr_staff_salary_assignments a INNER JOIN hr_staff_members s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.staff_id=a.staff_id WHERE a.tenant_id=? AND a.institution_id=? ORDER BY a.effective_from DESC,a.salary_assignment_id DESC LIMIT 300",[$tenant,$institution]);
        $runs=$this->rows("SELECT * FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? ORDER BY period_start DESC,payroll_run_id DESC LIMIT 36",[$tenant,$institution]);
        $policy=$this->one('SELECT * FROM hr_institution_payroll_attendance_policies WHERE tenant_id=? AND institution_id=?',[$tenant,$institution])??['is_enabled'=>1,'absent_factor'=>'1.0000','half_day_factor'=>'0.5000','late_factor'=>'0.0000','excused_factor'=>'0.0000'];
        $html='<h1>Staff payroll</h1><p><a href="/finance/tds?institution_id='.$institution.'">TDS deductions, challans and returns</a> · <a href="/finance/pf?institution_id='.$institution.'">PF compliance</a> · <a href="/finance/esi?institution_id='.$institution.'">ESI compliance</a> · <a href="/finance/professional-tax?institution_id='.$institution.'">Professional tax</a></p><p>Manage salary assignments and payroll. Only finalized daily attendance registers affect payroll; draft or missing registers are ignored.</p><p><strong>Calculation:</strong> monthly gross is prorated by eligible calendar days. Weighted finalized attendance days are deducted using the institution policy. Existing salary deductions are applied first; combined deductions are capped at gross pay so net pay cannot become negative.</p>';
        if($this->allows($user,$context,'staff.payroll.attendance_policy.manage')){
            $html.='<section><h2>Attendance deduction policy</h2><p>Each factor is a fraction of one day\'s gross pay: 1.00 = full daily deduction, 0.50 = half-day deduction, 0 = no deduction.</p><form method="post" action="/staff/payroll/attendance-policy">'.$this->hidden($context).'<label><input type="checkbox" name="is_enabled" value="1"'.((int)$policy['is_enabled']===1?' checked':'').'> Apply attendance deductions to new payroll runs</label><div class="grid">';
            foreach(['absent'=>'Absent factor','half_day'=>'Half-day factor','late'=>'Late factor','excused'=>'Excused factor'] as $key=>$label)$html.='<label>'.$label.'<input type="number" name="'.$key.'_factor" min="0" max="1" step="0.0001" value="'.$this->e((string)$policy[$key.'_factor']).'" required></label>';
            $html.='</div><button>Save attendance policy</button></form></section>';
        }
        $html.='<p><strong>Current policy:</strong> '.((int)$policy['is_enabled']===1?'Enabled':'Disabled').' · Absent '.$this->e((string)$policy['absent_factor']).' · Half day '.$this->e((string)$policy['half_day_factor']).' · Late '.$this->e((string)$policy['late_factor']).' · Excused '.$this->e((string)$policy['excused_factor']).'</p>';
        if($this->allows($user,$context,'staff.payroll.manage')){
            $html.='<section><h2>Assign monthly salary</h2><form method="post" action="/staff/payroll/assignment">'.$this->hidden($context).'<label>Staff member<select name="staff_id" required><option value="">Select staff</option>';
            foreach($staff as $s)$html.='<option value="'.(int)$s['staff_id'].'">'.$this->e($s['employee_number'].' — '.$s['first_name'].' '.$s['last_name'].' ('.$s['designation'].')').'</option>';
            $html.='</select></label><div class="grid"><label>Effective from<input type="date" name="effective_from" required></label><label>Effective to (optional)<input type="date" name="effective_to"></label><label>Currency<input name="currency_code" value="INR" minlength="3" maxlength="3" required></label><label>Monthly basic<input type="number" name="monthly_basic" min="0" step="0.01" required></label><label>Monthly allowances<input type="number" name="monthly_allowances" min="0" step="0.01" value="0" required></label><label>Monthly deductions<input type="number" name="monthly_deductions" min="0" step="0.01" value="0" required></label></div><label>Notes<input name="notes" maxlength="500"></label><button>Save salary assignment</button></form></section>';
            $html.='<section><h2>Prepare monthly payroll</h2><form method="post" action="/staff/payroll/create">'.$this->hidden($context).'<label>Payroll month<input type="month" name="payroll_month" required></label><button>Create draft payroll</button></form></section>';
        }
        $html.='<section><h2>Salary assignments</h2><table><tr><th>Employee</th><th>Effective period</th><th>Basic</th><th>Allowances</th><th>Deductions</th><th>Currency</th><th>Status</th></tr>';
        foreach($assignments as $a)$html.='<tr><td>'.$this->e($a['employee_number'].' — '.$a['first_name'].' '.$a['last_name']).'</td><td>'.$this->e($a['effective_from'].' to '.($a['effective_to']??'open')).'</td><td>'.$this->money($a['monthly_basic']).'</td><td>'.$this->money($a['monthly_allowances']).'</td><td>'.$this->money($a['monthly_deductions']).'</td><td>'.$this->e($a['currency_code']).'</td><td>'.$this->e($a['status']).'</td></tr>';
        if($assignments===[])$html.='<tr><td colspan="7">No salary assignments yet.</td></tr>';
        $html.='</table></section><section><h2>Payroll runs</h2><table><tr><th>Period</th><th>Run</th><th>Staff</th><th>Gross</th><th>Deductions</th><th>Net</th><th>Status / action</th></tr>';
        foreach($runs as $run){
            $html.='<tr><td>'.$this->e($run['period_start'].' to '.$run['period_end']).'</td><td>'.$this->e($run['run_number']).'</td><td>'.(int)$run['staff_count'].'</td><td>'.$this->money($run['gross_total']).' '.$this->e($run['currency_code']).'</td><td>'.$this->money($run['deduction_total']).'</td><td>'.$this->money($run['net_total']).'</td><td>'.$this->e($run['status']).' · <a href="/staff/payroll/run?institution_id='.$institution.'&payroll_run_id='.(int)$run['payroll_run_id'].'">Open</a></td></tr>';
        }
        if($runs===[])$html.='<tr><td colspan="7">No payroll runs yet.</td></tr>';
        $html.='</table></section>';
        return $this->page($html,$context);
    }

    public function saveAssignment(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.payroll.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $staffId=$this->id($request,'staff_id');$from=$this->date($request,'effective_from');$to=$this->date($request,'effective_to');
            $currency=strtoupper($this->input($request,'currency_code'));$basic=$this->amount($request,'monthly_basic');$allowance=$this->amount($request,'monthly_allowances');$deduction=$this->amount($request,'monthly_deductions');$notes=mb_substr($this->input($request,'notes'),0,500);
            if($staffId<1||$from===null||($this->input($request,'effective_to')!==''&&$to===null)||($to!==null&&$to<$from))throw new \InvalidArgumentException('Enter a valid staff member and effective date range.');
            if(!preg_match('/^[A-Z]{3}$/',$currency))throw new \InvalidArgumentException('Currency must be a three-letter ISO code.');
            if(StaffPayrollMoneyPolicy::toCents($basic)+StaffPayrollMoneyPolicy::toCents($allowance)<StaffPayrollMoneyPolicy::toCents($deduction))throw new \InvalidArgumentException('Monthly deductions cannot exceed basic plus allowances.');
            $this->db->beginTransaction();
            $staff=$this->one('SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? FOR UPDATE',[$tenant,$institution,$staffId]);
            if(!$staff)throw new \InvalidArgumentException('Staff member not found in this institution.');
            $overlap=$this->one("SELECT salary_assignment_id FROM hr_staff_salary_assignments WHERE tenant_id=? AND institution_id=? AND staff_id=? AND status='active' AND effective_from<=COALESCE(?, '9999-12-31') AND (effective_to IS NULL OR effective_to>=?) LIMIT 1 FOR UPDATE",[$tenant,$institution,$staffId,$to,$from]);
            if($overlap)throw new \InvalidArgumentException('This salary period overlaps an existing active assignment. End the earlier assignment before adding another.');
            $q=$this->db->prepare("INSERT INTO hr_staff_salary_assignments (tenant_id,institution_id,staff_id,effective_from,effective_to,currency_code,monthly_basic,monthly_allowances,monthly_deductions,status,notes,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,'active',?,?,?)");
            $q->execute([$tenant,$institution,$staffId,$from,$to,$currency,$basic,$allowance,$deduction,$notes?:null,$user->userId,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($request,$tenant,$institution,$user->userId,'staff.salary_assignment.created',$id,['staff_id'=>$staffId,'effective_from'=>$from,'effective_to'=>$to,'currency_code'=>$currency],'hr_staff_salary_assignments');
            $this->db->commit();return Response::redirect('/staff/payroll?institution_id='.$institution);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Salary assignment failed: '.$e->getMessage());return Response::html('Unable to save salary assignment.',500);}
    }

    public function saveAttendancePolicy(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.payroll.attendance_policy.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$factors=[];
        foreach(['absent','half_day','late','excused'] as $key){$raw=$this->input($request,$key.'_factor');try{$factors[$key]=StaffPayrollMoneyPolicy::formatFactor(StaffPayrollMoneyPolicy::factorUnits($raw));}catch(\InvalidArgumentException){return Response::html('All attendance factors must be numeric values between 0 and 1 with up to four decimal places.',422);}}
        $enabled=$request->input('is_enabled')==='1'?1:0;
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO hr_institution_payroll_attendance_policies (tenant_id,institution_id,is_enabled,absent_factor,half_day_factor,late_factor,excused_factor,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE is_enabled=VALUES(is_enabled),absent_factor=VALUES(absent_factor),half_day_factor=VALUES(half_day_factor),late_factor=VALUES(late_factor),excused_factor=VALUES(excused_factor),updated_by_user_id=VALUES(updated_by_user_id)');
            $q->execute([$tenant,$institution,$enabled,$factors['absent'],$factors['half_day'],$factors['late'],$factors['excused'],$user->userId]);
            $this->audit($request,$tenant,$institution,$user->userId,'staff.payroll.attendance_policy.updated',$institution,['enabled'=>$enabled,'factors'=>$factors],'hr_institution_payroll_attendance_policies');
            $this->db->commit();return Response::redirect('/staff/payroll?institution_id='.$institution);
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Attendance payroll policy update failed: '.$e->getMessage());return Response::html('Unable to save attendance deduction policy.',500);}
    }

    public function createRun(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.payroll.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$month=$this->input($request,'payroll_month');
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$month))return Response::html('Select a valid payroll month.',422);
        $start=$month.'-01';$end=(new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');$calendarDays=(int)(new \DateTimeImmutable($start))->format('t');
        try{
            $this->db->beginTransaction();
            $exists=$this->one('SELECT payroll_run_id FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND period_start=? AND period_end=? FOR UPDATE',[$tenant,$institution,$start,$end]);
            if($exists)throw new \InvalidArgumentException('A payroll run already exists for this month.');
            $eligible=$this->rows("SELECT s.staff_id,s.employee_number,s.first_name,s.middle_name,s.last_name,s.designation,s.hire_date,s.exit_date,a.salary_assignment_id,a.currency_code,a.monthly_basic,a.monthly_allowances,a.monthly_deductions,a.effective_from,a.effective_to FROM hr_staff_members s INNER JOIN hr_staff_salary_assignments a ON a.tenant_id=s.tenant_id AND a.institution_id=s.institution_id AND a.staff_id=s.staff_id AND a.status='active' AND a.effective_from<=? AND (a.effective_to IS NULL OR a.effective_to>=?) WHERE s.tenant_id=? AND s.institution_id=? AND s.hire_date<=? AND (s.exit_date IS NULL OR s.exit_date>=?) AND s.status IN ('active','on_leave','resigned','retired') ORDER BY s.employee_number FOR UPDATE",[$end,$start,$tenant,$institution,$end,$start]);
            if($eligible===[])throw new \InvalidArgumentException('No staff have a salary assignment covering this month.');
            $currencies=array_values(array_unique(array_column($eligible,'currency_code')));if(count($currencies)!==1)throw new \InvalidArgumentException('A payroll run must use one currency. Prepare separate runs after assigning a consistent currency.');
            $policy=$this->one('SELECT * FROM hr_institution_payroll_attendance_policies WHERE tenant_id=? AND institution_id=? FOR UPDATE',[$tenant,$institution])??['is_enabled'=>1,'absent_factor'=>'1.0000','half_day_factor'=>'0.5000','late_factor'=>'0.0000','excused_factor'=>'0.0000'];
            $factors=['absent'=>(string)$policy['absent_factor'],'half_day'=>(string)$policy['half_day_factor'],'late'=>(string)$policy['late_factor'],'excused'=>(string)$policy['excused_factor']];
            if((int)$policy['is_enabled']!==1)$factors=['absent'=>'0.0000','half_day'=>'0.0000','late'=>'0.0000','excused'=>'0.0000'];
            $attendanceRows=$this->rows("SELECT r.staff_id,s.attendance_date,r.attendance_status FROM hr_staff_attendance_records r INNER JOIN hr_staff_attendance_sessions s ON s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.attendance_session_id=r.attendance_session_id WHERE r.tenant_id=? AND r.institution_id=? AND s.status='finalized' AND s.attendance_date BETWEEN ? AND ? ORDER BY r.staff_id,s.attendance_date",[$tenant,$institution,$start,$end]);
            $attendanceByStaff=[];foreach($attendanceRows as $ar)$attendanceByStaff[(int)$ar['staff_id']][$ar['attendance_date']]=$ar['attendance_status'];
            $number='PAY-'.$month.'-'.strtoupper(bin2hex(random_bytes(3)));
            $q=$this->db->prepare("INSERT INTO hr_payroll_runs (tenant_id,institution_id,period_start,period_end,run_number,status,currency_code,created_by_user_id) VALUES (?,?,?,?,?,'draft',?,?)");
            $q->execute([$tenant,$institution,$start,$end,$number,$currencies[0],$user->userId]);$runId=(int)$this->db->lastInsertId();
            $insert=$this->db->prepare('INSERT INTO hr_payroll_items (tenant_id,institution_id,payroll_run_id,staff_id,salary_assignment_id,employee_number,staff_name,designation,calendar_days,paid_days,basic_amount,allowance_amount,deduction_amount,base_deduction_amount,attendance_absent_days,attendance_half_days,attendance_late_days,attendance_excused_days,attendance_absent_factor,attendance_half_day_factor,attendance_late_factor,attendance_excused_factor,attendance_deduction_amount,gross_amount,net_amount) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $grossTotal=0;$deductionTotal=0;$netTotal=0;$itemCount=0;$seenStaff=[];
            foreach($eligible as $s){
                $staffKey=(int)$s['staff_id'];if(isset($seenStaff[$staffKey]))throw new \InvalidArgumentException('More than one salary assignment overlaps this month for a staff member. Keep one assignment per staff member per payroll month.');$seenStaff[$staffKey]=true;
                $eligibleFrom=max($start,$s['hire_date'],$s['effective_from']);$eligibleTo=min($end,$s['exit_date']??$end,$s['effective_to']??$end);
                if($eligibleFrom>$eligibleTo)continue;
                $paidDays=(int)(new \DateTimeImmutable($eligibleFrom))->diff(new \DateTimeImmutable($eligibleTo))->days+1;
                if($paidDays<1)continue;
                $basic=StaffPayrollMoneyPolicy::prorateCents((string)$s['monthly_basic'],$paidDays,$calendarDays);$allowance=StaffPayrollMoneyPolicy::prorateCents((string)$s['monthly_allowances'],$paidDays,$calendarDays);$baseDeduction=StaffPayrollMoneyPolicy::prorateCents((string)$s['monthly_deductions'],$paidDays,$calendarDays);$gross=$basic+$allowance;$baseDeduction=min($baseDeduction,$gross);
                $attendanceCounts=['absent'=>0,'half_day'=>0,'late'=>0,'excused'=>0];
                foreach(($attendanceByStaff[(int)$s['staff_id']]??[]) as $attendanceDate=>$attendanceStatus){if($attendanceDate<$eligibleFrom||$attendanceDate>$eligibleTo)continue;if(array_key_exists($attendanceStatus,$attendanceCounts))$attendanceCounts[$attendanceStatus]++;}
                $dailyGross=StaffPayrollMoneyPolicy::toCents((string)$s['monthly_basic'])+StaffPayrollMoneyPolicy::toCents((string)$s['monthly_allowances']);$calc=StaffAttendancePayrollCalculator::calculate($gross,$dailyGross,$calendarDays,$attendanceCounts,$factors,$baseDeduction);
                $deduction=$calc['total_deduction_cents'];$attendanceDeduction=$calc['attendance_deduction_cents'];$net=$calc['net_cents'];
                $name=trim($s['first_name'].' '.($s['middle_name']??'').' '.($s['last_name']??''));
                $insert->execute([$tenant,$institution,$runId,(int)$s['staff_id'],(int)$s['salary_assignment_id'],$s['employee_number'],$name,$s['designation'],$calendarDays,$paidDays,StaffPayrollMoneyPolicy::formatCents($basic),StaffPayrollMoneyPolicy::formatCents($allowance),StaffPayrollMoneyPolicy::formatCents($deduction),StaffPayrollMoneyPolicy::formatCents($baseDeduction),$attendanceCounts['absent'],$attendanceCounts['half_day'],$attendanceCounts['late'],$attendanceCounts['excused'],$factors['absent'],$factors['half_day'],$factors['late'],$factors['excused'],StaffPayrollMoneyPolicy::formatCents($attendanceDeduction),StaffPayrollMoneyPolicy::formatCents($gross),StaffPayrollMoneyPolicy::formatCents($net)]);
                $grossTotal+=$gross;$deductionTotal+=$deduction;$netTotal+=$net;$itemCount++;
            }
            if($itemCount===0)throw new \InvalidArgumentException('No eligible paid days were found for this payroll month.');
            $update=$this->db->prepare('UPDATE hr_payroll_runs SET staff_count=?,gross_total=?,deduction_total=?,net_total=? WHERE tenant_id=? AND institution_id=? AND payroll_run_id=?');
            $update->execute([$itemCount,StaffPayrollMoneyPolicy::formatCents($grossTotal),StaffPayrollMoneyPolicy::formatCents($deductionTotal),StaffPayrollMoneyPolicy::formatCents($netTotal),$tenant,$institution,$runId]);
            $this->audit($request,$tenant,$institution,$user->userId,'staff.payroll_run.created',$runId,['period_start'=>$start,'period_end'=>$end,'staff_count'=>$itemCount,'net_total'=>StaffPayrollMoneyPolicy::formatCents($netTotal)]);
            $this->db->commit();return Response::redirect('/staff/payroll/run?institution_id='.$institution.'&payroll_run_id='.$runId);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Payroll run creation failed: '.$e->getMessage());return Response::html('Unable to prepare payroll run.',500);}
    }

    public function run(Request $request): Response
    {
        $scope=$this->scope($request,'staff.payroll.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'payroll_run_id');
        $run=$this->one('SELECT * FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND payroll_run_id=?',[$tenant,$institution,$id]);
        if(!$run)return Response::html('Payroll run not found.',404);
        $items=$this->rows('SELECT * FROM hr_payroll_items WHERE tenant_id=? AND institution_id=? AND payroll_run_id=? ORDER BY employee_number',[$tenant,$institution,$id]);
        $accrual=$this->one('SELECT a.status,a.salary_expense_amount,a.deductions_payable_amount,a.net_payable_amount,j.voucher_number FROM acc_payroll_accruals a LEFT JOIN acc_journals j ON j.tenant_id=a.tenant_id AND j.institution_id=a.institution_id AND j.journal_id=a.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.payroll_run_id=?',[$tenant,$institution,$id]);
        $html='<h1>Payroll '.$this->e($run['period_start']).'</h1><p>Run '.$this->e($run['run_number']).' · '.$this->e($run['status']).' · '.$this->e($run['currency_code']).'</p><p>Gross '.$this->money($run['gross_total']).' · Deductions '.$this->money($run['deduction_total']).' · Net '.$this->money($run['net_total']).'</p><p>Only finalized attendance is included. Counts, policy factors, and deductions are snapshotted and later changes never alter this run.</p>';
        if($accrual!==null)$html.='<p><strong>Accounting accrual:</strong> '.$this->e($accrual['status']).($accrual['voucher_number']!==null?' · Voucher '.$this->e($accrual['voucher_number']):' · No journal required because earned salary expense is zero').' · Salary expense '.$this->money($accrual['salary_expense_amount']).' · Deductions payable '.$this->money($accrual['deductions_payable_amount']).' · Net payable '.$this->money($accrual['net_payable_amount']).'</p>';
        $html.='<table><tr><th>Employee</th><th>Paid days</th><th>Absent</th><th>Half days</th><th>Attendance deduction</th><th>Total deductions</th><th>Net</th><th>Payslip</th><th>Payment record</th></tr>';
        foreach($items as $item)$html.='<tr><td>'.$this->e($item['employee_number'].' — '.$item['staff_name']).'</td><td>'.$this->e($item['paid_days']).'/'.(int)$item['calendar_days'].'</td><td>'.$this->e($item['attendance_absent_days']).'</td><td>'.$this->e($item['attendance_half_days']).'</td><td>'.$this->money($item['attendance_deduction_amount']).'</td><td>'.$this->money($item['deduction_amount']).'</td><td>'.$this->money($item['net_amount']).'</td><td><a href="/staff/payroll/payslip?institution_id='.$institution.'&payroll_item_id='.(int)$item['payroll_item_id'].'">View</a></td><td><a href="/staff/payroll/payments?institution_id='.$institution.'&payroll_item_id='.(int)$item['payroll_item_id'].'">Payments</a></td></tr>';
        if($items===[])$html.='<tr><td colspan="9">No payroll items.</td></tr>';
        $html.='</table>';
        if($run['status']==='draft'&&$this->allows($user,$context,'staff.payroll.finalize'))$html.='<form method="post" action="/staff/payroll/finalize">'.$this->hidden($context).'<input type="hidden" name="payroll_run_id" value="'.$id.'"><button>Finalize payroll and lock payslips</button></form>';
        return $this->page($html,$context);
    }

    public function finalize(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.payroll.finalize',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'payroll_run_id');
        try{
            $this->db->beginTransaction();$run=$this->one("SELECT payroll_run_id,status FROM hr_payroll_runs WHERE tenant_id=? AND institution_id=? AND payroll_run_id=? FOR UPDATE",[$tenant,$institution,$id]);
            if(!$run||$run['status']!=='draft')throw new \InvalidArgumentException('Only an existing draft payroll run can be finalized.');
            $count=(int)$this->one('SELECT COUNT(*) AS total FROM hr_payroll_items WHERE tenant_id=? AND institution_id=? AND payroll_run_id=?',[$tenant,$institution,$id])['total'];
            if($count<1)throw new \InvalidArgumentException('An empty payroll run cannot be finalized.');
            \EducationERP\Core\Accounting\PayrollAccrualPoster::post($this->db,$tenant,$institution,$id,$user->userId);
            $q=$this->db->prepare("UPDATE hr_payroll_runs SET status='finalized',finalized_by_user_id=?,finalized_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND payroll_run_id=? AND status='draft'");
            $q->execute([$user->userId,$tenant,$institution,$id]);if($q->rowCount()!==1)throw new \RuntimeException('Payroll run changed during finalization.');
            $this->audit($request,$tenant,$institution,$user->userId,'staff.payroll_run.finalized',$id,['staff_count'=>$count]);
            $this->db->commit();return Response::redirect('/staff/payroll/run?institution_id='.$institution.'&payroll_run_id='.$id);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Payroll finalization failed: '.$e->getMessage());return Response::html('Unable to finalize payroll.',500);}
    }


    public function payments(Request $request): Response
    {
        $scope=$this->scope($request,'staff.payroll.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'payroll_item_id');
        $item=$this->one("SELECT i.*,r.period_start,r.period_end,r.run_number,r.status AS run_status,r.currency_code FROM hr_payroll_items i INNER JOIN hr_payroll_runs r ON r.tenant_id=i.tenant_id AND r.institution_id=i.institution_id AND r.payroll_run_id=i.payroll_run_id WHERE i.tenant_id=? AND i.institution_id=? AND i.payroll_item_id=?",[$tenant,$institution,$id]);
        if(!$item)return Response::html('Payroll item not found.',404);
        $payments=$this->rows('SELECT p.*,u.username,pr.reversal_reference,pr.reversed_on FROM hr_payroll_payments p INNER JOIN auth_users u ON u.tenant_id=p.tenant_id AND u.user_id=p.recorded_by_user_id LEFT JOIN hr_payroll_payment_reversals pr ON pr.tenant_id=p.tenant_id AND pr.institution_id=p.institution_id AND pr.payroll_payment_id=p.payroll_payment_id WHERE p.tenant_id=? AND p.institution_id=? AND p.payroll_item_id=? ORDER BY p.paid_on DESC,p.payroll_payment_id DESC',[$tenant,$institution,$id]);
        $paid=0;foreach($payments as $payment){if($payment['reversal_reference']===null)$paid+=StaffPayrollMoneyPolicy::toCents((string)$payment['amount']);}
        $net=StaffPayrollMoneyPolicy::toCents((string)$item['net_amount']);$outstanding=max(0,$net-$paid);
        $html='<h1>Payroll payment record</h1><p>'.$this->e($item['staff_name']).' · '.$this->e($item['employee_number']).' · '.$this->e($item['period_start']).'</p><p>Net payable: '.$this->money($item['net_amount']).' '.$this->e($item['currency_code']).' · Paid: '.$this->money(StaffPayrollMoneyPolicy::formatCents($paid)).' · Outstanding: '.$this->money(StaffPayrollMoneyPolicy::formatCents($outstanding)).'</p><p>These entries record payments completed outside this application. No bank, UPI, or payment transfer is initiated. Reversals are audited and do not delete the original payment history.</p>';
        if($item['run_status']==='finalized'&&$outstanding>0&&$this->allows($user,$context,'staff.payroll.pay')){
            $html.='<form method="post" action="/staff/payroll/payment">'.$this->hidden($context).'<input type="hidden" name="payroll_item_id" value="'.$id.'"><h2>Record a completed payment</h2><div class="grid"><label>Amount ('.$this->e($item['currency_code']).')<input type="number" name="amount" min="0.01" max="'.StaffPayrollMoneyPolicy::formatCents($outstanding).'" step="0.01" required></label><label>Payment date<input type="date" name="paid_on" required></label><label>Method<select name="payment_method" required><option value="bank_transfer">Bank transfer</option><option value="upi">UPI</option><option value="cheque">Cheque</option><option value="cash">Cash</option><option value="other">Other</option></select></label><label>Unique payment reference<input name="payment_reference" minlength="3" maxlength="100" required></label></div><label>Notes<input name="notes" maxlength="500"></label><button>Save payment record</button></form>';
        }
        $html.='<h2>Payment history</h2><table><tr><th>Date</th><th>Method</th><th>Reference</th><th>Amount</th><th>Status</th><th>Recorded by</th><th>Correction</th></tr>';
        foreach($payments as $payment){
            $reversed=$payment['reversal_reference']!==null;
            $html.='<tr><td>'.$this->e($payment['paid_on']).'</td><td>'.$this->e(str_replace('_',' ',$payment['payment_method'])).'</td><td>'.$this->e($payment['payment_reference']).'</td><td>'.$this->money($payment['amount']).' '.$this->e($item['currency_code']).'</td><td>'.($reversed?'Reversed on '.$this->e((string)$payment['reversed_on']):'Active').'</td><td>'.$this->e($payment['username']).'</td><td>';
            if(!$reversed&&$this->allows($user,$context,'staff.payroll.pay')){
                $html.='<form method="post" action="/staff/payroll/payment/reverse">'.$this->hidden($context).'<input type="hidden" name="payroll_payment_id" value="'.(int)$payment['payroll_payment_id'].'"><label>Reversal reference<input name="reversal_reference" minlength="3" maxlength="100" required></label><label>Reason<input name="reason" minlength="10" maxlength="500" required></label><button>Reverse payment</button></form>';
            }elseif($reversed){$html.='Reversal: '.$this->e((string)$payment['reversal_reference']);}
            $html.='</td></tr>';
        }
        if($payments===[])$html.='<tr><td colspan="7">No payments recorded.</td></tr>';
        $html.='</table><p><a href="/staff/payroll/run?institution_id='.$institution.'&payroll_run_id='.(int)$item['payroll_run_id'].'">Back to payroll run</a></p>';
        return $this->page($html,$context);
    }

    public function reversePayment(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.payroll.pay',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $paymentId=$this->id($request,'payroll_payment_id');$reference=$this->input($request,'reversal_reference');$reason=mb_substr($this->input($request,'reason'),0,500);
        if($paymentId<1||strlen($reference)<3||strlen($reference)>100||mb_strlen($reason)<10)return Response::html('Enter a valid payment, reversal reference, and reason of at least 10 characters.',422);
        try{
            $this->db->beginTransaction();
            $payment=$this->one("SELECT p.*,i.payroll_run_id,i.net_amount,r.status AS run_status,r.currency_code FROM hr_payroll_payments p INNER JOIN hr_payroll_items i ON i.tenant_id=p.tenant_id AND i.institution_id=p.institution_id AND i.payroll_item_id=p.payroll_item_id INNER JOIN hr_payroll_runs r ON r.tenant_id=i.tenant_id AND r.institution_id=i.institution_id AND r.payroll_run_id=i.payroll_run_id WHERE p.tenant_id=? AND p.institution_id=? AND p.payroll_payment_id=? FOR UPDATE",[$tenant,$institution,$paymentId]);
            if(!$payment||$payment['run_status']!=='finalized')throw new \InvalidArgumentException('Only payments belonging to finalized payroll runs can be reversed.');
            if($this->one('SELECT payroll_payment_reversal_id FROM hr_payroll_payment_reversals WHERE tenant_id=? AND institution_id=? AND payroll_payment_id=? FOR UPDATE',[$tenant,$institution,$paymentId]))throw new \InvalidArgumentException('This payroll payment has already been reversed.');
            $event=$this->one('SELECT * FROM acc_source_events WHERE tenant_id=? AND institution_id=? AND source_key=\'payroll_payment\' AND source_id=? FOR UPDATE',[$tenant,$institution,$paymentId]);
            if(!$event)throw new \InvalidArgumentException('The accounting source event is missing; this payment cannot be safely reversed.');
            if(!in_array($event['status'],['pending','posted'],true))throw new \InvalidArgumentException('This accounting source event is not eligible for reversal.');
            $insert=$this->db->prepare('INSERT INTO hr_payroll_payment_reversals (tenant_id,institution_id,payroll_payment_id,reversal_reference,reason,reversed_on,created_by_user_id) VALUES (?,?,?,?,?,?,?)');
            $reversedOn=gmdate('Y-m-d');
            $insert->execute([$tenant,$institution,$paymentId,$reference,$reason,$reversedOn,$user->userId]);
            $reversalId=(int)$this->db->lastInsertId();
            $reversalJournalId=null;
            if($event['status']==='pending'){
                $cancel=$this->db->prepare("UPDATE acc_source_events SET status='cancelled' WHERE tenant_id=? AND institution_id=? AND event_id=? AND status='pending'");
                $cancel->execute([$tenant,$institution,(int)$event['event_id']]);
                if($cancel->rowCount()!==1)throw new \InvalidArgumentException('The pending accounting event changed; retry the reversal.');
            }else{
                $originalJournalId=(int)($event['journal_id']??0);
                if($originalJournalId<1)throw new \InvalidArgumentException('The posted accounting event has no journal voucher.');
                $original=$this->one('SELECT * FROM acc_journals WHERE tenant_id=? AND institution_id=? AND journal_id=? FOR UPDATE',[$tenant,$institution,$originalJournalId]);
                if(!$original||$original['status']!=='posted'||$original['source_key']!=='payroll_payment'||(int)$original['source_id']!==$paymentId)throw new \InvalidArgumentException('The original payroll payment journal is not in a reversible state.');
                \EducationERP\Core\Accounting\AccountingPeriodGuard::assertOpen($this->db,$tenant,$institution,$reversedOn);
                \EducationERP\Core\Accounting\BankReconciliationGuard::lockAndAssertReversalAllowed($this->db,$tenant,$institution,$originalJournalId);
                $lines=$this->rows('SELECT account_id,line_description,debit_amount,credit_amount FROM acc_journal_lines WHERE tenant_id=? AND institution_id=? AND journal_id=? ORDER BY journal_line_id',[$tenant,$institution,$originalJournalId]);
                if(count($lines)<2)throw new \InvalidArgumentException('The original payment journal has no valid lines to reverse.');
                $voucher='PAYREV-'.$reversalId;
                $q=$this->db->prepare("INSERT INTO acc_journals(tenant_id,institution_id,voucher_number,journal_date,narration,source_key,source_id,status,created_by_user_id,posted_by_user_id,posted_at) VALUES(?,?,?,?,?,'payroll_payment_reversal',?,'posted',?,?,UTC_TIMESTAMP(6))");
                $q->execute([$tenant,$institution,$voucher,$reversedOn,'Payroll payment reversal '.$reference.': '.mb_substr($reason,0,350),$reversalId,$user->userId,$user->userId]);
                $reversalJournalId=(int)$this->db->lastInsertId();
                $line=$this->db->prepare('INSERT INTO acc_journal_lines(tenant_id,institution_id,journal_id,account_id,line_description,debit_amount,credit_amount) VALUES(?,?,?,?,?,?,?)');
                foreach($lines as $row)$line->execute([$tenant,$institution,$reversalJournalId,(int)$row['account_id'],'Payroll payment reversal: '.(string)($row['line_description']??''),$row['credit_amount'],$row['debit_amount']]);
                $update=$this->db->prepare("UPDATE acc_journals SET status='reversed',reversal_journal_id=? WHERE tenant_id=? AND institution_id=? AND journal_id=? AND status='posted' AND reversal_journal_id IS NULL");
                $update->execute([$reversalJournalId,$tenant,$institution,$originalJournalId]);
                if($update->rowCount()!==1)throw new \InvalidArgumentException('The original payment journal was concurrently changed.');
                $eventUpdate=$this->db->prepare("UPDATE acc_source_events SET status='reversed' WHERE tenant_id=? AND institution_id=? AND event_id=? AND status='posted' AND journal_id=?");
                $eventUpdate->execute([$tenant,$institution,(int)$event['event_id'],$originalJournalId]);
                if($eventUpdate->rowCount()!==1)throw new \InvalidArgumentException('The original accounting source event changed during reversal.');
                $save=$this->db->prepare('UPDATE hr_payroll_payment_reversals SET reversal_journal_id=? WHERE tenant_id=? AND institution_id=? AND payroll_payment_reversal_id=?');
                $save->execute([$reversalJournalId,$tenant,$institution,$reversalId]);
            }
            $this->audit($request,$tenant,$institution,$user->userId,'staff.payroll_payment.reversed',$paymentId,['reversal_id'=>$reversalId,'reversal_reference'=>$reference,'reason'=>$reason,'reversal_journal_id'=>$reversalJournalId],'hr_payroll_payments');
            $this->db->commit();
            return Response::redirect('/staff/payroll/payments?institution_id='.$institution.'&payroll_item_id='.(int)$payment['payroll_item_id']);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(\PDOException $e){if($this->db->inTransaction())$this->db->rollBack();if($e->getCode()==='23000')return Response::html('That reversal reference is already used or the payment was already reversed.',422);error_log('Payroll payment reversal failed: '.$e->getMessage());return Response::html('Unable to reverse payroll payment.',500);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Payroll payment reversal failed: '.$e->getMessage());return Response::html('Unable to reverse payroll payment.',500);}
    }

    public function recordPayment(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.payroll.pay',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'payroll_item_id');
        $amount=$this->input($request,'amount');$date=$this->date($request,'paid_on');$method=$this->input($request,'payment_method');$reference=$this->input($request,'payment_reference');$notes=mb_substr($this->input($request,'notes'),0,500);
        if(!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/',$amount)||$date===null||!in_array($method,['bank_transfer','upi','cheque','cash','other'],true)||strlen($reference)<3||strlen($reference)>100)return Response::html('Enter a valid amount, date, method, and unique payment reference.',422);
        try{$amountCents=StaffPayrollMoneyPolicy::toCents($amount);}catch(\InvalidArgumentException){return Response::html('Enter a valid amount with up to two decimal places.',422);}if($amountCents<1)return Response::html('Payment amount must be greater than zero.',422);
        try{
            $this->db->beginTransaction();
            $item=$this->one("SELECT i.payroll_item_id,i.net_amount,i.payroll_run_id,r.status AS run_status,r.currency_code FROM hr_payroll_items i INNER JOIN hr_payroll_runs r ON r.tenant_id=i.tenant_id AND r.institution_id=i.institution_id AND r.payroll_run_id=i.payroll_run_id WHERE i.tenant_id=? AND i.institution_id=? AND i.payroll_item_id=? FOR UPDATE",[$tenant,$institution,$id]);
            if(!$item||$item['run_status']!=='finalized')throw new \InvalidArgumentException('Payments can only be recorded against an item in a finalized payroll run.');
            $paidRow=$this->one('SELECT COALESCE(SUM(CASE WHEN pr.payroll_payment_reversal_id IS NULL THEN p.amount ELSE 0 END),0) AS paid_total FROM hr_payroll_payments p LEFT JOIN hr_payroll_payment_reversals pr ON pr.tenant_id=p.tenant_id AND pr.institution_id=p.institution_id AND pr.payroll_payment_id=p.payroll_payment_id WHERE p.tenant_id=? AND p.institution_id=? AND p.payroll_item_id=?',[$tenant,$institution,$id]);
            $paidCents=StaffPayrollMoneyPolicy::toCents((string)$paidRow['paid_total']);$netCents=StaffPayrollMoneyPolicy::toCents((string)$item['net_amount']);
            if($amountCents>$netCents-$paidCents)throw new \InvalidArgumentException('Payment exceeds the outstanding net payable amount.');
            $q=$this->db->prepare('INSERT INTO hr_payroll_payments (tenant_id,institution_id,payroll_item_id,payment_reference,payment_method,amount,paid_on,notes,recorded_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$id,$reference,$method,StaffPayrollMoneyPolicy::formatCents($amountCents),$date,$notes?:null,$user->userId]);
            $paymentId=(int)$this->db->lastInsertId();
            $this->audit($request,$tenant,$institution,$user->userId,'staff.payroll_payment.recorded',$paymentId,['payroll_item_id'=>$id,'amount'=>StaffPayrollMoneyPolicy::formatCents($amountCents),'payment_reference'=>$reference,'payment_method'=>$method],'hr_payroll_payments');
            \EducationERP\Core\Accounting\AccountingSourcePoster::record($this->db,$tenant,$institution,$user->userId,'payroll_payment',$paymentId,$date,'Payroll payment '.$reference,StaffPayrollMoneyPolicy::formatCents($amountCents),(string)$item['currency_code']);
            $this->db->commit();return Response::redirect('/staff/payroll/payments?institution_id='.$institution.'&payroll_item_id='.$id);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(\PDOException $e){if($this->db->inTransaction())$this->db->rollBack();if($e->getCode()==='23000')return Response::html('That payment reference is already used in this institution.',422);error_log('Payroll payment failed: '.$e->getMessage());return Response::html('Unable to record payroll payment.',500);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Payroll payment failed: '.$e->getMessage());return Response::html('Unable to record payroll payment.',500);}
    }

    public function payslip(Request $request): Response
    {
        $scope=$this->scope($request,'staff.payroll.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'payroll_item_id');
        $item=$this->one("SELECT i.*,r.period_start,r.period_end,r.run_number,r.status AS run_status,r.currency_code AS run_currency FROM hr_payroll_items i INNER JOIN hr_payroll_runs r ON r.tenant_id=i.tenant_id AND r.institution_id=i.institution_id AND r.payroll_run_id=i.payroll_run_id WHERE i.tenant_id=? AND i.institution_id=? AND i.payroll_item_id=?",[$tenant,$institution,$id]);
        if(!$item)return Response::html('Payslip not found.',404);
        if($item['run_status']!=='finalized')return Response::html('Payslips are available only after payroll is finalized.',403);
        $html='<h1>Payslip</h1><p><strong>'.$this->e($item['staff_name']).'</strong> · '.$this->e($item['employee_number']).'</p><p>'.$this->e($item['designation']).'</p><p>Payroll period: '.$this->e($item['period_start']).' to '.$this->e($item['period_end']).'</p><p>Run: '.$this->e($item['run_number']).' · Paid days: '.$this->e($item['paid_days']).'/'.(int)$item['calendar_days'].'</p><table><tr><th>Earnings</th><th>Amount ('.$this->e($item['run_currency']).')</th></tr><tr><td>Basic</td><td>'.$this->money($item['basic_amount']).'</td></tr><tr><td>Allowances</td><td>'.$this->money($item['allowance_amount']).'</td></tr><tr><th>Gross</th><th>'.$this->money($item['gross_amount']).'</th></tr><tr><td>Base salary deductions</td><td>'.$this->money($item['base_deduction_amount']).'</td></tr><tr><td>Attendance deduction (absent '.$this->e($item['attendance_absent_days']).', half-day '.$this->e($item['attendance_half_days']).', late '.$this->e($item['attendance_late_days']).', excused '.$this->e($item['attendance_excused_days']).')</td><td>'.$this->money($item['attendance_deduction_amount']).'</td></tr><tr><th>Total deductions</th><th>'.$this->money($item['deduction_amount']).'</th></tr><tr><th>Net payable</th><th>'.$this->money($item['net_amount']).'</th></tr></table><p><button onclick="window.print()">Print payslip</button></p>';
        return $this->page($html,$context);
    }

    private function scope(Request $r,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission or the staff module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(Request $r,int $t,int $i,int $u,string $event,int $id,array $data,string $entityType='hr_payroll_runs'):void
    {
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'hr',$entityType,(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $s,array $p=[]):array{$q=$this->db->prepare($s);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $s,array $p=[]):?array{return $this->rows($s,$p)[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;$html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff payroll</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff?institution_id='.$i.'">Staff directory</a> · <a href="/staff/payroll?institution_id='.$i.'">Staff payroll</a></nav>'.$body.'</main></body></html>';return Response::html($html);}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function date(Request $r,string $k):?string{$v=$this->input($r,$k);if($v==='')return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v?$v:null;}
    private function amount(Request $r,string $k):string{return StaffPayrollMoneyPolicy::normalizeAmount($this->input($r,$k));}

    private function money(string|int|float $v):string{return StaffPayrollMoneyPolicy::formatCents(StaffPayrollMoneyPolicy::toCents((string)$v),true);}
    private function moneyCents(int $cents):string{return StaffPayrollMoneyPolicy::formatCents($cents,true);}
    private function csrf(Request $r):bool{$t=$r->input('csrf_token');return is_string($t)&&CsrfTokenManager::isValid($t);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
