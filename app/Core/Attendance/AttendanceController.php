<?php

declare(strict_types=1);

namespace EducationERP\Core\Attendance;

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

final class AttendanceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'attendance.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $offerings = $this->rows(
            "SELECT o.offering_id,o.academic_year_id,o.offering_name,o.offering_code,y.year_name
             FROM acad_academic_offerings o
             INNER JOIN acad_academic_years y ON y.tenant_id=o.tenant_id AND y.institution_id=o.institution_id AND y.academic_year_id=o.academic_year_id
             WHERE o.tenant_id=? AND o.institution_id=? AND o.status IN ('active','planned')
             ORDER BY y.start_date DESC,o.offering_name",
            [$tenant,$institution]
        );
        $offeringId = $this->id($request,'offering_id');
        $date = $this->input($request,'attendance_date');
        if (!$this->validDate($date)) $date = date('Y-m-d');
        $offering = null;
        foreach ($offerings as $candidate) if ((int)$candidate['offering_id'] === $offeringId) $offering = $candidate;
        if ($offering === null && $offerings !== []) {
            $offering = $offerings[0];
            $offeringId = (int)$offering['offering_id'];
        }
        if ($offering === null) {
            return $this->page('<h1>Student attendance</h1><p>Create an academic offering and activate it before recording attendance.</p>',$context);
        }
        $session = $this->one(
            'SELECT attendance_session_id,status FROM att_attendance_sessions WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND attendance_date=? AND session_label=?',
            [$tenant,$institution,(int)$offering['academic_year_id'],$offeringId,$date,'Daily']
        );
        $records = [];
        if ($session) {
            foreach ($this->rows('SELECT enrollment_id,attendance_status,note FROM att_student_attendance WHERE tenant_id=? AND institution_id=? AND attendance_session_id=?',[$tenant,$institution,(int)$session['attendance_session_id']]) as $record) {
                $records[(int)$record['enrollment_id']] = $record;
            }
        }
        $students = $this->rows(
            "SELECT e.enrollment_id,e.enrollment_number,s.student_id,s.student_number,s.first_name,s.middle_name,s.last_name,EXISTS (SELECT 1 FROM stu_student_leave_requests lr WHERE lr.tenant_id=e.tenant_id AND lr.institution_id=e.institution_id AND lr.enrollment_id=e.enrollment_id AND lr.status='approved' AND lr.start_date<=? AND lr.end_date>=?) AS approved_absence
             FROM stu_student_enrollments e
             INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id
             WHERE e.tenant_id=? AND e.institution_id=? AND e.academic_year_id=? AND e.offering_id=? AND e.status='active' AND s.deleted_at IS NULL AND s.status='active'
             ORDER BY s.last_name,s.first_name,s.student_number",
            [$date,$date,$tenant,$institution,(int)$offering['academic_year_id'],$offeringId]
        );
        $canMark = $this->allows($user,$context,'attendance.mark') && ($session['status'] ?? 'draft') !== 'finalized';
        $html = '<h1>Student attendance</h1><p>Record daily attendance for an academic offering. Each record is linked to the student’s active enrollment.</p>'
            . '<form method="get" action="/attendance"><input type="hidden" name="institution_id" value="'.$institution.'"><div class="grid"><label>Class / offering<select name="offering_id">';
        foreach ($offerings as $item) {
            $label = $item['year_name'].' — '.$item['offering_name'].' ('.$item['offering_code'].')';
            $html .= '<option value="'.(int)$item['offering_id'].'"'.((int)$item['offering_id']===$offeringId?' selected':'').'>'.$this->e($label).'</option>';
        }
        $html .= '</select></label><label>Attendance date<input type="date" name="attendance_date" value="'.$this->e($date).'" required></label></div><button>Load roster</button></form>'
            . '<h2>'.$this->e($offering['offering_name']).' · '.$this->e($date).'</h2>';
        if (($session['status'] ?? '') === 'finalized') $html .= '<p><strong>This attendance session is finalized and read-only.</strong></p>';
        if ($canMark) {
            $html .= '<form method="post" action="/attendance/mark"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'"><input type="hidden" name="offering_id" value="'.$offeringId.'"><input type="hidden" name="attendance_date" value="'.$this->e($date).'"><table><tr><th>Student number</th><th>Student</th><th>Attendance</th><th>Note</th></tr>';
        } else {
            $html .= '<table><tr><th>Student number</th><th>Student</th><th>Attendance</th><th>Note</th></tr>';
        }
        foreach ($students as $student) {
            $enrollmentId=(int)$student['enrollment_id'];
            $record=$records[$enrollmentId]??null;
            $status=$record['attendance_status']??((int)($student['approved_absence']??0)===1?'excused':'present');
            $name=trim($student['first_name'].' '.($student['middle_name']??'').' '.($student['last_name']??''));
            $html.='<tr><td>'.$this->e($student['student_number']).'</td><td>'.$this->e($name).((int)($student['approved_absence']??0)===1?'<br><small>Approved absence request</small>':'').'</td><td>';
            if ($canMark) {
                $html.='<input type="hidden" name="enrollment_ids[]" value="'.$enrollmentId.'"><select name="status_'.$enrollmentId.'">';
                foreach (['present'=>'Present','absent'=>'Absent','late'=>'Late','excused'=>'Excused'] as $value=>$label) $html.='<option value="'.$value.'"'.($status===$value?' selected':'').'>'.$label.'</option>';
                $html.='</select></td><td><input name="note_'.$enrollmentId.'" maxlength="500" value="'.$this->e((string)($record['note']??'')).'"></td>';
            } else {
                $html.=$this->e(ucfirst($status)).'</td><td>'.$this->e((string)($record['note']??'—')).'</td>';
            }
            $html.='</tr>';
        }
        if ($students===[]) $html.='<tr><td colspan="4">No active students are enrolled in this offering.</td></tr>';
        $html.='</table>';
        if ($canMark) $html.='<button'.($students===[]?' disabled':'').'>Save attendance</button></form>';
        $summary=$this->rows(
            "SELECT a.attendance_status,COUNT(*) AS total FROM att_student_attendance a
             INNER JOIN att_attendance_sessions s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.attendance_session_id=a.attendance_session_id
             WHERE a.tenant_id=? AND a.institution_id=? AND s.academic_year_id=? AND s.offering_id=? AND s.attendance_date=? GROUP BY a.attendance_status",
            [$tenant,$institution,(int)$offering['academic_year_id'],$offeringId,$date]
        );
        if ($summary!==[]) {
            $html.='<p><strong>Saved:</strong> ';
            foreach ($summary as $item) $html.=$this->e(ucfirst($item['attendance_status'])).': '.(int)$item['total'].' · ';
            $html.='</p>';
        }
        return $this->page($html,$context);
    }

    public function mark(Request $request): Response
    {
        $scope=$this->scope($request,'attendance.mark',true);
        if ($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;
        $institution=(int)$context->institutionId;
        $offeringId=$this->id($request,'offering_id');
        $date=$this->input($request,'attendance_date');
        if ($offeringId<1 || !$this->validDate($date)) return Response::html('A valid offering and attendance date are required.',422);
        $offering=$this->one("SELECT academic_year_id FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND offering_id=? AND status IN ('active','planned')",[$tenant,$institution,$offeringId]);
        if (!$offering) return Response::html('Academic offering not found for this institution.',404);
        $ids=$request->input('enrollment_ids',[]);
        if (!is_array($ids) || count($ids)>500) return Response::html('Invalid attendance roster.',422);
        $clean=[];
        foreach ($ids as $id) if (is_scalar($id) && ctype_digit((string)$id) && (int)$id>0) $clean[]=(int)$id;
        $clean=array_values(array_unique($clean));
        if (count($clean)!==count($ids)) return Response::html('Invalid or duplicate enrollment in attendance roster.',422);
        $valid=$this->rows("SELECT e.enrollment_id FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.academic_year_id=? AND e.offering_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL",[$tenant,$institution,(int)$offering['academic_year_id'],$offeringId]);
        $validIds=array_map(static fn(array $r):int=>(int)$r['enrollment_id'],$valid);
        sort($clean); sort($validIds);
        if ($clean!==$validIds) return Response::html('The roster changed or contains an enrollment outside this offering. Reload attendance and try again.',409);
        $this->db->beginTransaction();
        try {
            $this->db->prepare("INSERT INTO att_attendance_sessions (tenant_id,institution_id,academic_year_id,offering_id,attendance_date,session_label,marked_by_user_id) VALUES (?,?,?,?,?,'Daily',?) ON DUPLICATE KEY UPDATE attendance_session_id=LAST_INSERT_ID(attendance_session_id)")
                ->execute([$tenant,$institution,(int)$offering['academic_year_id'],$offeringId,$date,$user->userId]);
            $sessionId=(int)$this->db->lastInsertId();
            $statusQuery=$this->db->prepare('SELECT status FROM att_attendance_sessions WHERE tenant_id=? AND institution_id=? AND attendance_session_id=? FOR UPDATE');
            $statusQuery->execute([$tenant,$institution,$sessionId]);
            if ($statusQuery->fetchColumn()==='finalized') throw new RuntimeException('This attendance session has been finalized.');
            $save=$this->db->prepare("INSERT INTO att_student_attendance (tenant_id,institution_id,attendance_session_id,enrollment_id,student_id,attendance_status,note,marked_by_user_id) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE attendance_status=VALUES(attendance_status),note=VALUES(note),marked_by_user_id=VALUES(marked_by_user_id),updated_at=CURRENT_TIMESTAMP(6)");
            foreach ($clean as $enrollmentId) {
                $student=$this->one('SELECT student_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND academic_year_id=? AND offering_id=? AND status=\'active\'',[$tenant,$institution,$enrollmentId,(int)$offering['academic_year_id'],$offeringId]);
                if (!$student) throw new RuntimeException('An enrollment is no longer active.');
                $status=$this->input($request,'status_'.$enrollmentId);
                if (!in_array($status,['present','absent','late','excused'],true)) throw new RuntimeException('Invalid attendance status.');
                $note=$this->input($request,'note_'.$enrollmentId);
                if (strlen($note)>500) throw new RuntimeException('Attendance note is too long.');
                $save->execute([$tenant,$institution,$sessionId,$enrollmentId,(int)$student['student_id'],$status,$note===''?null:$note,$user->userId]);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return Response::html('Attendance was not saved: '.$this->e($exception->getMessage()),409);
        }
        return Response::redirect('/attendance?institution_id='.$institution.'&offering_id='.$offeringId.'&attendance_date='.rawurlencode($date));
    }

    private function scope(Request $request,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'_csrf')))return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');
        if($institution<1)return Response::html('Choose an institution first.',400);
        try {
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access attendance.',403);
        } catch(AuthorizationException) { return Response::html('You are not authorized for this institution.',403); }
        return [$user,$context];
    }
    private function rows(string $sql,array $params):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function allows(object $user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function page(string $body,TenantContext $context):Response{$i=(int)$context->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student attendance</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}button:disabled{opacity:.5}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/students?institution_id='.$i.'">Students</a><a href="/attendance?institution_id='.$i.'">Attendance</a></nav>'.$body.'</main></body></html>');}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function validDate(string $value):bool{$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $d!==false&&$d->format('Y-m-d')===$value;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
