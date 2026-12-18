<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Academics;

use EducationERP\\Core\\Auth\\AuthenticationGuard;
use EducationERP\\Core\\Auth\\AuthorizationException;
use EducationERP\\Core\\Auth\\AuthorizationService;
use EducationERP\\Core\\Http\\Request;
use EducationERP\\Core\\Http\\Response;
use EducationERP\\Core\\MultiTenancy\\TenantContext;
use EducationERP\\Core\\MultiTenancy\\TenantContextResolver;
use EducationERP\\Core\\Security\\CsrfTokenManager;
use PDO;
use Throwable;

final class HomeworkSubmissionController
{
    public function __construct(
        private readonly PDO $db,
        private readonly HomeworkSubmissionStorage $storage = new HomeworkSubmissionStorage()
    ) {
    }

    public function manage(Request $request): Response
    {
        $scope = $this->managerScope($request);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $submissions = $this->rows(
            "SELECT s.homework_submission_id,s.homework_assignment_id,s.student_id,s.enrollment_id,s.submission_text,s.status,s.submitted_at,s.marks_obtained,s.max_marks,s.feedback,h.title,h.due_date,st.student_number,st.first_name,st.last_name,sub.subject_name,o.offering_name "
            . "FROM acad_homework_submissions s "
            . "INNER JOIN acad_homework_assignments h ON h.tenant_id=s.tenant_id AND h.institution_id=s.institution_id AND h.homework_assignment_id=s.homework_assignment_id "
            . "INNER JOIN stu_students st ON st.tenant_id=s.tenant_id AND st.student_id=s.student_id "
            . "INNER JOIN acad_subjects sub ON sub.tenant_id=h.tenant_id AND sub.institution_id=h.institution_id AND sub.subject_id=h.subject_id "
            . "INNER JOIN acad_academic_offerings o ON o.tenant_id=h.tenant_id AND o.institution_id=h.institution_id AND o.academic_year_id=h.academic_year_id AND o.offering_id=h.offering_id "
            . "WHERE s.tenant_id=? AND s.institution_id=? ORDER BY CASE s.status WHEN 'submitted' THEN 0 WHEN 'returned' THEN 1 ELSE 2 END,s.submitted_at,s.homework_submission_id LIMIT 250",
            [$tenant, $institution]
        );
        $body = '<h1>Homework submissions and grading</h1><p>Review student work, download security-cleared attachments, award marks and provide feedback. Uploaded files remain unavailable until the malware scanner marks them clean.</p>'
            . '<p><a href="/homework?institution_id=' . $institution . '">Back to homework assignments</a></p>'
            . '<table><thead><tr><th>Student</th><th>Assignment</th><th>Submitted</th><th>Work</th><th>Attachments</th><th>Status</th><th>Marks and review</th></tr></thead><tbody>';
        foreach ($submissions as $submission) {
            $id = (int) $submission['homework_submission_id'];
            $studentName = trim((string) $submission['first_name'] . ' ' . (string) ($submission['last_name'] ?? ''));
            $body .= '<tr><td>' . $this->e($studentName) . '<br><small>' . $this->e($submission['student_number']) . '</small></td>'
                . '<td>' . $this->e($submission['title']) . '<br><small>' . $this->e($submission['offering_name']) . ' · ' . $this->e($submission['subject_name']) . ' · Due ' . $this->e($submission['due_date']) . '</small></td>'
                . '<td>' . $this->e($submission['submitted_at']) . '</td>'
                . '<td>' . nl2br($this->e((string) ($submission['submission_text'] ?? '—'))) . '</td><td>';
            $files = $this->rows(
                "SELECT f.submission_file_id,f.original_filename,f.file_size_bytes,r.scan_status FROM acad_homework_submission_files f INNER JOIN sys_file_registry r ON r.tenant_id=f.tenant_id AND r.institution_id=f.institution_id AND r.storage_key=f.storage_key AND r.owner_module='homework' AND r.owner_record_id=f.homework_submission_id WHERE f.tenant_id=? AND f.institution_id=? AND f.homework_submission_id=? ORDER BY f.created_at",
                [$tenant, $institution, $id]
            );
            foreach ($files as $file) {
                $body .= $this->e($file['original_filename']) . ' (' . (int) $file['file_size_bytes'] . ' bytes) ';
                if ($file['scan_status'] === 'clean') {
                    $body .= '<a href="/homework/submissions/download?institution_id=' . $institution . '&submission_id=' . $id . '&file_id=' . (int) $file['submission_file_id'] . '">Download</a>';
                } else {
                    $body .= '<small>Scan: ' . $this->e($file['scan_status']) . '</small>';
                }
                $body .= '<br>';
            }
            if ($files === []) $body .= '—';
            $body .= '</td><td>' . $this->e(ucfirst($submission['status']));
            if ($submission['status'] === 'graded') $body .= '<br><small>' . $this->e((string) $submission['marks_obtained']) . ' / ' . $this->e((string) $submission['max_marks']) . '</small>';
            $body .= '</td><td>';
            if ($submission['status'] !== 'graded') {
                $body .= '<form method="post" action="/homework/grade">' . $this->hidden($context)
                    . '<input type="hidden" name="homework_submission_id" value="' . $id . '">'
                    . '<label>Decision<select name="decision"><option value="graded">Grade</option><option value="returned">Return for revision</option></select></label>'
                    . '<label>Marks obtained<input name="marks_obtained" inputmode="decimal" placeholder="e.g. 18.50"></label>'
                    . '<label>Maximum marks<input name="max_marks" inputmode="decimal" value="100"></label>'
                    . '<label>Feedback<textarea name="feedback" maxlength="5000" rows="3">' . $this->e((string) ($submission['feedback'] ?? '')) . '</textarea></label>'
                    . '<button type="submit">Save review</button></form>';
            } else {
                $body .= $this->e((string) ($submission['feedback'] ?? '—'));
            }
            $body .= '</td></tr>';
        }
        if ($submissions === []) $body .= '<tr><td colspan="7">No student submissions have been received yet.</td></tr>';
        $body .= '</tbody></table>';
        return $this->page($body, $institution, 'Homework submissions');
    }

