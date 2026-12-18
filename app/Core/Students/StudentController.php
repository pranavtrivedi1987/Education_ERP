<?php

declare(strict_types=1);

namespace EducationERP\Core\Students;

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

final class StudentController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'student.records.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $search = $this->input($request, 'q');
        $status = $this->input($request, 'status');
        $allowed = ['prospective','active','inactive','graduated','withdrawn','archived'];
        $where = 's.tenant_id=? AND s.deleted_at IS NULL AND EXISTS (SELECT 1 FROM stu_student_enrollments e WHERE e.tenant_id=s.tenant_id AND e.student_id=s.student_id AND e.institution_id=?)';
        $params = [$tenant, $institution];
        if ($search !== '') {
            $where .= ' AND (s.student_number LIKE ? OR s.first_name LIKE ? OR s.middle_name LIKE ? OR s.last_name LIKE ? OR s.primary_phone LIKE ? OR s.primary_email LIKE ?)';
            $term = '%' . $search . '%';
            array_push($params, $term, $term, $term, $term, $term, $term);
        }
        if (in_array($status, $allowed, true)) {
            $where .= ' AND s.status=?';
            $params[] = $status;
        }
        $q = $this->db->prepare(
            'SELECT s.student_id,s.student_number,s.first_name,s.middle_name,s.last_name,s.primary_phone,s.primary_email,s.status,'
            . '(SELECT e.enrollment_number FROM stu_student_enrollments e WHERE e.tenant_id=s.tenant_id AND e.student_id=s.student_id AND e.institution_id=? ORDER BY e.enrollment_date DESC,e.enrollment_id DESC LIMIT 1) AS latest_enrollment '
            . 'FROM stu_students s WHERE ' . $where . ' ORDER BY s.last_name,s.first_name,s.student_number LIMIT 300'
        );
        $q->execute(array_merge([$institution], $params));
        $students = $q->fetchAll(PDO::FETCH_ASSOC);
        $body = '<h1>Student records</h1><p>Search student identities and review their profiles, guardians, and enrollment history.</p>'
            . '<form method="get" action="/students"><input type="hidden" name="institution_id" value="' . $institution . '"><div class="grid">'
            . '<label>Search<input name="q" maxlength="100" value="' . $this->e($search) . '" placeholder="Name, student number, phone, email"></label>'
            . '<label>Status<select name="status"><option value="">All statuses</option>';
        foreach ($allowed as $option) $body .= '<option value="' . $option . '"' . ($status === $option ? ' selected' : '') . '>' . ucfirst($option) . '</option>';
        $body .= '</select></label></div><button>Search</button></form><p>' . count($students) . ' matching student record(s), maximum 300 shown.</p>'
            . '<table><tr><th>Student number</th><th>Name</th><th>Phone</th><th>Email</th><th>Status</th><th>Latest enrollment</th><th></th></tr>';
        foreach ($students as $student) {
            $name = trim($student['first_name'] . ' ' . ($student['middle_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));
            $body .= '<tr><td>' . $this->e($student['student_number']) . '</td><td>' . $this->e($name) . '</td><td>' . $this->e((string) ($student['primary_phone'] ?? '—')) . '</td><td>' . $this->e((string) ($student['primary_email'] ?? '—')) . '</td><td>' . $this->e($student['status']) . '</td><td>' . $this->e((string) ($student['latest_enrollment'] ?? '—')) . '</td><td><a href="/students/view?institution_id=' . $institution . '&student_id=' . (int) $student['student_id'] . '">Open</a></td></tr>';
        }
        if ($students === []) $body .= '<tr><td colspan="7">No student records found for this institution.</td></tr>';
        $body .= '</table>';
        return $this->page($body, $context);
    }

    public function view(Request $request): Response
    {
        $scope = $this->scope($request, 'student.records.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $studentId = $this->id($request, 'student_id');
        $q = $this->db->prepare('SELECT s.*,p.birth_place,p.nationality,p.category_name,p.blood_group,p.previous_school_name,p.previous_school_board FROM stu_students s LEFT JOIN stu_student_profiles p ON p.tenant_id=s.tenant_id AND p.student_id=s.student_id WHERE s.tenant_id=? AND s.student_id=? AND s.deleted_at IS NULL AND EXISTS (SELECT 1 FROM stu_student_enrollments e WHERE e.tenant_id=s.tenant_id AND e.student_id=s.student_id AND e.institution_id=?)');
        $q->execute([$tenant, $studentId, $institution]);
        $student = $q->fetch(PDO::FETCH_ASSOC);
        if (!$student) return Response::html('Student record not found for this institution.', 404);
        $enrollments = $this->rows('SELECT e.enrollment_number,e.enrollment_date,e.status,y.year_name,o.offering_name FROM stu_student_enrollments e INNER JOIN acad_academic_years y ON y.tenant_id=e.tenant_id AND y.institution_id=e.institution_id AND y.academic_year_id=e.academic_year_id INNER JOIN acad_academic_offerings o ON o.tenant_id=e.tenant_id AND o.institution_id=e.institution_id AND o.academic_year_id=e.academic_year_id AND o.offering_id=e.offering_id WHERE e.tenant_id=? AND e.institution_id=? AND e.student_id=? ORDER BY e.enrollment_date DESC,e.enrollment_id DESC', [$tenant, $institution, $studentId]);
        $guardians = $this->rows('SELECT g.first_name,g.last_name,g.phone,g.email,sg.relationship_type,sg.is_primary_contact,sg.is_emergency_contact,sg.is_financial_responsible,sg.can_pick_up FROM stu_student_guardians sg INNER JOIN stu_guardians g ON g.tenant_id=sg.tenant_id AND g.guardian_id=sg.guardian_id WHERE sg.tenant_id=? AND sg.student_id=? ORDER BY sg.is_primary_contact DESC,g.first_name', [$tenant, $studentId]);
        $history = $this->rows('SELECT old_status,new_status,reason,changed_at FROM stu_student_status_history WHERE tenant_id=? AND student_id=? ORDER BY changed_at DESC,status_history_id DESC LIMIT 50', [$tenant, $studentId]);
        $canViewCertificates=$this->allows($user,$context,'student.certificates.view');
        $canIssueCertificates=$this->allows($user,$context,'student.certificates.issue');
        $certificates = ($canViewCertificates||$canIssueCertificates) ? $this->rows('SELECT certificate_id,certificate_number,certificate_type,purpose,issue_date,revoked_at FROM stu_student_certificates WHERE tenant_id=? AND institution_id=? AND student_id=? ORDER BY issue_date DESC,certificate_id DESC', [$tenant,$institution,$studentId]) : [];
        $name = trim($student['first_name'] . ' ' . ($student['middle_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));
        $body = '<h1>' . $this->e($name) . '</h1><p><strong>' . $this->e($student['student_number']) . '</strong> · Status: ' . $this->e($student['status']) . '</p><p><a href="/students?institution_id=' . $institution . '">Back to student directory</a></p>'
            . '<section><h2>Identity and contact</h2><p>Date of birth: ' . $this->e((string) ($student['date_of_birth'] ?? '—')) . ' · Gender: ' . $this->e($student['gender']) . '</p><p>Phone: ' . $this->e((string) ($student['primary_phone'] ?? '—')) . ' · Email: ' . $this->e((string) ($student['primary_email'] ?? '—')) . '</p></section>'
            . '<section><h2>Extended profile</h2><p>Birth place: ' . $this->e((string) ($student['birth_place'] ?? '—')) . ' · Nationality: ' . $this->e((string) ($student['nationality'] ?? '—')) . ' · Category: ' . $this->e((string) ($student['category_name'] ?? '—')) . ' · Blood group: ' . $this->e((string) ($student['blood_group'] ?? '—')) . '</p><p>Previous school: ' . $this->e((string) ($student['previous_school_name'] ?? '—')) . ' (' . $this->e((string) ($student['previous_school_board'] ?? '—')) . ')</p>';
        if ($this->allows($user, $context, 'student.records.edit')) {
            $body .= '<form method="post" action="/students/profile"><input type="hidden" name="csrf_token" value="' . $this->e(CsrfTokenManager::token()) . '"><input type="hidden" name="institution_id" value="' . $institution . '"><input type="hidden" name="student_id" value="' . $studentId . '">'
                . '<div class="grid"><label>First name<input name="first_name" maxlength="100" value="' . $this->e($student['first_name']) . '" required></label><label>Middle name<input name="middle_name" maxlength="100" value="' . $this->e((string) ($student['middle_name'] ?? '')) . '"></label><label>Last name<input name="last_name" maxlength="100" value="' . $this->e((string) ($student['last_name'] ?? '')) . '"></label><label>Phone<input name="primary_phone" maxlength="40" value="' . $this->e((string) ($student['primary_phone'] ?? '')) . '"></label><label>Email<input type="email" name="primary_email" maxlength="190" value="' . $this->e((string) ($student['primary_email'] ?? '')) . '"></label><label>Birth place<input name="birth_place" maxlength="150" value="' . $this->e((string) ($student['birth_place'] ?? '')) . '"></label><label>Nationality<input name="nationality" maxlength="80" value="' . $this->e((string) ($student['nationality'] ?? '')) . '"></label><label>Category<input name="category_name" maxlength="80" value="' . $this->e((string) ($student['category_name'] ?? '')) . '"></label><label>Blood group<input name="blood_group" maxlength="8" value="' . $this->e((string) ($student['blood_group'] ?? '')) . '"></label><label>Previous school<input name="previous_school_name" maxlength="190" value="' . $this->e((string) ($student['previous_school_name'] ?? '')) . '"></label><label>Previous board<input name="previous_school_board" maxlength="120" value="' . $this->e((string) ($student['previous_school_board'] ?? '')) . '"></label></div><button>Save profile</button></form>';
        }
        if ($canViewCertificates||$canIssueCertificates) {
        $body .= '</section><section><h2>Certificates</h2><p>Issued certificates are recorded against this institution and enrollment. Issued records are retained; contact an administrator for any correction.</p><table><tr><th>Number</th><th>Type</th><th>Issue date</th><th>Purpose</th><th>Status</th><th></th></tr>';
        foreach ($certificates as $certificate) {
            $action = $this->allows($user,$context,'student.certificates.view') ? '<a href="/students/certificates/view?institution_id='.$institution.'&certificate_id='.(int)$certificate['certificate_id'].'">Print / view</a>' : '—';
            if ($certificate['revoked_at'] === null && $this->allows($user,$context,'student.certificates.revoke')) {
                $action .= '<form method="post" action="/students/certificates/revoke"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'"><input type="hidden" name="student_id" value="'.$studentId.'"><input type="hidden" name="certificate_id" value="'.(int)$certificate['certificate_id'].'"><label>Revocation reason <input name="revocation_reason" maxlength="500" required></label><button type="submit">Revoke</button></form>';
            }
            $body .= '<tr><td>'.$this->e($certificate['certificate_number']).'</td><td>'.$this->e(ucfirst($certificate['certificate_type'])).'</td><td>'.$this->e($certificate['issue_date']).'</td><td>'.$this->e($certificate['purpose']).'</td><td>'.($certificate['revoked_at']===null?'Issued':'Revoked').'</td><td>'.$action.'</td></tr>';
        }
        if ($certificates === []) $body .= '<tr><td colspan="6">No certificates issued.</td></tr>';
        $body .= '</table>';
        if ($canIssueCertificates) {
            $body .= '<h3>Issue certificate</h3><form method="post" action="/students/certificates/issue"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'"><input type="hidden" name="student_id" value="'.$studentId.'"><label>Enrollment<select name="enrollment_id" required><option value="">Select enrollment</option>';
            foreach ($enrollments as $enrollment) if ($enrollment['status'] === 'active') $body .= '<option value="'.(int)$enrollment['enrollment_id'].'">'.$this->e($enrollment['enrollment_number'].' — '.$enrollment['year_name'].' — '.$enrollment['offering_name']).'</option>';
            $body .= '</select></label><label>Certificate type<select name="certificate_type" required><option value="bonafide">Bonafide certificate</option><option value="study">Study certificate</option><option value="character">Character certificate</option><option value="transfer">Transfer certificate</option></select></label><label>Purpose<textarea name="purpose" maxlength="500" required></textarea></label><label>Issue date<input type="date" name="issue_date" value="'.date('Y-m-d').'" required></label><button>Issue certificate</button></form>';
        }
        $body .= '</section>';
        }
        $body .= '<section><h2>Guardians</h2><table><tr><th>Name</th><th>Relationship</th><th>Phone</th><th>Email</th><th>Responsibilities</th></tr>';
        foreach ($guardians as $g) {
            $flags = []; foreach (['is_primary_contact'=>'Primary contact','is_emergency_contact'=>'Emergency','is_financial_responsible'=>'Financial','can_pick_up'=>'Pickup'] as $key=>$label) if ((int)$g[$key]===1) $flags[]=$label;
            $body .= '<tr><td>' . $this->e(trim($g['first_name'] . ' ' . ($g['last_name'] ?? ''))) . '</td><td>' . $this->e($g['relationship_type']) . '</td><td>' . $this->e((string) ($g['phone'] ?? '—')) . '</td><td>' . $this->e((string) ($g['email'] ?? '—')) . '</td><td>' . $this->e(implode(', ', $flags)) . '</td></tr>';
        }
        if ($guardians === []) $body .= '<tr><td colspan="5">No guardian linked.</td></tr>';
        $body .= '</table></section><section><h2>Enrollment history</h2><table><tr><th>Enrollment</th><th>Date</th><th>Academic year</th><th>Offering</th><th>Status</th></tr>';
        foreach ($enrollments as $e) $body .= '<tr><td>' . $this->e($e['enrollment_number']) . '</td><td>' . $this->e($e['enrollment_date']) . '</td><td>' . $this->e($e['year_name']) . '</td><td>' . $this->e($e['offering_name']) . '</td><td>' . $this->e($e['status']) . '</td></tr>';
        if ($enrollments === []) $body .= '<tr><td colspan="5">No enrollment history.</td></tr>';
        $body .= '</table></section><section><h2>Status history</h2><table><tr><th>Changed</th><th>From</th><th>To</th><th>Reason</th></tr>';
        foreach ($history as $h) $body .= '<tr><td>' . $this->e($h['changed_at']) . '</td><td>' . $this->e((string) ($h['old_status'] ?? '—')) . '</td><td>' . $this->e($h['new_status']) . '</td><td>' . $this->e((string) ($h['reason'] ?? '')) . '</td></tr>';
        if ($history === []) $body .= '<tr><td colspan="4">No status changes recorded.</td></tr>';
        $body .= '</table></section>';
        if ($this->allows($user, $context, 'student.records.status')) {
            $body .= '<section><h2>Change student status</h2><form method="post" action="/students/status"><input type="hidden" name="csrf_token" value="' . $this->e(CsrfTokenManager::token()) . '"><input type="hidden" name="institution_id" value="' . $institution . '"><input type="hidden" name="student_id" value="' . $studentId . '"><div class="grid"><label>New status<select name="status"><option value="active">Active</option><option value="inactive">Inactive</option><option value="graduated">Graduated</option><option value="withdrawn">Withdrawn</option><option value="archived">Archived</option></select></label><label>Reason<textarea name="reason" maxlength="2000" required></textarea></label></div><button>Record status change</button></form></section>';
        }
        return $this->page($body, $context);
    }

    public function issueCertificate(Request $request): Response
    {
        $scope=$this->scope($request,'student.certificates.issue',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $studentId=$this->id($request,'student_id');$enrollmentId=$this->id($request,'enrollment_id');
        try {
            $validated=StudentCertificatePolicy::validate($this->input($request,'certificate_type'),$this->input($request,'purpose'),$this->input($request,'issue_date'));
            if($studentId<1||$enrollmentId<1)throw new \InvalidArgumentException('Select a valid student and enrollment.');
            $this->db->beginTransaction();
            $q=$this->db->prepare("SELECT s.student_id FROM stu_students s INNER JOIN stu_student_enrollments e ON e.tenant_id=s.tenant_id AND e.student_id=s.student_id WHERE s.tenant_id=? AND s.student_id=? AND s.deleted_at IS NULL AND s.status='active' AND e.institution_id=? AND e.enrollment_id=? AND e.status='active' FOR UPDATE");
            $q->execute([$tenant,$studentId,$institution,$enrollmentId]);
            if(!$q->fetchColumn())throw new \InvalidArgumentException('An active student and active enrollment in this institution are required.');
            $number=StudentCertificatePolicy::certificateNumber($validated['issue_date'],bin2hex(random_bytes(6)));
            $q=$this->db->prepare('INSERT INTO stu_student_certificates (tenant_id,institution_id,student_id,enrollment_id,certificate_number,certificate_type,purpose,issue_date,issued_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$studentId,$enrollmentId,$number,$validated['certificate_type'],$validated['purpose'],$validated['issue_date'],$user->userId]);
            $this->db->commit();
        } catch(\Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();
            error_log('Student certificate issuance failed: '.$e->getMessage());
            return Response::html($e instanceof \InvalidArgumentException?$this->e($e->getMessage()):'Unable to issue the student certificate.',422);
        }
        return Response::redirect('/students/view?institution_id='.$institution.'&student_id='.$studentId);
    }

    public function revokeCertificate(Request $request): Response
    {
        $scope=$this->scope($request,'student.certificates.revoke',true);
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;
        $institution=(int)$context->institutionId;
        $studentId=$this->id($request,'student_id');
        $certificateId=$this->id($request,'certificate_id');
        try {
            $reason=StudentCertificatePolicy::validateRevocationReason($this->input($request,'revocation_reason'));
            if($studentId<1||$certificateId<1)throw new \InvalidArgumentException('Select a valid certificate.');
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT certificate_id,revoked_at FROM stu_student_certificates WHERE tenant_id=? AND institution_id=? AND student_id=? AND certificate_id=? FOR UPDATE');
            $q->execute([$tenant,$institution,$studentId,$certificateId]);
            $certificate=$q->fetch(PDO::FETCH_ASSOC);
            if(!$certificate)throw new \InvalidArgumentException('Certificate not found for this student and institution.');
            if($certificate['revoked_at']!==null)throw new \InvalidArgumentException('This certificate has already been revoked.');
            $q=$this->db->prepare('UPDATE stu_student_certificates SET revoked_at=UTC_TIMESTAMP(6),revoked_by_user_id=?,revocation_reason=? WHERE tenant_id=? AND institution_id=? AND student_id=? AND certificate_id=? AND revoked_at IS NULL');
            $q->execute([$user->userId,$reason,$tenant,$institution,$studentId,$certificateId]);
            if($q->rowCount()!==1)throw new \RuntimeException('Certificate revocation could not be saved.');
            $this->db->commit();
        } catch(\Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();
            error_log('Student certificate revocation failed: '.$e->getMessage());
            return Response::html($e instanceof \InvalidArgumentException?$this->e($e->getMessage()):'Unable to revoke the student certificate.',422);
        }
        return Response::redirect('/students/view?institution_id='.$institution.'&student_id='.$studentId);
    }

    public function viewCertificate(Request $request): Response
    {
        $scope=$this->scope($request,'student.certificates.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $certificateId=$this->id($request,'certificate_id');
        $q=$this->db->prepare('SELECT c.*,s.student_number,s.first_name,s.middle_name,s.last_name,e.enrollment_number,o.institution_name,o.legal_name FROM stu_student_certificates c INNER JOIN stu_students s ON s.tenant_id=c.tenant_id AND s.student_id=c.student_id INNER JOIN stu_student_enrollments e ON e.tenant_id=c.tenant_id AND e.institution_id=c.institution_id AND e.enrollment_id=c.enrollment_id AND e.student_id=c.student_id INNER JOIN org_institutions o ON o.tenant_id=c.tenant_id AND o.institution_id=c.institution_id WHERE c.tenant_id=? AND c.institution_id=? AND c.certificate_id=?');
        $q->execute([$tenant,$institution,$certificateId]);$c=$q->fetch(PDO::FETCH_ASSOC);
        if(!$c)return Response::html('Certificate not found for this institution.',404);
        $name=trim($c['first_name'].' '.($c['middle_name']??'').' '.($c['last_name']??''));
        $title=match($c['certificate_type']){'bonafide'=>'Bonafide Certificate','study'=>'Study Certificate','character'=>'Character Certificate','transfer'=>'Transfer Certificate',default=>'Student Certificate'};
        $status=$c['revoked_at']===null?'':'<div class="void">REVOKED / VOID</div><p class="void">Reason: '.$this->e((string)($c['revocation_reason']??'')).'</p><p class="void">Revoked at: '.$this->e((string)$c['revoked_at']).'</p>';
        $html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$this->e($title).'</title><style>body{font:16px Georgia,serif;color:#172033;margin:0;padding:2rem}.paper{max-width:850px;margin:auto;border:8px double #334155;padding:3rem;min-height:650px}.center{text-align:center}.number{text-align:right}.body{font-size:19px;line-height:2.1;margin:4rem 0}.void{color:#b91c1c;font:bold 30px sans-serif;text-align:center}@media print{.no-print{display:none}body{padding:0}.paper{border:8px double #334155}}</style></head><body><div class="paper">'.$status.'<div class="center"><h1>'.$this->e($c['institution_name']).'</h1><p>'.$this->e((string)($c['legal_name']??'')).'</p><h2>'.$this->e($title).'</h2></div><p class="number">Certificate No: <strong>'.$this->e($c['certificate_number']).'</strong></p><div class="body">This is to certify that <strong>'.$this->e($name).'</strong> (Student No. <strong>'.$this->e($c['student_number']).'</strong>) is / was enrolled in this institution under enrollment number <strong>'.$this->e($c['enrollment_number']).'</strong>. This certificate is issued for the following purpose: <strong>'.$this->e($c['purpose']).'</strong>.</div><p>Date of issue: '.$this->e($c['issue_date']).'</p><p style="text-align:right;margin-top:6rem">Authorized Signatory<br>Institution Seal</p></div><p class="center no-print"><button onclick="window.print()">Print certificate</button> <a href="/students/view?institution_id='.$institution.'&student_id='.(int)$c['student_id'].'">Return to student</a></p></body></html>';
        return Response::html($html);
    }

    public function updateProfile(Request $request): Response
    {
        $scope = $this->scope($request, 'student.records.edit', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope; $tenant = $user->tenantId; $institution = (int)$context->institutionId; $id = $this->id($request, 'student_id');
        $first = $this->input($request, 'first_name'); $middle = $this->input($request, 'middle_name'); $last = $this->input($request, 'last_name');
        $phone = $this->input($request, 'primary_phone'); $email = $this->input($request, 'primary_email');
        if ($id < 1 || $first === '' || mb_strlen($first)>100 || mb_strlen($middle)>100 || mb_strlen($last)>100 || mb_strlen($phone)>40 || mb_strlen($email)>190 || ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL))) return Response::html('Please provide valid student identity and contact details.',422);
        try {
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT student_id FROM stu_students WHERE tenant_id=? AND student_id=? AND deleted_at IS NULL AND EXISTS (SELECT 1 FROM stu_student_enrollments e WHERE e.tenant_id=stu_students.tenant_id AND e.student_id=stu_students.student_id AND e.institution_id=?) FOR UPDATE');
            $q->execute([$tenant,$id,$institution]); if(!$q->fetchColumn()) throw new InvalidArgumentException('Student not found in this institution.');
            $q=$this->db->prepare('UPDATE stu_students SET first_name=?,middle_name=?,last_name=?,primary_phone=?,primary_email=? WHERE tenant_id=? AND student_id=?');
            $q->execute([$first,$middle===''?null:$middle,$last===''?null:$last,$phone===''?null:$phone,$email===''?null:$email,$tenant,$id]);
            $q=$this->db->prepare('INSERT INTO stu_student_profiles (tenant_id,student_id,birth_place,nationality,category_name,blood_group,previous_school_name,previous_school_board) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE birth_place=VALUES(birth_place),nationality=VALUES(nationality),category_name=VALUES(category_name),blood_group=VALUES(blood_group),previous_school_name=VALUES(previous_school_name),previous_school_board=VALUES(previous_school_board)');
            $q->execute([$tenant,$id,$this->nullable($request,'birth_place'),$this->nullable($request,'nationality'),$this->nullable($request,'category_name'),$this->nullable($request,'blood_group'),$this->nullable($request,'previous_school_name'),$this->nullable($request,'previous_school_board')]);
            $this->db->commit();
        } catch(Throwable $e) { if($this->db->inTransaction())$this->db->rollBack(); error_log('Student profile update failed: '.$e->getMessage()); return Response::html($e instanceof InvalidArgumentException?$e->getMessage():'Unable to save the student profile.',422); }
        return Response::redirect('/students/view?institution_id='.$institution.'&student_id='.$id);
    }

    public function updateStatus(Request $request): Response
    {
        $scope=$this->scope($request,'student.records.status',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'student_id');
        $status=$this->input($request,'status');$reason=$this->input($request,'reason');
        $allowed=['active','inactive','graduated','withdrawn','archived'];
        if($id<1||!in_array($status,$allowed,true)||$reason===''||mb_strlen($reason)>2000)return Response::html('Select a valid status and provide a reason (up to 2,000 characters).',422);
        try {
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT s.status FROM stu_students s WHERE s.tenant_id=? AND s.student_id=? AND s.deleted_at IS NULL AND EXISTS (SELECT 1 FROM stu_student_enrollments e WHERE e.tenant_id=s.tenant_id AND e.student_id=s.student_id AND e.institution_id=?) FOR UPDATE');
            $q->execute([$tenant,$id,$institution]);$old=$q->fetchColumn();if($old===false)throw new InvalidArgumentException('Student not found in this institution.');
            if($old===$status)throw new InvalidArgumentException('Student already has this status.');
            $q=$this->db->prepare('UPDATE stu_students SET status=? WHERE tenant_id=? AND student_id=?');$q->execute([$status,$tenant,$id]);
            $q=$this->db->prepare('INSERT INTO stu_student_status_history (tenant_id,student_id,old_status,new_status,reason,changed_by_user_id) VALUES (?,?,?,?,?,?)');
            $q->execute([$tenant,$id,$old,$status,$reason,$user->userId]);
            $this->db->commit();
        } catch(Throwable $e) {if($this->db->inTransaction())$this->db->rollBack();error_log('Student status update failed: '.$e->getMessage());return Response::html($e instanceof InvalidArgumentException?$e->getMessage():'Unable to change student status.',422);}
        return Response::redirect('/students/view?institution_id='.$institution.'&student_id='.$id);
    }

    private function scope(Request $request,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'csrf_token')))return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access student records.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }

    private function rows(string $sql,array $params):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function allows(object $user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function page(string $body,TenantContext $context):Response
    {
        $i=(int)$context->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student records</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,select,textarea{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/students?institution_id='.$i.'">Students</a><a href="/admissions/finance?institution_id='.$i.'">Admission finance</a></nav>'.$body.'</main></body></html>');
    }
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function nullable(Request $r,string $k):?string{$v=$this->input($r,$k);return $v===''?null:$v;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
