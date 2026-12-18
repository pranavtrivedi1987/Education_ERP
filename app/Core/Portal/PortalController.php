<?php

declare(strict_types=1);

namespace EducationERP\Core\Portal;

use EducationERP\Core\Accounting\AccountingPolicy;

use EducationERP\Core\Auth\AuthenticatedUser;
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

final class PortalController
{
    public function __construct(private readonly PDO $db) {}

    public function home(Request $request): Response
    {
        $scope=$this->scope($request);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $links=$this->rows(
            "SELECT l.portal_account_link_id,l.link_type,s.student_id,s.student_number,s.first_name,s.middle_name,s.last_name,s.status AS student_status,
                    e.enrollment_id,e.academic_year_id,e.offering_id,e.enrollment_number,e.status AS enrollment_status,o.offering_name,y.year_name
             FROM portal_account_links l
             INNER JOIN stu_students s ON s.tenant_id=l.tenant_id AND s.student_id=l.student_id
             LEFT JOIN stu_student_enrollments e ON e.tenant_id=l.tenant_id AND e.institution_id=l.institution_id AND e.student_id=l.student_id AND e.status='active'
             LEFT JOIN acad_academic_offerings o ON o.tenant_id=e.tenant_id AND o.institution_id=e.institution_id AND o.academic_year_id=e.academic_year_id AND o.offering_id=e.offering_id
             LEFT JOIN acad_academic_years y ON y.tenant_id=e.tenant_id AND y.institution_id=e.institution_id AND y.academic_year_id=e.academic_year_id
             WHERE l.tenant_id=? AND l.institution_id=? AND l.user_id=? AND l.status='active' AND s.deleted_at IS NULL AND EXISTS (SELECT 1 FROM stu_student_enrollments active_e WHERE active_e.tenant_id=l.tenant_id AND active_e.institution_id=l.institution_id AND active_e.student_id=l.student_id AND active_e.status='active')
             ORDER BY s.first_name,s.last_name,s.student_number",
            [$tenant,$institution,$user->userId]
        );
        $announcements=$this->rows("SELECT announcement_id,title,body,priority,published_at,expires_at FROM sys_announcements WHERE tenant_id=? AND institution_id=? AND status='published' AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP(6)) ORDER BY CASE priority WHEN 'urgent' THEN 0 WHEN 'important' THEN 1 ELSE 2 END,published_at DESC,announcement_id DESC LIMIT 20",[$tenant,$institution]);
        $inbox=$this->one("SELECT COUNT(*) AS total,SUM(status<>'read') AS unread FROM sys_notifications WHERE tenant_id=? AND institution_id=? AND user_id=?",[$tenant,$institution,$user->userId]);
        $body='<h1>Student &amp; parent portal</h1><p>Read-only access to linked student information.</p>';
        $body.='<section><h2>School updates</h2><p><a href="/notifications?institution_id='.$institution.'">Notification inbox ('.(int)($inbox['unread']??0).' unread)</a></p>';
        if($announcements===[]) $body.='<p>No current school announcements.</p>';
        foreach($announcements as $announcement) {
            $priority=ucfirst($announcement['priority']);
            $body.='<article><h3>'.$this->e($announcement['title']).' <small>('.$this->e($priority).')</small></h3><p>'.nl2br($this->e($announcement['body'])).'</p><small>Published: '.$this->e((string)$announcement['published_at']);
            if($announcement['expires_at']!==null) $body.=' · Expires: '.$this->e((string)$announcement['expires_at']);
            $body.='</small></article>';
        }
        $body.='</section>';
        if($links===[]) $body.='<p>No student profile is linked to this account at this institution. Contact the institution office to request access.</p>';
        foreach($links as $link) {
            $studentId=(int)$link['student_id']; $enrollmentId=(int)($link['enrollment_id']??0);
            $name=trim($link['first_name'].' '.($link['middle_name']??'').' '.($link['last_name']??''));
            $body.='<section><h2>'.$this->e($name).'</h2><p><strong>'.$this->e($link['student_number']).'</strong> · '.$this->e(ucfirst($link['link_type']).' account')
                .' · Student status: '.$this->e($link['student_status']).'</p>';
            if($enrollmentId>0) {
                $attendance=$this->one("SELECT COUNT(*) AS total, SUM(a.attendance_status IN ('present','late')) AS attended FROM att_student_attendance a INNER JOIN att_attendance_sessions x ON x.tenant_id=a.tenant_id AND x.institution_id=a.institution_id AND x.attendance_session_id=a.attendance_session_id WHERE a.tenant_id=? AND a.institution_id=? AND a.enrollment_id=? AND x.academic_year_id=? AND x.offering_id=? AND x.status='finalized'",[$tenant,$institution,$enrollmentId,(int)$link['academic_year_id'],(int)$link['offering_id']]);
                $total=(int)($attendance['total']??0); $attended=(int)($attendance['attended']??0);
                $percent=$total>0?number_format(($attended/$total)*100,1).'%':'—';
                $body.='<p>Current class/offering: '.$this->e((string)$link['offering_name']).' · Academic year: '.$this->e((string)$link['year_name'])
                    .' · Attendance: '.$attended.'/'.$total.' ('.$percent.')</p>';
                $leaveRequests=$this->rows("SELECT absence_type,start_date,end_date,reason,status,decision_note,created_at FROM stu_student_leave_requests WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND student_id=? ORDER BY created_at DESC,student_leave_request_id DESC LIMIT 20",[$tenant,$institution,$enrollmentId,$studentId]);
                $body.='<h3>Leave and absence requests</h3><form method="post" action="/portal/leave/request"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'"><input type="hidden" name="enrollment_id" value="'.$enrollmentId.'"><label>Reason type<select name="absence_type" required><option value="illness">Illness / medical</option><option value="family">Family reason</option><option value="personal">Personal</option><option value="other">Other</option></select></label><label>From date<input type="date" name="start_date" required></label><label>To date<input type="date" name="end_date" required></label><label>Details<textarea name="reason" maxlength="1000" rows="3" required></textarea></label><button type="submit">Submit absence request</button></form>';
                $body.='<table><tr><th>Type</th><th>Dates</th><th>Reason</th><th>Status</th><th>Decision note</th></tr>';
                foreach($leaveRequests as $leave)$body.='<tr><td>'.$this->e(ucfirst($leave['absence_type'])).'</td><td>'.$this->e($leave['start_date']).' to '.$this->e($leave['end_date']).'</td><td>'.$this->e($leave['reason']).'</td><td>'.$this->e(ucfirst($leave['status'])).'</td><td>'.$this->e((string)($leave['decision_note']??'—')).'</td></tr>';
                if($leaveRequests===[])$body.='<tr><td colspan="5">No absence requests have been submitted for this enrollment.</td></tr>';
                $body.='</table>';
                $attendanceHistory=$this->rows("SELECT x.attendance_date,x.session_label,a.attendance_status,a.note FROM att_student_attendance a INNER JOIN att_attendance_sessions x ON x.tenant_id=a.tenant_id AND x.institution_id=a.institution_id AND x.attendance_session_id=a.attendance_session_id WHERE a.tenant_id=? AND a.institution_id=? AND a.enrollment_id=? AND a.student_id=? AND x.academic_year_id=? AND x.offering_id=? AND x.status='finalized' ORDER BY x.attendance_date DESC,x.attendance_session_id DESC LIMIT 20",[$tenant,$institution,$enrollmentId,$studentId,(int)$link['academic_year_id'],(int)$link['offering_id']]);
                $body.='<h3>Recent attendance history</h3><table><tr><th>Date</th><th>Session</th><th>Status</th><th>Teacher note</th></tr>';
                foreach($attendanceHistory as $record) {
                    $body.='<tr><td>'.$this->e($record['attendance_date']).'</td><td>'.$this->e($record['session_label']).'</td><td>'.$this->e(ucfirst($record['attendance_status'])).'</td><td>'.$this->e((string)($record['note']??'—')).'</td></tr>';
                }
                if($attendanceHistory===[]) $body.='<tr><td colspan="4">No finalized attendance records are available.</td></tr>';
                $body.='</table>';
                $feeRows=$this->rows("SELECT d.demand_number,d.demand_date,d.due_date,d.currency_code,d.net_amount,d.status,
                    COALESCE(SUM(CASE WHEN p.payment_id IS NOT NULL THEN pa.allocated_amount ELSE 0 END),0) AS paid_amount,
                    GROUP_CONCAT(DISTINCT CASE WHEN p.payment_id IS NOT NULL THEN r.receipt_number END ORDER BY r.issued_at SEPARATOR ', ') AS receipt_numbers
                    FROM fin_fee_demands d
                    LEFT JOIN fin_payment_allocations pa ON pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id
                    LEFT JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id AND p.status='posted'
                    LEFT JOIN fin_receipts r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payment_id=p.payment_id AND r.status='issued'
                    WHERE d.tenant_id=? AND d.institution_id=? AND d.enrollment_id=?
                    GROUP BY d.fee_demand_id,d.demand_number,d.demand_date,d.due_date,d.currency_code,d.net_amount,d.status
                    ORDER BY d.demand_date DESC,d.fee_demand_id DESC LIMIT 100",[$tenant,$institution,$enrollmentId]);
                $body.='<h3>Fee demands and payment history</h3><table><tr><th>Demand</th><th>Date</th><th>Due date</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Status</th><th>Receipts</th></tr>';
                $feeBalanceCents=0;
                foreach($feeRows as $fee) {
                    $amountCents=AccountingPolicy::signedAmountToCents((string)$fee['net_amount']);
                    $paidCents=AccountingPolicy::signedAmountToCents((string)$fee['paid_amount']);
                    $outstandingCents=max(0,$amountCents-$paidCents);
                    $feeBalanceCents+=$outstandingCents;
                    $currency=$this->e($fee['currency_code']);
                    $body.='<tr><td>'.$this->e($fee['demand_number']).'</td><td>'.$this->e($fee['demand_date']).'</td><td>'.$this->e((string)($fee['due_date']??'—')).'</td><td>'.$currency.' '.$this->e(AccountingPolicy::formatCents($amountCents)).'</td><td>'.$currency.' '.$this->e(AccountingPolicy::formatCents($paidCents)).'</td><td>'.$currency.' '.$this->e(AccountingPolicy::formatCents($outstandingCents)).'</td><td>'.$this->e(ucfirst($fee['status'])).'</td><td>'.$this->e((string)($fee['receipt_numbers']??'—')).'</td></tr>';
                }
                if($feeRows===[]) $body.='<tr><td colspan="8">No fee demands are available.</td></tr>';
                $body.='</table>';
                if($feeRows!==[]) $body.='<p><strong>Total outstanding:</strong> '.$this->e($feeRows[0]['currency_code']).' '.$this->e(AccountingPolicy::formatCents($feeBalanceCents)).'</p>';
                $transport=$this->one("SELECT a.allocation_id,a.trip_type,a.start_date,a.end_date,a.pickup_authorized_name,r.route_code,r.route_name,st.stop_name,st.stop_sequence,st.pickup_time,st.dropoff_time,v.registration_number FROM trn_student_allocations a INNER JOIN trn_routes r ON r.tenant_id=a.tenant_id AND r.institution_id=a.institution_id AND r.route_id=a.route_id INNER JOIN trn_route_stops st ON st.tenant_id=a.tenant_id AND st.institution_id=a.institution_id AND st.route_id=a.route_id AND st.route_stop_id=a.route_stop_id LEFT JOIN trn_vehicles v ON v.tenant_id=a.tenant_id AND v.institution_id=a.institution_id AND v.vehicle_id=a.vehicle_id WHERE a.tenant_id=? AND a.institution_id=? AND a.enrollment_id=? AND a.student_id=? AND a.status='active' AND a.start_date<=CURRENT_DATE() AND (a.end_date IS NULL OR a.end_date>=CURRENT_DATE()) LIMIT 1",[$tenant,$institution,$enrollmentId,$studentId]);
                $body.='<h3>Current transport allocation</h3>';
                if($transport===null) {
                    $body.='<p>No active transport allocation is recorded for this enrollment.</p>';
                } else {
                    $trip=['both'=>'Pickup and drop-off','pickup_only'=>'Pickup only','dropoff_only'=>'Drop-off only'][$transport['trip_type']]??$transport['trip_type'];
                    $body.='<table><tr><th>Route</th><th>Stop</th><th>Trip</th><th>Pickup</th><th>Drop-off</th><th>Vehicle</th><th>Valid dates</th></tr><tr><td>'.$this->e($transport['route_code'].' — '.$transport['route_name']).'</td><td>'.$this->e('#'.$transport['stop_sequence'].' — '.$transport['stop_name']).'</td><td>'.$this->e($trip).'</td><td>'.$this->e($transport['pickup_time']!==null?substr($transport['pickup_time'],0,5):'—').'</td><td>'.$this->e($transport['dropoff_time']!==null?substr($transport['dropoff_time'],0,5):'—').'</td><td>'.$this->e((string)($transport['registration_number']??'—')).'</td><td>'.$this->e($transport['start_date'].' – '.($transport['end_date']??'Open')).'</td></tr></table>';
                    if($transport['pickup_authorized_name']!==null&&$transport['pickup_authorized_name']!=='') $body.='<p>Pickup authorised person: '.$this->e($transport['pickup_authorized_name']).'</p>';
                    $transportFees=$this->rows("SELECT d.demand_number,d.period_start,d.period_end,d.demand_date,d.due_date,d.amount,d.currency_code,d.status,COALESCE(SUM(CASE WHEN p.payment_id IS NOT NULL THEN pa.allocated_amount ELSE 0 END),0) AS paid_amount FROM trn_transport_fee_demands d LEFT JOIN trn_transport_fee_payment_allocations pa ON pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id LEFT JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id AND p.status='posted' WHERE d.tenant_id=? AND d.institution_id=? AND d.allocation_id=? AND d.status<>'cancelled' GROUP BY d.fee_demand_id,d.demand_number,d.period_start,d.period_end,d.demand_date,d.due_date,d.amount,d.currency_code,d.status ORDER BY d.due_date DESC,d.fee_demand_id DESC LIMIT 50",[$tenant,$institution,(int)$transport['allocation_id']]);
                    $body.='<h3>Transport fee demands</h3><table><tr><th>Demand</th><th>Period</th><th>Due date</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Status</th></tr>';
                    foreach($transportFees as $fee) {
                        $amountCents=AccountingPolicy::signedAmountToCents((string)$fee['amount']);
                        $paidCents=AccountingPolicy::signedAmountToCents((string)$fee['paid_amount']);
                        $balanceCents=max(0,$amountCents-$paidCents);
                        $currency=$this->e($fee['currency_code']);
                        $body.='<tr><td>'.$this->e($fee['demand_number']).'</td><td>'.$this->e($fee['period_start'].' – '.$fee['period_end']).'</td><td>'.$this->e($fee['due_date']).'</td><td>'.$currency.' '.$this->e(AccountingPolicy::formatCents($amountCents)).'</td><td>'.$currency.' '.$this->e(AccountingPolicy::formatCents($paidCents)).'</td><td>'.$currency.' '.$this->e(AccountingPolicy::formatCents($balanceCents)).'</td><td>'.$this->e(ucfirst($fee['status'])).'</td></tr>';
                    }
                    if($transportFees===[]) $body.='<tr><td colspan="7">No transport fee demands are available.</td></tr>';
                    $body.='</table>';
                }
                $slots=$this->rows("SELECT weekday,period_number,start_time,end_time,room_label FROM acad_timetable_entries WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND status='active' ORDER BY weekday,period_number",[$tenant,$institution,(int)$link['academic_year_id'],(int)$link['offering_id']]);
                if($slots!==[]) {
                    $days=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
                    $body.='<h3>Weekly timetable</h3><table><tr><th>Day</th><th>Period</th><th>Time</th><th>Room</th></tr>';
                    foreach($slots as $slot) $body.='<tr><td>'.$days[(int)$slot['weekday']].'</td><td>'.(int)$slot['period_number'].'</td><td>'.$this->e(substr($slot['start_time'],0,5).'–'.substr($slot['end_time'],0,5)).'</td><td>'.$this->e((string)($slot['room_label']??'—')).'</td></tr>';
                    $body.='</table>';
                }
                $results=$this->rows("SELECT a.exam_name,sub.exam_date,s.subject_name,r.result_status,r.marks_obtained,sub.maximum_marks,sub.passing_marks,r.remarks FROM exam_student_results r INNER JOIN exam_assessment_subjects sub ON sub.tenant_id=r.tenant_id AND sub.institution_id=r.institution_id AND sub.academic_year_id=r.academic_year_id AND sub.offering_id=r.offering_id AND sub.exam_assessment_subject_id=r.exam_assessment_subject_id INNER JOIN exam_assessments a ON a.tenant_id=sub.tenant_id AND a.institution_id=sub.institution_id AND a.academic_year_id=sub.academic_year_id AND a.offering_id=sub.offering_id AND a.exam_assessment_id=sub.exam_assessment_id INNER JOIN acad_subjects s ON s.tenant_id=sub.tenant_id AND s.institution_id=sub.institution_id AND s.subject_id=sub.subject_id WHERE r.tenant_id=? AND r.institution_id=? AND r.enrollment_id=? AND a.status='published' ORDER BY sub.exam_date DESC,a.exam_name,s.subject_name",[$tenant,$institution,$enrollmentId]);
                $body.='<h3>Published examination results</h3><table><tr><th>Examination</th><th>Date</th><th>Subject</th><th>Result</th><th>Marks</th><th>Passing marks</th><th>Outcome</th><th>Teacher remarks</th></tr>';
                foreach($results as $result) {
                    $present=$result['result_status']==='present'&&$result['marks_obtained']!==null;
                    $marks=$present?number_format((float)$result['marks_obtained'],2).' / '.number_format((float)$result['maximum_marks'],2):ucfirst($result['result_status']);
                    $passing=$result['passing_marks']!==null?number_format((float)$result['passing_marks'],2):'—';
                    $outcome=$present&&$result['passing_marks']!==null?((float)$result['marks_obtained']>=(float)$result['passing_marks']?'Pass':'Below passing marks'):'—';
                    $body.='<tr><td>'.$this->e($result['exam_name']).'</td><td>'.$this->e($result['exam_date']).'</td><td>'.$this->e($result['subject_name']).'</td><td>'.$this->e(ucfirst($result['result_status'])).'</td><td>'.$this->e($marks).'</td><td>'.$this->e($passing).'</td><td>'.$this->e($outcome).'</td><td>'.$this->e((string)($result['remarks']??'—')).'</td></tr>';
                }
                if($results===[]) $body.='<tr><td colspan="8">No published results are available.</td></tr>';
                $body.='</table>';
                $certificates=$this->rows("SELECT certificate_number,certificate_type,purpose,issue_date,revoked_at FROM stu_student_certificates WHERE tenant_id=? AND institution_id=? AND student_id=? AND enrollment_id=? ORDER BY issue_date DESC,certificate_id DESC",[$tenant,$institution,$studentId,$enrollmentId]);
                $body.='<h3>Issued certificates</h3><table><tr><th>Certificate number</th><th>Type</th><th>Purpose</th><th>Issue date</th><th>Status</th></tr>';
                foreach($certificates as $certificate) {
                    $type=ucfirst(str_replace('_',' ',$certificate['certificate_type']));
                    $status=$certificate['revoked_at']===null?'Valid':'Revoked';
                    $body.='<tr><td>'.$this->e($certificate['certificate_number']).'</td><td>'.$this->e($type).'</td><td>'.$this->e($certificate['purpose']).'</td><td>'.$this->e($certificate['issue_date']).'</td><td>'.$this->e($status).'</td></tr>';
                }
                if($certificates===[]) $body.='<tr><td colspan="5">No certificates have been issued for this enrollment.</td></tr>';
                $body.='</table>';
                $homework=$this->rows("SELECT h.homework_assignment_id,h.title,h.instructions,h.assigned_date,h.due_date,s.subject_name,hs.status AS submission_status FROM acad_homework_assignments h INNER JOIN acad_subjects s ON s.tenant_id=h.tenant_id AND s.institution_id=h.institution_id AND s.subject_id=h.subject_id LEFT JOIN acad_homework_submissions hs ON hs.tenant_id=h.tenant_id AND hs.institution_id=h.institution_id AND hs.homework_assignment_id=h.homework_assignment_id AND hs.enrollment_id=? AND hs.student_id=? WHERE h.tenant_id=? AND h.institution_id=? AND h.academic_year_id=? AND h.offering_id=? AND h.status='published' AND h.assigned_date<=CURRENT_DATE() ORDER BY h.due_date ASC,h.homework_assignment_id DESC LIMIT 100",[$enrollmentId,$studentId,$tenant,$institution,(int)$link['academic_year_id'],(int)$link['offering_id']]);
                $body.='<h3>Homework and assignments</h3><table><tr><th>Subject</th><th>Assignment</th><th>Instructions</th><th>Assigned</th><th>Due date</th><th>Submission</th></tr>';
                foreach($homework as $assignment) {
                    $submissionStatus=ucfirst((string)($assignment['submission_status']??'Not submitted'));
                    $submitUrl='/homework/submit?institution_id='.$institution.'&homework_assignment_id='.(int)$assignment['homework_assignment_id'].'&student_id='.$studentId;
                    $action=($assignment['submission_status']??null)==='graded'?'View review':'Submit / update';
                    $body.='<tr><td>'.$this->e($assignment['subject_name']).'</td><td>'.$this->e($assignment['title']).'</td><td>'.nl2br($this->e($assignment['instructions'])).'</td><td>'.$this->e($assignment['assigned_date']).'</td><td>'.$this->e($assignment['due_date']).'</td><td>'.$this->e($submissionStatus).' · <a href="'.$this->e($submitUrl).'">'.$action.'</a></td></tr>';
                }
                if($homework===[]) $body.='<tr><td colspan="6">No published homework is available for this enrollment.</td></tr>';
                $body.='</table>';
            } else $body.='<p>No active enrollment is recorded for this student at this institution.</p>';
            $body.='</section>';
        }
        return Response::html($this->page($body,$institution));
    }

    public function links(Request $request): Response
    {
        $scope=$this->scope($request,'portal.links.manage');
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $students=$this->rows("SELECT DISTINCT s.student_id,s.student_number,s.first_name,s.last_name FROM stu_students s INNER JOIN stu_student_enrollments e ON e.tenant_id=s.tenant_id AND e.student_id=s.student_id WHERE s.tenant_id=? AND e.institution_id=? AND e.status='active' AND s.deleted_at IS NULL ORDER BY s.first_name,s.last_name,s.student_number",[$tenant,$institution]);
        $users=$this->rows("SELECT u.user_id,u.username,u.first_name,u.last_name,u.email FROM auth_user_institutions ui INNER JOIN auth_users u ON u.tenant_id=ui.tenant_id AND u.user_id=ui.user_id WHERE ui.tenant_id=? AND ui.institution_id=? AND ui.status='active' AND u.status='active' AND u.deleted_at IS NULL ORDER BY u.first_name,u.last_name,u.username",[$tenant,$institution]);
        $guardians=$this->rows("SELECT DISTINCT g.guardian_id,g.first_name,g.last_name,s.student_number FROM stu_student_guardians sg INNER JOIN stu_guardians g ON g.tenant_id=sg.tenant_id AND g.guardian_id=sg.guardian_id INNER JOIN stu_students s ON s.tenant_id=sg.tenant_id AND s.student_id=sg.student_id INNER JOIN stu_student_enrollments e ON e.tenant_id=s.tenant_id AND e.student_id=s.student_id WHERE sg.tenant_id=? AND e.institution_id=? AND e.status='active' ORDER BY g.first_name,g.last_name,s.student_number",[$tenant,$institution]);
        $links=$this->rows("SELECT l.portal_account_link_id,l.link_type,l.status,u.username,s.student_number,s.first_name,s.last_name,g.first_name AS guardian_first,g.last_name AS guardian_last FROM portal_account_links l INNER JOIN auth_users u ON u.tenant_id=l.tenant_id AND u.user_id=l.user_id INNER JOIN stu_students s ON s.tenant_id=l.tenant_id AND s.student_id=l.student_id LEFT JOIN stu_guardians g ON g.tenant_id=l.tenant_id AND g.guardian_id=l.guardian_id WHERE l.tenant_id=? AND l.institution_id=? ORDER BY l.status,l.created_at DESC",[$tenant,$institution]);
        $body='<h1>Portal account links</h1><p>Only explicitly linked accounts can view student information. Link an existing active user to a student or one of that student’s guardians.</p><form method="post" action="/admin/portal-links/create">'.$this->csrf($institution)
            .'<div class="grid"><label>Account<select name="user_id" required><option value="">Select account</option>';
        foreach($users as $u) $body.='<option value="'.(int)$u['user_id'].'">'.$this->e($u['username'].' — '.trim($u['first_name'].' '.($u['last_name']??'')).' '.($u['email']??'')).'</option>';
        $body.='</select></label><label>Student<select name="student_id" required><option value="">Select student</option>';
        foreach($students as $s) $body.='<option value="'.(int)$s['student_id'].'">'.$this->e($s['student_number'].' — '.trim($s['first_name'].' '.($s['last_name']??''))).'</option>';
        $body.='</select></label><label>Account type<select name="link_type"><option value="student">Student</option><option value="guardian">Parent / guardian</option></select></label><label>Guardian<select name="guardian_id"><option value="">Select guardian</option>';
        foreach($guardians as $g) $body.='<option value="'.(int)$g['guardian_id'].'">'.$this->e(trim($g['first_name'].' '.($g['last_name']??'')).' — '.$g['student_number']).'</option>';
        $body.='</select></label></div><button>Create link</button></form><h2>Existing links</h2><table><tr><th>Account</th><th>Student</th><th>Type</th><th>Guardian</th><th>Status</th><th>Action</th></tr>';
        foreach($links as $link) {
            $body.='<tr><td>'.$this->e($link['username']).'</td><td>'.$this->e($link['student_number'].' — '.trim($link['first_name'].' '.($link['last_name']??''))).'</td><td>'.$this->e($link['link_type']).'</td><td>'.$this->e(trim(($link['guardian_first']??'').' '.($link['guardian_last']??''))).'</td><td>'.$this->e($link['status']).'</td><td>';
            if($link['status']==='active') $body.='<form method="post" action="/admin/portal-links/revoke">'.$this->csrf($institution).'<input type="hidden" name="portal_account_link_id" value="'.(int)$link['portal_account_link_id'].'"><button>Revoke</button></form>';
            else $body.='—';
            $body.='</td></tr>';
        }
        if($links===[]) $body.='<tr><td colspan="6">No portal accounts linked yet.</td></tr>';
        $body.='</table><p><a href="/portal?institution_id='.$institution.'">Open portal</a></p>';
        return Response::html($this->page($body,$institution));
    }

    public function createLink(Request $request): Response
    {
        $scope=$this->scope($request,'portal.links.manage',true);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $userId=$this->id($request,'user_id'); $studentId=$this->id($request,'student_id'); $guardianId=$this->id($request,'guardian_id');
        $type=$this->input($request,'link_type');
        if($userId<1||$studentId<1||!in_array($type,['student','guardian'],true)||($type==='guardian'&&$guardianId<1)||($type==='student'&&$guardianId!==0)) return Response::html('Enter a valid account, student, and matching account type.',422);
        $account=$this->one("SELECT u.user_id FROM auth_users u INNER JOIN auth_user_institutions ui ON ui.tenant_id=u.tenant_id AND ui.user_id=u.user_id WHERE u.tenant_id=? AND u.user_id=? AND ui.institution_id=? AND ui.status='active' AND u.status='active' AND u.deleted_at IS NULL",[$tenant,$userId,$institution]);
        if(!$account) return Response::html('The selected account is not an active member of this institution.',422);
        $enrolled=$this->one("SELECT student_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND student_id=? AND status='active' LIMIT 1",[$tenant,$institution,$studentId]);
        if(!$enrolled) return Response::html('The selected student has no active enrollment at this institution.',422);
        if($type==='guardian'&&!$this->one("SELECT guardian_id FROM stu_student_guardians WHERE tenant_id=? AND student_id=? AND guardian_id=?",[$tenant,$studentId,$guardianId])) return Response::html('The selected guardian is not linked to this student.',422);
        try {
            $q=$this->db->prepare("INSERT INTO portal_account_links (tenant_id,institution_id,user_id,student_id,link_type,guardian_id,created_by_user_id) VALUES (?,?,?,?,?,?,?)");
            $q->execute([$tenant,$institution,$userId,$studentId,$type,$type==='guardian'?$guardianId:null,$user->userId]);
        } catch(Throwable $exception) {
            return Response::html('Portal account link was not created. This account may already be linked to this student.',409);
        }
        return Response::redirect('/admin/portal-links?institution_id='.$institution);
    }

    public function revokeLink(Request $request): Response
    {
        $scope=$this->scope($request,'portal.links.manage',true);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $institution=(int)$context->institutionId; $tenant=$user->tenantId;
        $linkId=$this->id($request,'portal_account_link_id');
        if($linkId<1) return Response::html('A valid portal link is required.',422);
        $q=$this->db->prepare("UPDATE portal_account_links SET status='revoked',revoked_at=CURRENT_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND portal_account_link_id=? AND status='active'");
        $q->execute([$tenant,$institution,$linkId]);
        if($q->rowCount()!==1) return Response::html('Active portal link not found.',404);
        return Response::redirect('/admin/portal-links?institution_id='.$institution);
    }

    private function scope(Request $request,?string $permission=null,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user) return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'_csrf'))) return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');
        if($institution<1) return Response::html('Choose an institution first.',400);
        try {
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if($permission!==null&&!(new AuthorizationService($this->db))->allows($user,$permission,$context)) return Response::html('You do not have permission to manage portal links.',403);
        } catch(AuthorizationException) { return Response::html('You are not authorized for this institution.',403); }
        return [$user,$context];
    }
    private function rows(string $sql,array $params):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function csrf(int $institution):string{return '<input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'">';}
    private function page(string $body,int $institution):string{return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Student &amp; parent portal</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}section{border:1px solid #dbe2ea;border-radius:10px;padding:1rem;margin:1rem 0}label{display:flex;flex-direction:column;gap:.35rem}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.6rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/portal?institution_id='.$institution.'">My portal</a> · <a href="/admin/portal-links?institution_id='.$institution.'">Portal account links</a> · <a href="/students?institution_id='.$institution.'">Students</a></nav>'.$body.'</main></body></html>';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