    public function studentForm(Request $request): Response
    {
        $scope = $this->studentScope($request, false);
        if ($scope instanceof Response) return $scope;
        [$user, $context, $assignment, $enrollment] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $submission = $this->one(
            'SELECT homework_submission_id,submission_text,status,submitted_at,marks_obtained,max_marks,feedback FROM acad_homework_submissions WHERE tenant_id=? AND institution_id=? AND homework_assignment_id=? AND enrollment_id=?',
            [$tenant, $institution, (int) $assignment['homework_assignment_id'], (int) $enrollment['enrollment_id']]
        );
        $body = '<h1>Submit homework</h1><h2>' . $this->e($assignment['title']) . '</h2>'
            . '<p><strong>Subject:</strong> ' . $this->e($assignment['subject_name']) . ' · <strong>Due:</strong> ' . $this->e($assignment['due_date']) . '</p>'
            . '<p>' . nl2br($this->e($assignment['instructions'])) . '</p>';
        if ($submission !== null && $submission['status'] === 'graded') {
            $body .= '<section><h3>Reviewed submission</h3><p>Marks: ' . $this->e((string) $submission['marks_obtained']) . ' / ' . $this->e((string) $submission['max_marks']) . '</p><p>Feedback: ' . nl2br($this->e((string) ($submission['feedback'] ?? '—'))) . '</p></section>';
        } else {
            $body .= '<form method="post" enctype="multipart/form-data" action="/homework/submit">'
                . $this->hidden($context) . '<input type="hidden" name="homework_assignment_id" value="' . (int) $assignment['homework_assignment_id'] . '"><input type="hidden" name="student_id" value="' . (int) $enrollment['student_id'] . '">
                . '<label>Your answer / notes<textarea name="submission_text" maxlength="12000" rows="6">' . $this->e((string) ($submission['submission_text'] ?? '')) . '</textarea></label>'
                . '<label>Attachment (PDF, JPEG, PNG or WEBP; max 10 MB each)<input type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"></label>'
                . '<p>Up to three attachments are allowed. You may update a submission until it is graded; returned work can be resubmitted.</p><button type="submit">Submit homework</button></form>';
        }
        if ($submission !== null) {
            $body .= '<h3>Submission status: ' . $this->e(ucfirst($submission['status'])) . '</h3><p>Last submitted: ' . $this->e($submission['submitted_at']) . '</p>';
            if ($submission['status'] === 'returned') $body .= '<p>Teacher feedback: ' . nl2br($this->e((string) ($submission['feedback'] ?? 'Please revise and resubmit.'))) . '</p>';
            $files = $this->rows(
                "SELECT f.submission_file_id,f.original_filename,r.scan_status FROM acad_homework_submission_files f INNER JOIN sys_file_registry r ON r.tenant_id=f.tenant_id AND r.institution_id=f.institution_id AND r.storage_key=f.storage_key AND r.owner_module='homework' AND r.owner_record_id=f.homework_submission_id WHERE f.tenant_id=? AND f.institution_id=? AND f.homework_submission_id=? ORDER BY f.created_at",
                [$tenant, $institution, (int) $submission['homework_submission_id']]
            );
            foreach ($files as $file) {
                $body .= '<p>' . $this->e($file['original_filename']) . ' — ';
                $body .= $file['scan_status'] === 'clean'
                    ? '<a href="/homework/submissions/download?institution_id=' . $institution . '&submission_id=' . (int) $submission['homework_submission_id'] . '&file_id=' . (int) $file['submission_file_id'] . '">Download</a>'
                    : 'Awaiting security scan';
                $body .= '</p>';
            }
        }
        $body .= '<p><a href="/portal?institution_id=' . $institution . '">Back to student portal</a></p>';
        return $this->page($body, $institution, 'Submit homework');
    }

