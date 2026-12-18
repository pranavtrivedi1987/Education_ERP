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

final class StaffProfileRequestController
{
    public function __construct(private readonly PDO $db) {}

    public function submit(Request $request): Response
    {
        if(!CsrfTokenManager::isValid($this->input($request,'_csrf')))return Response::html('Invalid or expired CSRF token.',419);
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);}catch(AuthorizationException){return Response::html('Not authorized for this institution.',403);}
        $tenant=$user->tenantId;
        $staff=$this->one("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND user_id=? AND status IN ('active','on_leave') FOR UPDATE",[$tenant,$institution,$user->userId]);
        if(!$staff)return Response::html('No active staff profile is linked to this account.',403);
        $email=$this->input($request,'work_email');$phone=$this->input($request,'phone');$reason=$this->input($request,'reason');
        if($email===''&&$phone==='')return Response::html('Enter at least one contact detail to change.',422);
        if($email!==''&&(mb_strlen($email)>190||filter_var($email,FILTER_VALIDATE_EMAIL)===false))return Response::html('Enter a valid work email address.',422);
        if($phone!==''&&(mb_strlen($phone)>40||!preg_match('/^[0-9+().\\-\\s]{7,40}$/D',$phone)))return Response::html('Enter a valid phone number (7–40 characters).',422);
        if($reason===''||mb_strlen($reason)>1000)return Response::html('A reason is required (up to 1,000 characters).',422);
        $this->db->beginTransaction();
        try{
            $lock=$this->db->prepare("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=? AND user_id=? AND status IN ('active','on_leave') FOR UPDATE");
            $lock->execute([$tenant,$institution,(int)$staff['staff_id'],$user->userId]);if(!$lock->fetchColumn())throw new RuntimeException('Staff profile is no longer active.');
            if($this->one("SELECT profile_change_request_id FROM hr_staff_profile_change_requests WHERE tenant_id=? AND institution_id=? AND staff_id=? AND status='pending' LIMIT 1",[$tenant,$institution,(int)$staff['staff_id']]))throw new RuntimeException('You already have a pending profile change request.');
            $q=$this->db->prepare("INSERT INTO hr_staff_profile_change_requests (tenant_id,institution_id,staff_id,requested_by_user_id,requested_work_email,requested_phone,reason,status) VALUES (?,?,?,?,?,?,?,'pending')");
            $q->execute([$tenant,$institution,(int)$staff['staff_id'],$user->userId,$email===''?null:$email,$phone===''?null:$phone,$reason]);
            $id=(int)$this->db->lastInsertId();
            $this->audit($request,$tenant,$institution,$user->userId,'staff.profile_change.requested',$id,['staff_id'=>(int)$staff['staff_id'],'work_email_requested'=>$email!=='','phone_requested'=>$phone!=='']);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/staff/self-service?institution_id='.$institution);
    }

    public function index(Request $request): Response
    {
        $scope=$this->managerScope($request,false);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $status=$this->input($request,'status');
        $sql="SELECT r.profile_change_request_id,r.requested_work_email,r.requested_phone,r.reason,r.status,r.decision_note,r.created_at,s.employee_number,s.first_name,s.middle_name,s.last_name FROM hr_staff_profile_change_requests r INNER JOIN hr_staff_members s ON s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.staff_id=r.staff_id WHERE r.tenant_id=? AND r.institution_id=?";
        $params=[$tenant,$institution];if(in_array($status,['pending','approved','rejected'],true)){$sql.=' AND r.status=?';$params[]=$status;}
        $sql.=" ORDER BY CASE r.status WHEN 'pending' THEN 0 ELSE 1 END,r.created_at DESC LIMIT 300";
        $rows=$this->rows($sql,$params);
        $html='<h1>Staff profile change requests</h1><p>Review contact detail changes submitted by employees. Existing staff records change only after approval.</p><form method="get" action="/staff/profile-requests"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Status<select name="status"><option value="">All</option>';
        foreach(['pending','approved','rejected'] as $v)$html.='<option value="'.$v.'"'.($status===$v?' selected':'').'>'.ucfirst($v).'</option>';
        $html.='</select></label><button>Filter</button></form><table><tr><th>Employee</th><th>Requested work email</th><th>Requested phone</th><th>Reason</th><th>Status</th><th>Decision</th></tr>';
        foreach($rows as $row){
            $name=trim($row['first_name'].' '.($row['middle_name']??'').' '.($row['last_name']??''));
            $html.='<tr><td>'.$this->e($row['employee_number'].' — '.$name).'</td><td>'.$this->e((string)($row['requested_work_email']??'—')).'</td><td>'.$this->e((string)($row['requested_phone']??'—')).'</td><td>'.$this->e($row['reason']).'</td><td>'.$this->e(ucfirst($row['status'])).'</td><td>'.$this->e((string)($row['decision_note']??'—'));
            if($row['status']==='pending')$html.='<form method="post" action="/staff/profile-requests/decision">'.$this->hidden($context).'<input type="hidden" name="profile_change_request_id" value="'.(int)$row['profile_change_request_id'].'"><input name="decision_note" maxlength="1000" placeholder="Decision note (optional)"><button name="decision" value="approve">Approve</button><button name="decision" value="reject">Reject</button></form>';
            $html.='</td></tr>';
        }
        if($rows===[])$html.='<tr><td colspan="6">No profile change requests found.</td></tr>';$html.='</table>';
        return $this->page($html,$institution);
    }

    public function decide(Request $request): Response
    {
        $scope=$this->managerScope($request,true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $id=$this->id($request,'profile_change_request_id');$decision=$this->input($request,'decision');$note=$this->input($request,'decision_note');
        if($id<1||!in_array($decision,['approve','reject'],true)||mb_strlen($note)>1000)return Response::html('Invalid profile change decision.',422);
        $this->db->beginTransaction();
        try{
            $row=$this->one("SELECT staff_id,requested_work_email,requested_phone FROM hr_staff_profile_change_requests WHERE tenant_id=? AND institution_id=? AND profile_change_request_id=? AND status='pending' FOR UPDATE",[$tenant,$institution,$id]);
            if(!$row)throw new RuntimeException('Request not found or already reviewed.');
            if($decision==='approve'){
                $update=$this->db->prepare('UPDATE hr_staff_members SET work_email=COALESCE(?,work_email),phone=COALESCE(?,phone) WHERE tenant_id=? AND institution_id=? AND staff_id=?');
                $update->execute([$row['requested_work_email'],$row['requested_phone'],$tenant,$institution,(int)$row['staff_id']]);
                if($update->rowCount()!==1)throw new RuntimeException('Staff record could not be updated.');
            }
            $status=$decision==='approve'?'approved':'rejected';
            $q=$this->db->prepare('UPDATE hr_staff_profile_change_requests SET status=?,reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP(6),decision_note=? WHERE tenant_id=? AND institution_id=? AND profile_change_request_id=? AND status=\'pending\'');
            $q->execute([$status,$user->userId,$note===''?null:$note,$tenant,$institution,$id]);if($q->rowCount()!==1)throw new RuntimeException('Request changed while being reviewed.');
            $this->audit($request,$tenant,$institution,$user->userId,'staff.profile_change.'.$status,$id,['decision_note'=>$note]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/staff/profile-requests?institution_id='.$institution);
    }

    private function managerScope(Request $request,bool $post):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'_csrf')))return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,'staff.profile.review',$context))return Response::html('You do not have permission to review staff profile changes.',403);}
        catch(AuthorizationException){return Response::html('Not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function audit(Request $r,int $t,int $i,int $u,string $event,int $id,array $data):void
    {
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;$agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'hr','hr_staff_profile_change_requests',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function hidden(TenantContext $context):string{return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,int $institution):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff profile requests</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.4rem 0}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.6rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.8rem 0}th,td{text-align:left;vertical-align:top;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff?institution_id='.$institution.'">Staff directory</a> · <a href="/staff/self-service?institution_id='.$institution.'">My staff portal</a></nav>'.$body.'</main></body></html>');}
    private function input(Request $request,string $key):string{$v=$request->input($key,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $request,string $key):int{$v=$request->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
