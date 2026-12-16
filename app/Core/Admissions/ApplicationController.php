<?php

declare(strict_types=1);

namespace EducationERP\Core\Admissions;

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

final class ApplicationController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'admission.application.view');
        if($scope instanceof Response)return $scope;
        [$user,$ctx]=$scope;$tenant=$user->tenantId;$inst=(int)$ctx->institutionId;
        $years=$this->rows('SELECT academic_year_id AS id,year_name AS label FROM acad_academic_years WHERE tenant_id=? AND institution_id=? AND deleted_at IS NULL ORDER BY start_date DESC',[$tenant,$inst]);
        $students=$this->rows(
            'SELECT s.inquiry_student_id,s.inquiry_id,s.first_name,s.middle_name,s.last_name,i.inquiry_number,i.inquiry_date '
            .'FROM adm_inquiry_students s INNER JOIN adm_inquiries i ON i.tenant_id=s.tenant_id AND i.institution_id=s.institution_id AND i.inquiry_id=s.inquiry_id '
            .'WHERE s.tenant_id=? AND s.institution_id=? AND i.deleted_at IS NULL ORDER BY i.inquiry_date DESC LIMIT 200',
            [$tenant,$inst]
        );
        $body='<h1>Admission applications</h1><p>Create a separate formal application for each prospective student and academic year.</p>';
        if($this->allows($user,$ctx,'admission.application.create')){
            $body.='<section><h2>Start an application</h2><form method="post" action="/admissions/applications/create">'.$this->hidden($ctx)
                .'<div class="grid"><label>Prospective student<select name="inquiry_student_id" required><option value="">Select student</option>';
            foreach($students as $s)$body.='<option value="'.(int)$s['inquiry_student_id'].'">'.$this->e(trim($s['first_name'].' '.($s['middle_name']??'').' '.($s['last_name']??'')).' — '.$s['inquiry_number']).'</option>';
            $body.='</select></label><label>Academic year<select name="academic_year_id" required>'.$this->options($years).'</select></label><label>Remarks<textarea name="remarks" rows="2" maxlength="5000"></textarea></label></div><button>Create draft application</button></form></section>';
        }
        $apps=$this->rows(
            'SELECT a.application_id,a.application_number,a.application_status,a.created_at,s.first_name,s.last_name,i.inquiry_number,y.year_name '
            .'FROM adm_applications a INNER JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id '
            .'INNER JOIN adm_inquiries i ON i.tenant_id=a.tenant_id AND i.institution_id=a.institution_id AND i.inquiry_id=a.inquiry_id '
            .'INNER JOIN acad_academic_years y ON y.tenant_id=a.tenant_id AND y.institution_id=a.institution_id AND y.academic_year_id=a.academic_year_id '
            .'WHERE a.tenant_id=? AND a.institution_id=? ORDER BY a.created_at DESC LIMIT 300',[$tenant,$inst]
        );
        $body.='<section><h2>Application register</h2><table><thead><tr><th>Application</th><th>Student</th><th>Inquiry</th><th>Academic year</th><th>Status</th></tr></thead><tbody>';
        foreach($apps as $a)$body.='<tr><td><a href="/admissions/applications/view?institution_id='.$inst.'&application_id='.(int)$a['application_id'].'">'.$this->e($a['application_number']).'</a></td><td>'.$this->e(trim($a['first_name'].' '.($a['last_name']??''))).'</td><td>'.$this->e($a['inquiry_number']).'</td><td>'.$this->e($a['year_name']).'</td><td>'.$this->e($a['application_status']).'</td></tr>';
        $body.='</tbody></table></section><p><a href="/admissions/inquiries?institution_id='.$inst.'">Back to inquiries</a></p>';
        return $this->page($body,$ctx,'Admission applications');
    }

    public function create(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'admission.application.create');if($scope instanceof Response)return $scope;
        [$user,$ctx]=$scope;$tenant=$user->tenantId;$inst=(int)$ctx->institutionId;
        try{
            $student=$this->integer($request,'inquiry_student_id');$year=$this->integer($request,'academic_year_id');
            $remarks=$this->optional($request,'remarks',5000);
            $q=$this->db->prepare('SELECT inquiry_id FROM adm_inquiry_students WHERE tenant_id=? AND institution_id=? AND inquiry_student_id=?');
            $q->execute([$tenant,$inst,$student]);$inquiry=$q->fetchColumn();
            if($inquiry===false)throw new \InvalidArgumentException('The selected prospective student is not available in this institution.');
            $this->assertRow('acad_academic_years','academic_year_id',$year,$tenant,$inst);
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO adm_applications (tenant_id,institution_id,inquiry_id,inquiry_student_id,academic_year_id,application_number,application_status,remarks,created_by_user_id) VALUES (?,?,?,?,?,?,\'draft\',?,?)');
            $q->execute([$tenant,$inst,(int)$inquiry,$student,$year,'TMP-'.bin2hex(random_bytes(12)),$remarks,$user->userId]);
            $id=(int)$this->db->lastInsertId();$number='APP-'.gmdate('Y').'-'.str_pad((string)$id,7,'0',STR_PAD_LEFT);
            $u=$this->db->prepare('UPDATE adm_applications SET application_number=? WHERE tenant_id=? AND institution_id=? AND application_id=?');
            $u->execute([$number,$tenant,$inst,$id]);$this->db->commit();
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return $this->error($ctx,$e->getMessage(),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Admission application create failed: '.$e->getMessage());return $this->error($ctx,'Application already exists for this student and academic year, or the record could not be saved.',409);}
        return Response::redirect('/admissions/applications/view?institution_id='.$inst.'&application_id='.$id);
    }

    public function view(Request $request): Response
    {
        $scope=$this->scope($request,'admission.application.view');if($scope instanceof Response)return $scope;
        [$user,$ctx]=$scope;$tenant=$user->tenantId;$inst=(int)$ctx->institutionId;$id=$this->queryId($request,'application_id');
        $q=$this->db->prepare('SELECT a.*,s.first_name,s.middle_name,s.last_name,s.date_of_birth,s.gender,s.target_class_id,s.target_program_id,i.inquiry_number,y.year_name FROM adm_applications a INNER JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id INNER JOIN adm_inquiries i ON i.tenant_id=a.tenant_id AND i.institution_id=a.institution_id AND i.inquiry_id=a.inquiry_id INNER JOIN acad_academic_years y ON y.tenant_id=a.tenant_id AND y.institution_id=a.institution_id AND y.academic_year_id=a.academic_year_id WHERE a.tenant_id=? AND a.institution_id=? AND a.application_id=?');
        $q->execute([$tenant,$inst,$id]);$a=$q->fetch(PDO::FETCH_ASSOC);if(!$a)return Response::html('Application not found.',404);
        $body='<h1>Application '.$this->e($a['application_number']).'</h1><p><a href="/admissions/documents?institution_id='.$inst.'&application_id='.$id.'">Manage application documents</a></p><p>Student: '.$this->e(trim($a['first_name'].' '.($a['middle_name']??'').' '.($a['last_name']??''))).' · Inquiry: '.$this->e($a['inquiry_number']).' · Academic year: '.$this->e($a['year_name']).'</p><p><strong>Status: '.$this->e($a['application_status']).'</strong></p><p>'.$this->e((string)($a['remarks']??'')).'</p>';
        if($this->allows($user,$ctx,'admission.application.edit')){
            $body.='<section><h2>Application progress</h2><form method="post" action="/admissions/applications/status">'.$this->hidden($ctx).'<input type="hidden" name="application_id" value="'.$id.'"><div class="grid"><label>Action<select name="application_status"><option value="submitted">Submit application</option><option value="under_review">Move to under review</option><option value="withdrawn">Withdraw application</option><option value="returned">Return for correction</option></select></label><label>Remarks<textarea name="remarks" rows="2" maxlength="5000"></textarea></label></div><button>Update application</button></form></section>';
        }
        if($this->allows($user,$ctx,'admission.application.assess')){
            $body.='<section><h2>Eligibility check</h2><form method="post" action="/admissions/applications/eligibility">'.$this->hidden($ctx).'<input type="hidden" name="application_id" value="'.$id.'"><div class="grid"><label>Rule code<input name="rule_code" maxlength="80" required></label><label>Rule name<input name="rule_name" maxlength="150" required></label><label>Result<select name="result"><option value="pass">Pass</option><option value="fail">Fail</option><option value="manual_review">Manual review</option><option value="not_applicable">Not applicable</option></select></label><label>Evaluated value / notes<textarea name="evaluated_value" rows="2" maxlength="5000"></textarea></label></div><button>Record eligibility check</button></form>'
                .'<h2>Schedule / record assessment</h2><form method="post" action="/admissions/applications/assessment">'.$this->hidden($ctx).'<input type="hidden" name="application_id" value="'.$id.'"><div class="grid"><label>Type<select name="assessment_type"><option value="test">Test</option><option value="interview">Interview</option><option value="audition">Audition</option><option value="other">Other</option></select></label><label>Assessment name<input name="assessment_name" maxlength="150" required></label><label>Scheduled at<input type="datetime-local" name="scheduled_at"></label><label>Maximum score<input name="maximum_score" type="number" min="0" step="0.01"></label><label>Obtained score<input name="obtained_score" type="number" min="0" step="0.01"></label><label>Result<select name="result"><option value="pending">Pending</option><option value="pass">Pass</option><option value="fail">Fail</option><option value="deferred">Deferred</option><option value="not_required">Not required</option></select></label><label class="wide">Notes<textarea name="notes" rows="2" maxlength="5000"></textarea></label></div><button>Save assessment</button></form></section>';
        }
        if($this->allows($user,$ctx,'admission.application.approve')){
            $body.='<section><h2>Application decision</h2><form method="post" action="/admissions/applications/decision">'.$this->hidden($ctx).'<input type="hidden" name="application_id" value="'.$id.'"><div class="grid"><label>Decision<select name="decision"><option value="approved">Approve</option><option value="rejected">Reject</option><option value="waitlisted">Waitlist</option><option value="returned">Return for correction</option></select></label><label>Decision notes<textarea name="decision_notes" rows="2" maxlength="5000"></textarea></label></div><button>Record decision</button></form></section>';
        }
        $checks=$this->rows('SELECT rule_code,rule_name,result,evaluated_value,checked_at FROM adm_eligibility_checks WHERE tenant_id=? AND institution_id=? AND application_id=? ORDER BY checked_at DESC',[$tenant,$inst,$id]);
        $body.='<section><h2>Eligibility history</h2><table><tr><th>Rule</th><th>Result</th><th>Details</th><th>Checked</th></tr>';
        foreach($checks as $c)$body.='<tr><td>'.$this->e($c['rule_name']).' ('.$this->e($c['rule_code']).')</td><td>'.$this->e($c['result']).'</td><td>'.$this->e((string)($c['evaluated_value']??'')).'</td><td>'.$this->e($c['checked_at']).'</td></tr>';
        $body.='</table></section>';
        $assess=$this->rows('SELECT assessment_type,assessment_name,scheduled_at,maximum_score,obtained_score,result,notes FROM adm_assessments WHERE tenant_id=? AND institution_id=? AND application_id=? ORDER BY scheduled_at DESC,assessment_id DESC',[$tenant,$inst,$id]);
        $body.='<section><h2>Assessments</h2><table><tr><th>Type</th><th>Name</th><th>Scheduled</th><th>Score</th><th>Result</th><th>Notes</th></tr>';
        foreach($assess as $x)$body.='<tr><td>'.$this->e($x['assessment_type']).'</td><td>'.$this->e($x['assessment_name']).'</td><td>'.$this->e((string)($x['scheduled_at']??'—')).'</td><td>'.$this->e((string)($x['obtained_score']??'—')).' / '.$this->e((string)($x['maximum_score']??'—')).'</td><td>'.$this->e($x['result']).'</td><td>'.$this->e((string)($x['notes']??'')).'</td></tr>';
        $body.='</table></section>';
        $history=$this->rows('SELECT approval_level,decision,decision_notes,decided_at FROM adm_approvals WHERE tenant_id=? AND institution_id=? AND application_id=? ORDER BY approval_level',[$tenant,$inst,$id]);
        $body.='<section><h2>Decision history</h2><ul>';foreach($history as $h)$body.='<li>Level '.$this->e((string)$h['approval_level']).': '.$this->e($h['decision']).' · '.$this->e((string)($h['decided_at']??'Pending')).' '.$this->e((string)($h['decision_notes']??'')).'</li>';$body.='</ul></section>';
        $body.='<p><a href="/admissions/applications?institution_id='.$inst.'">Back to application register</a></p>';
        return $this->page($body,$ctx,'Application details');
    }

    public function updateStatus(Request $request): Response
    {
        return $this->mutate($request,'admission.application.edit',function(array $u,TenantContext $ctx,int $id)use($request):void{
            $status=$this->input($request,'application_status');
            if(!in_array($status,['submitted','under_review','withdrawn'],true))throw new \InvalidArgumentException('Choose a supported application workflow action.');
            $current=$this->rows('SELECT application_status FROM adm_applications WHERE tenant_id=? AND institution_id=? AND application_id=?',[$u['tenant'],(int)$ctx->institutionId,$id])[0]['application_status']??'';
            if(($status==='submitted' && !in_array($current,['draft','under_review'],true)) || ($status==='under_review' && !in_array($current,['submitted','under_review'],true)) || ($status==='withdrawn' && in_array($current,['approved','rejected','enrolled','confirmed'],true)))throw new \InvalidArgumentException('This application cannot move from its current status to the selected status.');
            $remarks=$this->optional($request,'remarks',5000);$now=gmdate('Y-m-d H:i:s');
            $sql='UPDATE adm_applications SET application_status=?,remarks=COALESCE(?,remarks)';
            if($status==='submitted')$sql.=',submitted_at=COALESCE(submitted_at,?)';
            if($status==='under_review')$sql.=',reviewed_at=?';
            $sql.=' WHERE tenant_id=? AND institution_id=? AND application_id=?';
            $params=[$status,$remarks];if($status==='submitted'||$status==='under_review')$params[]=$now;$params[]=$u['tenant'];$params[]=(int)$ctx->institutionId;$params[]=$id;
            $q=$this->db->prepare($sql);$q->execute($params);
        });
    }

    public function eligibility(Request $request): Response
    {
        return $this->mutate($request,'admission.application.assess',function(array $u,TenantContext $ctx,int $id)use($request):void{
            $code=$this->required($request,'rule_code',80);$name=$this->required($request,'rule_name',150);
            $result=$this->input($request,'result');if(!in_array($result,['pass','fail','manual_review','not_applicable'],true))throw new \InvalidArgumentException('Invalid eligibility result.');
            $value=$this->optional($request,'evaluated_value',5000);
            $q=$this->db->prepare('INSERT INTO adm_eligibility_checks (tenant_id,institution_id,application_id,rule_code,rule_name,result,evaluated_value,checked_by_user_id) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$u['tenant'],(int)$ctx->institutionId,$id,$code,$name,$result,$value,$u['id']]);
        });
    }

    public function assessment(Request $request): Response
    {
        return $this->mutate($request,'admission.application.assess',function(array $u,TenantContext $ctx,int $id)use($request):void{
            $type=$this->input($request,'assessment_type');if(!in_array($type,['test','interview','audition','other'],true))throw new \InvalidArgumentException('Invalid assessment type.');
            $name=$this->required($request,'assessment_name',150);$scheduled=$this->input($request,'scheduled_at');
            $date=null;if($scheduled!==''){$d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$scheduled);if(!$d||$d->format('Y-m-d\TH:i')!==$scheduled)throw new \InvalidArgumentException('Enter a valid assessment date and time.');$date=$d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
            $max=$this->decimal($request,'maximum_score');$score=$this->decimal($request,'obtained_score');
            if($max!==null&&$score!==null&&$score>$max)throw new \InvalidArgumentException('Obtained score cannot exceed maximum score.');
            $result=$this->input($request,'result');if(!in_array($result,['pending','pass','fail','deferred','not_required'],true))throw new \InvalidArgumentException('Invalid assessment result.');
            $notes=$this->optional($request,'notes',5000);
            $q=$this->db->prepare('INSERT INTO adm_assessments (tenant_id,institution_id,application_id,assessment_type,assessment_name,scheduled_at,completed_at,maximum_score,obtained_score,result,assessor_user_id,notes) VALUES (?,?,?,?,?,?,IF(? IN (\'pass\',\'fail\',\'deferred\',\'not_required\'),UTC_TIMESTAMP(6),NULL),?,?,?,?,?)');
            $q->execute([$u['tenant'],(int)$ctx->institutionId,$id,$type,$name,$date,$result,$max,$score,$result,$u['id'],$notes]);
        });
    }

    public function decision(Request $request): Response
    {
        return $this->mutate($request,'admission.application.approve',function(array $u,TenantContext $ctx,int $id)use($request):void{
            $decision=$this->input($request,'decision');if(!in_array($decision,['approved','rejected','waitlisted','returned'],true))throw new \InvalidArgumentException('Invalid application decision.');
            $notes=$this->optional($request,'decision_notes',5000);$tenant=$u['tenant'];$inst=(int)$ctx->institutionId;
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT application_status FROM adm_applications WHERE tenant_id=? AND institution_id=? AND application_id=? FOR UPDATE');$q->execute([$tenant,$inst,$id]);$old=$q->fetchColumn();if($old===false)throw new \InvalidArgumentException('Application not found.');if(!in_array($old,['submitted','under_review','approved','rejected','waitlisted'],true))throw new \InvalidArgumentException('Submit the application before recording a decision.');
            $approval=$this->db->prepare('SELECT approval_id,decision FROM adm_approvals WHERE tenant_id=? AND institution_id=? AND application_id=? AND approval_level=1 FOR UPDATE');$approval->execute([$tenant,$inst,$id]);$row=$approval->fetch(PDO::FETCH_ASSOC);
            if($row){$approvalId=(int)$row['approval_id'];$oldDecision=$row['decision'];$q=$this->db->prepare('UPDATE adm_approvals SET decision=?,decision_notes=?,approver_user_id=?,decided_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND approval_id=?');$q->execute([$decision,$notes,$u['id'],$tenant,$inst,$approvalId]);}
            else{$oldDecision=null;$q=$this->db->prepare('INSERT INTO adm_approvals (tenant_id,institution_id,application_id,approval_level,approver_user_id,decision,decision_notes,decided_at) VALUES (?,?,?,1,?,?,?,UTC_TIMESTAMP(6))');$q->execute([$tenant,$inst,$id,$u['id'],$decision,$notes]);$approvalId=(int)$this->db->lastInsertId();}
            $h=$this->db->prepare('INSERT INTO adm_approval_history (tenant_id,institution_id,application_id,approval_id,old_decision,new_decision,comments,changed_by_user_id) VALUES (?,?,?,?,?,?,?,?)');$h->execute([$tenant,$inst,$id,$approvalId,$oldDecision,$decision,$notes,$u['id']]);
            $status=match($decision){'approved'=>'approved','rejected'=>'rejected','waitlisted'=>'waitlisted','returned'=>'under_review'};
            $q=$this->db->prepare('UPDATE adm_applications SET application_status=?,decision_at=UTC_TIMESTAMP(6),reviewed_at=COALESCE(reviewed_at,UTC_TIMESTAMP(6)) WHERE tenant_id=? AND institution_id=? AND application_id=?');$q->execute([$status,$tenant,$inst,$id]);
            $this->db->commit();
        });
    }

    private function mutate(Request $r,string $permission,callable $action):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,$permission);if($scope instanceof Response)return $scope;
        [$user,$ctx]=$scope;$id=$this->queryOrInputId($r,'application_id');if($id<1)return Response::html('Application not found.',404);
        try{$q=$this->db->prepare('SELECT 1 FROM adm_applications WHERE tenant_id=? AND institution_id=? AND application_id=?');$q->execute([$user->tenantId,$ctx->institutionId,$id]);if($q->fetchColumn()===false)throw new \InvalidArgumentException('Application not found.');
            $action(['tenant'=>$user->tenantId,'id'=>$user->userId],$ctx,$id);
        }catch(\InvalidArgumentException $e){return $this->error($ctx,$e->getMessage(),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Application workflow update failed: '.$e->getMessage());return $this->error($ctx,'The application update could not be saved.',409);}
        return Response::redirect('/admissions/applications/view?institution_id='.$ctx->institutionId.'&application_id='.$id);
    }

    private function scope(Request $r,string $permission):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $inst=(int)$r->input('institution_id',0);if($inst<1)return Response::html('Choose an institution first.',400);
        try{$ctx=(new TenantContextResolver($this->db))->forInstitution($user,$inst);if(!$this->allows($user,$ctx,$permission))return Response::html('You do not have permission or the admissions module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$ctx];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function rows(string $sql,array $params):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function assertRow(string $table,string $column,int $id,int $tenant,int $inst):void
    {if($table!=='acad_academic_years'||$column!=='academic_year_id')throw new \LogicException();$q=$this->db->prepare('SELECT 1 FROM acad_academic_years WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND deleted_at IS NULL');$q->execute([$tenant,$inst,$id]);if($q->fetchColumn()===false)throw new \InvalidArgumentException('Select an academic year belonging to this institution.');}
    private function options(array $rows):string{$h='<option value="">Select academic year</option>';foreach($rows as $r)$h.='<option value="'.(int)$r['id'].'">'.$this->e($r['label']).'</option>';return $h;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c,string $title):Response{$i=(int)$c->institutionId;$html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$this->e($title).'</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1150px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav, .grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,select,textarea{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/inquiries?institution_id='.$i.'">Inquiries</a><a href="/admissions/applications?institution_id='.$i.'">Applications</a><a href="/admissions/finance?institution_id='.$i.'">Admission finance</a></nav>'.$body.'</main></body></html>';return Response::html($html);}
    private function error(TenantContext $c,string $m,int $s):Response{return Response::html('<h1>Unable to save</h1><p>'.$this->e($m).'</p><a href="/admissions/applications?institution_id='.(int)$c->institutionId.'">Return to applications</a>',$s);}
    private function csrf(Request $r):bool{$v=$r->input('_csrf');return is_string($v)&&CsrfTokenManager::isValid($v);}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?(string)$v:'';}
    private function integer(Request $r,string $k):int{$v=$this->input($r,$k);if(!ctype_digit($v)||(int)$v<1)throw new \InvalidArgumentException('Select a valid record.');return (int)$v;}
    private function optional(Request $r,string $k,int $max):?string{$v=trim($this->input($r,$k));if(mb_strlen($v)>$max)throw new \InvalidArgumentException('A field exceeds its allowed length.');return $v===''?null:$v;}
    private function required(Request $r,string $k,int $max):string{$v=trim($this->input($r,$k));if($v===''||mb_strlen($v)>$max)throw new \InvalidArgumentException('Complete all required fields.');return $v;}
    private function decimal(Request $r,string $k):?string{$v=$this->input($r,$k);if($v==='')return null;if(!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/',$v))throw new \InvalidArgumentException('Enter a valid non-negative score.');return $v;}
    private function queryId(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function queryOrInputId(Request $r,string $k):int{$v=$this->input($r,$k);return ctype_digit($v)?(int)$v:0;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
