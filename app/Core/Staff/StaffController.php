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

final class StaffController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'staff.records.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $search=$this->input($request,'q');$status=$this->input($request,'status');
        $allowed=['active','on_leave','suspended','resigned','terminated','retired'];
        $where='s.tenant_id=? AND s.institution_id=?';$params=[$tenant,$institution];
        if($search!==''){$where.=' AND (s.employee_number LIKE ? OR s.first_name LIKE ? OR s.last_name LIKE ? OR s.work_email LIKE ? OR s.designation LIKE ?)';$v='%'.$search.'%';array_push($params,$v,$v,$v,$v,$v);}
        if(in_array($status,$allowed,true)){$where.=' AND s.status=?';$params[]=$status;}
        $rows=$this->rows("SELECT s.staff_id,s.employee_number,s.first_name,s.middle_name,s.last_name,s.work_email,s.phone,s.designation,s.employment_type,s.hire_date,s.exit_date,s.status,d.department_name FROM hr_staff_members s LEFT JOIN acad_departments d ON d.tenant_id=s.tenant_id AND d.institution_id=s.institution_id AND d.department_id=s.department_id WHERE $where ORDER BY s.last_name,s.first_name,s.employee_number LIMIT 300",$params);
        $body='<h1>Staff directory</h1><p>Manage institution employees, departments, designations, and employment status.</p><form method="get" action="/staff"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Search staff<input name="q" maxlength="100" value="'.$this->e($search).'" placeholder="Employee number, name, email, designation"></label><label>Status<select name="status"><option value="">All statuses</option>';
        if($this->allows($user,$context,'staff.profile.review'))$body.='<p><a href="/staff/profile-requests?institution_id='.$institution.'">Review staff profile change requests</a></p>';
        foreach($allowed as $v)$body.='<option value="'.$v.'"'.($status===$v?' selected':'').'>'.ucwords(str_replace('_',' ',$v)).'</option>';
        $body.='</select></label><button>Search</button></form><p>'.count($rows).' staff record(s), maximum 300 shown.</p><table><tr><th>Employee no.</th><th>Name</th><th>Department</th><th>Designation</th><th>Type</th><th>Hire date</th><th>Status</th><th>Update employment</th></tr>';
        foreach($rows as $s){
            $body.='<tr><td>'.$this->e($s['employee_number']).'</td><td>'.$this->e(trim($s['first_name'].' '.($s['middle_name']??'').' '.($s['last_name']??''))).'</td><td>'.$this->e((string)($s['department_name']??'—')).'</td><td>'.$this->e($s['designation']).'</td><td>'.$this->e(str_replace('_',' ',$s['employment_type'])).'</td><td>'.$this->e($s['hire_date']).'</td><td>'.$this->e(str_replace('_',' ',$s['status'])).'</td><td>';
            if($this->allows($user,$context,'staff.records.edit')){
                $body.='<form method="post" action="/staff/status">'.$this->hidden($context).'<input type="hidden" name="staff_id" value="'.(int)$s['staff_id'].'"><select name="status">';
                foreach(['active','on_leave','suspended','resigned','terminated','retired'] as $v)$body.='<option value="'.$v.'"'.($s['status']===$v?' selected':'').'>'.ucwords(str_replace('_',' ',$v)).'</option>';
                $body.='</select><input type="date" name="exit_date" value="'.$this->e((string)($s['exit_date']??'')).'"><button>Update</button></form>';
            }else{$body.='—';}
            $body.='</td></tr>';
        }
        if($rows===[])$body.='<tr><td colspan="8">No staff records found.</td></tr>';
        $body.='</table>';
        if($this->allows($user,$context,'staff.records.create')){
            $departments=$this->rows("SELECT department_id,department_name FROM acad_departments WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY department_name",[$tenant,$institution]);
            $body.='<section><h2>Add staff member</h2><form method="post" action="/staff/create">'.$this->hidden($context).'<div class="grid"><label>Employee number<input name="employee_number" maxlength="60" required></label><label>First name<input name="first_name" maxlength="100" required></label><label>Middle name<input name="middle_name" maxlength="100"></label><label>Last name<input name="last_name" maxlength="100"></label><label>Work email<input type="email" name="work_email" maxlength="190"></label><label>Phone<input name="phone" maxlength="40"></label><label>Designation<input name="designation" maxlength="150" required></label><label>Department<select name="department_id"><option value="">Unassigned</option>';
            foreach($departments as $d)$body.='<option value="'.(int)$d['department_id'].'">'.$this->e($d['department_name']).'</option>';
            $body.='</select></label><label>Employment type<select name="employment_type">';
            foreach(['permanent','contract','temporary','visiting','part_time','intern'] as $v)$body.='<option value="'.$v.'">'.ucwords(str_replace('_',' ',$v)).'</option>';
            $body.='</select></label><label>Hire date<input type="date" name="hire_date" required></label></div><button>Create staff record</button></form></section>';
        }
        return $this->page($body,$context);
    }

    public function create(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.records.create',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $number=$this->required($request,'employee_number',60);$first=$this->required($request,'first_name',100);$middle=$this->optional($request,'middle_name',100);$last=$this->optional($request,'last_name',100);
            $email=$this->optional($request,'work_email',190);if($email!==null&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new \InvalidArgumentException('Enter a valid work email.');
            $phone=$this->optional($request,'phone',40);$designation=$this->required($request,'designation',150);
            $type=$this->input($request,'employment_type');if(!in_array($type,['permanent','contract','temporary','visiting','part_time','intern'],true))throw new \InvalidArgumentException('Select a valid employment type.');
            $date=$this->date($request,'hire_date');if($date===null)throw new \InvalidArgumentException('Hire date is required.');
            $dept=$this->id($request,'department_id');
            if($dept>0&&!$this->one("SELECT department_id FROM acad_departments WHERE tenant_id=? AND institution_id=? AND department_id=? AND status='active'",[$tenant,$institution,$dept]))throw new \InvalidArgumentException('Select an active department in this institution.');
            $q=$this->db->prepare("INSERT INTO hr_staff_members (tenant_id,institution_id,department_id,employee_number,first_name,middle_name,last_name,work_email,phone,designation,employment_type,hire_date,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'active')");
            $q->execute([$tenant,$institution,$dept?:null,$number,$first,$middle,$last,$email,$phone,$designation,$type,$date]);
            $staffId=(int)$this->db->lastInsertId();
            $this->audit($request,$tenant,$institution,$user->userId,'staff.member.created',$staffId,['employee_number'=>$number,'designation'=>$designation,'employment_type'=>$type]);
            return Response::redirect('/staff?institution_id='.$institution);
        }catch(\InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Staff record creation failed: '.$e->getMessage());return Response::html('Unable to create staff record. Check that the employee number is unique.',409);}
    }

    public function updateStatus(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'staff.records.edit',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'staff_id');
        $status=$this->input($request,'status');$allowed=['active','on_leave','suspended','resigned','terminated','retired'];
        if($id<1||!in_array($status,$allowed,true))return Response::html('Select a valid staff record and employment status.',422);
        $exit=$this->date($request,'exit_date');
        if(in_array($status,['resigned','terminated','retired'],true)&&$exit===null)return Response::html('An exit date is required for this status.',422);
        if(in_array($status,['active','on_leave','suspended'],true))$exit=null;
        $q=$this->db->prepare('UPDATE hr_staff_members SET status=?,exit_date=? WHERE tenant_id=? AND institution_id=? AND staff_id=?');
        $q->execute([$status,$exit,$tenant,$institution,$id]);
        if($q->rowCount()>0)$this->audit($request,$tenant,$institution,$user->userId,'staff.employment_status.updated',$id,['status'=>$status,'exit_date'=>$exit]);
        if($q->rowCount()===0)return Response::html('Staff record not found or unchanged.',404);
        return Response::redirect('/staff?institution_id='.$institution);
    }

    private function scope(Request $r,string $permission,bool $post=false):array|Response{
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission or the staff module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}

    private function audit(Request $r,int $t,int $i,int $u,string $event,int $id,array $data):void{
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'hr','hr_staff_members',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $s,array $p=[]):array{$q=$this->db->prepare($s);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $s,array $p=[]):?array{return $this->rows($s,$p)[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;$html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff directory</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff?institution_id='.$i.'">Staff directory</a> · <a href="/academics/structure?institution_id='.$i.'">Academic structure</a></nav>'.$body.'</main></body></html>';return Response::html($html);}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function required(Request $r,string $k,int $m):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$m)throw new \InvalidArgumentException('Complete all required fields.');return $v;}
    private function optional(Request $r,string $k,int $m):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$m)throw new \InvalidArgumentException('A field exceeds its allowed length.');return $v===''?null:$v;}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function date(Request $r,string $k):?string{$v=$this->input($r,$k);if($v==='')return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v?$v:null;}
    private function csrf(Request $r):bool{$t=$r->input('csrf_token');return is_string($t)&&CsrfTokenManager::isValid($t);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
