<?php

declare(strict_types=1);

namespace EducationERP\Core\Academics;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;

final class HomeworkController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $offerings=$this->rows("SELECT academic_year_id,offering_id,offering_name FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND status='active' ORDER BY offering_name",[$tenant,$institution]);
        $assignments=$this->rows("SELECT h.homework_assignment_id,h.title,h.assigned_date,h.due_date,h.status,o.offering_name,s.subject_name FROM acad_homework_assignments h INNER JOIN acad_academic_offerings o ON o.tenant_id=h.tenant_id AND o.institution_id=h.institution_id AND o.academic_year_id=h.academic_year_id AND o.offering_id=h.offering_id INNER JOIN acad_subjects s ON s.tenant_id=h.tenant_id AND s.institution_id=h.institution_id AND s.subject_id=h.subject_id WHERE h.tenant_id=? AND h.institution_id=? ORDER BY h.created_at DESC,h.homework_assignment_id DESC LIMIT 200",[$tenant,$institution]);
        $body='<h1>Homework and assignments</h1><p>Create assignments for an active class or academic offering. Drafts remain hidden from students and guardians until published.</p>';
        if ((new AuthorizationService($this->db))->allows($user,'homework.grade',$context)) $body.='<p><a href="/homework/submissions?institution_id='.$institution.'">Review student submissions and grading</a></p>';
        $body.='<section><h2>Create homework</h2><form method="post" action="/homework/create">'.$this->csrf($institution).'<label>Academic offering<select name="offering_id" required><option value="">Choose offering</option>';
        foreach($offerings as $offering) $body.='<option value="'.(int)$offering['offering_id'].'" data-year="'.(int)$offering['academic_year_id'].'">'.$this->e($offering['offering_name']).'</option>';
        $body.='</select></label><label>Subject<select name="subject_id" required><option value="">Choose subject</option>';
        foreach($this->rows("SELECT os.offering_id,os.subject_id,s.subject_name FROM acad_academic_offering_subjects os INNER JOIN acad_subjects s ON s.tenant_id=os.tenant_id AND s.institution_id=os.institution_id AND s.subject_id=os.subject_id WHERE os.tenant_id=? AND os.institution_id=? ORDER BY s.subject_name",[$tenant,$institution]) as $subject) $body.='<option value="'.(int)$subject['subject_id'].'" data-offering="'.(int)$subject['offering_id'].'">'.$this->e($subject['subject_name']).' (offering #'.(int)$subject['offering_id'].')</option>';
        $body.='</select></label><label>Title<input name="title" maxlength="200" required></label><label>Instructions<textarea name="instructions" maxlength="12000" rows="5" required></textarea></label><label>Assigned date<input type="date" name="assigned_date" required value="'.gmdate('Y-m-d').'"></label><label>Due date<input type="date" name="due_date" required></label><button type="submit">Save draft</button></form></section>';
        $body.='<h2>Assignment register</h2><table><tr><th>Title</th><th>Offering</th><th>Subject</th><th>Assigned</th><th>Due</th><th>Status</th><th>Action</th></tr>';
        foreach($assignments as $a) {
            $body.='<tr><td>'.$this->e($a['title']).'</td><td>'.$this->e($a['offering_name']).'</td><td>'.$this->e($a['subject_name']).'</td><td>'.$this->e($a['assigned_date']).'</td><td>'.$this->e($a['due_date']).'</td><td>'.$this->e(ucfirst($a['status'])).'</td><td>';
            if($a['status']==='draft') $body.='<form method="post" action="/homework/publish">'.$this->csrf($institution).'<input type="hidden" name="homework_assignment_id" value="'.(int)$a['homework_assignment_id'].'"><button type="submit">Publish</button></form>';
            else $body.='—';
            $body.='</td></tr>';
        }
        if($assignments===[]) $body.='<tr><td colspan="7">No homework assignments have been created.</td></tr>';
        $body.='</table>';
        return Response::html($this->page($body,$institution));
    }

    public function create(Request $request): Response
    {
        $scope=$this->scope($request,true);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $offering=$this->id($request,'offering_id'); $subject=$this->id($request,'subject_id');
        $title=$this->input($request,'title'); $instructions=$this->input($request,'instructions');
        $assigned=$this->input($request,'assigned_date'); $due=$this->input($request,'due_date');
        if($offering<1||$subject<1||$title===''||$instructions===''||strlen($title)>200||strlen($instructions)>12000||!$this->validDate($assigned)||!$this->validDate($due)||$due<$assigned) return Response::html('Enter a valid offering, subject, title, instructions, assigned date and due date.',422);
        $target=$this->one("SELECT o.academic_year_id FROM acad_academic_offerings o INNER JOIN acad_academic_offering_subjects os ON os.tenant_id=o.tenant_id AND os.institution_id=o.institution_id AND os.academic_year_id=o.academic_year_id AND os.offering_id=o.offering_id AND os.subject_id=? WHERE o.tenant_id=? AND o.institution_id=? AND o.offering_id=? AND o.status='active'",[$subject,$tenant,$institution,$offering]);
        if(!$target) return Response::html('The selected subject does not belong to the selected active offering.',422);
        $q=$this->db->prepare("INSERT INTO acad_homework_assignments (tenant_id,institution_id,academic_year_id,offering_id,subject_id,title,instructions,assigned_date,due_date,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?)");
        $q->execute([$tenant,$institution,(int)$target['academic_year_id'],$offering,$subject,$title,$instructions,$assigned,$due,$user->userId]);
        return Response::redirect('/homework?institution_id='.$institution);
    }

    public function publish(Request $request): Response
    {
        $scope=$this->scope($request,true);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $id=$this->id($request,'homework_assignment_id');
        if($id<1) return Response::html('A valid homework assignment is required.',422);
        $q=$this->db->prepare("UPDATE acad_homework_assignments SET status='published',published_by_user_id=?,published_at=CURRENT_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND homework_assignment_id=? AND status='draft'");
        $q->execute([$user->userId,$tenant,$institution,$id]);
        if($q->rowCount()!==1) return Response::html('Draft homework assignment not found.',404);
        return Response::redirect('/homework?institution_id='.$institution);
    }

    private function scope(Request $request,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user) return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'_csrf'))) return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');
        if($institution<1) return Response::html('Choose an institution first.',400);
        try {
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if(!(new AuthorizationService($this->db))->allows($user,'homework.manage',$context)) return Response::html('You do not have permission to manage homework assignments.',403);
        } catch(AuthorizationException) { return Response::html('You are not authorized for this institution.',403); }
        return [$user,$context];
    }
    private function rows(string $sql,array $params):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function csrf(int $institution):string{return '<input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'">';}
    private function page(string $body,int $institution):string{return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Homework assignments</title></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/homework?institution_id='.$institution.'">Homework</a> · <a href="/portal?institution_id='.$institution.'">Student portal</a></nav>'.$body.'</main></body></html>';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function validDate(string $v):bool{$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d!==false&&$d->format('Y-m-d')===$v;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
