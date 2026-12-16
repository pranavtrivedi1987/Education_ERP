<?php
declare(strict_types=1);
namespace EducationERP\Core\Transport;
use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Auth\TenantContext;
use EducationERP\Core\Auth\TenantContextResolver;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use PDO;
final class TransportReportController
{
    private const REPORTS=['fleet'=>'Fleet register','drivers'=>'Driver register','routes'=>'Route and stop register','allocations'=>'Student allocation register','fees'=>'Transport fee register','maintenance'=>'Vehicle maintenance register','compliance'=>'Compliance expiry register'];
    public function __construct(private readonly PDO $db){}
    public function index(Request $request):Response
    {
        $scope=$this->scope($request,'transport.reports.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{[$report,$from,$to]=$this->filters($request);$rows=$this->reportRows($report,$tenant,$institution,$from,$to);}
        catch(\InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        $stats=$this->summary($tenant,$institution);
        $html='<h1>Transport registers and reports</h1><p>Institution-scoped operational registers and downloadable CSV reports. Date filters apply to the selected register.</p><section><h2>Transport overview</h2><div class="grid">';
        foreach($stats as $label=>$value)$html.='<article><strong>'.$this->e($label).'</strong><p>'.number_format((int)$value).'</p></article>';
        $html.='</div></section><section><h2>Register</h2><form method="get" action="/transport/reports"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Report<select name="report">';
        foreach(self::REPORTS as $key=>$label)$html.='<option value="'.$key.'"'.($key===$report?' selected':'').'>'.$this->e($label).'</option>';
        $html.='</select></label><label>From date<input type="date" name="from" value="'.$this->e((string)$from).'"></label><label>To date<input type="date" name="to" value="'.$this->e((string)$to).'"></label><button>View report</button></form>';
        if($this->allows($user,$context,'transport.reports.export'))$html.='<p><a href="/transport/reports/export?institution_id='.$institution.'&report='.rawurlencode($report).'&from='.rawurlencode((string)$from).'&to='.rawurlencode((string)$to).'">Download this register as CSV</a></p>';
        $html.='<p><strong>'.$this->e(self::REPORTS[$report]).'</strong> · '.count($rows).' record(s) shown (maximum 1,000).</p>'.$this->table($report,$rows).'</section>';
        return $this->page($html,$context);
    }
    public function export(Request $request):Response
    {
        $scope=$this->scope($request,'transport.reports.export');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try{[$report,$from,$to]=$this->filters($request);$rows=$this->reportRows($report,$user->tenantId,(int)$context->institutionId,$from,$to);}
        catch(\InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        $columns=$this->columns($report);$stream=fopen('php://temp','r+');if($stream===false)return Response::html('Unable to prepare CSV export.',500);
        fwrite($stream,"\xEF\xBB\xBF");fputcsv($stream,array_values($columns));
        foreach($rows as $row){$values=[];foreach(array_keys($columns) as $key)$values[]=$this->csvValue($row[$key]??'');fputcsv($stream,$values);}
        rewind($stream);$csv=stream_get_contents($stream);fclose($stream);if(!is_string($csv))return Response::html('Unable to prepare CSV export.',500);
        return Response::download($csv,'transport_'.$report.'_'.gmdate('Ymd_His').'.csv','text/csv');
    }
    private function filters(Request $request):array
    {
        $report=$this->input($request,'report');if(!isset(self::REPORTS[$report]))$report='fleet';
        $from=$this->date($request,'from');$to=$this->date($request,'to');
        if($from!==null&&$to!==null&&$to<$from)throw new \InvalidArgumentException('The end date must be on or after the start date.');
        return [$report,$from,$to];
    }
    private function reportRows(string $report,int $tenant,int $institution,?string $from,?string $to):array
    {
        $aliases=['fleet'=>'v','drivers'=>'dr','routes'=>'r','allocations'=>'a','fees'=>'d','maintenance'=>'m','compliance'=>'d'];
        $dateColumns=['allocations'=>'a.start_date','fees'=>'d.demand_date','maintenance'=>'m.scheduled_date','compliance'=>'d.expiry_date'];
        $where=' WHERE '.$aliases[$report].'.tenant_id=? AND '.$aliases[$report].'.institution_id=?';$params=[$tenant,$institution];
        if(isset($dateColumns[$report])&&$from!==null){$where.=' AND '.$dateColumns[$report].'>=?';$params[]=$from;}
        if(isset($dateColumns[$report])&&$to!==null){$where.=' AND '.$dateColumns[$report].'<=?';$params[]=$to;}
        $queries=[
            'fleet'=>"SELECT v.registration_number,v.vehicle_type,v.make,v.model,v.manufacture_year,v.seating_capacity,v.status,COUNT(DISTINCT a.allocation_id) AS active_students,v.insurance_expiry,v.fitness_expiry,v.permit_expiry FROM trn_vehicles v LEFT JOIN trn_student_allocations a ON a.tenant_id=v.tenant_id AND a.institution_id=v.institution_id AND a.vehicle_id=v.vehicle_id AND a.status='active'",
            'drivers'=>"SELECT dr.full_name,dr.phone,dr.license_number,dr.license_class,dr.license_expiry,dr.status,COUNT(DISTINCT a.allocation_id) AS active_allocations FROM trn_drivers dr LEFT JOIN trn_student_allocations a ON a.tenant_id=dr.tenant_id AND a.institution_id=dr.institution_id AND a.driver_id=dr.driver_id AND a.status='active'",
            'routes'=>"SELECT r.route_code,r.route_name,r.start_location,r.end_location,r.status,COUNT(DISTINCT s.route_stop_id) AS stop_count,COUNT(DISTINCT a.allocation_id) AS active_students FROM trn_routes r LEFT JOIN trn_route_stops s ON s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.route_id=r.route_id AND s.status='active' LEFT JOIN trn_student_allocations a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.route_id=r.route_id AND a.status='active'",
            'allocations'=>"SELECT s.student_number,CONCAT_WS(' ',s.first_name,s.middle_name,s.last_name) AS student_name,e.enrollment_number,r.route_code,r.route_name,st.stop_name,v.registration_number,dr.full_name AS driver_name,a.trip_type,a.start_date,a.end_date,a.status FROM trn_student_allocations a INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id INNER JOIN stu_student_enrollments e ON e.tenant_id=a.tenant_id AND e.institution_id=a.institution_id AND e.enrollment_id=a.enrollment_id INNER JOIN trn_routes r ON r.tenant_id=a.tenant_id AND r.institution_id=a.institution_id AND r.route_id=a.route_id INNER JOIN trn_route_stops st ON st.tenant_id=a.tenant_id AND st.institution_id=a.institution_id AND st.route_id=a.route_id AND st.route_stop_id=a.route_stop_id LEFT JOIN trn_vehicles v ON v.tenant_id=a.tenant_id AND v.institution_id=a.institution_id AND v.vehicle_id=a.vehicle_id LEFT JOIN trn_drivers dr ON dr.tenant_id=a.tenant_id AND dr.institution_id=a.institution_id AND dr.driver_id=a.driver_id",
            'fees'=>"SELECT d.demand_number,s.student_number,CONCAT_WS(' ',s.first_name,s.middle_name,s.last_name) AS student_name,p.plan_name,d.period_start,d.period_end,d.demand_date,d.due_date,d.amount,d.currency_code,COALESCE(SUM(CASE WHEN fp.status='posted' THEN pa.allocated_amount ELSE 0 END),0) AS paid_amount,GREATEST(d.amount-COALESCE(SUM(CASE WHEN fp.status='posted' THEN pa.allocated_amount ELSE 0 END),0),0) AS balance,d.status,GROUP_CONCAT(DISTINCT fr.receipt_number SEPARATOR ', ') AS receipts FROM trn_transport_fee_demands d INNER JOIN trn_student_allocations a ON a.tenant_id=d.tenant_id AND a.institution_id=d.institution_id AND a.allocation_id=d.allocation_id INNER JOIN stu_students s ON s.tenant_id=a.tenant_id AND s.student_id=a.student_id INNER JOIN trn_transport_fee_plans p ON p.tenant_id=d.tenant_id AND p.institution_id=d.institution_id AND p.fee_plan_id=d.fee_plan_id LEFT JOIN trn_transport_fee_payment_allocations pa ON pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id LEFT JOIN fin_payments fp ON fp.tenant_id=pa.tenant_id AND fp.institution_id=pa.institution_id AND fp.payment_id=pa.payment_id LEFT JOIN fin_receipts fr ON fr.tenant_id=fp.tenant_id AND fr.institution_id=fp.institution_id AND fr.payment_id=fp.payment_id",
            'maintenance'=>"SELECT v.registration_number,m.service_type,m.service_title,m.vendor_name,m.odometer_km,m.cost_amount,m.currency_code,m.scheduled_date,m.completed_date,m.next_service_due_date,m.next_service_odometer_km,m.status FROM trn_vehicle_maintenance m INNER JOIN trn_vehicles v ON v.tenant_id=m.tenant_id AND v.institution_id=m.institution_id AND v.vehicle_id=m.vehicle_id",
            'compliance'=>"SELECT COALESCE(v.registration_number,dr.full_name) AS registered_owner,CASE WHEN d.vehicle_id IS NOT NULL THEN 'vehicle' ELSE 'driver' END AS owner_type,d.document_type,d.document_number,d.issue_date,d.expiry_date,d.status,CASE WHEN d.status='revoked' THEN 'revoked' WHEN d.expiry_date IS NULL THEN 'no expiry' WHEN d.expiry_date<UTC_DATE() THEN 'expired' WHEN d.expiry_date<=DATE_ADD(UTC_DATE(),INTERVAL 30 DAY) THEN 'expiring soon' ELSE 'valid' END AS expiry_state FROM trn_compliance_documents d LEFT JOIN trn_vehicles v ON v.tenant_id=d.tenant_id AND v.institution_id=d.institution_id AND v.vehicle_id=d.vehicle_id LEFT JOIN trn_drivers dr ON dr.tenant_id=d.tenant_id AND dr.institution_id=d.institution_id AND dr.driver_id=d.driver_id",
        ];
        $sql=$queries[$report].$where;
        $groups=[
            'fleet'=>' GROUP BY v.vehicle_id,v.registration_number,v.vehicle_type,v.make,v.model,v.manufacture_year,v.seating_capacity,v.status,v.insurance_expiry,v.fitness_expiry,v.permit_expiry',
            'drivers'=>' GROUP BY dr.driver_id,dr.full_name,dr.phone,dr.license_number,dr.license_class,dr.license_expiry,dr.status',
            'routes'=>' GROUP BY r.route_id,r.route_code,r.route_name,r.start_location,r.end_location,r.status',
            'fees'=>' GROUP BY d.fee_demand_id,s.student_number,s.first_name,s.middle_name,s.last_name,p.plan_name,d.demand_number,d.period_start,d.period_end,d.demand_date,d.due_date,d.amount,d.currency_code,d.status',
        ];
        if(isset($groups[$report]))$sql.=$groups[$report];
        $sql.=' ORDER BY 1';
        $sql.=' LIMIT 1000';$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private function summary(int $tenant,int $institution):array
    {
        $row=$this->one("SELECT (SELECT COUNT(*) FROM trn_vehicles WHERE tenant_id=? AND institution_id=?) AS vehicles,(SELECT COUNT(*) FROM trn_drivers WHERE tenant_id=? AND institution_id=?) AS drivers,(SELECT COUNT(*) FROM trn_routes WHERE tenant_id=? AND institution_id=?) AS routes,(SELECT COUNT(*) FROM trn_student_allocations WHERE tenant_id=? AND institution_id=? AND status='active') AS active_allocations,(SELECT COUNT(*) FROM trn_transport_fee_demands WHERE tenant_id=? AND institution_id=? AND status IN ('issued','partially_paid','overdue')) AS open_demands,(SELECT COUNT(*) FROM trn_vehicle_maintenance WHERE tenant_id=? AND institution_id=? AND status IN ('scheduled','in_progress') AND next_service_due_date<=UTC_DATE()) AS maintenance_due,(SELECT COUNT(*) FROM trn_compliance_documents WHERE tenant_id=? AND institution_id=? AND status='active' AND expiry_date BETWEEN UTC_DATE() AND DATE_ADD(UTC_DATE(),INTERVAL 30 DAY)) AS compliance_expiring",[$tenant,$institution,$tenant,$institution,$tenant,$institution,$tenant,$institution,$tenant,$institution,$tenant,$institution,$tenant,$institution]);
        return ['Vehicles'=>$row['vehicles'],'Drivers'=>$row['drivers'],'Routes'=>$row['routes'],'Active student allocations'=>$row['active_allocations'],'Open fee demands'=>$row['open_demands'],'Maintenance due'=>$row['maintenance_due'],'Compliance expiring in 30 days'=>$row['compliance_expiring']];
    }
    private function columns(string $report):array
    {
        return match($report){
            'fleet'=>['registration_number'=>'Registration','vehicle_type'=>'Type','make'=>'Make','model'=>'Model','manufacture_year'=>'Year','seating_capacity'=>'Seats','status'=>'Status','active_students'=>'Active allocations','insurance_expiry'=>'Insurance expiry','fitness_expiry'=>'Fitness expiry','permit_expiry'=>'Permit expiry'],
            'drivers'=>['full_name'=>'Driver','phone'=>'Phone','license_number'=>'Licence number','license_class'=>'Licence class','license_expiry'=>'Licence expiry','status'=>'Status','active_allocations'=>'Active allocations'],
            'routes'=>['route_code'=>'Route code','route_name'=>'Route','start_location'=>'Start','end_location'=>'End','status'=>'Status','stop_count'=>'Stops','active_students'=>'Active allocations'],
            'allocations'=>['student_number'=>'Student number','student_name'=>'Student','enrollment_number'=>'Enrollment','route_code'=>'Route code','route_name'=>'Route','stop_name'=>'Stop','registration_number'=>'Vehicle','driver_name'=>'Driver','trip_type'=>'Trip type','start_date'=>'Start date','end_date'=>'End date','status'=>'Status'],
            'fees'=>['demand_number'=>'Demand number','student_number'=>'Student number','student_name'=>'Student','plan_name'=>'Fee plan','period_start'=>'Period start','period_end'=>'Period end','demand_date'=>'Demand date','due_date'=>'Due date','amount'=>'Demand amount','currency_code'=>'Currency','paid_amount'=>'Paid','balance'=>'Balance','status'=>'Status','receipts'=>'Receipts'],
            'maintenance'=>['registration_number'=>'Vehicle','service_type'=>'Service type','service_title'=>'Service','vendor_name'=>'Vendor','odometer_km'=>'Odometer km','cost_amount'=>'Cost','currency_code'=>'Currency','scheduled_date'=>'Scheduled','completed_date'=>'Completed','next_service_due_date'=>'Next service due','next_service_odometer_km'=>'Next service odometer','status'=>'Status'],
            default=>['registered_owner'=>'Vehicle / driver','owner_type'=>'Owner type','document_type'=>'Document type','document_number'=>'Document number','issue_date'=>'Issue date','expiry_date'=>'Expiry date','status'=>'Status','expiry_state'=>'Expiry state'],
        };
    }
    private function table(string $report,array $rows):string
    {
        $columns=$this->columns($report);$html='<div class="table-wrap"><table><thead><tr>';foreach($columns as $label)$html.='<th>'.$this->e($label).'</th>';$html.='</tr></thead><tbody>';
        foreach($rows as $row){$html.='<tr>';foreach(array_keys($columns) as $key)$html.='<td>'.$this->e((string)($row[$key]??'—')).'</td>';$html.='</tr>';}
        if($rows===[])$html.='<tr><td colspan="'.count($columns).'">No matching records.</td></tr>';
        return $html.'</tbody></table></div>';
    }
    private function scope(Request $request,string $permission):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access transport reports.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        $enabled=$this->one('SELECT is_enabled FROM trn_institution_settings WHERE tenant_id=? AND institution_id=?',[$user->tenantId,$institution]);
        if((int)($enabled['is_enabled']??1)!==1)return Response::html('Transport is disabled for this institution.',403);
        return [$user,$context];
    }
    private function allows($user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{return $this->rows($sql,$params)[0]??null;}
    private function input(Request $request,string $key):string{$value=$request->input($key,'');return is_scalar($value)?trim((string)$value):'';}
    private function id(Request $request,string $key):int{$value=$request->input($key,0);return is_scalar($value)&&ctype_digit((string)$value)?(int)$value:0;}
    private function date(Request $request,string $key):?string{$value=$this->input($request,$key);if($value==='')return null;if(!TransportPolicy::isValidIsoDate($value))throw new \InvalidArgumentException('Enter a valid date.');return $value;}
    private function csvValue(mixed $value):string{$value=(string)($value??'');return preg_match('/^[\s]*[=+@\-]/u',$value)===1?"'".$value:$value;}
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $context):Response
    {
        $i=(int)$context->institutionId;
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Transport reports</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1450px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:1.5rem;padding-top:1rem}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem}.grid article{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px}.grid p{font-size:1.4rem;font-weight:700;margin:.3rem 0}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;margin:.7rem 0;white-space:nowrap}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/transport?institution_id='.$i.'">Transport</a> · <a href="/transport/allocations?institution_id='.$i.'">Student allocations</a> · <a href="/transport/fees?institution_id='.$i.'">Transport fees</a> · <a href="/transport/maintenance?institution_id='.$i.'">Maintenance & compliance</a></nav>'.$body.'</main></body></html>');
    }
}
