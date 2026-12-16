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
use RuntimeException;
use Throwable;

final class StaffLeaveController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'staff.leave.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $status=$this->input($request,'status');$allowed=['pending','approved','rejected','cancelled'];
        $sql="SELECT r.leave_request_id,r.staff_id,r.leave_type_id,r.start_date,r.end_date,r.day_part,r.reason,r.status,r.decision_note,r.created_at,s.employee_number,s.first_name,s.middle_name,s.last_name,t.leave_name,t.is_paid FROM hr_staff_leave_requests r INNER JOIN hr_staff_members s ON s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.staff_id=r.staff_id INNER JOIN hr_staff_leave_types t ON t.tenant_id=r.tenant_id AND t.institution_id=r.institution_id AND t.leave_type_id=r.leave_type_id WHERE r.tenant_id=? AND r.institution_id=?";
        $params=[$tenant,$institution];if(in_array($status,$allowed,true)){$sql.=' AND r.status=?';$params[]=$status;}$sql.=' ORDER BY r.start_date DESC,r.leave_request_id DESC LIMIT 300';
        $requests=$this->rows($sql,$params);
        $types=$this->rows('SELECT leave_type_id,leave_code,leave_name,is_paid,is_active FROM hr_staff_leave_types WHERE tenant_id=? AND institution_id=? ORDER BY leave_name',[$tenant,$institution]);
        $staff=$this->rows("SELECT staff_id,employee_number,first_name,middle_name,last_name FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND status IN ('active','on_leave') ORDER BY last_name,first_name,employee_number",[$tenant,$institution]);
        $canCreate=$this->allows($user,$context,'staff.leave.create');$canTypes=$this->allows($user,$context,'staff.leave.manage_types');
        $canDecide=$this->allows($user,$context,'staff.leave.decide');$canCancel=$this->allows($user,$context,'staff.leave.cancel');$canBalanceView=$this->allows($user,$context,'staff.leave.balance.view');$canBalanceManage=$this->allows($user,$context,'staff.leave.balance.manage');
        $html='<h1>Staff leave management</h1><p>Configure leave categories, submit staff leave requests, and review approval decisions. Paid leave is checked against manually assigned annual entitlements when approved. Active public and institutional holidays are excluded; weekends, optional holidays, automatic accrual, carry-forward, and payroll are not calculated.</p><form method="get" action="/staff/leave"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Request status<select name="status"><option value="">All statuses</option>';
        foreach($allowed as $v)$html.='<option value="'.$v.'"'.($status===$v?' selected':'').'>'.ucfirst($v).'</option>';
        $html.='</select></label><button>Filter</button></form>';
        if($canTypes){$html.='<section><h2>Leave categories</h2><table><tr><th>Code</th><th>Name</th><th>Paid</th><th>Status</th></tr>';foreach($types as $t)$html.='<tr><td>'.$this->e($t['leave_code']).'</td><td>'.$this->e($t['leave_name']).'</td><td>'.((int)$t['is_paid']?'Yes':'No').'</td><td>'.((int)$t['is_active']?'Active':'Inactive').'</td></tr>';$html.='</table><form method="post" action="/staff/leave/type">'.$this->hidden($context).'<h3>Add leave category</h3><label>Code<input name="leave_code" maxlength="40" required></label><label>Name<input name="leave_name" maxlength="100" required></label><label><input type="checkbox" name="is_paid" value="1" checked> Paid leave</label><button>Create category</button></form></section>';}
        if($canCreate){$activeTypes=array_values(array_filter($types,static fn(array $t):bool=>(int)$t['is_active']===1));$html.='<section><h2>Submit leave request</h2><form method="post" action="/staff/leave/request">'.$this->hidden($context).'<label>Staff member<select name="staff_id" required><option value="">Choose staff</option>';foreach($staff as $s)$html.='<option value="'.(int)$s['staff_id'].'">'.$this->e($s['employee_number'].' — '.trim($s['first_name'].' '.($s['middle_name']??'').' '.($s['last_name']??''))).'</option>';$html.='</select></label><label>Leave category<select name="leave_type_id" required><option value="">Choose category</option>';foreach($activeTypes as $t)$html.='<option value="'.(int)$t['leave_type_id'].'">'.$this->e($t['leave_name']).((int)$t['is_paid']?' (paid)':' (unpaid)').'</option>';$html.='</select></label><label>Start date<input type="date" name="start_date" required></label><label>End date<input type="date" name="end_date" required></label><label>Day portion<select name="day_part"><option value="full_day">Full day(s)</option><option value="first_half">First half (single date)</option><option value="second_half">Second half (single date)</option></select></label><label>Reason<textarea name="reason" maxlength="1000" required></textarea></label><button>Submit request</button></form></section>';}
        if($canBalanceView||$canBalanceManage){
            $balanceYear=$this->input($request,'balance_year');if(!preg_match('/^20[0-9]{2}$/',$balanceYear))$balanceYear=date('Y');
            $entitlements=$this->rows("SELECT e.leave_entitlement_id,e.staff_id,e.leave_type_id,e.entitled_days,s.employee_number,s.first_name,s.middle_name,s.last_name,t.leave_name FROM hr_staff_leave_entitlements e INNER JOIN hr_staff_members s ON s.tenant_id=e.tenant_id AND s.institution_id=e.institution_id AND s.staff_id=e.staff_id INNER JOIN hr_staff_leave_types t ON t.tenant_id=e.tenant_id AND t.institution_id=e.institution_id AND t.leave_type_id=e.leave_type_id WHERE e.tenant_id=? AND e.institution_id=? AND e.leave_year=? ORDER BY s.last_name,s.first_name,t.leave_name",[$tenant,$institution,(int)$balanceYear]);
            $html.='<section><h2>Annual paid-leave balances</h2><form method="get" action="/staff/leave"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Leave year<input type="number" name="balance_year" min="2000" max="2099" value="'.$this->e($balanceYear).'"></label><button>View balances</button></form><table><tr><th>Staff</th><th>Paid leave category</th><th>Entitled</th><th>Used</th><th>Available</th></tr>';
            foreach($entitlements as $e){
                $yearStart=$balanceYear.'-01-01';$yearEnd=$balanceYear.'-12-31';
                $usedRows=$this->rows("SELECT start_date,end_date,day_part FROM hr_staff_leave_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? AND leave_type_id=? AND status='approved' AND start_date<=? AND end_date>=?",[$tenant,$institution,(int)$e['staff_id'],(int)$e['leave_type_id'],$yearEnd,$yearStart]);
                $used=0.0;foreach($usedRows as $u){$clipStart=max($u['start_date'],$yearStart);$clipEnd=min($u['end_date'],$yearEnd);$used+=(float)$this->days($clipStart,$clipEnd,$u['day_part'],$tenant,$institution);}
                $entitled=(float)$e['entitled_days'];$available=max(0,$entitled-$used);
                $staffName=trim($e['first_name'].' '.($e['middle_name']??'').' '.($e['last_name']??''));
                $html.='<tr><td>'.$this->e($e['employee_number'].' — '.$staffName).'</td><td>'.$this->e($e['leave_name']).'</td><td>'.number_format($entitled,2).'</td><td>'.number_format($used,2).'</td><td>'.number_format($available,2).'</td></tr>';
            }
            if($entitlements===[])$html.='<tr><td colspan="5">No paid-leave entitlements assigned for this year.</td></tr>';
            $html.='</table>';
            if($canBalanceManage){
                $paidTypes=array_values(array_filter($types,static fn(array $t):bool=>(int)$t['is_active']===1&&(int)$t['is_paid']===1));
                $html.='<form method="post" action="/staff/leave/entitlement">'.$this->hidden($context).'<h3>Assign or update annual entitlement</h3><label>Staff member<select name="staff_id" required><option value="">Choose staff</option>';
                foreach($staff as $member)$html.='<option value="'.(int)$member['staff_id'].'">'.$this->e($member['employee_number'].' — '.trim($member['first_name'].' '.($member['middle_name']??'').' '.($member['last_name']??''))).'</option>';
                $html.='</select></label><label>Paid leave category<select name="leave_type_id" required><option value="">Choose category</option>';
                foreach($paidTypes as $type)$html.='<option value="'.(int)$type['leave_type_id'].'">'.$this->e($type['leave_name']).'</option>';
                $html.='</select></label><label>Leave year<input type="number" name="leave_year" min="2000" max="2099" value="'.$this->e($balanceYear).'" required></label><label>Entitled days<input type="number" name="entitled_days" min="0" max="9999" step="0.5" required></label><button>Save entitlement</button></form>';
            }
            $html.='</section>';
        }
        $html.='<section><h2>Leave requests</h2><table><tr><th>Staff</th><th>Category</th><th>Dates</th><th>Duration</th><th>Reason</th><th>Status</th><th>Decision / actions</th></tr>';
        foreach($requests as $r){$name=trim($r['first_name'].' '.($r['middle_name']??'').' '.($r['last_name']??''));$days=$this->days($r['start_date'],$r['end_date'],$r['day_part'],$tenant,$institution);$html.='<tr><td>'.$this->e($r['employee_number'].' — '.$name).'</td><td>'.$this->e($r['leave_name']).' ('.((int)$r['is_paid']?'paid':'unpaid').')</td><td>'.$this->e($r['start_date']).' to '.$this->e($r['end_date']).'</td><td>'.$days.'</td><td>'.$this->e($r['reason']).'</td><td>'.$this->e(ucfirst($r['status'])).'</td><td>'.$this->e((string)($r['decision_note']??'—'));
            if($r['status']==='pending'&&$canDecide){$html.='<form method="post" action="/staff/leave/decision">'.$this->hidden($context).'<input type="hidden" name="leave_request_id" value="'.(int)$r['leave_request_id'].'"><input name="decision_note" maxlength="1000" placeholder="Decision note (optional)"><button name="decision" value="approve">Approve</button><button name="decision" value="reject">Reject</button></form>';}
            if(in_array($r['status'],['pending','approved'],true)&&$canCancel)$html.='<form method="post" action="/staff/leave/cancel">'.$this->hidden($context).'<input type="hidden" name="leave_request_id" value="'.(int)$r['leave_request_id'].'"><input name="cancellation_note" maxlength="500" placeholder="Cancellation reason"><button>Cancel request</button></form>';
            $html.='</td></tr>';
        }
        if($requests===[])$html.='<tr><td colspan="7">No leave requests found.</td></tr>';$html.='</table></section>';
        return $this->page($html,$context);
    }

    public function createType(Request $request):Response
    {
        $scope=$this->scope($request,'staff.leave.manage_types',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$code=strtoupper($this->input($request,'leave_code'));$name=$this->input($request,'leave_name');
        if(!preg_match('/^[A-Z0-9_-]{2,40}$/',$code)||$name===''||mb_strlen($name)>100)return Response::html('Enter a valid leave code and name.',422);
        $paid=$request->input('is_paid')==='1'?1:0;
        try{$q=$this->db->prepare('INSERT INTO hr_staff_leave_types (tenant_id,institution_id,leave_code,leave_name,is_paid,created_by_user_id) VALUES (?,?,?,?,?,?)');$q->execute([$user->tenantId,$context->institutionId,$code,$name,$paid,$user->userId]);$id=(int)$this->db->lastInsertId();$this->audit($request,$user->tenantId,(int)$context->institutionId,$user->userId,'staff.leave_type.created',$id,['code'=>$code,'name'=>$name,'is_paid'=>$paid]);}
        catch(Throwable $e){return Response::html('Could not create leave category. The code may already exist.',409);}
        return Response::redirect('/staff/leave?institution_id='.(int)$context->institutionId);
    }

    public function createRequest(Request $request):Response
    {
        $scope=$this->scope($request,'staff.leave.create',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$staffId=$this->id($request,'staff_id');$typeId=$this->id($request,'leave_type_id');
        $start=$this->date($request,'start_date');$end=$this->date($request,'end_date');$part=$this->input($request,'day_part');$reason=$this->input($request,'reason');
        if($staffId<1||$typeId<1||$start===null||$end===null||$end<$start||substr($start,0,4)!==substr($end,0,4)||!in_array($part,['full_day','first_half','second_half'],true)||($part!=='full_day'&&$start!==$end)||$reason===''||mb_strlen($reason)>1000)return Response::html('Check the staff member, leave category, dates (within one calendar year), day portion, and reason.',422);
        if(!$this->one("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? AND status IN ('active','on_leave')",[$tenant,$institution,$staffId]))return Response::html('Select an active staff member in this institution.',422);
        if(!$this->one('SELECT leave_type_id FROM hr_staff_leave_types WHERE tenant_id=? AND institution_id=? AND leave_type_id=? AND is_active=1',[$tenant,$institution,$typeId]))return Response::html('Select an active leave category in this institution.',422);
        $this->db->beginTransaction();
        try{
            $staffLock=$this->db->prepare("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? FOR UPDATE");$staffLock->execute([$tenant,$institution,$staffId]);
            if(!$staffLock->fetchColumn())throw new RuntimeException('Staff record is no longer available.');
            $overlap=$this->one("SELECT leave_request_id FROM hr_staff_leave_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? AND status IN ('pending','approved') AND start_date<=? AND end_date>=? FOR UPDATE",[$tenant,$institution,$staffId,$end,$start]);
            if($overlap)throw new RuntimeException('This staff member already has a pending or approved leave request overlapping these dates.');
            $q=$this->db->prepare("INSERT INTO hr_staff_leave_requests (tenant_id,institution_id,staff_id,leave_type_id,start_date,end_date,day_part,reason,status,requested_by_user_id) VALUES (?,?,?,?,?,?,?,?,'pending',?)");
            $q->execute([$tenant,$institution,$staffId,$typeId,$start,$end,$part,$reason,$user->userId]);$id=(int)$this->db->lastInsertId();
            $this->audit($request,$tenant,$institution,$user->userId,'staff.leave.requested',$id,['staff_id'=>$staffId,'leave_type_id'=>$typeId,'start_date'=>$start,'end_date'=>$end,'day_part'=>$part]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/staff/leave?institution_id='.$institution);
    }

    public function saveEntitlement(Request $request):Response
    {
        $scope=$this->scope($request,'staff.leave.balance.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $staffId=$this->id($request,'staff_id');$typeId=$this->id($request,'leave_type_id');
        $year=$this->input($request,'leave_year');$days=$this->input($request,'entitled_days');
        if($staffId<1||$typeId<1||!preg_match('/^20[0-9]{2}$/',$year)||!preg_match('/^[0-9]{1,4}(?:\.[0-9]{1,2})?$/',$days)||(float)$days>9999)return Response::html('Enter a valid staff member, paid leave category, year, and entitlement days.',422);
        if(!$this->one("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? AND status IN ('active','on_leave')",[$tenant,$institution,$staffId]))return Response::html('Select an active staff member in this institution.',422);
        if(!$this->one("SELECT leave_type_id FROM hr_staff_leave_types WHERE tenant_id=? AND institution_id=? AND leave_type_id=? AND is_active=1 AND is_paid=1",[$tenant,$institution,$typeId]))return Response::html('Select an active paid leave category in this institution.',422);
        try{
            $q=$this->db->prepare('INSERT INTO hr_staff_leave_entitlements (tenant_id,institution_id,staff_id,leave_type_id,leave_year,entitled_days,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE entitled_days=VALUES(entitled_days),updated_by_user_id=VALUES(updated_by_user_id)');
            $q->execute([$tenant,$institution,$staffId,$typeId,(int)$year,(float)$days,$user->userId,$user->userId]);
            $row=$this->one('SELECT leave_entitlement_id FROM hr_staff_leave_entitlements WHERE tenant_id=? AND institution_id=? AND staff_id=? AND leave_type_id=? AND leave_year=?',[$tenant,$institution,$staffId,$typeId,(int)$year]);
            $this->audit($request,$tenant,$institution,$user->userId,'staff.leave.entitlement_saved',(int)$row['leave_entitlement_id'],['staff_id'=>$staffId,'leave_type_id'=>$typeId,'leave_year'=>(int)$year,'entitled_days'=>(float)$days]);
        }catch(Throwable $e){return Response::html('Could not save this leave entitlement.',409);}
        return Response::redirect('/staff/leave?institution_id='.$institution.'&balance_year='.(int)$year);
    }

    public function decide(Request $request):Response
    {
        $scope=$this->scope($request,'staff.leave.decide',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->id($request,'leave_request_id');$decision=$this->input($request,'decision');$note=$this->input($request,'decision_note');
        if($id<1||!in_array($decision,['approve','reject'],true)||mb_strlen($note)>1000)return Response::html('Invalid leave decision.',422);
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;$status=$decision==='approve'?'approved':'rejected';
        $this->db->beginTransaction();
        try{
            $q=$this->db->prepare("SELECT r.staff_id,r.leave_type_id,r.start_date,r.end_date,r.day_part,t.is_paid FROM hr_staff_leave_requests r INNER JOIN hr_staff_leave_types t ON t.tenant_id=r.tenant_id AND t.institution_id=r.institution_id AND t.leave_type_id=r.leave_type_id WHERE r.tenant_id=? AND r.institution_id=? AND r.leave_request_id=? AND r.status='pending' FOR UPDATE");
            $q->execute([$tenant,$institution,$id]);$requestRow=$q->fetch(PDO::FETCH_ASSOC);
            if(!$requestRow)throw new RuntimeException('Request not found or it has already been reviewed.');
            if($decision==='approve'&&substr($requestRow['start_date'],0,4)!==substr($requestRow['end_date'],0,4))throw new RuntimeException('This older request crosses calendar years. Split it into separate annual requests before approval.');
            if($decision==='approve'&&(int)$requestRow['is_paid']===1){
                $year=(int)substr($requestRow['start_date'],0,4);$staffId=(int)$requestRow['staff_id'];$typeId=(int)$requestRow['leave_type_id'];
                $staffLock=$this->db->prepare('SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? FOR UPDATE');$staffLock->execute([$tenant,$institution,$staffId]);
                $entitlement=$this->one('SELECT entitled_days FROM hr_staff_leave_entitlements WHERE tenant_id=? AND institution_id=? AND staff_id=? AND leave_type_id=? AND leave_year=? FOR UPDATE',[$tenant,$institution,$staffId,$typeId,$year]);
                if(!$entitlement)throw new RuntimeException('Assign an annual paid-leave entitlement before approving this request.');
                $yearStart=$year.'-01-01';$yearEnd=$year.'-12-31';
                $usedRows=$this->rows("SELECT start_date,end_date,day_part FROM hr_staff_leave_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? AND leave_type_id=? AND status='approved' AND start_date<=? AND end_date>=?",[$tenant,$institution,$staffId,$typeId,$yearEnd,$yearStart]);
                $used=0.0;foreach($usedRows as $usedRow){$clipStart=max($usedRow['start_date'],$yearStart);$clipEnd=min($usedRow['end_date'],$yearEnd);$used+=(float)$this->days($clipStart,$clipEnd,$usedRow['day_part'],$tenant,$institution);}
                $requested=(float)$this->days($requestRow['start_date'],$requestRow['end_date'],$requestRow['day_part'],$tenant,$institution);
                if($used+$requested>(float)$entitlement['entitled_days']+0.00001)throw new RuntimeException('Insufficient paid-leave balance. Assign a higher entitlement or reject the request.');
            }
            $update=$this->db->prepare("UPDATE hr_staff_leave_requests SET status=?,decided_by_user_id=?,decided_at=CURRENT_TIMESTAMP(6),decision_note=? WHERE tenant_id=? AND institution_id=? AND leave_request_id=? AND status='pending'");
            $update->execute([$status,$user->userId,$note===''?null:$note,$tenant,$institution,$id]);
            if($update->rowCount()!==1)throw new RuntimeException('Request could not be updated.');
            $this->audit($request,$tenant,$institution,$user->userId,'staff.leave.'.$status,$id,['decision_note'=>$note]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/staff/leave?institution_id='.$institution);
    }

    public function cancel(Request $request):Response
    {
        $scope=$this->scope($request,'staff.leave.cancel',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->id($request,'leave_request_id');$note=$this->input($request,'cancellation_note');
        if($id<1||mb_strlen($note)>500)return Response::html('Invalid cancellation request.',422);
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $q=$this->db->prepare("UPDATE hr_staff_leave_requests SET status='cancelled',cancelled_by_user_id=?,cancelled_at=CURRENT_TIMESTAMP(6),cancellation_note=? WHERE tenant_id=? AND institution_id=? AND leave_request_id=? AND status IN ('pending','approved')");
        $q->execute([$user->userId,$note===''?null:$note,$tenant,$institution,$id]);if($q->rowCount()!==1)return Response::html('Request not found or cannot be cancelled.',409);
        $this->audit($request,$tenant,$institution,$user->userId,'staff.leave.cancelled',$id,['cancellation_note'=>$note]);
        return Response::redirect('/staff/leave?institution_id='.$institution);
    }

    private function scope(Request $r,string $permission,bool $post=false):array|Response{
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($r,'csrf_token')))return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission or the HR module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows(object $u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(Request $r,int $t,int $i,int $u,string $event,int $id,array $data):void{
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;$agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'hr','hr_staff_leave_requests',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $s,array $p=[]):array{$q=$this->db->prepare($s);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $s,array $p=[]):?array{return $this->rows($s,$p)[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff leave management</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:1.5rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select,textarea{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer;margin-right:.3rem}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;vertical-align:top;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff?institution_id='.$i.'">Staff directory</a> · <a href="/staff/attendance?institution_id='.$i.'">Staff attendance</a> · <a href="/staff/leave?institution_id='.$i.'">Staff leave</a> · <a href="/staff/holidays?institution_id='.$i.'">Holiday calendar</a></nav>'.$body.'</main></body></html>');}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function date(Request $r,string $k):?string{$v=$this->input($r,$k);if($v==='')return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v?$v:null;}
    private function days(string $start,string $end,string $part,int $tenant,int $institution):string{$holiday=$this->one("SELECT COUNT(*) AS total FROM hr_institution_holidays WHERE tenant_id=? AND institution_id=? AND is_active=1 AND holiday_type IN ('public','institutional') AND holiday_date BETWEEN ? AND ?",[$tenant,$institution,$start,$end]);$calendar=$part==='full_day'?(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days+1:0.5;$days=max(0,$calendar-(int)($holiday['total']??0));return $days===floor($days)?(string)(int)$days:number_format($days,1,'.','');}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
