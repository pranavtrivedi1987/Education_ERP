<?php
declare(strict_types=1);

namespace EducationERP\Core\Hostel;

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

final class HostelRollCallController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r):Response
    {
        $type=$this->input($r,'type');if(!in_array($type,['roll_call','curfew'],true))$type='roll_call';
        $permission=$type==='curfew'?'hostel.curfew.view':'hostel.rollcall.view';
        $s=$this->scope($r,$permission);if($s instanceof Response)return $s;[$u,$c]=$s;
        $sessions=$this->rows('SELECT * FROM hst_roll_call_sessions WHERE tenant_id=? AND institution_id=? AND session_type=? ORDER BY session_date DESC,scheduled_at DESC,session_id DESC LIMIT 100',[$u->tenantId,$c->institutionId,$type]);
        $selected=$this->id($r,'session_id');$current=null;$entries=[];
        foreach($sessions as $session)if((int)$session['session_id']===$selected)$current=$session;
        if(!$current&&$sessions)$current=$sessions[0];
        if($current)$entries=$this->rows("SELECT e.*,s.student_number,s.first_name,s.last_name,be.bed_code,ro.room_code FROM hst_roll_call_entries e INNER JOIN hst_allocations a ON a.tenant_id=e.tenant_id AND a.institution_id=e.institution_id AND a.allocation_id=e.allocation_id INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id INNER JOIN hst_beds be ON be.tenant_id=a.tenant_id AND be.institution_id=a.institution_id AND be.bed_id=a.bed_id INNER JOIN hst_rooms ro ON ro.tenant_id=be.tenant_id AND ro.institution_id=be.institution_id AND ro.room_id=be.room_id WHERE e.tenant_id=? AND e.institution_id=? AND e.session_id=? ORDER BY s.first_name,s.last_name",[$u->tenantId,$c->institutionId,$current['session_id']]);
        $manage=$type==='curfew'?'hostel.curfew.manage':'hostel.rollcall.manage';
        $base='/hostel/roll-call?institution_id='.$c->institutionId.'&type='.$type;
        $h='<h1>'.($type==='curfew'?'Hostel curfew register':'Hostel resident roll-call').'</h1><p>Record one immutable attendance outcome for each resident in a scheduled check. Curfew checks use the same resident register with a separate permission set.</p><p><a href="/hostel/roll-call?institution_id='.$c->institutionId.'&type=roll_call">Daily roll-call</a> · <a href="/hostel/roll-call?institution_id='.$c->institutionId.'&type=curfew">Curfew checks</a></p>';
        if($this->allows($u,$c,$manage)){
            $h.='<h2>Create '.($type==='curfew'?'curfew check':'roll-call session').'</h2><form method="post" action="/hostel/roll-call/create">'.$this->hidden($c).'<input type="hidden" name="session_type" value="'.$type.'"><label>Date <input type="date" name="session_date" required></label><label>Label <input name="session_label" maxlength="100" placeholder="'.($type==='curfew'?'Night curfew':'Evening roll-call').'" required></label><label>Scheduled time <input type="datetime-local" name="scheduled_at" required></label><label>Notes <input name="notes" maxlength="1000"></label><button>Create resident register</button></form>';
        }
        $h.='<h2>Sessions</h2><table><tr><th>Date</th><th>Session</th><th>Scheduled</th><th>Status</th><th>Register</th></tr>';
        foreach($sessions as $x)$h.='<tr><td>'.$this->e($x['session_date']).'</td><td>'.$this->e($x['session_label']).'</td><td>'.$this->e($x['scheduled_at']).'</td><td>'.$this->e($x['status']).'</td><td><a href="'.$base.'&session_id='.(int)$x['session_id'].'">Open</a></td></tr>';
        $h.='</table>';
        if($current){
            $h.='<h2>'.($type==='curfew'?'Curfew':'Roll-call').' entries — '.$this->e($current['session_label']).'</h2><p>Present: '.count(array_filter($entries,static fn($e)=>$e['attendance_status']==='present')).' · Absent: '.count(array_filter($entries,static fn($e)=>$e['attendance_status']==='absent')).' · Late: '.count(array_filter($entries,static fn($e)=>$e['attendance_status']==='late')).' · Excused: '.count(array_filter($entries,static fn($e)=>$e['attendance_status']==='excused')).' · Pending: '.count(array_filter($entries,static fn($e)=>$e['attendance_status']==='pending')).'</p><table><tr><th>Resident</th><th>Room / bed</th><th>Status</th><th>Remarks</th><th>Action</th></tr>';
            foreach($entries as $e){
                $h.='<tr><td>'.$this->e($e['student_number'].' — '.$e['first_name'].' '.$e['last_name']).'</td><td>'.$this->e($e['room_code'].' / '.$e['bed_code']).'</td><td>'.$this->e($e['attendance_status']).'</td><td>'.$this->e((string)$e['remarks']).'</td><td>';
                if($current['status']==='open'&&$e['attendance_status']==='pending'&&$this->allows($u,$c,$manage))$h.='<form method="post" action="/hostel/roll-call/mark">'.$this->hidden($c).'<input type="hidden" name="session_id" value="'.(int)$current['session_id'].'"><input type="hidden" name="session_type" value="'.$type.'"><input type="hidden" name="entry_id" value="'.(int)$e['entry_id'].'"><select name="attendance_status"><option value="present">Present</option><option value="absent">Absent</option><option value="late">Late</option><option value="excused">Excused</option></select><input name="remarks" maxlength="500" placeholder="Remarks (required if excused)"><button>Save mark</button></form>';
                $h.='</td></tr>';
            }
            $h.='</table>';
            if($current['status']==='open'&&$this->allows($u,$c,$manage))$h.='<form method="post" action="/hostel/roll-call/close">'.$this->hidden($c).'<input type="hidden" name="session_id" value="'.(int)$current['session_id'].'"><input type="hidden" name="session_type" value="'.$type.'"><button>Close register</button></form>';
        }
        return $this->page($h,$c);
    }

    public function create(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $type=$this->input($r,'session_type');$permission=$type==='curfew'?'hostel.curfew.manage':'hostel.rollcall.manage';
        $s=$this->scope($r,$permission);if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $date=$this->required($r,'session_date',10);$label=$this->required($r,'session_label',100);$scheduled=$this->required($r,'scheduled_at',16);$notes=$this->optional($r,'notes',1000);
            HostelRollCallPolicy::validateSession($type,$date,$label,$scheduled);
            $this->db->beginTransaction();
            $stays=$this->rows("SELECT allocation_id FROM hst_allocations WHERE tenant_id=? AND institution_id=? AND status='checked_in' ORDER BY allocation_id FOR UPDATE",[$u->tenantId,$c->institutionId]);
            if(!$stays)throw new InvalidArgumentException('There are no checked-in hostel residents to include.');
            $q=$this->db->prepare('INSERT INTO hst_roll_call_sessions (tenant_id,institution_id,session_type,session_date,session_label,scheduled_at,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$type,$date,$label,str_replace('T',' ',$scheduled).':00',$notes,$u->userId]);$id=(int)$this->db->lastInsertId();
            $entry=$this->db->prepare('INSERT INTO hst_roll_call_entries (tenant_id,institution_id,session_id,allocation_id) VALUES (?,?,?,?)');
            foreach($stays as $stay)$entry->execute([$u->tenantId,$c->institutionId,$id,$stay['allocation_id']]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.'.$type.'.created',$id);$this->db->commit();
            return Response::redirect('/hostel/roll-call?institution_id='.$c->institutionId.'&type='.$type.'&session_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel roll-call create failed: '.$e->getMessage());return Response::html('Unable to create the resident register. Check that this session slot is unique.',409);}
    }

    public function mark(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$type=$this->input($r,'session_type');$type=$type==='curfew'?'curfew':'roll_call';$permission=$type==='curfew'?'hostel.curfew.manage':'hostel.rollcall.manage';
        $s=$this->scope($r,$permission);if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $sessionId=$this->id($r,'session_id');$entryId=$this->id($r,'entry_id');$status=$this->input($r,'attendance_status');$remarks=$this->optional($r,'remarks',500);
            $this->db->beginTransaction();
            $session=$this->one('SELECT session_id,session_type,status FROM hst_roll_call_sessions WHERE tenant_id=? AND institution_id=? AND session_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$sessionId]);
            if(!$session||$session['status']!=='open')throw new InvalidArgumentException('An open register is required.');
            $requiredType=$session['session_type'];$requiredPermission=$requiredType==='curfew'?'hostel.curfew.manage':'hostel.rollcall.manage';
            if(!$this->allows($u,$c,$requiredPermission))throw new InvalidArgumentException('You cannot mark this register.');
            $entry=$this->one('SELECT entry_id,attendance_status FROM hst_roll_call_entries WHERE tenant_id=? AND institution_id=? AND session_id=? AND entry_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$sessionId,$entryId]);
            if(!$entry)throw new InvalidArgumentException('Resident entry not found.');
            HostelRollCallPolicy::validateMark($entry['attendance_status'],$status,$remarks);
            $q=$this->db->prepare('UPDATE hst_roll_call_entries SET attendance_status=?,remarks=?,marked_by_user_id=?,marked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND session_id=? AND entry_id=?');
            $q->execute([$status,$remarks,$u->userId,$u->tenantId,$c->institutionId,$sessionId,$entryId]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.'.$requiredType.'.marked',$entryId);$this->db->commit();
            return Response::redirect('/hostel/roll-call?institution_id='.$c->institutionId.'&type='.$requiredType.'&session_id='.$sessionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel roll-call mark failed: '.$e->getMessage());return Response::html('Unable to save resident mark.',409);}
    }

    public function close(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$requestedType=$this->input($r,'session_type');$permission=$requestedType==='curfew'?'hostel.curfew.manage':'hostel.rollcall.manage';$s=$this->scope($r,$permission);if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $id=$this->id($r,'session_id');$this->db->beginTransaction();
            $x=$this->one('SELECT session_id,session_type,status FROM hst_roll_call_sessions WHERE tenant_id=? AND institution_id=? AND session_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$x||$x['status']!=='open')throw new InvalidArgumentException('Open register not found.');
            if($x['session_type']==='curfew'&&!$this->allows($u,$c,'hostel.curfew.manage'))throw new InvalidArgumentException('Curfew management permission is required.');
            $pending=(int)$this->one('SELECT COUNT(*) AS total FROM hst_roll_call_entries WHERE tenant_id=? AND institution_id=? AND session_id=? AND attendance_status=\'pending\'',[$u->tenantId,$c->institutionId,$id])['total'];
            if($pending>0)throw new InvalidArgumentException('Mark every resident before closing this register.');
            $q=$this->db->prepare("UPDATE hst_roll_call_sessions SET status='closed',closed_by_user_id=?,closed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND session_id=?");
            $q->execute([$u->userId,$u->tenantId,$c->institutionId,$id]);$this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.'.$x['session_type'].'.closed',$id);$this->db->commit();
            return Response::redirect('/hostel/roll-call?institution_id='.$c->institutionId.'&type='.$x['session_type'].'&session_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel roll-call close failed: '.$e->getMessage());return Response::html('Unable to close resident register.',409);}
    }

    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access this hostel register.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'hostel','hst_roll_call_sessions',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function optional(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$k);return $v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hostel roll-call and curfew</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/hostel?institution_id='.(int)$c->institutionId.'">Hostel</a></p>'.$body.'</main></body></html>');}
}
