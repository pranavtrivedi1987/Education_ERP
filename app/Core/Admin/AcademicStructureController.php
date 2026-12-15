<?php

declare(strict_types=1);

namespace EducationERP\Core\Admin;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use EducationERP\Core\Security\SessionManager;
use PDO;
use Throwable;

final class AcademicStructureController
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'academic.setup.view');
        if ($scope instanceof Response) {
            return $scope;
        }
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        $years = $this->options('acad_academic_years', 'academic_year_id', 'year_name', $tenant, $institution, ' AND deleted_at IS NULL');
        $classes = $this->options('acad_classes', 'class_id', 'class_name', $tenant, $institution);
        $programs = $this->options('acad_programs', 'program_id', 'program_name', $tenant, $institution);
        $terms = $this->options('acad_academic_terms', 'term_id', 'term_name', $tenant, $institution);
        $sections = $this->options('acad_sections', 'section_id', 'section_name', $tenant, $institution);
        $mediums = $this->options('acad_mediums', 'medium_id', 'medium_name', $tenant, $institution);
        $streams = $this->options('acad_streams', 'stream_id', 'stream_name', $tenant, $institution);
        $subjects = $this->options('acad_subjects', 'subject_id', 'subject_name', $tenant, $institution);
        $yearSelect = $this->select('academic_year_id', $years, 'Academic year');

        $html = '<h1>Academic structure</h1><p>Configure year-specific terms, divisions, class/program offerings, batches, and subjects.</p>';
        $html .= '<section><h2>Terms and semesters</h2><form method="post" action="/academics/structure/create">' . $this->hidden($context)
            . '<input type="hidden" name="kind" value="term"><div class="grid">' . $yearSelect
            . '<label>Code<input name="code" maxlength="40" required></label><label>Name<input name="name" maxlength="100" required></label>'
            . '<label>Type<select name="term_type"><option value="term">Term</option><option value="semester">Semester</option><option value="trimester">Trimester</option><option value="quarter">Quarter</option><option value="other">Other</option></select></label>'
            . '<label>Sequence<input name="sequence_no" type="number" min="1" max="999" required></label>'
            . '<label>Start date<input name="start_date" type="date" required></label><label>End date<input name="end_date" type="date" required></label></div><button>Add term</button></form>'
            . $this->termList($tenant, $institution) . '</section>';

        $html .= '<section><h2>Class sections / divisions</h2><form method="post" action="/academics/structure/create">' . $this->hidden($context)
            . '<input type="hidden" name="kind" value="section"><div class="grid">' . $yearSelect . $this->select('class_id', $classes, 'Class')
            . '<label>Section code<input name="code" maxlength="30" required placeholder="A"></label>'
            . '<label>Section name<input name="name" maxlength="80" required placeholder="Division A"></label>'
            . '<label>Capacity (optional)<input name="capacity" type="number" min="1" max="65535"></label></div><button>Add section</button></form>'
            . $this->sectionList($tenant, $institution) . '</section>';

        $html .= '<section><h2>Academic offerings and batches</h2><form method="post" action="/academics/structure/create">' . $this->hidden($context)
            . '<input type="hidden" name="kind" value="offering"><div class="grid">' . $yearSelect
            . '<label>Offering target<select name="target_type"><option value="class">School class</option><option value="program">College program</option></select></label>'
            . $this->select('class_id', $classes, 'Class (school)')
            . $this->select('program_id', $programs, 'Program (college)')
            . $this->select('term_id', $terms, 'Term / semester (optional)', true)
            . $this->select('section_id', $sections, 'Section (optional)', true)
            . $this->select('medium_id', $mediums, 'Medium (optional)', true)
            . $this->select('stream_id', $streams, 'Stream (optional)', true)
            . '<label>Offering code<input name="code" maxlength="80" required></label><label>Offering name<input name="name" maxlength="160" required></label>'
            . '<label>Batch name<input name="batch_name" maxlength="100"></label><label>Capacity<input name="capacity" type="number" min="1" max="4294967295"></label>'
            . '</div><button>Create offering</button></form>' . $this->offeringList($tenant, $institution, $context, (new AuthorizationService($this->db))->allows($user, 'academic.setup.manage', $context)) . '</section>';

        $html .= '<section><h2>Subjects taught in an offering</h2><form method="post" action="/academics/structure/create">' . $this->hidden($context)
            . '<input type="hidden" name="kind" value="offering_subject"><div class="grid">' . $yearSelect
            . $this->select('offering_id', $this->options('acad_academic_offerings', 'offering_id', 'offering_name', $tenant, $institution), 'Offering')
            . $this->select('subject_id', $subjects, 'Subject')
            . '<label class="check"><input type="checkbox" name="is_mandatory" value="1" checked> Mandatory subject</label></div><button>Assign subject</button></form></section>';

        return $this->page($html, $context);
    }

    public function create(Request $request): Response
    {
        if (!$this->csrf($request)) {
            return Response::html('Invalid session token.', 419);
        }
        $scope = $this->scope($request, 'academic.setup.manage');
        if ($scope instanceof Response) {
            return $scope;
        }
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        try {
            $kind = $this->input($request, 'kind');
            if ($kind === 'term') {
                $yearId = $this->integer($request, 'academic_year_id', 1, PHP_INT_MAX);
                $code = $this->required($request, 'code', 40);
                $name = $this->required($request, 'name', 100);
                $type = $this->enum($request, 'term_type', ['term','semester','trimester','quarter','other'], 'term');
                $sequence = $this->integer($request, 'sequence_no', 1, 999);
                $start = $this->input($request, 'start_date');
                $end = $this->input($request, 'end_date');
                if (!$this->validDates($start, $end)) {
                    throw new \InvalidArgumentException('Enter a valid term date range.');
                }
                $year = $this->db->prepare('SELECT start_date,end_date FROM acad_academic_years WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND deleted_at IS NULL');
                $year->execute([$tenant, $institution, $yearId]);
                $dates = $year->fetch(PDO::FETCH_ASSOC);
                if (!$dates || $start < $dates['start_date'] || $end > $dates['end_date']) {
                    throw new \InvalidArgumentException('Term dates must fall within the selected academic year.');
                }
                $statement = $this->db->prepare('INSERT INTO acad_academic_terms (tenant_id,institution_id,academic_year_id,term_code,term_name,term_type,sequence_no,start_date,end_date) VALUES (?,?,?,?,?,?,?,?,?)');
                $statement->execute([$tenant,$institution,$yearId,$code,$name,$type,$sequence,$start,$end]);
            } elseif ($kind === 'section') {
                $yearId = $this->integer($request, 'academic_year_id', 1, PHP_INT_MAX);
                $classId = $this->integer($request, 'class_id', 1, PHP_INT_MAX);
                $code = $this->required($request, 'code', 30);
                $name = $this->required($request, 'name', 80);
                $capacity = $this->optionalInteger($request, 'capacity', 1, 65535);
                $this->assertParent('acad_academic_years','academic_year_id',$yearId,$tenant,$institution);
                $this->assertParent('acad_classes','class_id',$classId,$tenant,$institution);
                $statement = $this->db->prepare('INSERT INTO acad_sections (tenant_id,institution_id,academic_year_id,class_id,section_code,section_name,capacity) VALUES (?,?,?,?,?,?,?)');
                $statement->execute([$tenant,$institution,$yearId,$classId,$code,$name,$capacity]);
            } elseif ($kind === 'offering') {
                $yearId = $this->integer($request, 'academic_year_id', 1, PHP_INT_MAX);
                $target = $this->input($request, 'target_type');
                $programId = $target === 'program' ? $this->integer($request, 'program_id', 1, PHP_INT_MAX) : null;
                $classId = $target === 'class' ? $this->integer($request, 'class_id', 1, PHP_INT_MAX) : null;
                if ($programId === null && $classId === null) {
                    throw new \InvalidArgumentException('Choose either a school class or a college program.');
                }
                $termId = $this->optionalInteger($request, 'term_id', 1, PHP_INT_MAX);
                $sectionId = $this->optionalInteger($request, 'section_id', 1, PHP_INT_MAX);
                $mediumId = $this->optionalInteger($request, 'medium_id', 1, PHP_INT_MAX);
                $streamId = $this->optionalInteger($request, 'stream_id', 1, PHP_INT_MAX);
                if ($programId !== null && $sectionId !== null) {
                    throw new \InvalidArgumentException('A college program offering cannot use a school section.');
                }
                $code = $this->required($request, 'code', 80);
                $name = $this->required($request, 'name', 160);
                $batch = $this->optional($request, 'batch_name', 100);
                $capacity = $this->optionalInteger($request, 'capacity', 1, 4294967295);
                $this->assertParent('acad_academic_years','academic_year_id',$yearId,$tenant,$institution);
                if ($termId !== null) $this->assertParent('acad_academic_terms','term_id',$termId,$tenant,$institution,'academic_year_id',$yearId);
                if ($programId !== null) $this->assertParent('acad_programs','program_id',$programId,$tenant,$institution);
                if ($classId !== null) $this->assertParent('acad_classes','class_id',$classId,$tenant,$institution);
                if ($mediumId !== null) $this->assertParent('acad_mediums','medium_id',$mediumId,$tenant,$institution);
                if ($streamId !== null) $this->assertParent('acad_streams','stream_id',$streamId,$tenant,$institution);
                if ($sectionId !== null) {
                    $this->assertParent('acad_sections','section_id',$sectionId,$tenant,$institution,'academic_year_id',$yearId);
                    $q = $this->db->prepare('SELECT class_id FROM acad_sections WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND section_id=?');
                    $q->execute([$tenant,$institution,$yearId,$sectionId]);
                    if ((int)$q->fetchColumn() !== $classId) throw new \InvalidArgumentException('The selected section does not belong to the selected class and year.');
                }
                $statement = $this->db->prepare('INSERT INTO acad_academic_offerings (tenant_id,institution_id,academic_year_id,term_id,program_id,class_id,section_id,medium_id,stream_id,offering_code,offering_name,batch_name,capacity) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $statement->execute([$tenant,$institution,$yearId,$termId,$programId,$classId,$sectionId,$mediumId,$streamId,$code,$name,$batch,$capacity]);
            } elseif ($kind === 'offering_status') {
                $offeringId = $this->integer($request, 'offering_id', 1, PHP_INT_MAX);
                $status = $this->input($request, 'status');
                if (!in_array($status, ['active', 'closed'], true)) {
                    throw new \InvalidArgumentException('Choose active or closed for the offering status.');
                }
                $statement = $this->db->prepare('SELECT status FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND offering_id=? FOR UPDATE');
                $statement->execute([$tenant, $institution, $offeringId]);
                $current = $statement->fetchColumn();
                if ($current === false || $current === 'cancelled') {
                    throw new \InvalidArgumentException('This offering cannot be activated or closed.');
                }
                $statement = $this->db->prepare('UPDATE acad_academic_offerings SET status=? WHERE tenant_id=? AND institution_id=? AND offering_id=?');
                $statement->execute([$status, $tenant, $institution, $offeringId]);
            } elseif ($kind === 'offering_subject') {
                $yearId = $this->integer($request, 'academic_year_id', 1, PHP_INT_MAX);
                $offeringId = $this->integer($request, 'offering_id', 1, PHP_INT_MAX);
                $subjectId = $this->integer($request, 'subject_id', 1, PHP_INT_MAX);
                $this->assertParent('acad_academic_offerings','offering_id',$offeringId,$tenant,$institution,'academic_year_id',$yearId);
                $this->assertParent('acad_subjects','subject_id',$subjectId,$tenant,$institution);
                $mandatory = $this->input($request, 'is_mandatory') === '1' ? 1 : 0;
                $statement = $this->db->prepare('INSERT INTO acad_academic_offering_subjects (tenant_id,institution_id,academic_year_id,offering_id,subject_id,is_mandatory) VALUES (?,?,?,?,?,?)');
                $statement->execute([$tenant,$institution,$yearId,$offeringId,$subjectId,$mandatory]);
            } else {
                throw new \InvalidArgumentException('Unknown academic structure record type.');
            }
        } catch (\InvalidArgumentException $exception) {
            return $this->error($request, $context, $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            error_log('Academic structure save failed: ' . $exception->getMessage());
            return $this->error($request, $context, 'The academic record could not be saved. Check duplicate codes and selected relationships.', 409);
        }

        return Response::redirect('/academics/structure?institution_id=' . $institution);
    }

    private function scope(Request $request, string $permission): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if ($user === null) return Response::redirect('/login');
        $institutionId = (int)$request->input('institution_id', 0);
        if ($institutionId < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institutionId);
            if (!(new AuthorizationService($this->db))->allows($user, $permission, $context)) return Response::html('You do not have permission.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user,$context];
    }

    private function options(string $table,string $id,string $label,int $tenant,int $institution,string $extra=''): array
    {
        $allowed=['acad_academic_years'=>['academic_year_id','year_name'],'acad_classes'=>['class_id','class_name'],'acad_programs'=>['program_id','program_name'],'acad_academic_terms'=>['term_id','term_name'],'acad_sections'=>['section_id','section_name'],'acad_mediums'=>['medium_id','medium_name'],'acad_streams'=>['stream_id','stream_name'],'acad_subjects'=>['subject_id','subject_name'],'acad_academic_offerings'=>['offering_id','offering_name']];
        if (!isset($allowed[$table]) || $allowed[$table]!==[$id,$label]) throw new \LogicException('Invalid option source.');
        $q=$this->db->prepare('SELECT '.$id.' AS id,'.$label.' AS label FROM '.$table.' WHERE tenant_id=? AND institution_id=?'.$extra.' ORDER BY '.$label);
        $q->execute([$tenant,$institution]);
        return array_map(static fn(array $r):array=>['id'=>(int)$r['id'],'label'=>(string)$r['label']],$q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function select(string $name,array $options,string $label,bool $optional=false): string
    {
        $html='<label>'.$this->e($label).'<select name="'.$this->e($name).'"'.(!$optional?' required':'').'><option value="">'.($optional?'— None —':'Choose…').'</option>';
        foreach($options as $option) $html.='<option value="'.$option['id'].'">'.$this->e($option['label']).'</option>';
        return $html.'</select></label>';
    }

    private function termList(int $tenant,int $institution): string
    {
        $q=$this->db->prepare('SELECT y.year_name,t.term_name,t.term_type,t.start_date,t.end_date FROM acad_academic_terms t INNER JOIN acad_academic_years y ON y.tenant_id=t.tenant_id AND y.institution_id=t.institution_id AND y.academic_year_id=t.academic_year_id WHERE t.tenant_id=? AND t.institution_id=? ORDER BY y.start_date DESC,t.sequence_no');
        $q->execute([$tenant,$institution]); $html='<ul>';
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $html.='<li>'.$this->e($r['year_name']).' · '.$this->e($r['term_name']).' ('.$this->e($r['term_type']).', '.$this->e($r['start_date']).' – '.$this->e($r['end_date']).')</li>';
        return $html.'</ul>';
    }

    private function sectionList(int $tenant,int $institution): string
    {
        $q=$this->db->prepare('SELECT y.year_name,c.class_name,s.section_code,s.section_name FROM acad_sections s INNER JOIN acad_classes c ON c.tenant_id=s.tenant_id AND c.institution_id=s.institution_id AND c.class_id=s.class_id INNER JOIN acad_academic_years y ON y.tenant_id=s.tenant_id AND y.institution_id=s.institution_id AND y.academic_year_id=s.academic_year_id WHERE s.tenant_id=? AND s.institution_id=? ORDER BY y.start_date DESC,c.sequence_no,s.section_code');
        $q->execute([$tenant,$institution]); $html='<ul>';
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $html.='<li>'.$this->e($r['year_name']).' · '.$this->e($r['class_name']).' · '.$this->e($r['section_name']).' ('.$this->e($r['section_code']).')</li>';
        return $html.'</ul>';
    }

    private function offeringList(int $tenant,int $institution,TenantContext $context,bool $canManage): string
    {
        $q=$this->db->prepare('SELECT o.offering_id,o.offering_code,o.offering_name,o.batch_name,o.status,y.year_name,COALESCE(p.program_name,c.class_name) AS target_name,t.term_name FROM acad_academic_offerings o INNER JOIN acad_academic_years y ON y.tenant_id=o.tenant_id AND y.institution_id=o.institution_id AND y.academic_year_id=o.academic_year_id LEFT JOIN acad_programs p ON p.tenant_id=o.tenant_id AND p.institution_id=o.institution_id AND p.program_id=o.program_id LEFT JOIN acad_classes c ON c.tenant_id=o.tenant_id AND c.institution_id=o.institution_id AND c.class_id=o.class_id LEFT JOIN acad_academic_terms t ON t.tenant_id=o.tenant_id AND t.institution_id=o.institution_id AND t.academic_year_id=o.academic_year_id AND t.term_id=o.term_id WHERE o.tenant_id=? AND o.institution_id=? ORDER BY y.start_date DESC,o.offering_name');
        $q->execute([$tenant,$institution]); $html='<table><thead><tr><th>Offering</th><th>Year</th><th>Class / program</th><th>Term</th><th>Batch</th><th>Status</th><th>Action</th></tr></thead><tbody>';
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $html.='<tr><td>'.$this->e($r['offering_name']).' ('.$this->e($r['offering_code']).')</td><td>'.$this->e($r['year_name']).'</td><td>'.$this->e((string)$r['target_name']).'</td><td>'.$this->e((string)($r['term_name']??'—')).'</td><td>'.$this->e((string)($r['batch_name']??'—')).'</td><td>'.$this->e($r['status']).'</td><td>';
            if($canManage && in_array($r['status'],['planned','active','closed'],true)) {
                $next=$r['status']==='active'?'closed':'active';
                $label=$next==='active'?'Activate':'Close';
                $html.='<form method="post" action="/academics/structure/create">'.$this->hidden($context).'<input type="hidden" name="kind" value="offering_status"><input type="hidden" name="offering_id" value="'.(int)$r['offering_id'].'"><input type="hidden" name="status" value="'.$next.'"><button>'.$label.'</button></form>';
            }
            $html.='</td></tr>';
        }
        return $html.'</tbody></table>';
    }

    private function assertParent(string $table,string $idColumn,int $id,int $tenant,int $institution,?string $extraColumn=null,?int $extraValue=null): void
    {
        $allowed=['acad_academic_years'=>'academic_year_id','acad_academic_terms'=>'term_id','acad_classes'=>'class_id','acad_programs'=>'program_id','acad_sections'=>'section_id','acad_mediums'=>'medium_id','acad_streams'=>'stream_id','acad_subjects'=>'subject_id','acad_academic_offerings'=>'offering_id'];
        if (($allowed[$table]??null)!==$idColumn) throw new \LogicException('Invalid academic parent.');
        $sql='SELECT 1 FROM '.$table.' WHERE tenant_id=? AND institution_id=? AND '.$idColumn.'=?'; $params=[$tenant,$institution,$id];
        if($extraColumn!==null && $extraValue!==null){if($extraColumn!=='academic_year_id')throw new \LogicException('Invalid parent scope.');$sql.=' AND academic_year_id=?';$params[]=$extraValue;}
        $q=$this->db->prepare($sql.' LIMIT 1');$q->execute($params);
        if($q->fetchColumn()===false)throw new \InvalidArgumentException('A selected record is outside this institution or academic year.');
    }

    private function integer(Request $request,string $key,int $min,int $max): int
    {
        $value=$this->input($request,$key);
        if($value===''||!ctype_digit($value)||(int)$value<$min||(int)$value>$max)throw new \InvalidArgumentException('Enter valid numeric values.');
        return (int)$value;
    }

    private function optionalInteger(Request $request,string $key,int $min,int $max): ?int
    {
        $value=$this->input($request,$key); if($value==='')return null;
        if(!ctype_digit($value)||(int)$value<$min||(int)$value>$max)throw new \InvalidArgumentException('Enter a valid optional number.');
        return (int)$value;
    }

    private function required(Request $request,string $key,int $max): string
    {
        $value=trim($this->input($request,$key));if($value===''||mb_strlen($value)>$max)throw new \InvalidArgumentException('Complete all required fields.');
        return $value;
    }

    private function optional(Request $request,string $key,int $max): ?string
    {
        $value=trim($this->input($request,$key));if(mb_strlen($value)>$max)throw new \InvalidArgumentException('An optional field is too long.');
        return $value===''?null:$value;
    }

    private function enum(Request $request,string $key,array $allowed,string $default): string
    {
        $value=$this->input($request,$key);return in_array($value,$allowed,true)?$value:$default;
    }

    private function validDates(string $start,string $end): bool
    {
        $a=\DateTimeImmutable::createFromFormat('!Y-m-d',$start);$b=\DateTimeImmutable::createFromFormat('!Y-m-d',$end);
        return $a!==false&&$b!==false&&$a->format('Y-m-d')===$start&&$b->format('Y-m-d')===$end&&$b>=$a;
    }

    private function input(Request $request,string $key): string
    {
        $v=$request->input($key,'');return is_scalar($v)?(string)$v:'';
    }

    private function csrf(Request $request): bool
    {
        $token=$request->input('_csrf');return is_string($token)&&CsrfTokenManager::isValid($token);
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';
    }

    private function page(string $body,TenantContext $context): Response
    {
        SessionManager::start();$id=(int)$context->institutionId;
        $html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Academic structure - Education ERP</title><style>'
            .'body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1100px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav{display:flex;gap:1rem;margin-bottom:1.5rem}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;padding-top:1rem;margin-top:2rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:1rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}.check{display:inline-flex;flex-direction:row;align-items:center}'
            .'</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/academics?institution_id='.$id.'">Academic catalogue</a><a href="/academics/structure?institution_id='.$id.'">Academic structure</a></nav>'.$body.'</main></body></html>';
        return Response::html($html);
    }

    private function error(Request $request,TenantContext $context,string $message,int $status): Response
    {
        $id=(int)$context->institutionId;
        return Response::html('<h1>Unable to save</h1><p role="alert">'.$this->e($message).'</p><a href="/academics/structure?institution_id='.$id.'">Return to academic structure</a>',$status);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