    public function submit(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid or expired CSRF token.', 419);
        $scope = $this->studentScope($request, true);
        if ($scope instanceof Response) return $scope;
        [$user, $context, $assignment, $enrollment] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $assignmentId = (int) $assignment['homework_assignment_id'];
        $text = $this->input($request, 'submission_text');
        if (mb_strlen($text) > 12000) return Response::html('Submission text must be 12,000 characters or fewer.', 422);
        $upload = $request->file('attachment');
        if ($upload !== null && (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE)) $upload = null;

        $stored = null;
        try {
            $this->db->beginTransaction();
            $existing = $this->one(
                'SELECT homework_submission_id,status FROM acad_homework_submissions WHERE tenant_id=? AND institution_id=? AND homework_assignment_id=? AND enrollment_id=? FOR UPDATE',
                [$tenant, $institution, $assignmentId, (int) $enrollment['enrollment_id']]
            );
            if ($existing !== null && $existing['status'] === 'graded') {
                $this->db->rollBack();
                return Response::html('This homework has already been graded and cannot be changed.', 409);
            }
            $submissionId = (int) ($existing['homework_submission_id'] ?? 0);
            if ($submissionId === 0) {
                $insert = $this->db->prepare(
                    "INSERT INTO acad_homework_submissions (tenant_id,institution_id,homework_assignment_id,enrollment_id,student_id,submission_text,submitted_by_user_id) VALUES (?,?,?,?,?,?,?)"
                );
                $insert->execute([$tenant, $institution, $assignmentId, (int) $enrollment['enrollment_id'], (int) $enrollment['student_id'], $text === '' ? null : $text, $user->userId]);
                $submissionId = (int) $this->db->lastInsertId();
            } else {
                $update = $this->db->prepare(
                    "UPDATE acad_homework_submissions SET submission_text=?,status='submitted',submitted_at=UTC_TIMESTAMP(6),submitted_by_user_id=?,marks_obtained=NULL,max_marks=NULL,feedback=NULL,reviewed_by_user_id=NULL,reviewed_at=NULL WHERE tenant_id=? AND institution_id=? AND homework_submission_id=?"
                );
                $update->execute([$text === '' ? null : $text, $user->userId, $tenant, $institution, $submissionId]);
            }
            $fileCount = (int) $this->db->query(
                'SELECT COUNT(*) FROM acad_homework_submission_files WHERE tenant_id=' . $tenant . ' AND institution_id=' . $institution . ' AND homework_submission_id=' . $submissionId
            )->fetchColumn();
            if ($upload !== null) {
                if ($fileCount >= 3) throw new InvalidArgumentException('A maximum of three attachments is allowed per submission.');
                $stored = $this->storage->store($upload, $tenant, $institution, $assignmentId, $submissionId);
            } elseif ($text === '' && $fileCount === 0) {
                throw new InvalidArgumentException('Enter an answer or attach at least one file before submitting.');
            }
            if ($stored !== null) {
                $registry = $this->db->prepare(
                    "INSERT INTO sys_file_registry (tenant_id,institution_id,storage_key,original_filename,detected_mime_type,file_extension,file_size_bytes,checksum_sha256,owner_module,owner_record_id,uploaded_by_user_id,scan_status) VALUES (?,?,?,?,?,?,?,?, 'homework',?,?, 'pending')"
                );
                $registry->execute([$tenant, $institution, $stored['storage_key'], $stored['original_filename'], $stored['mime_type'], $stored['file_extension'], $stored['file_size_bytes'], $stored['checksum_sha256'], $submissionId, $user->userId]);
                $file = $this->db->prepare(
                    'INSERT INTO acad_homework_submission_files (tenant_id,institution_id,homework_submission_id,storage_key,original_filename,mime_type,file_size_bytes,checksum_sha256,uploaded_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)'
                );
                $file->execute([$tenant, $institution, $submissionId, $stored['storage_key'], $stored['original_filename'], $stored['mime_type'], $stored['file_size_bytes'], $stored['checksum_sha256'], $user->userId]);
            }
            $this->audit($request, $tenant, $institution, $user->userId, 'homework.submission.submitted', $submissionId, ['homework_assignment_id' => $assignmentId, 'attachment_added' => $stored !== null]);
            $this->db->commit();
        } catch (InvalidArgumentException $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($stored !== null) $this->storage->delete($stored['storage_key']);
            return Response::html($this->e($exception->getMessage()), 422);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($stored !== null) $this->storage->delete($stored['storage_key']);
            error_log('Homework submission failed: ' . $exception->getMessage());
            return Response::html('The homework submission could not be saved. Check the attachment type and size, then try again.', 422);
        }
        return Response::redirect('/homework/submit?institution_id=' . $institution . '&homework_assignment_id=' . $assignmentId . '&student_id=' . (int) $enrollment['student_id']);
    }

