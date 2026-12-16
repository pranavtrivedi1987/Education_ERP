<?php

declare(strict_types=1);

namespace EducationERP\Core\Examinations;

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

final class ExaminationController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'exams.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;

        $exams = $this->rows(
            "SELECT x.*,o.offering_name,y.year_name
             FROM exam_assessments x
             INNER JOIN acad_academic_offerings o ON o.tenant_id=x.tenant_id AND o.institution_id=x.institution_id AND o.academic_year_id=x.academic_year_id AND o.offering_id=x.offering_id
             INNER JOIN acad_academic_years y ON y.tenant_id=x.tenant_id AND y.institution_id=x.institution_id AND y.academic_year_id=x.academic_year_id
             WHERE x.tenant_id=? AND x.institution_id=?
             ORDER BY x.start_date DESC,x.exam_assessment_id DESC",
            [$tenant, $institution]
        );
        $examId = $this->id($request, 'exam_assessment_id');
        $exam = null;
        foreach ($exams as $candidate) {
            if ((int) $candidate['exam_assessment_id'] === $examId) $exam = $candidate;
        }
        if ($exam === null && $exams !== []) {
            $exam = $exams[0];
            $examId = (int) $exam['exam_assessment_id'];
        }

        $canManage = $this->allows($user, $context, 'exams.manage');
        $canMark = $this->allows($user, $context, 'exams.marks');
        $offerings = $this->rows(
            "SELECT o.offering_id,o.academic_year_id,o.offering_name,o.offering_code,y.year_name
             FROM acad_academic_offerings o
             INNER JOIN acad_academic_years y ON y.tenant_id=o.tenant_id AND y.institution_id=o.institution_id AND y.academic_year_id=o.academic_year_id
             WHERE o.tenant_id=? AND o.institution_id=? AND o.status IN ('active','planned')
             ORDER BY y.start_date DESC,o.offering_name",
            [$tenant, $institution]
        );

        $html = '<h1>Examinations and results</h1><p>Create examinations, schedule offering subjects, enter student marks, and publish completed results.</p>';
        if ($canManage && $offerings !== []) {
            $html .= '<h2>Create examination</h2><form method="post" action="/exams/create">'
                . $this->csrf($institution)
                . '<div class="grid"><label>Academic offering<select name="offering_id" required>';
            foreach ($offerings as $offering) {
                $label = $offering['year_name'] . ' — ' . $offering['offering_name'] . ' (' . $offering['offering_code'] . ')';
                $html .= '<option value="' . (int) $offering['offering_id'] . '">' . $this->e($label) . '</option>';
            }
            $html .= '</select></label><label>Exam name<input name="exam_name" maxlength="160" required></label>'
                . '<label>Exam code<input name="exam_code" maxlength="60" required></label>'
                . '<label>Start date<input type="date" name="start_date" required></label>'
                . '<label>End date<input type="date" name="end_date" required></label></div><button>Create examination</button></form>';
        }

        $html .= '<h2>Examination register</h2><table><tr><th>Exam</th><th>Offering</th><th>Dates</th><th>Status</th><th>Open</th></tr>';
        foreach ($exams as $item) {
            $html .= '<tr><td>' . $this->e($item['exam_name']) . ' (' . $this->e($item['exam_code']) . ')</td>'
                . '<td>' . $this->e($item['offering_name']) . '</td>'
                . '<td>' . $this->e($item['start_date']) . ' – ' . $this->e($item['end_date']) . '</td>'
                . '<td>' . $this->e(ucfirst($item['status'])) . '</td>'
                . '<td><a href="/exams?institution_id=' . $institution . '&exam_assessment_id=' . (int) $item['exam_assessment_id'] . '">Manage</a></td></tr>';
        }
        if ($exams === []) $html .= '<tr><td colspan="5">No examinations have been created.</td></tr>';
        $html .= '</table>';

        if ($exam !== null) {
            $examId = (int) $exam['exam_assessment_id'];
            $isDraft = $exam['status'] === 'draft';
            $html .= '<h2>' . $this->e($exam['exam_name']) . ' — ' . $this->e($exam['offering_name']) . '</h2>'
                . '<p>Period: ' . $this->e($exam['start_date']) . ' to ' . $this->e($exam['end_date'])
                . ' · Status: <strong>' . $this->e(ucfirst($exam['status'])) . '</strong></p>';

            $scheduled = $this->rows(
                "SELECT es.*,s.subject_code,s.subject_name
                 FROM exam_assessment_subjects es
                 INNER JOIN acad_subjects s ON s.tenant_id=es.tenant_id AND s.institution_id=es.institution_id AND s.subject_id=es.subject_id
                 WHERE es.tenant_id=? AND es.institution_id=? AND es.exam_assessment_id=?
                 ORDER BY es.exam_date,es.start_time,s.subject_name",
                [$tenant, $institution, $examId]
            );

            if ($canManage && $isDraft) {
                $subjects = $this->rows(
                    "SELECT os.offering_subject_id,s.subject_code,s.subject_name
                     FROM acad_academic_offering_subjects os
                     INNER JOIN acad_subjects s ON s.tenant_id=os.tenant_id AND s.institution_id=os.institution_id AND s.subject_id=os.subject_id
                     WHERE os.tenant_id=? AND os.institution_id=? AND os.academic_year_id=? AND os.offering_id=?
                     ORDER BY s.subject_name",
                    [$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id']]
                );
                $html .= '<h3>Schedule a subject</h3>';
                if ($subjects !== []) {
                    $html .= '<form method="post" action="/exams/schedule">' . $this->csrf($institution)
                        . '<input type="hidden" name="exam_assessment_id" value="' . $examId . '"><div class="grid"><label>Subject<select name="offering_subject_id" required>';
                    foreach ($subjects as $subject) {
                        $html .= '<option value="' . (int) $subject['offering_subject_id'] . '">' . $this->e($subject['subject_code'] . ' — ' . $subject['subject_name']) . '</option>';
                    }
                    $html .= '</select></label><label>Exam date<input type="date" name="exam_date" min="' . $this->e($exam['start_date']) . '" max="' . $this->e($exam['end_date']) . '" required></label>'
                        . '<label>Start time<input type="time" name="start_time"></label><label>End time<input type="time" name="end_time"></label>'
                        . '<label>Maximum marks<input type="number" name="maximum_marks" min="0.01" max="999999.99" step="0.01" required></label>'
                        . '<label>Passing marks<input type="number" name="passing_marks" min="0" max="999999.99" step="0.01" required></label></div><button>Add subject to exam</button></form>';
                } else {
                    $html .= '<p>No subjects are assigned to this offering yet. Assign subjects in academic structure first.</p>';
                }
            }

            $html .= '<h3>Subject schedule and marks</h3><table><tr><th>Subject</th><th>Date</th><th>Time</th><th>Marks</th><th>Pass</th><th>Entry</th></tr>';
            foreach ($scheduled as $subject) {
                $sid = (int) $subject['exam_assessment_subject_id'];
                $time = trim((string) ($subject['start_time'] ?? '') . ' – ' . (string) ($subject['end_time'] ?? ''), ' –');
                $html .= '<tr><td>' . $this->e($subject['subject_code'] . ' — ' . $subject['subject_name']) . '</td>'
                    . '<td>' . $this->e($subject['exam_date']) . '</td><td>' . $this->e($time !== '' ? $time : 'Not set') . '</td>'
                    . '<td>' . $this->e((string) $subject['maximum_marks']) . '</td><td>' . $this->e((string) $subject['passing_marks']) . '</td>'
                    . '<td><a href="/exams?institution_id=' . $institution . '&exam_assessment_id=' . $examId . '&exam_assessment_subject_id=' . $sid . '">Marks</a></td></tr>';
            }
            if ($scheduled === []) $html .= '<tr><td colspan="6">No subjects scheduled.</td></tr>';
            $html .= '</table>';

            $subjectId = $this->id($request, 'exam_assessment_subject_id');
            $selectedSubject = null;
            foreach ($scheduled as $item) if ((int) $item['exam_assessment_subject_id'] === $subjectId) $selectedSubject = $item;
            if ($selectedSubject !== null) {
                $roster = $this->rows(
                    "SELECT e.enrollment_id,e.student_id,s.student_number,s.first_name,s.middle_name,s.last_name
                     FROM stu_student_enrollments e
                     INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id
                     WHERE e.tenant_id=? AND e.institution_id=? AND e.academic_year_id=? AND e.offering_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL
                     ORDER BY s.last_name,s.first_name,s.student_number",
                    [$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id']]
                );
                $savedRows = $this->rows(
                    'SELECT enrollment_id,result_status,marks_obtained,remarks FROM exam_student_results WHERE tenant_id=? AND institution_id=? AND exam_assessment_subject_id=?',
                    [$tenant, $institution, $subjectId]
                );
                $saved = [];
                foreach ($savedRows as $row) $saved[(int) $row['enrollment_id']] = $row;
                $html .= '<h3>Marks — ' . $this->e($selectedSubject['subject_name']) . '</h3>';
                if ($canMark && $isDraft) {
                    $html .= '<form method="post" action="/exams/marks">' . $this->csrf($institution)
                        . '<input type="hidden" name="exam_assessment_id" value="' . $examId . '"><input type="hidden" name="exam_assessment_subject_id" value="' . $subjectId . '">'
                        . '<table><tr><th>Student number</th><th>Student</th><th>Result status</th><th>Marks</th><th>Remarks</th></tr>';
                } else {
                    $html .= '<table><tr><th>Student number</th><th>Student</th><th>Result status</th><th>Marks</th><th>Remarks</th></tr>';
                }
                foreach ($roster as $student) {
                    $enrollmentId = (int) $student['enrollment_id'];
                    $record = $saved[$enrollmentId] ?? null;
                    $status = $record['result_status'] ?? 'present';
                    $name = trim($student['first_name'] . ' ' . ($student['middle_name'] ?? '') . ' ' . ($student['last_name'] ?? ''));
                    $html .= '<tr><td>' . $this->e($student['student_number']) . '</td><td>' . $this->e($name) . '</td><td>';
                    if ($canMark && $isDraft) {
                        $html .= '<input type="hidden" name="enrollment_ids[]" value="' . $enrollmentId . '"><select name="status_' . $enrollmentId . '">';
                        foreach (['present' => 'Present', 'absent' => 'Absent', 'exempt' => 'Exempt'] as $value => $label) {
                            $html .= '<option value="' . $value . '"' . ($status === $value ? ' selected' : '') . '>' . $label . '</option>';
                        }
                        $html .= '</select></td><td><input type="number" min="0" max="' . $this->e((string) $selectedSubject['maximum_marks']) . '" step="0.01" name="marks_' . $enrollmentId . '" value="' . $this->e((string) ($record['marks_obtained'] ?? '')) . '"></td>'
                            . '<td><input maxlength="500" name="remarks_' . $enrollmentId . '" value="' . $this->e((string) ($record['remarks'] ?? '')) . '"></td>';
                    } else {
                        $marks = $record && $record['marks_obtained'] !== null ? (string) $record['marks_obtained'] : '—';
                        $html .= $this->e(ucfirst($status)) . '</td><td>' . $this->e($marks) . '</td><td>' . $this->e((string) ($record['remarks'] ?? '—'));
                    }
                    $html .= '</td></tr>';
                }
                if ($roster === []) $html .= '<tr><td colspan="5">No active students are enrolled in this offering.</td></tr>';
                $html .= '</table>';
                if ($canMark && $isDraft) $html .= '<button' . ($roster === [] ? ' disabled' : '') . '>Save marks</button></form>';
            }

            if ($canManage && $isDraft && $scheduled !== []) {
                $html .= '<form method="post" action="/exams/publish" onsubmit="return confirm(\'Publish this examination and lock marks?\')">'
                    . $this->csrf($institution) . '<input type="hidden" name="exam_assessment_id" value="' . $examId . '">'
                    . '<button>Publish results and lock examination</button></form>';
            }
        }
        return $this->page($html, $context);
    }

    public function create(Request $request): Response
    {
        $scope = $this->scope($request, 'exams.manage', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId; $institution = (int) $context->institutionId;
        $offeringId = $this->id($request, 'offering_id');
        $name = $this->input($request, 'exam_name'); $code = strtoupper($this->input($request, 'exam_code'));
        $start = $this->input($request, 'start_date'); $end = $this->input($request, 'end_date');
        if ($offeringId < 1 || $name === '' || strlen($name) > 160 || $code === '' || strlen($code) > 60 || !$this->validDate($start) || !$this->validDate($end) || $end < $start) {
            return Response::html('Enter a valid exam name, code, offering, and date range.', 422);
        }
        $offering = $this->one("SELECT academic_year_id FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND offering_id=? AND status IN ('active','planned')", [$tenant, $institution, $offeringId]);
        if (!$offering) return Response::html('Academic offering not found for this institution.', 404);
        $this->db->prepare('INSERT INTO exam_assessments (tenant_id,institution_id,academic_year_id,offering_id,exam_name,exam_code,start_date,end_date,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$tenant, $institution, (int) $offering['academic_year_id'], $offeringId, $name, $code, $start, $end, $user->userId]);
        return Response::redirect('/exams?institution_id=' . $institution . '&exam_assessment_id=' . (int) $this->db->lastInsertId());
    }

    public function schedule(Request $request): Response
    {
        $scope = $this->scope($request, 'exams.manage', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId; $institution = (int) $context->institutionId;
        $examId = $this->id($request, 'exam_assessment_id'); $offeringSubjectId = $this->id($request, 'offering_subject_id');
        $date = $this->input($request, 'exam_date'); $start = $this->input($request, 'start_time'); $end = $this->input($request, 'end_time');
        $maximum = $this->decimal($request, 'maximum_marks'); $passing = $this->decimal($request, 'passing_marks');
        $exam = $this->one("SELECT * FROM exam_assessments WHERE tenant_id=? AND institution_id=? AND exam_assessment_id=? AND status='draft'", [$tenant, $institution, $examId]);
        if (!$exam || $offeringSubjectId < 1 || !$this->validDate($date) || $date < $exam['start_date'] || $date > $exam['end_date'] || $maximum === null || $passing === null || $maximum <= 0 || $passing < 0 || $passing > $maximum) {
            return Response::html('Invalid exam, subject, date, or marks configuration. Check that the exam is still a draft.', 422);
        }
        if (($start !== '' && !$this->validTime($start)) || ($end !== '' && !$this->validTime($end)) || ($start !== '' && $end !== '' && $end <= $start)) {
            return Response::html('Enter a valid subject exam time range.', 422);
        }
        $subject = $this->one('SELECT offering_subject_id,subject_id FROM acad_academic_offering_subjects WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND offering_subject_id=?', [$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id'], $offeringSubjectId]);
        if (!$subject) return Response::html('Subject is not assigned to this academic offering.', 404);
        $this->db->prepare('INSERT INTO exam_assessment_subjects (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_id,offering_subject_id,subject_id,exam_date,start_time,end_time,maximum_marks,passing_marks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id'], $examId, $offeringSubjectId, (int) $subject['subject_id'], $date, $start === '' ? null : $start, $end === '' ? null : $end, $maximum, $passing]);
        return Response::redirect('/exams?institution_id=' . $institution . '&exam_assessment_id=' . $examId);
    }

    public function saveMarks(Request $request): Response
    {
        $scope = $this->scope($request, 'exams.marks', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId; $institution = (int) $context->institutionId;
        $examId = $this->id($request, 'exam_assessment_id'); $subjectId = $this->id($request, 'exam_assessment_subject_id');
        $exam = $this->one("SELECT x.*,es.maximum_marks FROM exam_assessments x INNER JOIN exam_assessment_subjects es ON es.tenant_id=x.tenant_id AND es.institution_id=x.institution_id AND es.exam_assessment_id=x.exam_assessment_id WHERE x.tenant_id=? AND x.institution_id=? AND x.exam_assessment_id=? AND es.exam_assessment_subject_id=? AND x.status='draft'", [$tenant, $institution, $examId, $subjectId]);
        if (!$exam) return Response::html('Draft examination subject not found.', 404);
        $ids = $request->input('enrollment_ids', []);
        if (!is_array($ids) || count($ids) > 500) return Response::html('Invalid student roster.', 422);
        $clean = [];
        foreach ($ids as $id) if (is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0) $clean[] = (int) $id;
        $clean = array_values(array_unique($clean));
        if (count($clean) !== count($ids)) return Response::html('Invalid or duplicate enrollment in marks roster.', 422);
        $validRows = $this->rows("SELECT e.enrollment_id,e.student_id FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.academic_year_id=? AND e.offering_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL", [$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id']]);
        $validIds = array_map(static fn (array $row): int => (int) $row['enrollment_id'], $validRows);
        sort($clean); sort($validIds);
        if ($clean !== $validIds) return Response::html('The active roster changed. Reload the marks sheet and try again.', 409);
        $byEnrollment = [];
        foreach ($validRows as $row) $byEnrollment[(int) $row['enrollment_id']] = (int) $row['student_id'];
        $this->db->beginTransaction();
        try {
            $lock = $this->one("SELECT status FROM exam_assessments WHERE tenant_id=? AND institution_id=? AND exam_assessment_id=? FOR UPDATE", [$tenant, $institution, $examId]);
            if (!$lock || $lock['status'] !== 'draft') throw new \RuntimeException('This examination is no longer open for marks entry.');
            $save = $this->db->prepare("INSERT INTO exam_student_results (tenant_id,institution_id,academic_year_id,offering_id,exam_assessment_subject_id,enrollment_id,student_id,result_status,marks_obtained,remarks,entered_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE result_status=VALUES(result_status),marks_obtained=VALUES(marks_obtained),remarks=VALUES(remarks),entered_by_user_id=VALUES(entered_by_user_id),updated_at=CURRENT_TIMESTAMP(6)");
            foreach ($clean as $enrollmentId) {
                $status = $this->input($request, 'status_' . $enrollmentId);
                if (!in_array($status, ['present', 'absent', 'exempt'], true)) throw new \RuntimeException('Invalid result status.');
                $rawMarks = $this->input($request, 'marks_' . $enrollmentId);
                $marks = null;
                if ($status === 'present') {
                    if ($rawMarks === '' || !is_numeric($rawMarks)) throw new \RuntimeException('Marks are required for students marked present.');
                    $marks = (float) $rawMarks;
                    if ($marks < 0 || $marks > (float) $exam['maximum_marks']) throw new \RuntimeException('Marks must be between zero and the maximum marks.');
                } elseif ($rawMarks !== '') {
                    throw new \RuntimeException('Absent or exempt students must not have marks entered.');
                }
                $remarks = $this->input($request, 'remarks_' . $enrollmentId);
                if (strlen($remarks) > 500) throw new \RuntimeException('Remarks cannot exceed 500 characters.');
                $save->execute([$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id'], $subjectId, $enrollmentId, $byEnrollment[$enrollmentId], $status, $marks, $remarks === '' ? null : $remarks, $user->userId]);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return Response::html('Marks were not saved: ' . $this->e($exception->getMessage()), 409);
        }
        return Response::redirect('/exams?institution_id=' . $institution . '&exam_assessment_id=' . $examId . '&exam_assessment_subject_id=' . $subjectId);
    }

    public function publish(Request $request): Response
    {
        $scope = $this->scope($request, 'exams.manage', true);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId; $institution = (int) $context->institutionId;
        $examId = $this->id($request, 'exam_assessment_id');
        $this->db->beginTransaction();
        try {
            $exam = $this->one("SELECT * FROM exam_assessments WHERE tenant_id=? AND institution_id=? AND exam_assessment_id=? AND status='draft' FOR UPDATE", [$tenant, $institution, $examId]);
            if (!$exam) throw new \RuntimeException('Draft examination not found.');
            $subjects = $this->rows('SELECT exam_assessment_subject_id FROM exam_assessment_subjects WHERE tenant_id=? AND institution_id=? AND exam_assessment_id=?', [$tenant, $institution, $examId]);
            if ($subjects === []) throw new \RuntimeException('Schedule at least one subject before publishing.');
            $rosterCount = (int) $this->one("SELECT COUNT(*) AS total FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.academic_year_id=? AND e.offering_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL", [$tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id']])['total'];
            if ($rosterCount < 1) throw new \RuntimeException('There are no active students in this offering.');
            $missing = $this->db->prepare("SELECT COUNT(*) FROM stu_student_enrollments e
                INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id
                LEFT JOIN exam_student_results r ON r.tenant_id=e.tenant_id AND r.institution_id=e.institution_id AND r.exam_assessment_subject_id=? AND r.enrollment_id=e.enrollment_id
                WHERE e.tenant_id=? AND e.institution_id=? AND e.academic_year_id=? AND e.offering_id=? AND e.status='active' AND s.status='active' AND s.deleted_at IS NULL AND r.exam_student_result_id IS NULL");
            $stale = $this->db->prepare("SELECT COUNT(*) FROM exam_student_results r
                LEFT JOIN stu_student_enrollments e ON e.tenant_id=r.tenant_id AND e.institution_id=r.institution_id AND e.enrollment_id=r.enrollment_id AND e.academic_year_id=r.academic_year_id AND e.offering_id=r.offering_id AND e.status='active'
                INNER JOIN exam_assessment_subjects es ON es.tenant_id=r.tenant_id AND es.institution_id=r.institution_id AND es.exam_assessment_subject_id=r.exam_assessment_subject_id
                WHERE r.tenant_id=? AND r.institution_id=? AND es.exam_assessment_id=? AND e.enrollment_id IS NULL");
            foreach ($subjects as $subject) {
                $missing->execute([(int) $subject['exam_assessment_subject_id'], $tenant, $institution, (int) $exam['academic_year_id'], (int) $exam['offering_id']]);
                $stale->execute([$tenant, $institution, $examId]);
                if ((int) $missing->fetchColumn() !== 0 || (int) $stale->fetchColumn() !== 0) {
                    throw new \RuntimeException('Every current active student must have a result for every scheduled subject. Reload rosters and correct marks before publication.');
                }
            }
            $this->db->prepare("UPDATE exam_assessments SET status='published',published_by_user_id=?,published_at=CURRENT_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND exam_assessment_id=?")
                ->execute([$user->userId, $tenant, $institution, $examId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return Response::html('Examination was not published: ' . $this->e($exception->getMessage()), 409);
        }
        return Response::redirect('/exams?institution_id=' . $institution . '&exam_assessment_id=' . $examId);
    }

    private function scope(Request $request, string $permission, bool $post = false): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        if ($post && !CsrfTokenManager::isValid($this->input($request, '_csrf'))) return Response::html('Invalid or expired CSRF token.', 419);
        $institution = $this->id($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, $permission, $context)) return Response::html('You do not have permission to access examinations.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    private function rows(string $sql, array $params): array { $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchAll(PDO::FETCH_ASSOC); }
    private function one(string $sql, array $params): ?array { $q = $this->db->prepare($sql); $q->execute($params); $r = $q->fetch(PDO::FETCH_ASSOC); return $r ?: null; }
    private function allows(object $user, TenantContext $context, string $permission): bool { return (new AuthorizationService($this->db))->allows($user, $permission, $context); }
    private function id(Request $r, string $key): int { $v = $r->input($key, 0); return is_scalar($v) && ctype_digit((string) $v) ? (int) $v : 0; }
    private function input(Request $r, string $key): string { $v = $r->input($key, ''); return is_scalar($v) ? trim((string) $v) : ''; }
    private function decimal(Request $r, string $key): ?float { $v = $this->input($r, $key); return $v !== '' && is_numeric($v) ? (float) $v : null; }
    private function validDate(string $value): bool { $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value); return $d !== false && $d->format('Y-m-d') === $value; }
    private function validTime(string $value): bool { return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1; }
    private function csrf(int $institution): string { return '<input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '"><input type="hidden" name="institution_id" value="' . $institution . '">'; }
    private function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    private function page(string $body, TenantContext $context): Response
    {
        $i = (int) $context->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Examinations and results</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}h2,h3{margin-top:1.5rem}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/students?institution_id='.$i.'">Students</a><a href="/attendance?institution_id='.$i.'">Attendance</a><a href="/exams?institution_id='.$i.'">Examinations</a></nav>'.$body.'</main></body></html>');
    }
}
