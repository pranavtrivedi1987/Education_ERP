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

final class HostelOutpassController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r):Response
    {
        $scope=$this->scope($r,'hostel.outpasses.view');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        $rows=$this->rows("SELECT o.*,s.student_number,s.first_name,s.last_name,be.bed_code,ro.room_code,b.building_name FROM hst_outpasses o INNER JOIN hst_allocations a ON a.tenant_id=o.tenant_id AND a.institution_id=o.institution_id AND a.allocation_id=o.allocation_id INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id INNER JOIN hst_beds be ON be.tenant_id=a.tenant_id AND be.institution_id=a.institution_id AND be.bed_id=a.bed_id INNER JOIN hst_rooms ro ON ro.tenant_id=be.tenant_id AND ro.institution_id=be.institution_id AND ro.room_id=be.room_id INNER JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE o.tenant_id=? AND o.institution_id=? ORDER BY CASE o.approval_status WHEN 'pending' THEN 0 ELSE 1 END,o.expected_departure DESC,o.outpass_id DESC LIMIT 500",[$u->tenantId,$c->institutionId]);
        $h='<h1>Resident outpass register</h1><p>Residents request permission to leave the hostel. Wardens approve requests and security records departure and return.</p>';
        if($this->allows($u,$c,'hostel.outpasses.create')){
            $stays=$this->rows("SELECT a.allocation_id,s.student_number,s.first_name,s.last_name FROM hst_allocations a INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id WHERE a.tenant_id=? AND a.institution_id=? AND a.status='checked_in' ORDER BY s.first_name,s.last_name",[$u->tenantId,$c->institutionId]);
            $h.='<h2>Request outpass</h2><form method="post" action="/hostel/outpasses/create">'.$this->hidden($c).'<label>Resident <select name="allocation_id" required><option value="">Select current resident</option>';
            foreach($stays as $s)$h.='<option value="'.(int)$s['allocation_id'].'">'.$this->e($s['student_number'].' — '.$s['first_name'].' '.$s['last_name']).'</option>';
            $h.='</select></label><label>Reason <input name="reason" maxlength="500" required></label><label>Destination <input name="destination" maxlength="250" required></label><label>Guardian / responsible person <input name="guardian_name" maxlength="150" required></label><label>Guardian phone <input name="guardian_phone" maxlength="30" required></label><label>Departure <input type="datetime-local" name="expected_departure" required></label><label>Expected return <input type="datetime-local" name="expected_return" required></label><button>Submit outpass request</button></form>';
        }
        $h.='<h2>Requests and gate register</h2><table><tr><th>Resident</th><th>Room / bed</th><th>Reason / destination</th><th>Guardian</th><th>Schedule</th><th>Approval</th><th>Movement</th><th>Actions</th></tr>';
        foreach($rows as $o){
            $h.='<tr><td>'.$this->e($o['student_number'].' — '.$o['first_name'].' '.$o['last_name']).'</td><td>'.$this->e($o['building_name'].' / '.$o['room_code'].' / '.$o['bed_code']).'</td><td>'.$this->e($o['reason'].' / '.$o['destination']).'</td><td>'.$this->e($o['guardian_name'].' / '.$o['guardian_phone']).'</td><td>'.$this->e($o['expected_departure'].' to '.$o['expected_return']).'</td><td>'.$this->e($o['approval_status']).($o['decision_note']?' — '.$this->e($o['decision_note']):'').'</td><td>'.$this->e($o['movement_status']).'</td><td>';
            if($o['approval_status']==='pending'&&$this->allows($u,$c,'hostel.outpasses.approve')){
                foreach(['approved'=>'Approve','rejected'=>'Reject'] as $decision=>$label)$h.='<form method="post" action="/hostel/outpasses/decision" style="display:inline">'.$this->hidden($c).'<input type="hidden" name="outpass_id" value="'.(int)$o['outpass_id'].'"><input type="hidden" name="decision" value="'.$decision.'"><button>'.$label.'</button></form>';
            }
            if($o['approval_status']==='approved'&&$this->allows($u,$c,'hostel.outpasses.gate')){
                if($o['movement_status']==='not_departed')$h.='<form method="post" action="/hostel/outpasses/gate">'.$this->hidden($c).'<input type="hidden" name="outpass_id" value="'.(int)$o['outpass_id'].'"><input type="hidden" name="next_status" value="departed"><button>Record departure</button></form>';
                if($o['movement_status']==='departed')$h.='<form method="post" action="/hostel/outpasses/gate">'.$this->hidden($c).'<input type="hidden" name="outpass_id" value="'.(int)$o['outpass_id'].'"><input type="hidden" name="next_status" value="returned"><button>Record return</button></form>';
            }
            $h.='</td></tr>';
        }
        $h.='</table>';
        return $this->page($h,$c);
    }

    public function create(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'hostel.outpasses.create');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $allocation=$this->id($r,'allocation_id');$reason=$this->required($r,'reason',500);$destination=$this->required($r,'destination',250);$guardian=$this->required($r,'guardian_name',150);$phone=$this->required($r,'guardian_phone',30);$departure=$this->required($r,'expected_departure',16);$return=$this->required($r,'expected_return',16);
            HostelOutpassPolicy::validateRequest($reason,$destination,$guardian,$phone,$departure,$return);
            $this->db->beginTransaction();
            $stay=$this->one("SELECT allocation_id FROM hst_allocations WHERE tenant_id=? AND institution_id=? AND allocation_id=? AND status='checked_in' FOR UPDATE",[$u->tenantId,$c->institutionId,$allocation]);
            if(!$stay)throw new InvalidArgumentException('Select a currently checked-in hostel resident.');
            $active=$this->one("SELECT outpass_id FROM hst_outpasses WHERE tenant_id=? AND institution_id=? AND allocation_id=? AND approval_status IN ('pending','approved') AND movement_status<>'returned' LIMIT 1 FOR UPDATE",[$u->tenantId,$c->institutionId,$allocation]);
            if($active)throw new InvalidArgumentException('This resident already has an active pending or approved outpass request.');
            $q=$this->db->prepare("INSERT INTO hst_outpasses (tenant_id,institution_id,allocation_id,reason,destination,guardian_name,guardian_phone,expected_departure,expected_return,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $q->execute([$u->tenantId,$c->institutionId,$allocation,$reason,$destination,$guardian,$phone,str_replace('T',' ',$departure).':00',str_replace('T',' ',$return).':00',$u->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.outpass.requested',$id);$this->db->commit();
            return Response::redirect('/hostel/outpasses?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel outpass request failed: '.$e->getMessage());return Response::html('Unable to create resident outpass request.',409);}
    }

    public function decide(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'hostel.outpasses.approve');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $id=$this->id($r,'outpass_id');$decision=$this->input($r,'decision');if(!in_array($decision,['approved','rejected'],true))throw new InvalidArgumentException('Invalid outpass decision.');
            $note=$this->optional($r,'decision_note',500);$this->db->beginTransaction();
            $o=$this->one('SELECT o.outpass_id,o.approval_status FROM hst_outpasses o INNER JOIN hst_allocations a ON a.tenant_id=o.tenant_id AND a.institution_id=o.institution_id AND a.allocation_id=o.allocation_id AND a.status='checked_in' WHERE o.tenant_id=? AND o.institution_id=? AND o.outpass_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$o)throw new InvalidArgumentException('Outpass request not found.');
            HostelOutpassPolicy::validateDecision($o['approval_status'],$decision);
            $q=$this->db->prepare('UPDATE hst_outpasses SET approval_status=?,decision_note=?,decided_by_user_id=?,decided_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND outpass_id=?');
            $q->execute([$decision,$note,$u->userId,$u->tenantId,$c->institutionId,$id]);$this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.outpass.'.$decision,$id);$this->db->commit();
            return Response::redirect('/hostel/outpasses?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel outpass decision failed: '.$e->getMessage());return Response::html('Unable to update outpass decision.',409);}
    }

    public function gate(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'hostel.outpasses.gate');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $id=$this->id($r,'outpass_id');$next=$this->input($r,'next_status');if(!in_array($next,['departed','returned'],true))throw new InvalidArgumentException('Invalid gate movement.');
            $this->db->beginTransaction();$o=$this->one('SELECT o.outpass_id,o.approval_status,o.movement_status FROM hst_outpasses o INNER JOIN hst_allocations a ON a.tenant_id=o.tenant_id AND a.institution_id=o.institution_id AND a.allocation_id=o.allocation_id AND a.status='checked_in' WHERE o.tenant_id=? AND o.institution_id=? AND o.outpass_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$o)throw new InvalidArgumentException('Outpass request not found.');
            HostelOutpassPolicy::validateMovement($o['approval_status'],$o['movement_status'],$next);
            if($next==='departed'){$sql="UPDATE hst_outpasses SET movement_status='departed',departure_by_user_id=?,departed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND outpass_id=?";$event='hostel.outpass.departed';}
            else{$sql="UPDATE hst_outpasses SET movement_status='returned',return_by_user_id=?,returned_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND outpass_id=?";$event='hostel.outpass.returned';}
            $q=$this->db->prepare($sql);$q->execute([$u->userId,$u->tenantId,$c->institutionId,$id]);$this->audit($u->tenantId,$c->institutionId,$u->userId,$event,$id);$this->db->commit();
            return Response::redirect('/hostel/outpasses?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel outpass gate action failed: '.$e->getMessage());return Response::html('Unable to record outpass gate movement.',409);}
    }

    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access resident outpasses.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'hostel','hst_outpasses',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function optional(Request $r,string $k,int $max):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$k);return $v===''?null:$v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Resident outpasses</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/hostel?institution_id='.(int)$c->institutionId.'">Hostel</a> · <a href="/hostel/outpasses?institution_id='.(int)$c->institutionId.'">Outpasses</a></p>'.$body.'</main></body></html>');}
}
