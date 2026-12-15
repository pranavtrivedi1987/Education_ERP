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
use EducationERP\Core\Security\SessionManager;
use PDO;
use Throwable;

final class InquiryController
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.inquiry.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $this->seedDefaults($tenant, $institution);

        $years = $this->options('acad_academic_years', 'academic_year_id', 'year_name', $tenant, $institution, ' AND deleted_at IS NULL');
        $classes = $this->options('acad_classes', 'class_id', 'class_name', $tenant, $institution, " AND status='active'");
        $programs = $this->options('acad_programs', 'program_id', 'program_name', $tenant, $institution, " AND status='active'");
        $mediums = $this->options('acad_mediums', 'medium_id', 'medium_name', $tenant, $institution, " AND status='active'");
        $streams = $this->options('acad_streams', 'stream_id', 'stream_name', $tenant, $institution, " AND status='active'");
        $sources = $this->rows('SELECT source_id AS id,source_name AS label FROM adm_inquiry_sources WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY sort_order,source_name', [$tenant,$institution]);
        $stages = $this->rows('SELECT stage_id AS id,stage_name AS label FROM adm_workflow_stages WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY sequence_no', [$tenant,$institution]);
        $statuses = $this->rows('SELECT business_status_id AS id,status_name AS label FROM adm_business_statuses WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY sort_order,status_name', [$tenant,$institution]);

        $body = '<h1>Admission inquiries</h1><p>Capture family inquiries and prospective students, then track process stages separately from business outcomes.</p>';
        if ($this->allows($user, $context, 'admission.inquiry.create')) {
            $body .= '<section><h2>New inquiry</h2><form method="post" action="/admissions/inquiries/create">' . $this->hidden($context)
                . '<div class="grid"><label>Academic year<select name="academic_year_id"><option value="">Not selected</option>' . $this->optionHtml($years) . '</select></label>'
                . '<label>Inquiry source<select name="source_id"><option value="">Not specified</option>' . $this->optionHtml($sources) . '</select></label>'
                . '<label>Process stage<select name="stage_id" required>' . $this->optionHtml($stages, 'new') . '</select></label>'
                . '<label>Business status<select name="business_status_id" required>' . $this->optionHtml($statuses, 'interested') . '</select></label>'
                . '<label>Family contact type<select name="contact_type"><option value="father">Father</option><option value="mother">Mother</option><option value="guardian" selected>Guardian</option><option value="other">Other</option></select></label>'
                . '<label>Contact first name<input name="contact_first_name" maxlength="100" required></label>'
                . '<label>Contact last name<input name="contact_last_name" maxlength="100"></label>'
                . '<label>Phone<input name="phone" maxlength="40" autocomplete="tel"></label>'
                . '<label>Alternate phone<input name="alternate_phone" maxlength="40"></label>'
                . '<label>Email<input name="email" type="email" maxlength="190" autocomplete="email"></label>'
                . '<label>Prospective student first name<input name="student_first_name" maxlength="100" required></label>'
                . '<label>Middle name<input name="student_middle_name" maxlength="100"></label>'
                . '<label>Last name<input name="student_last_name" maxlength="100"></label>'
                . '<label>Date of birth<input name="date_of_birth" type="date"></label>'
                . '<label>Gender<select name="gender"><option value="undisclosed">Undisclosed</option><option value="female">Female</option><option value="male">Male</option><option value="other">Other</option></select></label>'
                . '<label>Admission target<select name="target_type"><option value="class">School class</option><option value="program">College program</option></select></label>'
                . '<label>Target class<select name="target_class_id"><option value="">Choose class</option>' . $this->optionHtml($classes) . '</select></label>'
                . '<label>Target program<select name="target_program_id"><option value="">Choose program</option>' . $this->optionHtml($programs) . '</select></label>'
                . '<label>Medium (optional)<select name="target_medium_id"><option value="">Not selected</option>' . $this->optionHtml($mediums) . '</select></label>'
                . '<label>Stream (optional)<select name="target_stream_id"><option value="">Not selected</option>' . $this->optionHtml($streams) . '</select></label>'
                . '<label>Previous school / college<input name="previous_school_name" maxlength="190"></label>'
                . '<label class="wide">Inquiry details<textarea name="subject" rows="3" maxlength="5000"></textarea></label></div>'
                . '<p class="hint">Provide at least a phone number or email address. Choose either a school class or a college program.</p><button type="submit">Save inquiry</button></form></section>';
        }

        $query = $this->db->prepare(
            'SELECT i.inquiry_id,i.inquiry_number,i.inquiry_date,i.subject,s.stage_name,b.status_name,src.source_name,'
            . 'c.first_name AS contact_first_name,c.last_name AS contact_last_name,c.phone,c.email,'
            . 'st.first_name AS student_first_name,st.last_name AS student_last_name '
            . 'FROM adm_inquiries i INNER JOIN adm_workflow_stages s ON s.tenant_id=i.tenant_id AND s.institution_id=i.institution_id AND s.stage_id=i.stage_id '
            . 'INNER JOIN adm_business_statuses b ON b.tenant_id=i.tenant_id AND b.institution_id=i.institution_id AND b.business_status_id=i.business_status_id '
            . 'LEFT JOIN adm_inquiry_sources src ON src.tenant_id=i.tenant_id AND src.institution_id=i.institution_id AND src.source_id=i.source_id '
            . 'LEFT JOIN adm_inquiry_contacts c ON c.tenant_id=i.tenant_id AND c.institution_id=i.institution_id AND c.inquiry_id=i.inquiry_id AND c.is_primary=1 '
            . 'LEFT JOIN adm_inquiry_students st ON st.tenant_id=i.tenant_id AND st.institution_id=i.institution_id AND st.inquiry_id=i.inquiry_id '
            . 'WHERE i.tenant_id=? AND i.institution_id=? AND i.deleted_at IS NULL ORDER BY i.inquiry_date DESC,i.inquiry_id DESC LIMIT 200'
        );
        $query->execute([$tenant,$institution]);
        $body .= '<section><h2>Inquiry pipeline</h2><table><thead><tr><th>Inquiry</th><th>Family contact</th><th>Prospective student</th><th>Source</th><th>Process stage</th><th>Business status</th><th>Date</th></tr></thead><tbody>';
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $body .= '<tr><td><a href="/admissions/inquiries/view?institution_id=' . $institution . '&inquiry_id=' . (int)$row['inquiry_id'] . '">' . $this->e((string)$row['inquiry_number']) . '</a></td>'
                . '<td>' . $this->e(trim((string)$row['contact_first_name'] . ' ' . (string)($row['contact_last_name']??''))) . '<br>' . $this->e((string)($row['phone']??'')) . '</td>'
                . '<td>' . $this->e(trim((string)$row['student_first_name'] . ' ' . (string)($row['student_last_name']??''))) . '</td>'
                . '<td>' . $this->e((string)($row['source_name']??'—')) . '</td><td>' . $this->e((string)$row['stage_name']) . '</td><td>'
                . $this->e((string)$row['status_name']) . '</td><td>' . $this->e((string)$row['inquiry_date']) . '</td></tr>';
        }
        $body .= '</tbody></table></section>';
        return $this->page($body, $context, 'Admission inquiries');
    }

    public function create(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, 'admission.inquiry.create');
        if ($scope instanceof Response) return $scope;
        [$user,$context] = $scope;
        $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        try {
            $this->seedDefaults($tenant,$institution);
            $contactFirst=$this->required($request,'contact_first_name',100);
            $contactLast=$this->optional($request,'contact_last_name',100);
            $phone=$this->optional($request,'phone',40);
            $alternate=$this->optional($request,'alternate_phone',40);
            $email=$this->optional($request,'email',190);
            if ($phone===null && $email===null) throw new \InvalidArgumentException('Enter a phone number or email address for the family contact.');
            if ($email!==null && !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Enter a valid contact email address.');
            $studentFirst=$this->required($request,'student_first_name',100);
            $studentMiddle=$this->optional($request,'student_middle_name',100);
            $studentLast=$this->optional($request,'student_last_name',100);
            $dob=$this->input($request,'date_of_birth');
            if ($dob!=='' && !$this->validDate($dob)) throw new \InvalidArgumentException('Enter a valid student date of birth.');
            $gender=$this->enum($request,'gender',['female','male','other','undisclosed'],'undisclosed');
            $target=$this->input($request,'target_type');
            $classId=$target==='class'?$this->integer($request,'target_class_id',1,PHP_INT_MAX):null;
            $programId=$target==='program'?$this->integer($request,'target_program_id',1,PHP_INT_MAX):null;
            if ($classId===null && $programId===null) throw new \InvalidArgumentException('Select a school class or college program.');
            $yearId=$this->optionalInteger($request,'academic_year_id',1,PHP_INT_MAX);
            $sourceId=$this->optionalInteger($request,'source_id',1,PHP_INT_MAX);
            $stageId=$this->integer($request,'stage_id',1,PHP_INT_MAX);
            $statusId=$this->integer($request,'business_status_id',1,PHP_INT_MAX);
            $mediumId=$this->optionalInteger($request,'target_medium_id',1,PHP_INT_MAX);
            $streamId=$this->optionalInteger($request,'target_stream_id',1,PHP_INT_MAX);
            $previous=$this->optional($request,'previous_school_name',190);
            $subject=$this->optional($request,'subject',5000);
            if ($yearId!==null) $this->assertParent('acad_academic_years','academic_year_id',$yearId,$tenant,$institution);
            if ($sourceId!==null) $this->assertParent('adm_inquiry_sources','source_id',$sourceId,$tenant,$institution,'is_active',1);
            $this->assertParent('adm_workflow_stages','stage_id',$stageId,$tenant,$institution,'is_active',1);
            $this->assertParent('adm_business_statuses','business_status_id',$statusId,$tenant,$institution,'is_active',1);
            if ($classId!==null) $this->assertParent('acad_classes','class_id',$classId,$tenant,$institution);
            if ($programId!==null) $this->assertParent('acad_programs','program_id',$programId,$tenant,$institution);
            if ($mediumId!==null) $this->assertParent('acad_mediums','medium_id',$mediumId,$tenant,$institution);
            if ($streamId!==null) $this->assertParent('acad_streams','stream_id',$streamId,$tenant,$institution);

            $this->db->beginTransaction();
            $insert=$this->db->prepare('INSERT INTO adm_inquiries (tenant_id,institution_id,academic_year_id,source_id,stage_id,business_status_id,inquiry_number,subject,created_by_user_id) VALUES (?,?,?,?,?,?,?, ?,?)');
            $temporary='TMP-'.bin2hex(random_bytes(16));
            $insert->execute([$tenant,$institution,$yearId,$sourceId,$stageId,$statusId,$temporary,$subject,$user->userId]);
            $inquiryId=(int)$this->db->lastInsertId();
            $number='INQ-'.gmdate('Y').'-'.str_pad((string)$inquiryId,7,'0',STR_PAD_LEFT);
            $update=$this->db->prepare('UPDATE adm_inquiries SET inquiry_number=? WHERE tenant_id=? AND institution_id=? AND inquiry_id=?');
            $update->execute([$number,$tenant,$institution,$inquiryId]);
            $contact=$this->db->prepare('INSERT INTO adm_inquiry_contacts (tenant_id,institution_id,inquiry_id,contact_type,first_name,last_name,phone,alternate_phone,email,is_primary) VALUES (?,?,?,?,?,?,?,?,?,1)');
            $contact->execute([$tenant,$institution,$inquiryId,$this->enum($request,'contact_type',['father','mother','guardian','other'],'guardian'),$contactFirst,$contactLast,$phone,$alternate,$email]);
            $student=$this->db->prepare('INSERT INTO adm_inquiry_students (tenant_id,institution_id,inquiry_id,first_name,middle_name,last_name,date_of_birth,gender,target_class_id,target_program_id,target_medium_id,target_stream_id,previous_school_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $student->execute([$tenant,$institution,$inquiryId,$studentFirst,$studentMiddle,$studentLast,$dob!==''?$dob:null,$gender,$classId,$programId,$mediumId,$streamId,$previous]);
            $history=$this->db->prepare('INSERT INTO adm_inquiry_status_history (tenant_id,institution_id,inquiry_id,new_stage_id,new_business_status_id,changed_by_user_id,change_reason) VALUES (?,?,?,?,?,?,?)');
            $history->execute([$tenant,$institution,$inquiryId,$stageId,$statusId,$user->userId,'Inquiry created']);
            $this->db->commit();
        } catch (\InvalidArgumentException $exception) {
            if($this->db->inTransaction())$this->db->rollBack();
            return $this->error($context,$exception->getMessage(),422);
        } catch (Throwable $exception) {
            if($this->db->inTransaction())$this->db->rollBack();
            error_log('Admission inquiry create failed: '.$exception->getMessage());
            return $this->error($context,'The inquiry could not be saved. Check duplicate or invalid selections.',409);
        }
        return Response::redirect('/admissions/inquiries?institution_id='.$institution);
    }

    public function view(Request $request): Response
    {
        $scope=$this->scope($request,'admission.inquiry.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope; $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $id=$this->queryInteger($request,'inquiry_id');
        if($id<1)return Response::html('Inquiry not found.',404);
        $q=$this->db->prepare('SELECT i.*,s.stage_name,b.status_name,src.source_name FROM adm_inquiries i INNER JOIN adm_workflow_stages s ON s.tenant_id=i.tenant_id AND s.institution_id=i.institution_id AND s.stage_id=i.stage_id INNER JOIN adm_business_statuses b ON b.tenant_id=i.tenant_id AND b.institution_id=i.institution_id AND b.business_status_id=i.business_status_id LEFT JOIN adm_inquiry_sources src ON src.tenant_id=i.tenant_id AND src.institution_id=i.institution_id AND src.source_id=i.source_id WHERE i.tenant_id=? AND i.institution_id=? AND i.inquiry_id=? AND i.deleted_at IS NULL');
        $q->execute([$tenant,$institution,$id]); $inquiry=$q->fetch(PDO::FETCH_ASSOC);
        if(!$inquiry)return Response::html('Inquiry not found.',404);
        $contacts=$this->rows('SELECT contact_type,first_name,last_name,phone,alternate_phone,email FROM adm_inquiry_contacts WHERE tenant_id=? AND institution_id=? AND inquiry_id=? ORDER BY is_primary DESC,contact_id',[$tenant,$institution,$id]);
        $students=$this->rows('SELECT s.*,c.class_name,p.program_name,m.medium_name,st.stream_name FROM adm_inquiry_students s LEFT JOIN acad_classes c ON c.tenant_id=s.tenant_id AND c.institution_id=s.institution_id AND c.class_id=s.target_class_id LEFT JOIN acad_programs p ON p.tenant_id=s.tenant_id AND p.institution_id=s.institution_id AND p.program_id=s.target_program_id LEFT JOIN acad_mediums m ON m.tenant_id=s.tenant_id AND m.institution_id=s.institution_id AND m.medium_id=s.target_medium_id LEFT JOIN acad_streams st ON st.tenant_id=s.tenant_id AND st.institution_id=s.institution_id AND st.stream_id=s.target_stream_id WHERE s.tenant_id=? AND s.institution_id=? AND s.inquiry_id=?',[$tenant,$institution,$id]);
        $body='<h1>Inquiry '.$this->e((string)$inquiry['inquiry_number']).'</h1><p>Source: '.$this->e((string)($inquiry['source_name']??'—')).' · Stage: '.$this->e((string)$inquiry['stage_name']).' · Business status: '.$this->e((string)$inquiry['status_name']).'</p>';
        $body.='<h2>Family contacts</h2><ul>';
        foreach($contacts as $c)$body.='<li>'.$this->e(ucfirst((string)$c['contact_type']).': '.$c['first_name'].' '.($c['last_name']??'')).' — '.$this->e((string)($c['phone']??'')).' '.$this->e((string)($c['email']??'')).'</li>';
        $body.='</ul><h2>Prospective students</h2><ul>';
        foreach($students as $s)$body.='<li>'.$this->e(trim($s['first_name'].' '.($s['middle_name']??'').' '.($s['last_name']??''))).' — '.$this->e((string)($s['class_name']??$s['program_name']??'')).' · '.$this->e((string)($s['medium_name']??'')).' · '.$this->e((string)($s['stream_name']??'')).'</li>';
        $body.='</ul><p>'.$this->e((string)($inquiry['subject']??'')).'</p>';
        if($this->allows($user,$context,'admission.inquiry.edit')){
            $stages=$this->rows('SELECT stage_id AS id,stage_name AS label FROM adm_workflow_stages WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY sequence_no',[$tenant,$institution]);
            $statuses=$this->rows('SELECT business_status_id AS id,status_name AS label FROM adm_business_statuses WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY sort_order,status_name',[$tenant,$institution]);
            $body.='<section><h2>Update pipeline</h2><form method="post" action="/admissions/inquiries/status">'.$this->hidden($context).'<input type="hidden" name="inquiry_id" value="'.$id.'"><div class="grid"><label>Process stage<select name="stage_id" required>'.$this->optionHtml($stages,(string)$inquiry['stage_id']).'</select></label><label>Business status<select name="business_status_id" required>'.$this->optionHtml($statuses,(string)$inquiry['business_status_id']).'</select></label><label>Reason<input name="change_reason" maxlength="1000"></label></div><button>Update status</button></form></section>';
            $body.='<section><h2>Add communication note</h2><form method="post" action="/admissions/inquiries/note">'.$this->hidden($context).'<input type="hidden" name="inquiry_id" value="'.$id.'"><div class="grid"><label>Type<select name="note_type"><option>general</option><option>call</option><option>email</option><option>whatsapp</option><option>counselling</option><option>internal</option></select></label><label>Note<textarea name="note_text" rows="3" maxlength="10000" required></textarea></label></div><button>Add note</button></form></section>';
            $body.='<section><h2>Schedule follow-up</h2><form method="post" action="/admissions/inquiries/followup">'.$this->hidden($context).'<input type="hidden" name="inquiry_id" value="'.$id.'"><div class="grid"><label>Type<select name="followup_type"><option>call</option><option>message</option><option>email</option><option>meeting</option><option>other</option></select></label><label>Due date and time<input type="datetime-local" name="due_at" required></label></div><button>Schedule follow-up</button></form></section>';
        }
        $notes=$this->rows('SELECT note_type,note_text,created_at FROM adm_inquiry_notes WHERE tenant_id=? AND institution_id=? AND inquiry_id=? ORDER BY created_at DESC',[$tenant,$institution,$id]);
        $body.='<section><h2>Communication history</h2><ul>';
        foreach($notes as $n)$body.='<li><strong>'.$this->e(ucfirst((string)$n['note_type'])).'</strong> · '.$this->e((string)$n['created_at']).'<br>'.$this->e((string)$n['note_text']).'</li>';
        $body.='</ul></section>';
        $followups=$this->rows('SELECT followup_type,due_at,status,outcome FROM adm_followups WHERE tenant_id=? AND institution_id=? AND inquiry_id=? ORDER BY due_at DESC',[$tenant,$institution,$id]);
        $body.='<section><h2>Follow-ups</h2><ul>';
        foreach($followups as $f)$body.='<li>'.$this->e(ucfirst((string)$f['followup_type'])).' · '.$this->e((string)$f['due_at']).' · '.$this->e((string)$f['status']).' '.$this->e((string)($f['outcome']??'')).'</li>';
        $body.='</ul></section><p><a href="/admissions/inquiries?institution_id='.$institution.'">Back to inquiry pipeline</a></p>';
        return $this->page($body,$context,'Inquiry details');
    }

    public function updateStatus(Request $request): Response
    {
        return $this->mutate($request,function(array $user,TenantContext $context,int $id)use($request):void{
            $tenant=$user['tenant'];$institution=(int)$context->institutionId;
            $stage=$this->integer($request,'stage_id',1,PHP_INT_MAX);$status=$this->integer($request,'business_status_id',1,PHP_INT_MAX);
            $reason=$this->optional($request,'change_reason',1000);
            $this->assertParent('adm_workflow_stages','stage_id',$stage,$tenant,$institution,'is_active',1);
            $this->assertParent('adm_business_statuses','business_status_id',$status,$tenant,$institution,'is_active',1);
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT stage_id,business_status_id FROM adm_inquiries WHERE tenant_id=? AND institution_id=? AND inquiry_id=? AND deleted_at IS NULL FOR UPDATE');
            $q->execute([$tenant,$institution,$id]);$old=$q->fetch(PDO::FETCH_ASSOC);
            if(!$old)throw new \InvalidArgumentException('Inquiry not found.');
            if((int)$old['stage_id']!==$stage||(int)$old['business_status_id']!==$status){
                $u=$this->db->prepare('UPDATE adm_inquiries SET stage_id=?,business_status_id=? WHERE tenant_id=? AND institution_id=? AND inquiry_id=?');
                $u->execute([$stage,$status,$tenant,$institution,$id]);
                $h=$this->db->prepare('INSERT INTO adm_inquiry_status_history (tenant_id,institution_id,inquiry_id,old_stage_id,new_stage_id,old_business_status_id,new_business_status_id,changed_by_user_id,change_reason) VALUES (?,?,?,?,?,?,?,?,?)');
                $h->execute([$tenant,$institution,$id,$old['stage_id'],$stage,$old['business_status_id'],$status,$user['id'],$reason]);
            }
            $this->db->commit();
        });
    }

    public function addNote(Request $request): Response
    {
        return $this->mutate($request,function(array $user,TenantContext $context,int $id)use($request):void{
            $type=$this->enum($request,'note_type',['general','call','email','whatsapp','counselling','internal'],'general');
            $note=$this->required($request,'note_text',10000);
            $q=$this->db->prepare('INSERT INTO adm_inquiry_notes (tenant_id,institution_id,inquiry_id,note_type,note_text,created_by_user_id) VALUES (?,?,?,?,?,?)');
            $q->execute([$user['tenant'],(int)$context->institutionId,$id,$type,$note,$user['id']]);
        });
    }

    public function addFollowup(Request $request): Response
    {
        return $this->mutate($request,function(array $user,TenantContext $context,int $id)use($request):void{
            $type=$this->enum($request,'followup_type',['call','message','email','meeting','other'],'call');
            $raw=$this->input($request,'due_at');
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw);
            if(!$date||$date->format('Y-m-d\TH:i')!==$raw)throw new \InvalidArgumentException('Enter a valid follow-up date and time.');
            $utc=$date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $q=$this->db->prepare('INSERT INTO adm_followups (tenant_id,institution_id,inquiry_id,assigned_user_id,followup_type,due_at,created_by_user_id) VALUES (?,?,?,?,?,?,?)');
            $q->execute([$user['tenant'],(int)$context->institutionId,$id,$user['id'],$type,$utc,$user['id']]);
        });
    }

    private function mutate(Request $request,callable $action): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'admission.inquiry.edit');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->input($request,'inquiry_id');
        if(!ctype_digit($id)||(int)$id<1)return Response::html('Inquiry not found.',404);
        try{
            $check=$this->db->prepare('SELECT 1 FROM adm_inquiries WHERE tenant_id=? AND institution_id=? AND inquiry_id=? AND deleted_at IS NULL');
            $check->execute([$user->tenantId,$context->institutionId,(int)$id]);
            if($check->fetchColumn()===false)return Response::html('Inquiry not found.',404);
            $action(['tenant'=>$user->tenantId,'id'=>$user->userId],$context,(int)$id);
        }catch(\InvalidArgumentException $e){return $this->error($context,$e->getMessage(),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Admission inquiry update failed: '.$e->getMessage());return $this->error($context,'The inquiry update could not be saved.',409);}
        return Response::redirect('/admissions/inquiries/view?institution_id='.$context->institutionId.'&inquiry_id='.(int)$id);
    }

    private function seedDefaults(int $tenant,int $institution): void
    {
        $sources=[['walk_in','Walk-in'],['phone','Phone'],['website','Website'],['whatsapp','WhatsApp'],['referral','Referral'],['other','Other']];
        $q=$this->db->prepare('INSERT IGNORE INTO adm_inquiry_sources (tenant_id,institution_id,source_code,source_name,sort_order) VALUES (?,?,?,?,?)');
        foreach($sources as $i=>$s)$q->execute([$tenant,$institution,$s[0],$s[1],$i+1]);
        $stages=[['new','New inquiry',1,0],['contacted','Contacted',2,0],['counselling','Counselling',3,0],['application','Application',4,0],['closed','Closed',5,1]];
        $q=$this->db->prepare('INSERT IGNORE INTO adm_workflow_stages (tenant_id,institution_id,stage_code,stage_name,sequence_no,is_terminal) VALUES (?,?,?,?,?,?)');
        foreach($stages as $s)$q->execute([$tenant,$institution,...$s]);
        $statuses=[['interested','Interested',1,0],['approved','Approved',2,0],['fee_pending','Fee pending',3,0],['enrolled','Enrolled',4,1],['lost','Lost',5,1]];
        $q=$this->db->prepare('INSERT IGNORE INTO adm_business_statuses (tenant_id,institution_id,status_code,status_name,sort_order,is_terminal) VALUES (?,?,?,?,?,?)');
        foreach($statuses as $s)$q->execute([$tenant,$institution,...$s]);
    }

    private function scope(Request $request,string $permission): array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if($user===null)return Response::redirect('/login');
        $institution=(int)$request->input('institution_id',0);if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!$this->allows($user,$context,$permission))return Response::html('You do not have permission or the admissions module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }

    private function allows($user,TenantContext $context,string $permission):bool
    {
        return (new AuthorizationService($this->db))->allows($user,$permission,$context);
    }

    private function options(string $table,string $id,string $label,int $tenant,int $institution,string $extra=''):array
    {
        $allowed=['acad_academic_years'=>['academic_year_id','year_name'],'acad_classes'=>['class_id','class_name'],'acad_programs'=>['program_id','program_name'],'acad_mediums'=>['medium_id','medium_name'],'acad_streams'=>['stream_id','stream_name']];
        if(($allowed[$table]??null)!==[$id,$label])throw new \LogicException('Invalid option source.');
        $q=$this->db->prepare('SELECT '.$id.' AS id,'.$label.' AS label FROM '.$table.' WHERE tenant_id=? AND institution_id=?'.$extra.' ORDER BY '.$label);
        $q->execute([$tenant,$institution]);return array_map(static fn(array $r):array=>['id'=>(int)$r['id'],'label'=>(string)$r['label']],$q->fetchAll(PDO::FETCH_ASSOC));
    }

    private function rows(string $sql,array $params):array
    {
        $q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function optionHtml(array $options,string $selected=''):string
    {
        $html='';foreach($options as $o)$html.='<option value="'.(int)$o['id'].'"'.((string)$o['id']===$selected?' selected':'').'>'.$this->e((string)$o['label']).'</option>';return $html;
    }

    private function assertParent(string $table,string $idColumn,int $id,int $tenant,int $institution,?string $extraColumn=null,?int $extraValue=null):void
    {
        $allowed=['acad_academic_years'=>'academic_year_id','acad_classes'=>'class_id','acad_programs'=>'program_id','acad_mediums'=>'medium_id','acad_streams'=>'stream_id','adm_inquiry_sources'=>'source_id','adm_workflow_stages'=>'stage_id','adm_business_statuses'=>'business_status_id'];
        if(($allowed[$table]??null)!==$idColumn)throw new \LogicException('Invalid parent scope.');
        $sql='SELECT 1 FROM '.$table.' WHERE tenant_id=? AND institution_id=? AND '.$idColumn.'=?';$params=[$tenant,$institution,$id];
        if($extraColumn!==null){if($extraColumn==='is_active')$sql.=' AND is_active=?';else throw new \LogicException('Invalid parent filter.');$params[]=$extraValue;}
        $q=$this->db->prepare($sql.' LIMIT 1');$q->execute($params);if($q->fetchColumn()===false)throw new \InvalidArgumentException('A selected record is not available in this institution.');
    }

    private function page(string $body,TenantContext $context,string $title):Response
    {
        SessionManager::start();$id=(int)$context->institutionId;
        $html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$this->e($title).' - Education ERP</title><style>'
            .'body{font:16px system-ui,sans-serif;margin:0;background:#f5f7fb;color:#172033}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:1.5rem}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;padding-top:1rem;margin-top:2rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:1rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select,textarea{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}.wide{grid-column:1/-1}.hint{color:#475569;font-size:.9rem}'
            .'</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/inquiries?institution_id='.$id.'">Admission inquiries</a><a href="/academics?institution_id='.$id.'">Academic setup</a></nav>'.$body.'</main></body></html>';
        return Response::html($html);
    }

    private function hidden(TenantContext $context):string
    {
        return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'">';
    }

    private function csrf(Request $request):bool
    {
        $token=$request->input('_csrf');return is_string($token)&&CsrfTokenManager::isValid($token);
    }

    private function error(TenantContext $context,string $message,int $status):Response
    {
        $id=(int)$context->institutionId;return Response::html('<h1>Unable to save</h1><p role="alert">'.$this->e($message).'</p><a href="/admissions/inquiries?institution_id='.$id.'">Return to inquiries</a>',$status);
    }

    private function required(Request $request,string $key,int $max):string
    {
        $v=trim($this->input($request,$key));if($v===''||mb_strlen($v)>$max)throw new \InvalidArgumentException('Complete all required fields using the allowed lengths.');return $v;
    }

    private function optional(Request $request,string $key,int $max):?string
    {
        $v=trim($this->input($request,$key));if(mb_strlen($v)>$max)throw new \InvalidArgumentException('An optional field is too long.');return $v===''?null:$v;
    }

    private function integer(Request $request,string $key,int $min,int $max):int
    {
        $v=$this->input($request,$key);if($v===''||!ctype_digit($v)||(int)$v<$min||(int)$v>$max)throw new \InvalidArgumentException('Enter a valid numeric selection.');return (int)$v;
    }

    private function optionalInteger(Request $request,string $key,int $min,int $max):?int
    {
        $v=$this->input($request,$key);if($v==='')return null;if(!ctype_digit($v)||(int)$v<$min||(int)$v>$max)throw new \InvalidArgumentException('Enter a valid optional selection.');return (int)$v;
    }

    private function queryInteger(Request $request,string $key):int
    {
        $v=$request->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;
    }

    private function enum(Request $request,string $key,array $allowed,string $default):string
    {
        $v=$this->input($request,$key);return in_array($v,$allowed,true)?$v:$default;
    }

    private function input(Request $request,string $key):string
    {
        $v=$request->input($key,'');return is_scalar($v)?(string)$v:'';
    }

    private function validDate(string $date):bool
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);return $d!==false&&$d->format('Y-m-d')===$date;
    }

    private function e(string $v):string
    {
        return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
