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

final class HostelMaintenanceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r):Response
    {
        $scope=$this->scope($r,'hostel.maintenance.view');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        $items=$this->rows("SELECT m.*,ro.room_code,be.bed_code,b.building_name FROM hst_maintenance_requests m LEFT JOIN hst_beds be ON be.tenant_id=m.tenant_id AND be.institution_id=m.institution_id AND be.bed_id=m.bed_id LEFT JOIN hst_rooms ro ON ro.tenant_id=m.tenant_id AND ro.institution_id=m.institution_id AND ro.room_id=COALESCE(m.room_id,be.room_id) LEFT JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE m.tenant_id=? AND m.institution_id=? ORDER BY FIELD(m.status,'open','in_progress','resolved','closed'),FIELD(m.priority,'urgent','high','medium','low'),m.reported_at DESC,m.maintenance_request_id DESC LIMIT 500",[$u->tenantId,$c->institutionId]);
        $h='<h1>Hostel maintenance and repairs</h1><p>Log room and bed defects, prioritize repair work, and retain resolution and closure notes.</p>';
        if($this->allows($u,$c,'hostel.maintenance.create')){
            $rooms=$this->rows("SELECT ro.room_id,CONCAT(b.building_name,' / ',ro.room_code) AS label FROM hst_rooms ro INNER JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE ro.tenant_id=? AND ro.institution_id=? ORDER BY b.building_name,ro.room_code",[$u->tenantId,$c->institutionId]);
            $beds=$this->rows("SELECT be.bed_id,CONCAT(b.building_name,' / ',ro.room_code,' / ',be.bed_code) AS label FROM hst_beds be INNER JOIN hst_rooms ro ON ro.tenant_id=be.tenant_id AND ro.institution_id=be.institution_id AND ro.room_id=be.room_id INNER JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE be.tenant_id=? AND be.institution_id=? ORDER BY b.building_name,ro.room_code,be.bed_code",[$u->tenantId,$c->institutionId]);
            $h.='<h2>Report a repair</h2><form method="post" action="/hostel/maintenance/create">'.$this->hidden($c).'<label>Location type <select name="location_type"><option value="room">Room</option><option value="bed">Bed</option></select></label><label>Room <select name="room_id"><option value="">Select room if room issue</option>';
            foreach($rooms as $x)$h.='<option value="'.(int)$x['room_id'].'">'.$this->e($x['label']).'</option>';
            $h.='</select></label><label>Bed <select name="bed_id"><option value="">Select bed if bed issue</option>';
            foreach($beds as $x)$h.='<option value="'.(int)$x['bed_id'].'">'.$this->e($x['label']).'</option>';
            $h.='</select></label><label>Category <input name="category" maxlength="80" placeholder="Electrical, plumbing, furniture..." required></label><label>Title <input name="title" maxlength="180" required></label><label>Description <textarea name="description" maxlength="10000" required></textarea></label><label>Priority <select name="priority"><option value="low">Low</option><option value="medium" selected>Medium</option><option value="high">High</option><option value="urgent">Urgent</option></select></label><button>Submit repair request</button></form>';
        }
        $h.='<h2>Maintenance work orders</h2><table><tr><th>Issue</th><th>Location</th><th>Priority</th><th>Reported</th><th>Status</th><th>Resolution / actions</th></tr>';
        foreach($items as $x){
            $location=$x['room_id']!==null?'Room '.$x['room_code']:'Bed '.$x['bed_code'];
            if($x['building_name'])$location=$x['building_name'].' / '.$location;
            $h.='<tr><td>#'.(int)$x['maintenance_request_id'].' — '.$this->e($x['category'].' / '.$x['title']).'<br>'.$this->e($x['description']).'</td><td>'.$this->e($location).'</td><td>'.$this->e($x['priority']).'</td><td>'.$this->e($x['reported_at']).'</td><td>'.$this->e($x['status']).'</td><td>'.$this->e((string)($x['resolution_notes']??'—'));
            if($x['status']==='open'&&$this->allows($u,$c,'hostel.maintenance.manage'))$h.=$this->actionForm($c,(int)$x['maintenance_request_id'],'in_progress','Start work');
            if($x['status']==='in_progress'&&$this->allows($u,$c,'hostel.maintenance.resolve'))$h.=$this->actionForm($c,(int)$x['maintenance_request_id'],'resolved','Mark resolved');
            if($x['status']==='resolved'&&$this->allows($u,$c,'hostel.maintenance.resolve'))$h.=$this->actionForm($c,(int)$x['maintenance_request_id'],'closed','Close work order');
            $h.='</td></tr>';
        }
        $h.='</table>';
        return $this->page($h,$c);
    }

    public function create(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'hostel.maintenance.create');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        try{
            $type=$this->required($r,'location_type',4);$room=$this->id($r,'room_id');$bed=$this->id($r,'bed_id');
            $locationId=$type==='room'?$room:$bed;
            HostelMaintenancePolicy::validateRequest($type,$locationId,$this->required($r,'category',80),$this->required($r,'title',180),$this->required($r,'description',10000),$this->input($r,'priority'));
            if(($type==='room'&&$bed!==0)||($type==='bed'&&$room!==0))throw new InvalidArgumentException('Select a location only in the matching room or bed field.');
            $table=$type==='room'?'hst_rooms':'hst_beds';$key=$type==='room'?'room_id':'bed_id';
            $valid=$this->one("SELECT {$key} FROM {$table} WHERE tenant_id=? AND institution_id=? AND {$key}=?",[$u->tenantId,$c->institutionId,$locationId]);
            if(!$valid)throw new InvalidArgumentException('The selected room or bed does not belong to this institution.');
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO hst_maintenance_requests (tenant_id,institution_id,room_id,bed_id,category,title,description,priority,reported_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$type==='room'?$locationId:null,$type==='bed'?$locationId:null,$this->input($r,'category'),$this->input($r,'title'),$this->input($r,'description'),$this->input($r,'priority'),$u->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.maintenance.created',$id);$this->db->commit();
            return Response::redirect('/hostel/maintenance?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel maintenance create failed: '.$e->getMessage());return Response::html('Unable to create maintenance request.',409);}
    }

    public function transition(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $next=$this->input($r,'status');$permission=$next==='in_progress'?'hostel.maintenance.manage':'hostel.maintenance.resolve';
        $scope=$this->scope($r,$permission);if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        try{
            $id=$this->id($r,'maintenance_request_id');$notes=$this->input($r,'resolution_notes');
            $this->db->beginTransaction();
            $x=$this->one('SELECT maintenance_request_id,status FROM hst_maintenance_requests WHERE tenant_id=? AND institution_id=? AND maintenance_request_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$x)throw new InvalidArgumentException('Maintenance request not found.');
            HostelMaintenancePolicy::validateTransition($x['status'],$next,$notes);
            if($next==='in_progress')$sql="UPDATE hst_maintenance_requests SET status='in_progress' WHERE tenant_id=? AND institution_id=? AND maintenance_request_id=?";
            elseif($next==='resolved')$sql="UPDATE hst_maintenance_requests SET status='resolved',resolution_notes=?,resolved_by_user_id=?,resolved_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND maintenance_request_id=?";
            else $sql="UPDATE hst_maintenance_requests SET status='closed',resolution_notes=CONCAT(COALESCE(resolution_notes,''),CHAR(10),'Closure: ',?),closed_by_user_id=?,closed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND maintenance_request_id=?";
            $q=$this->db->prepare($sql);
            if($next==='in_progress')$q->execute([$u->tenantId,$c->institutionId,$id]);else $q->execute([$notes,$u->userId,$u->tenantId,$c->institutionId,$id]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.maintenance.'.$next,$id);
            $this->db->commit();
            return Response::redirect('/hostel/maintenance?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel maintenance transition failed: '.$e->getMessage());return Response::html('Unable to update maintenance request.',409);}
    }

    private function actionForm(TenantContext $c,int $id,string $status,string $label):string
    {
        return '<form method="post" action="/hostel/maintenance/transition">'.$this->hidden($c).'<input type="hidden" name="maintenance_request_id" value="'.$id.'"><input type="hidden" name="status" value="'.$status.'"><label>Work notes <textarea name="resolution_notes" maxlength="10000" '.(in_array($status,['resolved','closed'],true)?'required':'').'></textarea></label><button>'.$label.'</button></form>';
    }
    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access hostel maintenance.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'hostel','hst_maintenance_requests',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hostel maintenance</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/hostel?institution_id='.(int)$c->institutionId.'">Hostel</a> · <a href="/hostel/maintenance?institution_id='.(int)$c->institutionId.'">Maintenance</a></p>'.$body.'</main></body></html>');}
}
