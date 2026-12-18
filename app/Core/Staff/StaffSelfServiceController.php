<?php
declare(strict_types=1);
namespace EducationERP\Core\Staff;
use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;
use RuntimeException;
use Throwable;

final class StaffSelfServiceController
{
    public function __construct(private readonly PDO $db) {}
    public function home(Request $r): Response
    {
        $s=$this->scope($r);if($s instanceof Response)return $s;[$u,$ctx,$staff]=$s;
        $t=$u->tenantId;$i=(int)$ctx->institutionId;$sid=(int)$staff['staff_id'];$year=(int)date('Y');
        $profileRequests=$this->rows('SELECT requested_work_email,requested_phone,reason,status,decision_note,created_at FROM hr_staff_profile_change_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? ORDER BY created_at DESC LIMIT 20',[$t,$i,$sid]);
        $attendance=$this->rows("SELECT x.attendance_date,a.attendance_status,a.check_in_time,a.check_out_time,a.note FROM hr_staff_attendance_records a JOIN hr_staff_attendance_sessions x ON x.tenant_id=a.tenant_id AND x.institution_id=a.institution_id AND x.attendance_session_id=a.attendance_session_id WHERE a.tenant_id=? AND a.institution_id=? AND a.staff_id=? AND x.status='finalized' ORDER BY x.attendance_date DESC LIMIT 90",[$t,$i,$sid]);
        $leave=$this->rows("SELECT r.start_date,r.end_date,r.day_part,r.reason,r.status,r.decision_note,l.leave_name,l.is_paid FROM hr_staff_leave_requests r JOIN hr_staff_leave_types l ON l.tenant_id=r.tenant_id AND l.institution_id=r.institution_id AND l.leave_type_id=r.leave_type_id WHERE r.tenant_id=? AND r.institution_id=? AND r.staff_id=? ORDER BY r.start_date DESC LIMIT 100",[$t,$i,$sid]);
        $types=$this->rows("SELECT leave_type_id,leave_name,is_paid FROM hr_staff_leave_types WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY leave_name",[$t,$i]);
        $balances=$this->rows("SELECT e.leave_type_id,e.entitled_days,l.leave_name FROM hr_staff_leave_entitlements e JOIN hr_staff_leave_types l ON l.tenant_id=e.tenant_id AND l.institution_id=e.institution_id AND l.leave_type_id=e.leave_type_id WHERE e.tenant_id=? AND e.institution_id=? AND e.staff_id=? AND e.leave_year=? ORDER BY l.leave_name",[$t,$i,$sid,$year]);
        $pay=$this->rows("SELECT p.payroll_item_id,p.employee_number,p.staff_name,p.designation,p.gross_amount,p.deduction_amount,p.net_amount,r.period_start,r.period_end,r.currency_code,COALESCE(x.paid_total,0) paid_total FROM hr_payroll_items p JOIN hr_payroll_runs r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payroll_run_id=p.payroll_run_id LEFT JOIN (SELECT tenant_id,institution_id,payroll_item_id,SUM(amount) paid_total FROM hr_payroll_payments GROUP BY tenant_id,institution_id,payroll_item_id) x ON x.tenant_id=p.tenant_id AND x.institution_id=p.institution_id AND x.payroll_item_id=p.payroll_item_id WHERE p.tenant_id=? AND p.institution_id=? AND p.staff_id=? AND r.status='finalized' ORDER BY r.period_start DESC LIMIT 36",[$t,$i,$sid]);
        $name=trim($staff['first_name'].' '.($staff['middle_name']??'').' '.($staff['last_name']??''));
        $h='<h1>My staff portal</h1><section><h2>'.$this->e($name).'</h2><p><b>'.$this->e($staff['employee_number']).'</b> · '.$this->e($staff['designation']).'</p><p>'.$this->e(str_replace('_',' ',$staff['status'])).' · '.$this->e(str_replace('_',' ',$staff['employment_type'])).' · Joined '.$this->e($staff['hire_date']).'</p><p>'.$this->e((string)($staff['work_email']??'—')).' · '.$this->e((string)($staff['phone']??'—')).'</p></section>';
        $h.='<section><h2>Request a contact detail change</h2><p>Your current contact details are shown above. Changes take effect only after institution approval.</p><form method="post" action="/staff/self-service/profile-change">'.$this->hidden($i).'<label>New work email (leave blank if unchanged)<input type="email" name="work_email" maxlength="190"></label><label>New phone (leave blank if unchanged)<input type="tel" name="phone" maxlength="40"></label><label>Reason<textarea name="reason" maxlength="1000" required></textarea></label><button>Submit profile change request</button></form><h3>My profile change requests</h3><table><tr><th>Requested email</th><th>Requested phone</th><th>Reason</th><th>Status</th><th>Decision note</th></tr>';
        foreach($profileRequests as $v)$h.='<tr><td>'.$this->e((string)($v['requested_work_email']??'—')).'</td><td>'.$this->e((string)($v['requested_phone']??'—')).'</td><td>'.$this->e($v['reason']).'</td><td>'.$this->e(ucfirst($v['status'])).'</td><td>'.$this->e((string)($v['decision_note']??'—')).'</td></tr>';
        if(!$profileRequests)$h.='<tr><td colspan="5">No profile change requests.</td></tr>';$h.='</table></section>';
        $h.='<section><h2>Paid-leave balance — '.$year.'</h2><table><tr><th>Category</th><th>Entitled</th><th>Used</th><th>Available</th></tr>';
        foreach($balances as $b){$used=0.0;$rs=$this->rows("SELECT start_date,end_date,day_part FROM hr_staff_leave_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? AND leave_type_id=? AND status='approved' AND start_date<=? AND end_date>=?",[$t,$i,$sid,(int)$b['leave_type_id'],$year.'-12-31',$year.'-01-01']);foreach($rs as $v)$used+=$this->days($t,$i,max($v['start_date'],$year.'-01-01'),min($v['end_date'],$year.'-12-31'),$v['day_part']);$n=(float)$b['entitled_days'];$h.='<tr><td>'.$this->e($b['leave_name']).'</td><td>'.number_format($n,2).'</td><td>'.number_format($used,2).'</td><td>'.number_format(max(0,$n-$used),2).'</td></tr>';}
        if(!$balances)$h.='<tr><td colspan="4">No entitlement assigned for this year.</td></tr>';$h.='</table><p>Approved leave excludes active public/institutional holidays; weekends count and optional holidays do not reduce duration.</p></section>';
        $h.='<section><h2>Request leave</h2><form method="post" action="/staff/self-service/leave">'.$this->hidden($i).'<label>Category<select name="leave_type_id" required><option value="">Choose</option>';
        foreach($types as $v)$h.='<option value="'.(int)$v['leave_type_id'].'">'.$this->e($v['leave_name']).((int)$v['is_paid']?' (paid)':' (unpaid)').'</option>';
        $h.='</select></label><label>Start<input type="date" name="start_date" required></label><label>End<input type="date" name="end_date" required></label><label>Portion<select name="day_part"><option value="full_day">Full day(s)</option><option value="first_half">First half</option><option value="second_half">Second half</option></select></label><label>Reason<textarea name="reason" maxlength="1000" required></textarea></label><button>Submit request</button></form></section>';
        $h.='<section><h2>My leave requests</h2><table><tr><th>Category</th><th>Dates</th><th>Portion</th><th>Paid</th><th>Status</th><th>Reason / decision</th></tr>';
        foreach($leave as $v)$h.='<tr><td>'.$this->e($v['leave_name']).'</td><td>'.$this->e($v['start_date'].' – '.$v['end_date']).'</td><td>'.$this->e(str_replace('_',' ',$v['day_part'])).'</td><td>'.((int)$v['is_paid']?'Yes':'No').'</td><td>'.$this->e($v['status']).'</td><td>'.$this->e($v['reason'].' '.($v['decision_note']??'')).'</td></tr>';
        if(!$leave)$h.='<tr><td colspan="6">No requests yet.</td></tr>';$h.='</table></section>';
        $h.='<section><h2>Finalized attendance</h2><table><tr><th>Date</th><th>Status</th><th>In</th><th>Out</th><th>Note</th></tr>';
        foreach($attendance as $v)$h.='<tr><td>'.$this->e($v['attendance_date']).'</td><td>'.$this->e($v['attendance_status']).'</td><td>'.$this->e((string)($v['check_in_time']??'—')).'</td><td>'.$this->e((string)($v['check_out_time']??'—')).'</td><td>'.$this->e((string)($v['note']??'')).'</td></tr>';
        if(!$attendance)$h.='<tr><td colspan="5">No finalized attendance.</td></tr>';$h.='</table></section>';
        $h.='<section><h2>Finalized payslips and payment history</h2><table><tr><th>Period</th><th>Gross</th><th>Deduction</th><th>Net</th><th>Paid</th><th>Outstanding</th><th></th></tr>';
        foreach($pay as $v){$net=StaffPayrollMoneyPolicy::toCents((string)$v['net_amount']);$paid=StaffPayrollMoneyPolicy::toCents((string)$v['paid_total']);$h.='<tr><td>'.$this->e($v['period_start'].' – '.$v['period_end']).'</td><td>'.$this->money($v['currency_code'],$v['gross_amount']).'</td><td>'.$this->money($v['currency_code'],$v['deduction_amount']).'</td><td>'.$this->money($v['currency_code'],$v['net_amount']).'</td><td>'.$this->money($v['currency_code'],$v['paid_total']).'</td><td>'.$this->money($v['currency_code'],StaffPayrollMoneyPolicy::formatCents(max(0,$net-$paid))).'</td><td><a href="/staff/self-service/payslip?institution_id='.$i.'&payroll_item_id='.(int)$v['payroll_item_id'].'">View</a></td></tr>';}
        if(!$pay)$h.='<tr><td colspan="7">No finalized payslips.</td></tr>';$h.='</table></section>';
        return Response::html($this->page($h,$i));
    }
    public function requestLeave(Request $r):Response
    {
        $s=$this->scope($r,true);if($s instanceof Response)return $s;[$u,$ctx,$staff]=$s;$t=$u->tenantId;$i=(int)$ctx->institutionId;$sid=(int)$staff['staff_id'];
        $type=$this->id($r,'leave_type_id');$start=$this->date($r,'start_date');$end=$this->date($r,'end_date');$part=$this->input($r,'day_part');$reason=$this->input($r,'reason');
        if($type<1||!$start||!$end||$end<$start||substr($start,0,4)!==substr($end,0,4)||!in_array($part,['full_day','first_half','second_half'],true)||($part!=='full_day'&&$start!==$end)||$reason===''||mb_strlen($reason)>1000)return Response::html('Check the leave category, dates (same calendar year), day portion, and reason.',422);
        if(!$this->one('SELECT leave_type_id FROM hr_staff_leave_types WHERE tenant_id=? AND institution_id=? AND leave_type_id=? AND is_active=1',[$t,$i,$type]))return Response::html('Leave category unavailable.',422);
        $this->db->beginTransaction();
        try{$q=$this->db->prepare("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? AND user_id=? AND status IN ('active','on_leave') FOR UPDATE");$q->execute([$t,$i,$sid,$u->userId]);if(!$q->fetchColumn())throw new RuntimeException('Staff profile is no longer active.');
            if($this->one("SELECT leave_request_id FROM hr_staff_leave_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? AND status IN ('pending','approved') AND start_date<=? AND end_date>=? LIMIT 1 FOR UPDATE",[$t,$i,$sid,$end,$start]))throw new RuntimeException('A pending or approved request already overlaps these dates.');
            $q=$this->db->prepare("INSERT INTO hr_staff_leave_requests (tenant_id,institution_id,staff_id,leave_type_id,start_date,end_date,day_part,reason,status,requested_by_user_id) VALUES (?,?,?,?,?,?,?,?,'pending',?)");$q->execute([$t,$i,$sid,$type,$start,$end,$part,$reason,$u->userId]);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/staff/self-service?institution_id='.$i);
    }
    public function payslip(Request $r):Response
    {
        $s=$this->scope($r);if($s instanceof Response)return $s;[$u,$ctx,$staff]=$s;$id=$this->id($r,'payroll_item_id');if($id<1)return Response::html('Payslip required.',422);
        $item=$this->one("SELECT p.*,r.period_start,r.period_end,r.currency_code,r.run_number FROM hr_payroll_items p JOIN hr_payroll_runs r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payroll_run_id=p.payroll_run_id WHERE p.tenant_id=? AND p.institution_id=? AND p.staff_id=? AND p.payroll_item_id=? AND r.status='finalized'",[$u->tenantId,(int)$ctx->institutionId,(int)$staff['staff_id'],$id]);if(!$item)return Response::html('Finalized payslip not found.',404);
        $payments=$this->rows('SELECT payment_reference,payment_method,amount,paid_on,notes FROM hr_payroll_payments WHERE tenant_id=? AND institution_id=? AND payroll_item_id=? ORDER BY paid_on,payroll_payment_id',[$u->tenantId,(int)$ctx->institutionId,$id]);$paidCents=0;foreach($payments as $p)$paidCents+=StaffPayrollMoneyPolicy::toCents((string)$p['amount']);
        $h='<h1>Payslip</h1><section><h2>'.$this->e($item['staff_name']).'</h2><p>'.$this->e($item['employee_number']).' · '.$this->e($item['designation']).' · '.$this->e($item['period_start'].' – '.$item['period_end']).'</p><table><tr><th>Basic</th><td>'.$this->money($item['currency_code'],$item['basic_amount']).'</td></tr><tr><th>Allowances</th><td>'.$this->money($item['currency_code'],$item['allowance_amount']).'</td></tr><tr><th>Gross</th><td>'.$this->money($item['currency_code'],$item['gross_amount']).'</td></tr><tr><th>Deductions</th><td>'.$this->money($item['currency_code'],$item['deduction_amount']).'</td></tr><tr><th>Net</th><td>'.$this->money($item['currency_code'],$item['net_amount']).'</td></tr><tr><th>Paid</th><td>'.$this->money($item['currency_code'],StaffPayrollMoneyPolicy::formatCents($paidCents)).'</td></tr></table><h3>Payment history</h3><table><tr><th>Date</th><th>Reference</th><th>Method</th><th>Amount</th><th>Notes</th></tr>';
        foreach($payments as $p)$h.='<tr><td>'.$this->e($p['paid_on']).'</td><td>'.$this->e($p['payment_reference']).'</td><td>'.$this->e($p['payment_method']).'</td><td>'.$this->money($item['currency_code'],$p['amount']).'</td><td>'.$this->e((string)($p['notes']??'')).'</td></tr>';
        if(!$payments)$h.='<tr><td colspan="5">No payment records.</td></tr>';$h.='</table><a href="/staff/self-service?institution_id='.(int)$ctx->institutionId.'">Back to portal</a></section>';return Response::html($this->page($h,(int)$ctx->institutionId));
    }
    private function scope(Request $r,bool $post=false):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');if($post&&!CsrfTokenManager::isValid($this->input($r,'_csrf')))return Response::html('Invalid or expired CSRF token.',419);
        $i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$ctx=(new TenantContextResolver($this->db))->forInstitution($u,$i);}catch(AuthorizationException){return Response::html('Not authorized for this institution.',403);}
        $staff=$this->one("SELECT staff_id,employee_number,first_name,middle_name,last_name,work_email,phone,designation,employment_type,hire_date,status FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND user_id=? AND status IN ('active','on_leave') LIMIT 1",[$u->tenantId,$i,$u->userId]);if(!$staff)return Response::html('No active staff profile is linked to this account. Contact your institution administrator.',403);return [$u,$ctx,$staff];
    }
    private function days(int $t,int $i,string $start,string $end,string $part):float
    {
        $rows=$this->rows("SELECT holiday_date FROM hr_institution_holidays WHERE tenant_id=? AND institution_id=? AND is_active=1 AND holiday_type IN ('public','institutional') AND holiday_date BETWEEN ? AND ?",[$t,$i,$start,$end]);$holidays=array_fill_keys(array_column($rows,'holiday_date'),true);if($part!=='full_day')return isset($holidays[$start])?0.0:0.5;$n=0;$d=new \DateTimeImmutable($start);$last=new \DateTimeImmutable($end);while($d<=$last){if(!isset($holidays[$d->format('Y-m-d')]))$n++;$d=$d->modify('+1 day');}return (float)$n;
    }
    private function page(string $body,int $i):string{return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>My staff portal</title><style>body{font:16px system-ui;background:#f5f7fb;color:#172033;margin:0}main{max-width:1100px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}section{border:1px solid #dbe2ea;border-radius:10px;padding:1rem;margin:1rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.6rem 0}input,select,textarea{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}textarea{min-height:5rem}button{padding:.6rem .9rem;background:#1d4ed8;color:white;border:0;border-radius:6px}table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff/self-service?institution_id='.$i.'">My staff portal</a></nav>'.$body.'</main></body></html>';}
    private function hidden(int $i):string{return '<input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$i.'">';}
    private function rows(string $sql,array $p):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p):?array{$q=$this->db->prepare($sql);$q->execute($p);$v=$q->fetch(PDO::FETCH_ASSOC);return $v?:null;}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function date(Request $r,string $k):?string{$v=$this->input($r,$k);$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v?$v:null;}
    private function money(string $currency,string $amount):string{return $this->e($currency.' '.StaffPayrollMoneyPolicy::formatCents(StaffPayrollMoneyPolicy::toCents($amount),true));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
