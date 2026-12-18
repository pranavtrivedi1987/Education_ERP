<?php

declare(strict_types=1);

namespace EducationERP\Core\Students;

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

final class StudentLeaveRequestController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->managerScope($request,'student.leave.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $status=$this->input($request,'status');
        $sql="SELECT r.student_leave_request_id,r.enrollment_id,r.student_id,r.absence_type,r.start_date,r.end_date,r.reason,r.status,r.decision_note,r.created_at,s.student_number,s.first_name,s.middle_name,s.last_name,e.enrollment_number,o.offering_name "
            ."FROM stu_student_leave_requests r "
            ."INNER JOIN stu_students s ON s.tenant_id=r.tenant_id AND s.student_id=r.student_id "
            ."INNER JOIN stu_student_enrollments e ON e.tenant_id=r.tenant_id AND e.institution_id=r.institution_id AND e.enrollment_id=r.enrollment_id AND e.student_id=r.student_id "
            ."INNER JOIN acad_academic_offerings o ON o.tenant_id=e.tenant_id AND o.institution_id=e.institution_id AND o.academic_year_id=e.academic_year_id AND o.offering_id=e.offering_id "
            ."WHERE r.tenant_id=? AND r.institution_id=?";
        $params=[$tenant,$institution];
        if(in_array($status,['pending','approved','rejected','cancelled'],true)){$sql.=' AND r.status=?';$params[]=$status;}
        $sql.=" ORDER BY CASE r.status WHEN 'pending' THEN 0 ELSE 1 END,r.start_date DESC,r.student_leave_request_id DESC LIMIT 300";
        $requests=$this->rows($sql,$params);
        $canDecide=$this->allows($user,$context,'student.leave.decide');
        $html='<h1>Student leave and absence requests</h1><p>Review absence requests submitted by linked students and parents. Approval records the decision; it does not silently overwrite finalized attendance.</p>'
            .'<form method="get" action="/students/leave"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Status<select name="status"><option value="">All statuses</option>';
        foreach(['pending','approved','rejected','cancelled'] as $value)$html.='<option value="'.$value.'"'.($status===$value?' selected':'').'>'.ucfirst($value).'</option>';
        $html.='</select></label><button>Filter</button></form><table><tr><th>Student</th><th>Class / enrollment</th><th>Absence</th><th>Dates</th><th>Reason</th><th>Status</th><th>Decision</th></tr>';
        foreach($requests as $row){
            $name=trim($row['first_name'].' '.($row['middle_name']??'').' '.($row['last_name']??''));
            $html.='<tr><td>'.$this->e($row['student_number'].' — '.$name).'</td><td>'.$this->e($row['offering_name']).'<br><small>'.$this->e($row['enrollment_number']).'</small></td>'
                .'<td>'.$this->e(ucfirst($row['absence_type'])).'</td><td>'.$this->e($row['start_date']).' to '.$this->e($row['end_date']).'</td>'
                .'<td>'.$this->e($row['reason']).'</td><td>'.$this->e(ucfirst($row['status'])).'</td><td>'.$this->e((string)($row['decision_note']??'—'));
            if($row['status']==='pending'&&$canDecide){
                $html.='<form method="post" action="/students/leave/decision">'.$this->hidden($context).'<input type="hidden" name="student_leave_request_id" value="'.(int)$row['student_leave_request_id'].'">'
                    .'<input name="decision_note" maxlength="1000" placeholder="Decision note (optional)">'
                    .'<button name="decision" value="approve">Approve</button><button name="decision" value="reject">Reject</button></form>';
            }
            $html.='</td></tr>';
        }
        if($requests===[])$html.='<tr><td colspan="7">No absence requests found.</td></tr>';
        $html.='</table>';
        return $this->page($html,$context);
    }

    public function request(Request $request): Response
    {
        if(!CsrfTokenManager::isValid($this->input($request,'_csrf')))return Response::html('Invalid or expired CSRF token.',419);
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');
        $enrollmentId=$this->id($request,'enrollment_id');
        if($institution<1||$enrollmentId<1)return Response::html('Choose a valid student enrollment.',422);
        try{(new TenantContextResolver($this->db))->forInstitution($user,$institution);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        $tenant=$user->tenantId;
        $link=$this->one(
            "SELECT e.enrollment_id,e.student_id FROM portal_account_links l INNER JOIN stu_student_enrollments e ON e.tenant_id=l.tenant_id AND e.institution_id=l.institution_id AND e.student_id=l.student_id WHERE l.tenant_id=? AND l.institution_id=? AND l.user_id=? AND l.status='active' AND e.enrollment_id=? AND e.status='active'",
            [$tenant,$institution,$user->userId,$enrollmentId]
        );
        if(!$link)return Response::html('This enrollment is not linked to your active student/parent portal account.',403);
        $start=$this->date($request,'start_date');$end=$this->date($request,'end_date');
        $type=$this->input($request,'absence_type');$reason=$this->input($request,'reason');
        if($start===null||$end===null||$end<$start||!in_array($type,['illness','family','personal','other'],true)||$reason===''||mb_strlen($reason)>1000)
            return Response::html('Enter a valid absence type, date range and reason (up to 1,000 characters).',422);
        $duration=(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days+1;
        if($duration>90)return Response::html('A single absence request cannot exceed 90 calendar days.',422);
        $this->db->beginTransaction();
        try{
            $lock=$this->db->prepare("SELECT enrollment_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND student_id=? AND status='active' FOR UPDATE");
            $lock->execute([$tenant,$institution,$enrollmentId,(int)$link['student_id']]);
            if(!$lock->fetchColumn())throw new RuntimeException('The enrollment is no longer active.');
            $overlap=$this->one("SELECT student_leave_request_id FROM stu_student_leave_requests WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND status IN ('pending','approved') AND start_date<=? AND end_date>=? LIMIT 1 FOR UPDATE",[$tenant,$institution,$enrollmentId,$end,$start]);
            if($overlap)throw new RuntimeException('A pending or approved absence request already overlaps these dates.');
            $insert=$this->db->prepare("INSERT INTO stu_student_leave_requests (tenant_id,institution_id,enrollment_id,student_id,absence_type,start_date,end_date,reason,status,requested_by_user_id) VALUES (?,?,?,?,?,?,?,?,'pending',?)");
            $insert->execute([$tenant,$institution,$enrollmentId,(int)$link['student_id'],$type,$start,$end,$reason,$user->userId]);
            $id=(int)$this->db->lastInsertId();
            $this->audit($request,$tenant,$institution,$user->userId,'student.leave.requested',$id,['student_id'=>(int)$link['student_id'],'enrollment_id'=>$enrollmentId,'absence_type'=>$type,'start_date'=>$start,'end_date'=>$end]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/portal?institution_id='.$institution);
    }

    public function decide(Request $request): Response
    {
        $scope=$this->managerScope($request,'student.leave.decide',true);
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $id=$this->id($request,'student_leave_request_id');$decision=$this->input($request,'decision');$note=$this->input($request,'decision_note');
        if($id<1||!in_array($decision,['approve','reject'],true)||mb_strlen($note)>1000)return Response::html('Invalid absence decision.',422);
        $status=$decision==='approve'?'approved':'rejected';
        $this->db->beginTransaction();
        try{
            $row=$this->one("SELECT enrollment_id,start_date,end_date FROM stu_student_leave_requests WHERE tenant_id=? AND institution_id=? AND student_leave_request_id=? AND status='pending' FOR UPDATE",[$tenant,$institution,$id]);
            if(!$row)throw new RuntimeException('Request not found or already reviewed.');
            if($decision==='approve'){
                $conflict=$this->one("SELECT student_leave_request_id FROM stu_student_leave_requests WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND student_leave_request_id<>? AND status='approved' AND start_date<=? AND end_date>=? LIMIT 1 FOR UPDATE",[$tenant,$institution,(int)$row['enrollment_id'],$id,$row['end_date'],$row['start_date']]);
                if($conflict)throw new RuntimeException('Another approved absence request overlaps this period.');
            }
            $update=$this->db->prepare("UPDATE stu_student_leave_requests SET status=?,decided_by_user_id=?,decided_at=UTC_TIMESTAMP(6),decision_note=? WHERE tenant_id=? AND institution_id=? AND student_leave_request_id=? AND status='pending'");
            $update->execute([$status,$user->userId,$note===''?null:$note,$tenant,$institution,$id]);
            if($update->rowCount()!==1)throw new RuntimeException('The request changed while it was being reviewed.');
            $this->audit($request,$tenant,$institution,$user->userId,'student.leave.'.$status,$id,['decision_note'=>$note]);
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/students/leave?institution_id='.$institution);
    }

    private function managerScope(Request $request,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'_csrf')))return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to review student absence requests.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }

    private function audit(Request $request,int $tenant,int $institution,int $user,string $event,int $id,array $data):void
    {
        $ip=$request->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$request->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$tenant,$institution,$user,$event,'students','stu_student_leave_requests',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }

    private function allows(object $user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function hidden(TenantContext $context):string{return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $context):Response{$i=(int)$context->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student absence requests</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.4rem 0}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.6rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.8rem 0}th,td{text-align:left;vertical-align:top;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/students?institution_id='.$i.'">Students</a> · <a href="/attendance?institution_id='.$i.'">Attendance</a></nav>'.$body.'</main></body></html>');}
    private function input(Request $request,string $key):string{$value=$request->input($key,'');return is_scalar($value)?trim((string)$value):'';}
    private function id(Request $request,string $key):int{$value=$request->input($key,0);return is_scalar($value)&&ctype_digit((string)$value)?(int)$value:0;}
    private function date(Request $request,string $key):?string{$value=$this->input($request,$key);if($value==='')return null;$date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $date&&$date->format('Y-m-d')===$value?$value:null;}
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
