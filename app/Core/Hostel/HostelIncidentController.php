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

final class HostelIncidentController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r):Response
    {
        $scope=$this->scope($r,'hostel.incidents.view');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        $rows=$this->rows("SELECT x.*,s.student_number,s.first_name,s.last_name FROM hst_incidents x INNER JOIN hst_allocations a ON a.tenant_id=x.tenant_id AND a.institution_id=x.institution_id AND a.allocation_id=x.allocation_id INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id WHERE x.tenant_id=? AND x.institution_id=? ORDER BY FIELD(x.severity,'critical','high','medium','low'),FIELD(x.status,'open','investigating','resolved','closed'),x.occurred_at DESC,x.incident_id DESC LIMIT 500",[$u->tenantId,$c->institutionId]);
        $h='<h1>Hostel incident register</h1><p>Record resident safety and welfare incidents. Wardens investigate, resolve and close reports with an auditable history.</p>';
        if($this->allows($u,$c,'hostel.incidents.create')){
            $stays=$this->rows("SELECT a.allocation_id,s.student_number,s.first_name,s.last_name FROM hst_allocations a INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id WHERE a.tenant_id=? AND a.institution_id=? AND a.status='checked_in' ORDER BY s.first_name,s.last_name",[$u->tenantId,$c->institutionId]);
            $h.='<h2>Report incident</h2><form method="post" action="/hostel/incidents/create">'.$this->hidden($c).'<label>Resident <select name="allocation_id" required><option value="">Select current resident</option>';
            foreach($stays as $a)$h.='<option value="'.(int)$a['allocation_id'].'">'.$this->e($a['student_number'].' — '.$a['first_name'].' '.$a['last_name']).'</option>';
            $h.='</select></label><label>Category <input name="category" maxlength="80" placeholder="Safety, health, conduct, property..." required></label><label>Title <input name="title" maxlength="180" required></label><label>Description <textarea name="description" maxlength="10000" required></textarea></label><label>Severity <select name="severity" required><option value="low">Low</option><option value="medium" selected>Medium</option><option value="high">High</option><option value="critical">Critical</option></select></label><label>Occurred at <input type="datetime-local" name="occurred_at" required></label><button>Submit incident report</button></form>';
        }
        $h.='<h2>Incident records</h2><table><tr><th>Incident</th><th>Resident</th><th>Severity</th><th>Occurred</th><th>Status</th><th>Resolution notes</th><th>Actions</th></tr>';
        foreach($rows as $x){
            $h.='<tr><td>#'.(int)$x['incident_id'].' — '.$this->e($x['category'].' / '.$x['title']).'<br>'.$this->e($x['description']).'</td><td>'.$this->e($x['student_number'].' — '.$x['first_name'].' '.$x['last_name']).'</td><td>'.$this->e($x['severity']).'</td><td>'.$this->e($x['occurred_at']).'</td><td>'.$this->e($x['status']).'</td><td>'.$this->e((string)($x['resolution_notes']??'—')).($x['closure_notes']?' / Closure: '.$this->e($x['closure_notes']):'').'</td><td>';
            if(in_array($x['status'],['open','investigating'],true)&&$this->allows($u,$c,'hostel.incidents.manage')){
                if($x['status']==='open')$h.=$this->actionForm($c,(int)$x['incident_id'],'investigating','Start investigation');
            }
            if(in_array($x['status'],['open','investigating'],true)&&$this->allows($u,$c,'hostel.incidents.resolve')){
                $h.=$this->actionForm($c,(int)$x['incident_id'],'resolved','Resolve incident');
            }
            if($x['status']==='resolved'&&$this->allows($u,$c,'hostel.incidents.resolve'))$h.=$this->actionForm($c,(int)$x['incident_id'],'closed','Close incident');
            $h.='</td></tr>';
        }
        $h.='</table>';
        return $this->page($h,$c);
    }

    public function create(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$s=$this->scope($r,'hostel.incidents.create');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $allocation=$this->id($r,'allocation_id');$category=$this->required($r,'category',80);$title=$this->required($r,'title',180);$description=$this->required($r,'description',10000);$severity=$this->input($r,'severity');$occurred=$this->required($r,'occurred_at',16);
            HostelIncidentPolicy::validateReport($category,$title,$description,$severity,$occurred);
            $this->db->beginTransaction();
            $stay=$this->one("SELECT allocation_id FROM hst_allocations WHERE tenant_id=? AND institution_id=? AND allocation_id=? AND status='checked_in' FOR UPDATE",[$u->tenantId,$c->institutionId,$allocation]);
            if(!$stay)throw new InvalidArgumentException('Select a currently checked-in hostel resident.');
            $q=$this->db->prepare('INSERT INTO hst_incidents (tenant_id,institution_id,allocation_id,category,title,description,severity,occurred_at,reported_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$allocation,$category,$title,$description,$severity,str_replace('T',' ',$occurred).':00',$u->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.incident.reported',$id);$this->db->commit();
            return Response::redirect('/hostel/incidents?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel incident report failed: '.$e->getMessage());return Response::html('Unable to submit incident report.',409);}
    }

    public function transition(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);$id=$this->id($r,'incident_id');$next=$this->input($r,'next_status');
        $permission=$next==='investigating'?'hostel.incidents.manage':'hostel.incidents.resolve';
        $s=$this->scope($r,$permission);if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $notes=$this->required($r,'resolution_notes',10000);$this->db->beginTransaction();
            $x=$this->one('SELECT incident_id,status FROM hst_incidents WHERE tenant_id=? AND institution_id=? AND incident_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$x)throw new InvalidArgumentException('Incident record not found.');
            HostelIncidentPolicy::validateTransition($x['status'],$next,$notes);
            if($next==='resolved')$sql="UPDATE hst_incidents SET status='resolved',resolution_notes=?,resolved_by_user_id=?,resolved_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND incident_id=?";
            elseif($next==='closed')$sql="UPDATE hst_incidents SET status='closed',closure_notes=?,closed_by_user_id=?,closed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND incident_id=?";
            else $sql="UPDATE hst_incidents SET status='investigating',assigned_to_user_id=? WHERE tenant_id=? AND institution_id=? AND incident_id=?";
            $q=$this->db->prepare($sql);$q->execute($next==='investigating'?[$u->userId,$u->tenantId,$c->institutionId,$id]:[$notes,$u->userId,$u->tenantId,$c->institutionId,$id]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.incident.'.$next,$id);$this->db->commit();
            return Response::redirect('/hostel/incidents?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel incident transition failed: '.$e->getMessage());return Response::html('Unable to update incident status.',409);}
    }

    private function actionForm(TenantContext $c,int $id,string $status,string $label):string
    {
        $note=in_array($status,['resolved','closed'],true)?'<label>Resolution / closure notes <textarea name="resolution_notes" maxlength="10000" required></textarea></label>':'<input type="hidden" name="resolution_notes" value="Investigation started.">';
        return '<form method="post" action="/hostel/incidents/transition">'.$this->hidden($c).'<input type="hidden" name="incident_id" value="'.$id.'"><input type="hidden" name="next_status" value="'.$status.'">'.$note.'<button>'.$label.'</button></form>';
    }
    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access hostel incidents.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'hostel','hst_incidents',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hostel incidents</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/hostel?institution_id='.(int)$c->institutionId.'">Hostel</a> · <a href="/hostel/incidents?institution_id='.(int)$c->institutionId.'">Incidents</a></p>'.$body.'</main></body></html>');}
}
