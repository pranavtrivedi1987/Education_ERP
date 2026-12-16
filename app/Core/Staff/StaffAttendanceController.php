<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Staff;

use EducationERP\\Core\\Auth\\AuthenticationGuard;
use EducationERP\\Core\\Auth\\AuthorizationException;
use EducationERP\\Core\\Auth\\AuthorizationService;
use EducationERP\\Core\\Http\\Request;
use EducationERP\\Core\\Http\\Response;
use EducationERP\\Core\\MultiTenancy\\TenantContext;
use EducationERP\\Core\\MultiTenancy\\TenantContextResolver;
use EducationERP\\Core\\Security\\CsrfTokenManager;
use PDO;
use RuntimeException;
use Throwable;

final class StaffAttendanceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'staff.attendance.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $date=$this->input($request,'attendance_date');
        if(!$this->validDate($date))$date=date('Y-m-d');
        $session=$this->one("SELECT attendance_session_id,status FROM hr_staff_attendance_sessions WHERE tenant_id=? AND institution_id=? AND attendance_date=? AND session_label='Daily'",[$tenant,$institution,$date]);
        $records=[];
        if($session){
            foreach($this->rows('SELECT staff_id,attendance_status,check_in_time,check_out_time,note FROM hr_staff_attendance_records WHERE tenant_id=? AND institution_id=? AND attendance_session_id=?',[$tenant,$institution,(int)$session['attendance_session_id']]) as $r)$records[(int)$r['staff_id']]=$r;
        }
        $staff=$this->rows("SELECT staff_id,employee_number,first_name,middle_name,last_name,designation FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY last_name,first_name,employee_number",[$tenant,$institution]);
        $canMark=$this->allows($user,$context,'staff.attendance.mark')&&($session['status']??'draft')!=='finalized';
        $html='<h1>Staff attendance</h1><p>Daily register for active staff. Saved attendance is institution-scoped; finalized sessions are read-only.</p>'
            .'<form method="get" action="/staff/attendance"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Attendance date<input type="date" name="attendance_date" value="'.$this->e($date).'" required></label><button>Load register</button></form><h2>'.$this->e($date).'</h2>';
        if(($session['status']??'')==='finalized')$html.='<p><strong>Finalized — this register is read-only.</strong></p>';
        if($canMark)$html.='<form method="post" action="/staff/attendance/mark">'.$this->hidden($context).'<input type="hidden" name="attendance_date" value="'.$this->e($date).'"><table><tr><th>Employee no.</th><th>Staff member</th><th>Status</th><th>Check in</th><th>Check out</th><th>Note</th></tr>';
        else $html.='<table><tr><th>Employee no.</th><th>Staff member</th><th>Status</th><th>Check in</th><th>Check out</th><th>Note</th></tr>';
        foreach($staff as $s){
            $id=(int)$s['staff_id'];$r=$records[$id]??null;$status=$r['attendance_status']??'present';
            $name=trim($s['first_name'].' '.($s['middle_name']??'').' '.($s['last_name']??''));
            $html.='<tr><td>'.$this->e($s['employee_number']).'</td><td>'.$this->e($name).' — '.$this->e($s['designation']).'</td><td>';
            if($canMark){
                $html.='<input type="hidden" name="staff_ids[]" value="'.$id.'"><select name="status_'.$id.'">';
                foreach(['present'=>'Present','absent'=>'Absent','late'=>'Late','half_day'=>'Half day','excused'=>'Excused'] as $v=>$label)$html.='<option value="'.$v.'"'.($status===$v?' selected':'').'>'.$label.'</option>';
                $html.='</select></td><td><input type="time" name="check_in_'.$id.'" value="'.$this->e((string)($r['check_in_time']??'' )).'"></td><td><input type="time" name="check_out_'.$id.'" value="'.$this->e((string)($r['check_out_time']??'' )).'"></td><td><input name="note_'.$id.'" maxlength="500" value="'.$this->e((string)($r['note']??'')).'"></td>';
            }else{
                $html.=$this->e(ucwords(str_replace('_',' ',$status))).'</td><td>'.$this->e((string)($r['check_in_time']??'—')).'</td><td>'.$this->e((string)($r['check_out_time']??'—')).'</td><td>'.$this->e((string)($r['note']??'—')).'</td>';
            }
            $html.='</tr>';
        }
        if($staff===[])$html.='<tr><td colspan="6">No active staff records found.</td></tr>';
        $html.='</table>';if($canMark)$html.='<button'.($staff===[]?' disabled':'').'>Save attendance</button></form>';
        if($session&&$session['status']==='draft'&&$this->allows($user,$context,'staff.attendance.finalize')&&count($records)>0)$html.='<form method="post" action="/staff/attendance/finalize">'.$this->hidden($context).'<input type="hidden" name="attendance_session_id" value="'.(int)$session['attendance_session_id'].'"><button>Finalize register</button></form>';
        if($session){$summary=$this->rows('SELECT attendance_status,COUNT(*) AS total FROM hr_staff_attendance_records WHERE tenant_id=? AND institution_id=? AND attendance_session_id=? GROUP BY attendance_status',[$tenant,$institution,(int)$session['attendance_session_id']]);if($summary!==[]){$html.='<p><strong>Summary:</strong> ';foreach($summary as $r)$html.=$this->e(ucwords(str_replace('_',' ',$r['attendance_status']))).': '.(int)$r['total'].' · ';$html.='</p>';}}
        return $this->page($html,$context);
    }

    public function mark(Request $request): Response
    {
        $scope=$this->scope($request,'staff.attendance.mark',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$date=$this->input($request,'attendance_date');
        if(!$this->validDate($date))return Response::html('A valid attendance date is required.',422);
        $ids=$request->input('staff_ids',[]);if(!is_array($ids)||count($ids)>1000)return Response::html('Invalid staff roster.',422);
        $clean=[];foreach($ids as $id)if(is_scalar($id)&&ctype_digit((string)$id)&&(int)$id>0)$clean[]=(int)$id;
        $clean=array_values(array_unique($clean));if(count($clean)!==count($ids))return Response::html('Invalid or duplicate staff member in roster.',422);
        $valid=array_map(static fn(array $r):int=>(int)$r['staff_id'],$this->rows("SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND status='active'",[$tenant,$institution]));
        sort($clean);sort($valid);if($clean!==$valid)return Response::html('The staff roster changed or includes a member outside this institution. Reload and retry.',409);
        $this->db->beginTransaction();
        try{
            $this->db->prepare("INSERT INTO hr_staff_attendance_sessions (tenant_id,institution_id,attendance_date,session_label,marked_by_user_id) VALUES (?,?,?,'Daily',?) ON DUPLICATE KEY UPDATE attendance_session_id=LAST_INSERT_ID(attendance_session_id)")->execute([$tenant,$institution,$date,$user->userId]);
            $sessionId=(int)$this->db->lastInsertId();$lock=$this->db->prepare('SELECT status FROM hr_staff_attendance_sessions WHERE tenant_id=? AND institution_id=? AND attendance_session_id=? FOR UPDATE');$lock->execute([$tenant,$institution,$sessionId]);
            if($lock->fetchColumn()==='finalized')throw new RuntimeException('This attendance register has been finalized.');
            $save=$this->db->prepare('INSERT INTO hr_staff_attendance_records (tenant_id,institution_id,attendance_session_id,staff_id,attendance_status,check_in_time,check_out_time,note,marked_by_user_id) VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE attendance_status=VALUES(attendance_status),check_in_time=VALUES(check_in_time),check_out_time=VALUES(check_out_time),note=VALUES(note),marked_by_user_id=VALUES(marked_by_user_id),updated_at=CURRENT_TIMESTAMP(6)');
            foreach($clean as $id){
                $status=$this->input($request,'status_'.$id);if(!in_array($status,['present','absent','late','half_day','excused'],true))throw new RuntimeException('Invalid attendance status.');
                $in=$this->time($request,'check_in_'.$id);$out=$this->time($request,'check_out_'.$id);if($in!==null&&$out!==null&&$out<$in)throw new RuntimeException('Check-out time cannot be earlier than check-in time.');
                $note=$this->input($request,'note_'.$id);if(mb_strlen($note)>500)throw new RuntimeException('Attendance note is too long.');
                $save->execute([$tenant,$institution,$sessionId,$id,$status,$in,$out,$note===''?null:$note,$user->userId]);
            }
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html('Staff attendance was not saved: '.$this->e($e->getMessage()),409);}
        return Response::redirect('/staff/attendance?institution_id='.$institution.'&attendance_date='.rawurlencode($date));
    }

    public function finalize(Request $request): Response
    {
        $scope=$this->scope($request,'staff.attendance.finalize',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'attendance_session_id');
        if($id<1)return Response::html('Invalid attendance register.',422);
        $q=$this->db->prepare("UPDATE hr_staff_attendance_sessions SET status='finalized',finalized_by_user_id=?,finalized_at=CURRENT_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND attendance_session_id=? AND status='draft' AND EXISTS (SELECT 1 FROM hr_staff_attendance_records r WHERE r.tenant_id=hr_staff_attendance_sessions.tenant_id AND r.institution_id=hr_staff_attendance_sessions.institution_id AND r.attendance_session_id=hr_staff_attendance_sessions.attendance_session_id)");
        $q->execute([$user->userId,$tenant,$institution,$id]);if($q->rowCount()!==1)return Response::html('Register not found, empty, or already finalized.',409);
        $session=$this->one('SELECT attendance_date FROM hr_staff_attendance_sessions WHERE tenant_id=? AND institution_id=? AND attendance_session_id=?',[$tenant,$institution,$id]);
        return Response::redirect('/staff/attendance?institution_id='.$institution.'&attendance_date='.rawurlencode((string)$session['attendance_date']));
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
    private function rows(string $s,array $p=[]):array{$q=$this->db->prepare($s);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $s,array $p=[]):?array{$r=$this->rows($s,$p);return $r[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff attendance</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav{margin-bottom:1rem}a{color:#1d4ed8}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}label{display:flex;flex-direction:column;gap:.35rem;max-width:300px}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/staff?institution_id='.$i.'">Staff directory</a> · <a href="/staff/attendance?institution_id='.$i.'">Staff attendance</a></nav>'.$body.'</main></body></html>');}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function validDate(string $v):bool{$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d&&$d->format('Y-m-d')===$v;}
    private function time(Request $r,string $k):?string{$v=$this->input($r,$k);if($v==='')return null;return preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d$/',$v)?$v.':00':throw new RuntimeException('Enter a valid check-in/check-out time.');}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
