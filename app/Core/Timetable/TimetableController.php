<?php

declare(strict_types=1);

namespace EducationERP\Core\Timetable;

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

final class TimetableController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'timetable.view');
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
        $selected = null;
        foreach ($offerings as $item) if ((int)$item['offering_id']===$offeringId) $selected=$item;
        if ($selected===null && $offerings!==[]) { $selected=$offerings[0]; $offeringId=(int)$selected['offering_id']; }
        $canManage = $this->allows($user,$context,'timetable.manage');
        $html = '<h1>Weekly timetable</h1><p>Build a weekly timetable for each academic offering. Slot overlaps are checked before saving.</p>';
        $html .= '<form method="get" action="/timetable"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Academic offering<select name="offering_id" onchange="this.form.submit()">';
        foreach ($offerings as $item) {
            $label=$item['year_name'].' — '.$item['offering_name'].' ('.$item['offering_code'].')';
            $html.='<option value="'.(int)$item['offering_id'].'"'.((int)$item['offering_id']===$offeringId?' selected':'').'>'.$this->e($label).'</option>';
        }
        $html.='</select></label><button>View timetable</button></form>';
        if ($selected===null) return Response::html($this->page($html.'<p>Create an academic offering and assign subjects before building its timetable.',$institution));
        $subjects=$this->rows(
            "SELECT os.offering_subject_id,s.subject_code,s.subject_name
             FROM acad_academic_offering_subjects os
             INNER JOIN acad_subjects s ON s.tenant_id=os.tenant_id AND s.institution_id=os.institution_id AND s.subject_id=os.subject_id
             WHERE os.tenant_id=? AND os.institution_id=? AND os.academic_year_id=? AND os.offering_id=?
             ORDER BY s.subject_name",
            [$tenant,$institution,(int)$selected['academic_year_id'],$offeringId]
        );
        if ($canManage && $subjects!==[]) {
            $html.='<h2>Add timetable slot</h2><form method="post" action="/timetable/create">'.$this->csrf($institution)
                .'<input type="hidden" name="offering_id" value="'.$offeringId.'"><div class="grid"><label>Subject<select name="offering_subject_id" required>';
            foreach($subjects as $subject) $html.='<option value="'.(int)$subject['offering_subject_id'].'">'.$this->e($subject['subject_code'].' — '.$subject['subject_name']).'</option>';
            $html.='</select></label><label>Weekday<select name="weekday" required>';
            foreach([1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'] as $day=>$name) $html.='<option value="'.$day.'">'.$name.'</option>';
            $html.='</select></label><label>Period number<input type="number" name="period_number" min="1" max="30" required></label>'
                .'<label>Start time<input type="time" name="start_time" required></label><label>End time<input type="time" name="end_time" required></label>'
                .'<label>Room / venue<input name="room_label" maxlength="100"></label></div><label>Notes<input name="notes" maxlength="500"></label><button>Add slot</button></form>';
        } elseif ($canManage) $html.='<p>Assign subjects to this offering before adding timetable slots.</p>';
        $entries=$this->rows(
            "SELECT t.*,s.subject_code,s.subject_name FROM acad_timetable_entries t
             INNER JOIN acad_academic_offering_subjects os ON os.tenant_id=t.tenant_id AND os.institution_id=t.institution_id AND os.academic_year_id=t.academic_year_id AND os.offering_id=t.offering_id AND os.offering_subject_id=t.offering_subject_id
             INNER JOIN acad_subjects s ON s.tenant_id=os.tenant_id AND s.institution_id=os.institution_id AND s.subject_id=os.subject_id
             WHERE t.tenant_id=? AND t.institution_id=? AND t.academic_year_id=? AND t.offering_id=? AND t.status='active'
             ORDER BY t.weekday,t.period_number,t.start_time",
            [$tenant,$institution,(int)$selected['academic_year_id'],$offeringId]
        );
        $days=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
        $html.='<h2>Scheduled periods</h2><table><tr><th>Day</th><th>Period</th><th>Time</th><th>Subject</th><th>Room</th><th>Action</th></tr>';
        foreach($entries as $entry) {
            $html.='<tr><td>'.$days[(int)$entry['weekday']].'</td><td>'.(int)$entry['period_number'].'</td><td>'.$this->e(substr($entry['start_time'],0,5).'–'.substr($entry['end_time'],0,5)).'</td>'
                .'<td>'.$this->e($entry['subject_code'].' — '.$entry['subject_name']).'</td><td>'.$this->e((string)($entry['room_label']??'—')).'</td><td>';
            if($canManage) $html.='<form method="post" action="/timetable/cancel">'.$this->csrf($institution).'<input type="hidden" name="timetable_entry_id" value="'.(int)$entry['timetable_entry_id'].'"><input type="hidden" name="offering_id" value="'.$offeringId.'"><button>Cancel</button></form>';
            else $html.='—';
            $html.='</td></tr>';
        }
        if($entries===[]) $html.='<tr><td colspan="6">No timetable slots have been added for this offering.</td></tr>';
        $html.='</table>';
        return Response::html($this->page($html,$institution));
    }

    public function create(Request $request): Response
    {
        $scope=$this->scope($request,'timetable.manage',true);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId; $institution=(int)$context->institutionId;
        $offeringId=$this->id($request,'offering_id'); $subjectId=$this->id($request,'offering_subject_id');
        $weekday=$this->id($request,'weekday'); $period=$this->id($request,'period_number');
        $start=$this->input($request,'start_time'); $end=$this->input($request,'end_time');
        $room=$this->input($request,'room_label'); $notes=$this->input($request,'notes');
        if($offeringId<1||$subjectId<1||$weekday<1||$weekday>7||$period<1||$period>30||!$this->validTime($start)||!$this->validTime($end)||$end<=$start||strlen($room)>100||strlen($notes)>500)
            return Response::html('Enter a valid offering, subject, weekday, period, time range, room, and notes.',422);
        $offering=$this->one("SELECT academic_year_id FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND offering_id=? AND status IN ('active','planned')",[$tenant,$institution,$offeringId]);
        if(!$offering) return Response::html('Academic offering not found for this institution.',404);
        $year=(int)$offering['academic_year_id'];
        $subject=$this->one("SELECT offering_subject_id,subject_id FROM acad_academic_offering_subjects WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND offering_subject_id=?",[$tenant,$institution,$year,$offeringId,$subjectId]);
        if(!$subject) return Response::html('The selected subject is not assigned to this offering.',422);
        $this->db->beginTransaction();
        try {
            $this->db->prepare("SELECT institution_id FROM org_institutions WHERE tenant_id=? AND institution_id=? FOR UPDATE")->execute([$tenant,$institution]);
            $this->db->prepare("SELECT offering_id FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? FOR UPDATE")->execute([$tenant,$institution,$year,$offeringId]);
            $slot=$this->one("SELECT timetable_entry_id FROM acad_timetable_entries WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND weekday=? AND period_number=? AND status='active' FOR UPDATE",[$tenant,$institution,$year,$offeringId,$weekday,$period]);
            if($slot) throw new RuntimeException('This period is already occupied in the selected offering.');
            if($room!=='') {
                $roomConflict=$this->one("SELECT timetable_entry_id FROM acad_timetable_entries WHERE tenant_id=? AND institution_id=? AND weekday=? AND room_label=? AND status='active' AND start_time<? AND end_time>? FOR UPDATE",[$tenant,$institution,$weekday,$room,$end,$start]);
                if($roomConflict) throw new RuntimeException('This room is already booked during the selected time.');
            }
            $this->db->prepare("INSERT INTO acad_timetable_entries (tenant_id,institution_id,academic_year_id,offering_id,offering_subject_id,subject_id,weekday,period_number,start_time,end_time,room_label,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$tenant,$institution,$year,$offeringId,$subjectId,(int)$subject['subject_id'],$weekday,$period,$start,$end,$room===''?null:$room,$notes===''?null:$notes,$user->userId]);
            $this->db->commit();
        } catch(Throwable $exception) {
            if($this->db->inTransaction()) $this->db->rollBack();
            return Response::html('Timetable slot was not saved: '.$this->e($exception->getMessage()),409);
        }
        return Response::redirect('/timetable?institution_id='.$institution.'&offering_id='.$offeringId);
    }

    public function cancel(Request $request): Response
    {
        $scope=$this->scope($request,'timetable.manage',true);
        if($scope instanceof Response) return $scope;
        [$user,$context]=$scope; $institution=(int)$context->institutionId; $tenant=$user->tenantId;
        $entryId=$this->id($request,'timetable_entry_id'); $offeringId=$this->id($request,'offering_id');
        if($entryId<1||$offeringId<1) return Response::html('A valid timetable entry is required.',422);
        $q=$this->db->prepare("UPDATE acad_timetable_entries SET status='cancelled' WHERE tenant_id=? AND institution_id=? AND timetable_entry_id=? AND offering_id=? AND status='active'");
        $q->execute([$tenant,$institution,$entryId,$offeringId]);
        if($q->rowCount()!==1) return Response::html('Active timetable entry not found.',404);
        return Response::redirect('/timetable?institution_id='.$institution.'&offering_id='.$offeringId);
    }

    private function scope(Request $request,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user) return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($request,'_csrf'))) return Response::html('Invalid or expired CSRF token.',419);
        $institution=$this->id($request,'institution_id');
        if($institution<1) return Response::html('Choose an institution first.',400);
        try {
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if(!(new AuthorizationService($this->db))->allows($user,$permission,$context)) return Response::html('You do not have permission to access timetables.',403);
        } catch(AuthorizationException) { return Response::html('You are not authorized for this institution.',403); }
        return [$user,$context];
    }
    private function rows(string $sql,array $params):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function allows(object $user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function csrf(int $institution):string{return '<input type="hidden" name="_csrf" value="'.$this->e(CsrfTokenManager::token()).'"><input type="hidden" name="institution_id" value="'.$institution.'">';}
    private function page(string $body,int $institution):string{return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Weekly timetable</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}a{color:#1d4ed8}label{display:flex;flex-direction:column;gap:.35rem;margin:.5rem 0}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.6rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/academics/structure?institution_id='.$institution.'">Academic structure</a><a href="/attendance?institution_id='.$institution.'">Attendance</a><a href="/exams?institution_id='.$institution.'">Examinations</a></nav>'.$body.'</main></body></html>';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function validTime(string $value):bool{return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$value)===1;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