    public function grade(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid or expired CSRF token.', 419);
        $scope = $this->managerScope($request);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $submissionId = $this->id($request, 'homework_submission_id');
        $decision = $this->input($request, 'decision');
        $feedback = $this->input($request, 'feedback');
        if ($submissionId < 1 || !in_array($decision, ['graded', 'returned'], true) || mb_strlen($feedback) > 5000) {
            return Response::html('Enter a valid review decision and feedback of at most 5,000 characters.', 422);
        }
        $marks = null;
        $maximum = null;
        if ($decision === 'graded') {
            $marksText = $this->input($request, 'marks_obtained');
            $maximumText = $this->input($request, 'max_marks');
            $marks = $this->decimalHundredths($marksText);
            $maximum = $this->decimalHundredths($maximumText);
            if ($marks === null || $maximum === null || $maximum < 1 || $marks > $maximum) {
                return Response::html('Enter valid marks where marks obtained are not greater than a positive maximum.', 422);
            }
        } elseif ($feedback === '') {
            return Response::html('Feedback is required when returning work for revision.', 422);
        }

        $this->db->beginTransaction();
        try {
            $submission = $this->one(
                'SELECT homework_submission_id,status FROM acad_homework_submissions WHERE tenant_id=? AND institution_id=? AND homework_submission_id=? FOR UPDATE',
                [$tenant, $institution, $submissionId]
            );
            if ($submission === null || $submission['status'] === 'graded') {
                $this->db->rollBack();
                return Response::html('Submission not found or already graded.', 409);
            }
            $update = $this->db->prepare(
                'UPDATE acad_homework_submissions SET status=?,marks_obtained=?,max_marks=?,feedback=?,reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND homework_submission_id=?'
            );
            $update->execute([$decision, $marks === null ? null : number_format($marks / 100, 2, '.', ''), $maximum === null ? null : number_format($maximum / 100, 2, '.', ''), $feedback === '' ? null : $feedback, $user->userId, $tenant, $institution, $submissionId]);
            $this->audit($request, $tenant, $institution, $user->userId, 'homework.submission.' . $decision, $submissionId, ['decision' => $decision, 'marks_obtained' => $marks, 'max_marks' => $maximum, 'feedback' => $feedback]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Homework grading failed: ' . $exception->getMessage());
            return Response::html('The homework review could not be saved.', 409);
        }
        return Response::redirect('/homework/submissions?institution_id=' . $institution);
    }

    public function download(Request $request): Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->id($request, 'institution_id');
        $submissionId = $this->id($request, 'submission_id');
        $fileId = $this->id($request, 'file_id');
        if ($institution < 1 || $submissionId < 1 || $fileId < 1) return Response::html('A valid homework attachment is required.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        $authorized = (new AuthorizationService($this->db))->allows($user, 'homework.grade', $context);
        $file = $this->one(
            "SELECT f.storage_key,f.original_filename,f.mime_type,f.checksum_sha256,s.student_id,s.enrollment_id FROM acad_homework_submission_files f INNER JOIN acad_homework_submissions s ON s.tenant_id=f.tenant_id AND s.institution_id=f.institution_id AND s.homework_submission_id=f.homework_submission_id INNER JOIN sys_file_registry r ON r.tenant_id=f.tenant_id AND r.institution_id=f.institution_id AND r.storage_key=f.storage_key AND r.owner_module='homework' AND r.owner_record_id=s.homework_submission_id AND r.scan_status='clean' WHERE f.tenant_id=? AND f.institution_id=? AND f.homework_submission_id=? AND f.submission_file_id=?",
            [$user->tenantId, $institution, $submissionId, $fileId]
        );
        if ($file === null) return Response::html('Attachment not found or not security-cleared.', 404);
        if (!$authorized) {
            $link = $this->one(
                "SELECT 1 FROM portal_account_links l INNER JOIN stu_student_enrollments e ON e.tenant_id=l.tenant_id AND e.institution_id=l.institution_id AND e.student_id=l.student_id AND e.enrollment_id=? AND e.status='active' WHERE l.tenant_id=? AND l.institution_id=? AND l.user_id=? AND l.student_id=? AND l.status='active' LIMIT 1",
                [(int) $file['enrollment_id'], $user->tenantId, $institution, $user->userId, (int) $file['student_id']]
            );
            if ($link === null) return Response::html('You are not authorized to download this attachment.', 403);
        }
        $path = $this->storage->resolve((string) $file['storage_key']);
        if ($path === null || !is_readable($path)) return Response::html('Attachment not found.', 404);
        $actual = hash_file('sha256', $path);
        if (!is_string($actual) || !hash_equals((string) $file['checksum_sha256'], $actual)) return Response::html('Attachment integrity verification failed.', 409);
        $content = file_get_contents($path);
        if (!is_string($content)) return Response::html('Attachment could not be read.', 500);
        return Response::download($content, (string) $file['original_filename'], (string) $file['mime_type']);
    }

    /** @return array{0:mixed,1:TenantContext}|Response */
    private function managerScope(Request $request): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        if (!$this->csrf($request) && $request->method() === 'POST') return Response::html('Invalid or expired CSRF token.', 419);
        $institution = $this->id($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, 'homework.grade', $context)) return Response::html('You do not have permission to review homework.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    /** @return array{0:mixed,1:TenantContext,2:array,3:array}|Response */
    private function studentScope(Request $request, bool $post): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        if ($post && !$this->csrf($request)) return Response::html('Invalid or expired CSRF token.', 419);
        $institution = $this->id($request, 'institution_id');
        $assignmentId = $this->id($request, 'homework_assignment_id');
        $studentId = $this->id($request, 'student_id');
        if ($institution < 1 || $assignmentId < 1 || $studentId < 1) return Response::html('Choose an institution, student and homework assignment.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        $assignment = $this->one(
            "SELECT h.homework_assignment_id,h.academic_year_id,h.offering_id,h.title,h.instructions,h.assigned_date,h.due_date,s.subject_name FROM acad_homework_assignments h INNER JOIN acad_subjects s ON s.tenant_id=h.tenant_id AND s.institution_id=h.institution_id AND s.subject_id=h.subject_id WHERE h.tenant_id=? AND h.institution_id=? AND h.homework_assignment_id=? AND h.status='published' AND h.assigned_date<=CURRENT_DATE()",
            [$user->tenantId, $institution, $assignmentId]
        );
        if ($assignment === null) return Response::html('Published homework assignment not found.', 404);
        $enrollment = $this->one(
            "SELECT e.enrollment_id,e.student_id FROM portal_account_links l INNER JOIN stu_student_enrollments e ON e.tenant_id=l.tenant_id AND e.institution_id=l.institution_id AND e.student_id=l.student_id AND e.status='active' WHERE l.tenant_id=? AND l.institution_id=? AND l.user_id=? AND l.student_id=? AND l.status='active' AND e.academic_year_id=? AND e.offering_id=? AND EXISTS (SELECT 1 FROM stu_students s WHERE s.tenant_id=l.tenant_id AND s.student_id=l.student_id AND s.deleted_at IS NULL) ORDER BY e.enrollment_id DESC LIMIT 1",
            [$user->tenantId, $institution, $user->userId, $studentId, (int) $assignment['academic_year_id'], (int) $assignment['offering_id']]
        );
        if ($enrollment === null) return Response::html('This homework is not assigned to a student linked to your active portal account.', 403);
        return [$user, $context, $assignment, $enrollment];
    }

    private function audit(Request $request, int $tenant, int $institution, int $userId, string $event, int $submissionId, array $after): void
    {
        $ip = $request->server('REMOTE_ADDR');
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) $ip = null;
        $agent = $request->header('user-agent');
        if ($agent !== null) $agent = mb_substr($agent, 0, 500);
        $statement = $this->db->prepare(
            'INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)'
        );
        $statement->execute([$tenant, $institution, $userId, $event, 'academics', 'homework_submission', (string) $submissionId, $ip, $agent, json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    private function rows(string $sql, array $params): array
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function one(string $sql, array $params): ?array
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function page(string $body, int $institution, string $title): Response
    {
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $this->e($title) . '</title></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/homework?institution_id=' . $institution . '">Homework</a> · <a href="/portal?institution_id=' . $institution . '">Student portal</a></nav>' . $body . '</main></body></html>');
    }

    private function csrf(Request $request): bool
    {
        $token = $request->input('_csrf');
        return is_string($token) && CsrfTokenManager::isValid($token);
    }

    private function id(Request $request, string $key): int
    {
        $value = $request->input($key, 0);
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function decimalHundredths(string $value): ?int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,5})(?:\\.([0-9]{1,2}))?$/D', trim($value), $matches)) return null;
        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
