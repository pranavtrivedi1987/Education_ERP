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

final class HostelInspectionController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r): Response
    {
        $s = $this->scope($r, 'hostel.inspections.view'); if ($s instanceof Response) return $s; [$u,$c] = $s;
        $rows = $this->rows("SELECT x.*,ro.room_code,be.bed_code,b.building_name FROM hst_inspections x LEFT JOIN hst_beds be ON be.tenant_id=x.tenant_id AND be.institution_id=x.institution_id AND be.bed_id=x.bed_id LEFT JOIN hst_rooms ro ON ro.tenant_id=x.tenant_id AND ro.institution_id=x.institution_id AND ro.room_id=COALESCE(x.room_id,be.room_id) LEFT JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE x.tenant_id=? AND x.institution_id=? ORDER BY x.inspection_date DESC,x.inspection_id DESC LIMIT 200", [$u->tenantId,$c->institutionId]);
        $selected = $this->id($r,'inspection_id'); $current = null;
        foreach ($rows as $row) if ((int)$row['inspection_id'] === $selected) $current = $row;
        if (!$current && $rows) $current = $rows[0];
        $items = $current ? $this->rows('SELECT * FROM hst_inspection_items WHERE tenant_id=? AND institution_id=? AND inspection_id=? ORDER BY inspection_item_id',[$u->tenantId,$c->institutionId,$current['inspection_id']]) : [];
        $linksByItem = [];
        if ($current) foreach ($this->rows('SELECT inspection_item_id,maintenance_request_id FROM hst_inspection_maintenance_links WHERE tenant_id=? AND institution_id=? AND inspection_item_id IN (SELECT inspection_item_id FROM hst_inspection_items WHERE tenant_id=? AND institution_id=? AND inspection_id=?)',[$u->tenantId,$c->institutionId,$u->tenantId,$c->institutionId,$current['inspection_id']]) as $link) $linksByItem[(int)$link['inspection_item_id']] = (int)$link['maintenance_request_id'];
        $canCreate = $this->allows($u,$c,'hostel.inspections.create'); $canManage = $this->allows($u,$c,'hostel.inspections.manage');
        $base='/hostel/inspections?institution_id='.(int)$c->institutionId;
        $h='<h1>Hostel room inspections</h1><p>Record routine, arrival, departure, follow-up and safety inspections. Completed checklists are retained as inspection history.</p>';
        if ($canCreate) {
            $rooms=$this->rows("SELECT ro.room_id,ro.room_code,b.building_name FROM hst_rooms ro INNER JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE ro.tenant_id=? AND ro.institution_id=? ORDER BY b.building_name,ro.room_code",[$u->tenantId,$c->institutionId]);
            $beds=$this->rows("SELECT be.bed_id,be.bed_code,ro.room_code,b.building_name FROM hst_beds be INNER JOIN hst_rooms ro ON ro.tenant_id=be.tenant_id AND ro.institution_id=be.institution_id AND ro.room_id=be.room_id INNER JOIN hst_buildings b ON b.tenant_id=ro.tenant_id AND b.institution_id=ro.institution_id AND b.building_id=ro.building_id WHERE be.tenant_id=? AND be.institution_id=? ORDER BY b.building_name,ro.room_code,be.bed_code",[$u->tenantId,$c->institutionId]);
            $h.='<h2>Start inspection</h2><form method="post" action="/hostel/inspections/create">'.$this->hidden($c).'<label>Location type <select name="location_type"><option value="room">Room</option><option value="bed">Bed</option></select></label><label>Room <select name="room_id"><option value="">Choose room</option>';
            foreach($rooms as $x)$h.='<option value="'.(int)$x['room_id'].'">'.$this->e($x['building_name'].' / '.$x['room_code']).'</option>';
            $h.='</select></label><label>Bed <select name="bed_id"><option value="">Choose bed</option>';
            foreach($beds as $x)$h.='<option value="'.(int)$x['bed_id'].'">'.$this->e($x['building_name'].' / '.$x['room_code'].' / '.$x['bed_code']).'</option>';
            $h.='</select></label><label>Date <input type="date" name="inspection_date" required></label><label>Type <select name="inspection_type"><option value="routine">Routine</option><option value="arrival">Arrival</option><option value="departure">Departure</option><option value="follow_up">Follow-up</option><option value="safety">Safety</option></select></label><label>Overall condition <select name="overall_condition"><option value="good">Good</option><option value="fair">Fair</option><option value="poor">Poor</option><option value="unsafe">Unsafe</option></select></label><label>Notes <textarea name="notes" maxlength="10000"></textarea></label><button>Create checklist</button></form>';
        }
        $h.='<h2>Inspection history</h2><table><tr><th>Date</th><th>Location</th><th>Type</th><th>Condition</th><th>Status</th><th>Open</th></tr>';
        foreach($rows as $x)$h.='<tr><td>'.$this->e($x['inspection_date']).'</td><td>'.$this->e(($x['building_name']??'').' / '.($x['room_code']??'').' / '.($x['bed_code']??'Room')).'</td><td>'.$this->e($x['inspection_type']).'</td><td>'.$this->e($x['overall_condition']).'</td><td>'.$this->e($x['status']).'</td><td><a href="'.$base.'&inspection_id='.(int)$x['inspection_id'].'">Open</a></td></tr>';
        $h.='</table>';
        if($current){
            $h.='<h2>Checklist — '.$this->e($current['inspection_date'].' / '.($current['room_code']??'').' '.($current['bed_code']??'')).'</h2><table><tr><th>Check</th><th>Result</th><th>Notes</th><th>Action</th></tr>';
            foreach($items as $item){
                $h.='<tr><td>'.$this->e($item['item_label']).'</td><td>'.$this->e($item['result']).'</td><td>'.$this->e((string)$item['notes']).'</td><td>';
                if(isset($linksByItem[(int)$item['inspection_item_id']])) $h.='<p><a href="/hostel/maintenance?institution_id='.(int)$c->institutionId.'">Repair request #'.$linksByItem[(int)$item['inspection_item_id']].'</a></p>';
                if($current['status']==='open'&&$canManage)$h.='<form method="post" action="/hostel/inspections/item">'.$this->hidden($c).'<input type="hidden" name="inspection_id" value="'.(int)$current['inspection_id'].'"><input type="hidden" name="item_id" value="'.(int)$item['inspection_item_id'].'"><select name="result"><option value="pass">Pass</option><option value="fail">Fail</option><option value="not_applicable">Not applicable</option></select><input name="notes" maxlength="1000" placeholder="Required for failed items"><button>Save result</button></form>';
                $h.='</td></tr>';
            }
            $h.='</table>';
            if($current['status']==='open'&&$canManage)$h.='<form method="post" action="/hostel/inspections/complete">'.$this->hidden($c).'<input type="hidden" name="inspection_id" value="'.(int)$current['inspection_id'].'"><button>Complete inspection</button></form>';
        }
        return $this->page($h,$c);
    }

    public function create(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'hostel.inspections.create');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $type=$this->input($r,'location_type');$room=$this->id($r,'room_id');$bed=$this->id($r,'bed_id');
            if($type==='room'&&$room>0){$locationId=$room;$roomValue=$room;$bedValue=null;}
            elseif($type==='bed'&&$bed>0){$locationId=$bed;$roomValue=null;$bedValue=$bed;}
            else throw new InvalidArgumentException('Choose exactly one matching room or bed.');
            $date=$this->required($r,'inspection_date',10);$kind=$this->input($r,'inspection_type');$condition=$this->input($r,'overall_condition');$notes=$this->optional($r,'notes',10000);
            HostelInspectionPolicy::validateInspection($type,$locationId,$date,$kind,$condition,$notes);
            $table=$type==='room'?'hst_rooms':'hst_beds';$key=$type==='room'?'room_id':'bed_id';
            if(!$this->one("SELECT {$key} FROM {$table} WHERE tenant_id=? AND institution_id=? AND {$key}=?",[$u->tenantId,$c->institutionId,$locationId]))throw new InvalidArgumentException('Selected location does not belong to this institution.');
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO hst_inspections (tenant_id,institution_id,room_id,bed_id,inspection_date,inspection_type,overall_condition,notes,inspected_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$roomValue,$bedValue,$date,$kind,$condition,$notes?:null,$u->userId]);$id=(int)$this->db->lastInsertId();
            $q=$this->db->prepare('INSERT INTO hst_inspection_items (tenant_id,institution_id,inspection_id,item_key,item_label) VALUES (?,?,?,?,?)');
            foreach(HostelInspectionPolicy::CHECKLIST as $key=>$label)$q->execute([$u->tenantId,$c->institutionId,$id,$key,$label]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.inspection.created',$id);$this->db->commit();
            return Response::redirect('/hostel/inspections?institution_id='.$c->institutionId.'&inspection_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel inspection create failed: '.$e->getMessage());return Response::html('Unable to create inspection.',409);}
    }

    public function item(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'hostel.inspections.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $id=$this->id($r,'inspection_id');$itemId=$this->id($r,'item_id');$result=$this->input($r,'result');$notes=$this->optional($r,'notes',1000);HostelInspectionPolicy::validateItem($result,$notes);
            $this->db->beginTransaction();
            $inspection=$this->one('SELECT status,room_id,bed_id FROM hst_inspections WHERE tenant_id=? AND institution_id=? AND inspection_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$inspection||$inspection['status']!=='open')throw new InvalidArgumentException('Only an open inspection can be edited.');
            $checkItem=$this->one('SELECT item_key,item_label FROM hst_inspection_items WHERE tenant_id=? AND institution_id=? AND inspection_id=? AND inspection_item_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id,$itemId]);
            if(!$checkItem)throw new InvalidArgumentException('Checklist item not found.');
            $q=$this->db->prepare('UPDATE hst_inspection_items SET result=?,notes=?,checked_by_user_id=?,checked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND inspection_id=? AND inspection_item_id=?');
            $q->execute([$result,$notes?:null,$u->userId,$u->tenantId,$c->institutionId,$id,$itemId]);
            if($result==='fail'){
                if(!$this->allows($u,$c,'hostel.maintenance.create'))throw new InvalidArgumentException('Maintenance-create permission is required to convert a failed inspection item into a repair request.');
                $existingLink=$this->one('SELECT maintenance_request_id FROM hst_inspection_maintenance_links WHERE tenant_id=? AND institution_id=? AND inspection_item_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$itemId]);
                if(!$existingLink){
                    $priority=in_array($checkItem['item_key'],['fire_safety','electrical'],true)?'high':'medium';
                    $category='Inspection: '.$checkItem['item_label'];
                    $title='Inspection defect: '.$checkItem['item_label'];
                    $description='Created from hostel inspection #'.$id.'. Defect recorded: '.$notes;
                    $q=$this->db->prepare('INSERT INTO hst_maintenance_requests (tenant_id,institution_id,room_id,bed_id,category,title,description,priority,reported_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
                    $q->execute([$u->tenantId,$c->institutionId,$inspection['room_id'],$inspection['bed_id'],$category,$title,$description,$priority,$u->userId]);
                    $maintenanceId=(int)$this->db->lastInsertId();
                    $q=$this->db->prepare('INSERT INTO hst_inspection_maintenance_links (tenant_id,institution_id,inspection_item_id,maintenance_request_id,created_by_user_id) VALUES (?,?,?,?,?)');
                    $q->execute([$u->tenantId,$c->institutionId,$itemId,$maintenanceId,$u->userId]);
                    $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.maintenance.created_from_inspection',$maintenanceId);
                    $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.inspection.maintenance_linked',$itemId);
                }
            }
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.inspection.item_saved',$itemId);$this->db->commit();
            return Response::redirect('/hostel/inspections?institution_id='.$c->institutionId.'&inspection_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel inspection item failed: '.$e->getMessage());return Response::html('Unable to save checklist item.',409);}
    }

    public function complete(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'hostel.inspections.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $id=$this->id($r,'inspection_id');$this->db->beginTransaction();
            $x=$this->one('SELECT status FROM hst_inspections WHERE tenant_id=? AND institution_id=? AND inspection_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$x||$x['status']!=='open')throw new InvalidArgumentException('Open inspection not found.');
            $counts=$this->one("SELECT COUNT(*) total,SUM(CASE WHEN result='pending' THEN 1 ELSE 0 END) pending FROM hst_inspection_items WHERE tenant_id=? AND institution_id=? AND inspection_id=?",[$u->tenantId,$c->institutionId,$id]);
            HostelInspectionPolicy::validateCompletion((int)$counts['total'],(int)$counts['pending']);
            $q=$this->db->prepare("UPDATE hst_inspections SET status='completed',completed_by_user_id=?,completed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND inspection_id=?");
            $q->execute([$u->userId,$u->tenantId,$c->institutionId,$id]);$this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.inspection.completed',$id);$this->db->commit();
            return Response::redirect('/hostel/inspections?institution_id='.$c->institutionId.'&inspection_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel inspection completion failed: '.$e->getMessage());return Response::html('Unable to complete inspection.',409);}
    }

    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access hostel inspections.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'hostel','hst_inspections',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function optional(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$k);return $v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hostel inspections</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/hostel?institution_id='.(int)$c->institutionId.'">Hostel</a></p>'.$body.'</main></body></html>');}
}
