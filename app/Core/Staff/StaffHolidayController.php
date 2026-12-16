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

final class StaffHolidayController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'staff.holidays.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $year=$this->input($request,'year');
        if(!preg_match('/^20[0-9]{2}$/',$year))$year=date('Y');
        $rows=$this->rows('SELECT holiday_id,holiday_date,holiday_name,holiday_type,is_active FROM hr_institution_holidays WHERE tenant_id=? AND institution_id=? AND YEAR(holiday_date)=? ORDER BY holiday_date,holiday_name',[$tenant,$institution,(int)$year]);
        $canManage=$this->allows($user,$context,'staff.holidays.manage');
        $html='<h1>Institution holiday calendar</h1><p>Maintain public and institution-specific holidays used when displaying staff leave duration. Optional holidays are listed but are not automatically deducted. Weekends are not excluded in this milestone.</p>'
            .'<form method="get" action="/staff/holidays"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Calendar year<input type="number" name="year" min="2000" max="2099" value="'.$this->e($year).'"></label><button>View calendar</button></form>';
        if($canManage){
            $html.='<section><h2>Add holiday</h2><form method="post" action="/staff/holidays/create">'.$this->hidden($context)
                .'<label>Date<input type="date" name="holiday_date" required></label><label>Holiday name<input name="holiday_name" maxlength="150" required></label><label>Type<select name="holiday_type"><option value="public">Public holiday</option><option value="institutional" selected>Institutional holiday</option><option value="optional">Optional holiday</option></select></label><button>Add holiday</button></form></section>';
        }
        $html.='<section><h2>'.$this->e($year).' holidays</h2><table><tr><th>Date</th><th>Name</th><th>Type</th><th>Status</th><th>Action</th></tr>';
        foreach($rows as $row){
            $html.='<tr><td>'.$this->e($row['holiday_date']).'</td><td>'.$this->e($row['holiday_name']).'</td><td>'.ucfirst($this->e($row['holiday_type'])).'</td><td>'.((int)$row['is_active']?'Active':'Inactive').'</td><td>';
            if($canManage&&(int)$row['is_active']===1)$html.='<form method="post" action="/staff/holidays/status">'.$this->hidden($context).'<input type="hidden" name="holiday_id" value="'.(int)$row['holiday_id'].'"><input type="hidden" name="is_active" value="0"><button>Deactivate</button></form>';
            elseif($canManage)$html.='<form method="post" action="/staff/holidays/status">'.$this->hidden($context).'<input type="hidden" name="holiday_id" value="'.(int)$row['holiday_id'].'"><input type="hidden" name="is_active" value="1"><button>Reactivate</button></form>';
            else $html.='—';
            $html.='</td></tr>';
        }
        if($rows===[])$html.='<tr><td colspan="5">No holidays recorded for this year.</td></tr>';
        $html.='</table></section>';
        return $this->page($html,$context);
    }

    public function create(Request $request): Response
    {
        $scope=$this->scope($request,'staff.holidays.manage',true);
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $date=$this->date($request,'holiday_date');
        $name=$this->input($request,'holiday_name');
        $type=$this->input($request,'holiday_type');
        if($date===null||$name===''||mb_strlen($name)>150||!in_array($type,['public','institutional','optional'],true))return Response::html('Enter a valid holiday date, name, and type.',422);
        try{
            $q=$this->db->prepare('INSERT INTO hr_institution_holidays (tenant_id,institution_id,holiday_date,holiday_name,holiday_type,created_by_user_id) VALUES (?,?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$date,$name,$type,$user->userId]);
            $id=(int)$this->db->lastInsertId();
            $this->audit($request,$user->tenantId,(int)$context->institutionId,$user->userId,'staff.holiday.created',$id,['date'=>$date,'name'=>$name,'type'=>$type]);
        }catch(Throwable $e){return Response::html('Could not add holiday. This institution may already have a holiday on that date.',409);}
        return Response::redirect('/staff/holidays?institution_id='.(int)$context->institutionId.'&year='.substr($date,0,4));
    }

    public function updateStatus(Request $request): Response
    {
        $scope=$this->scope($request,'staff.holidays.manage',true);
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $id=$this->id($request,'holiday_id');$active=$this->input($request,'is_active');
        if($id<1||!in_array($active,['0','1'],true))return Response::html('Invalid holiday status change.',422);
        $q=$this->db->prepare('UPDATE hr_institution_holidays SET is_active=? WHERE tenant_id=? AND institution_id=? AND holiday_id=? AND is_active<>?');
        $q->execute([(int)$active,$user->tenantId,$context->institutionId,$id,(int)$active]);
        if($q->rowCount()!==1)return Response::html('Holiday not found or status unchanged.',404);
        $this->audit($request,$user->tenantId,(int)$context->institutionId,$user->userId,'staff.holiday.status_updated',$id,['is_active'=>(int)$active]);
        return Response::redirect('/staff/holidays?institution_id='.(int)$context->institutionId);
    }

    private function scope(Request $r,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($r,'csrf_token')))return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($r,'institution_id');
        if($institution<1)return Response::html('Choose an institution first.',400);
        try{
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission or the HR module is not enabled.',403);
        }catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows(object $u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(Request $r,int $t,int $i,int $u,string $event,int $id,array $data):void
    {
        $ip=$r->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;
        $agent=$r->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$t,$i,$u,$event,'hr','hr_institution_holidays',(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function rows(string $s,array $p=[]):array{$q=$this->db->prepare($s);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response
    {
        $i=(int)$c->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Holiday calendar</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1100px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:1.5rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff?institution_id='.$i.'">Staff</a> · <a href="/staff/leave?institution_id='.$i.'">Leave</a> · <a href="/staff/holidays?institution_id='.$i.'">Holiday calendar</a></nav>'.$body.'</main></body></html>');
    }
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function date(Request $r,string $k):?string{$v=$this->input($r,$k);if($v==='')return null;$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v?$v:null;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
