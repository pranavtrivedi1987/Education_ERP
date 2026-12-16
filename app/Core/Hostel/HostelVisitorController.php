<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Hostel;

use EducationERP\\Core\\Auth\\AuthenticationGuard;
use EducationERP\\Core\\Auth\\AuthorizationException;
use EducationERP\\Core\\Auth\\AuthorizationService;
use EducationERP\\Core\\Http\\Request;
use EducationERP\\Core\\Http\\Response;
use EducationERP\\Core\\MultiTenancy\\TenantContext;
use EducationERP\\Core\\MultiTenancy\\TenantContextResolver;
use EducationERP\\Core\\Security\\CsrfTokenManager;
use InvalidArgumentException;
use PDO;
use Throwable;

final class HostelVisitorController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $r): Response
    {
        $scope = $this->scope($r, 'hostel.visitors.view');
        if ($scope instanceof Response) return $scope;
        [$u,$c] = $scope;
        $t=$u->tenantId; $i=(int)$c->institutionId;
        $rows=$this->rows(
            "SELECT v.*,s.student_number,s.first_name,s.last_name,a.allocation_id
             FROM hst_visitors v
             INNER JOIN hst_allocations a ON a.tenant_id=v.tenant_id AND a.institution_id=v.institution_id AND a.allocation_id=v.allocation_id
             INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id
             WHERE v.tenant_id=? AND v.institution_id=?
             ORDER BY CASE v.approval_status WHEN 'pending' THEN 0 ELSE 1 END, v.expected_at DESC, v.visitor_id DESC
             LIMIT 300",[$t,$i]);
        $html='<h1>Hostel visitor management</h1><p>Register expected visitors, record warden decisions and maintain the gate check-in/check-out log.</p>';
        if($this->allows($u,$c,'hostel.visitors.create')) {
            $stays=$this->rows("SELECT a.allocation_id,s.student_number,s.first_name,s.last_name FROM hst_allocations a INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id WHERE a.tenant_id=? AND a.institution_id=? AND a.status='checked_in' ORDER BY s.first_name,s.last_name",[$t,$i]);
            $html.='<h2>Register visitor</h2><form method="post" action="/hostel/visitors/create">'.$this->hidden($c)
                .'<label>Resident <select name="allocation_id" required><option value="">Select current resident</option>'.$this->options($stays).'</select></label>'
                .'<label>Visitor name <input name="visitor_name" maxlength="150" required></label>'
                .'<label>Phone <input name="phone" maxlength="30" required></label>'
                .'<label>Relationship <input name="relationship_label" maxlength="80" placeholder="Parent, sibling, guardian..." required></label>'
                .'<label>Purpose <input name="purpose" maxlength="250" required></label>'
                .'<label>Expected arrival <input type="datetime-local" name="expected_at" required></label>'
                .'<label>Expected departure <input type="datetime-local" name="expected_until"></label>'
                .'<label>Notes <input name="notes" maxlength="500"></label><button>Submit for warden approval</button></form>';
        }
        $html.='<h2>Visitor register</h2><table><tr><th>Visitor</th><th>Resident</th><th>Relationship / purpose</th><th>Expected</th><th>Approval</th><th>Gate status</th><th>Actions</th></tr>';
        foreach($rows as $v) {
            $html.='<tr><td>'.$this->e($v['visitor_name']).'<br>'.$this->e($v['phone']).'</td>'
                .'<td>'.$this->e($v['student_number'].' — '.$v['first_name'].' '.$v['last_name']).'</td>'
                .'<td>'.$this->e($v['relationship_label'].' / '.$v['purpose']).'</td>'
                .'<td>'.$this->e($v['expected_at'].' – '.($v['expected_until']??'—')).'</td>'
                .'<td>'.$this->e($v['approval_status']).'</td><td>'.$this->e($v['visit_status']).'</td><td>';
            if($v['approval_status']==='pending' && $this->allows($u,$c,'hostel.visitors.approve')) {
                foreach(['approved'=>'Approve','rejected'=>'Reject'] as $decision=>$label)
                    $html.='<form method="post" action="/hostel/visitors/decision" style="display:inline">'.$this->hidden($c).'<input type="hidden" name="visitor_id" value="'.(int)$v['visitor_id'].'"><input type="hidden" name="decision" value="'.$decision.'"><button>'.$label.'</button></form>';
            }
            if($this->allows($u,$c,'hostel.visitors.checkin')) {
                if($v['approval_status']==='approved' && $v['visit_status']==='not_arrived')
                    $html.='<form method="post" action="/hostel/visitors/gate">'.$this->hidden($c).'<input type="hidden" name="visitor_id" value="'.(int)$v['visitor_id'].'"><input type="hidden" name="next_status" value="checked_in"><button>Check in</button></form>';
                if($v['visit_status']==='checked_in')
                    $html.='<form method="post" action="/hostel/visitors/gate">'.$this->hidden($c).'<input type="hidden" name="visitor_id" value="'.(int)$v['visitor_id'].'"><input type="hidden" name="next_status" value="checked_out"><button>Check out</button></form>';
            }
            $html.='</td></tr>';
        }
        $html.='</table>';
        return $this->page($html,$c);
    }

    public function create(Request $r): Response
    {
        if(!$this->csrf($r)) return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'hostel.visitors.create'); if($s instanceof Response)return $s; [$u,$c]=$s;
        try {
            $allocation=$this->id($r,'allocation_id'); $name=$this->required($r,'visitor_name',150);
            $phone=$this->required($r,'phone',30); $relationship=$this->required($r,'relationship_label',80); $purpose=$this->required($r,'purpose',250);
            HostelVisitorPolicy::validateRequest($name,$phone,$relationship,$purpose);
            $arrival=$this->required($r,'expected_at',16); $until=$this->optional($r,'expected_until',16);
            HostelVisitorPolicy::validateSchedule($arrival,$until);
            $stay=$this->one("SELECT allocation_id FROM hst_allocations WHERE tenant_id=? AND institution_id=? AND allocation_id=? AND status='checked_in'",[$u->tenantId,$c->institutionId,$allocation]);
            if(!$stay)throw new InvalidArgumentException('Select a currently checked-in hostel resident.');
            $q=$this->db->prepare("INSERT INTO hst_visitors (tenant_id,institution_id,allocation_id,visitor_name,phone,relationship_label,purpose,expected_at,expected_until,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
            $q->execute([$u->tenantId,$c->institutionId,$allocation,$name,$phone,$relationship,$purpose,str_replace('T',' ',$arrival).':00',$until?str_replace('T',' ',$until).':00':null,$this->optional($r,'notes',500),$u->userId]);
            $id=(int)$this->db->lastInsertId(); $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.visitor.registered',$id);
            return Response::redirect('/hostel/visitors?institution_id='.$c->institutionId);
        } catch(InvalidArgumentException $e) { return Response::html($this->e($e->getMessage()),422); }
        catch(Throwable $e) { error_log('Hostel visitor registration failed: '.$e->getMessage()); return Response::html('Unable to register visitor.',409); }
    }

    public function decide(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'hostel.visitors.approve');if($s instanceof Response)return $s;[$u,$c]=$s;
        try {
            $id=$this->id($r,'visitor_id');$decision=$this->input($r,'decision');
            if(!in_array($decision,['approved','rejected'],true))throw new InvalidArgumentException('Invalid visitor decision.');
            $this->db->beginTransaction();
            $v=$this->one('SELECT visitor_id,approval_status FROM hst_visitors WHERE tenant_id=? AND institution_id=? AND visitor_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$v)throw new InvalidArgumentException('Visitor request not found.');
            HostelVisitorPolicy::validateDecision($v['approval_status'],$decision);
            $q=$this->db->prepare('UPDATE hst_visitors SET approval_status=?,approved_by_user_id=?,approved_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND visitor_id=?');
            $q->execute([$decision,$u->userId,$u->tenantId,$c->institutionId,$id]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'hostel.visitor.'.$decision,$id);
            $this->db->commit();return Response::redirect('/hostel/visitors?institution_id='.$c->institutionId);
        } catch(InvalidArgumentException $e) {if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e) {if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel visitor decision failed: '.$e->getMessage());return Response::html('Unable to update visitor approval.',409);}
    }

    public function gate(Request $r): Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'hostel.visitors.checkin');if($s instanceof Response)return $s;[$u,$c]=$s;
        try {
            $id=$this->id($r,'visitor_id');$next=$this->input($r,'next_status');
            if(!in_array($next,['checked_in','checked_out'],true))throw new InvalidArgumentException('Invalid gate status.');
            $this->db->beginTransaction();
            $v=$this->one('SELECT visitor_id,approval_status,visit_status FROM hst_visitors WHERE tenant_id=? AND institution_id=? AND visitor_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$v)throw new InvalidArgumentException('Visitor request not found.');
            HostelVisitorPolicy::validateGateTransition($v['approval_status'],$v['visit_status'],$next);
            if($next==='checked_in') {
                $q=$this->db->prepare("UPDATE hst_visitors SET visit_status='checked_in',checked_in_by_user_id=?,checked_in_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND visitor_id=?");
                $event='hostel.visitor.checked_in';
            } else {
                $q=$this->db->prepare("UPDATE hst_visitors SET visit_status='checked_out',checked_out_by_user_id=?,checked_out_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND visitor_id=?");
                $event='hostel.visitor.checked_out';
            }
            $q->execute([$u->userId,$u->tenantId,$c->institutionId,$id]);$this->audit($u->tenantId,$c->institutionId,$u->userId,$event,$id);
            $this->db->commit();return Response::redirect('/hostel/visitors?institution_id='.$c->institutionId);
        } catch(InvalidArgumentException $e) {if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e) {if($this->db->inTransaction())$this->db->rollBack();error_log('Hostel visitor gate action failed: '.$e->getMessage());return Response::html('Unable to update visitor gate status.',409);}
    }

    private function scope(Request $r,string $permission): array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$institution);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access hostel visitors.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'hostel','hst_visitors',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function options(array $rows):string{$h='';foreach($rows as $r)$h.='<option value="'.(int)$r['allocation_id'].'">'.$this->e($r['student_number'].' — '.$r['first_name'].' '.$r['last_name']).'</option>';return $h;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function optional(Request $r,string $k,int $max):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$k);return $v===''?null:$v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Hostel visitors</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/hostel?institution_id='.(int)$c->institutionId.'">Hostel</a> · <a href="/hostel/visitors?institution_id='.(int)$c->institutionId.'">Visitors</a></p>'.$body.'</main></body></html>');}
}
