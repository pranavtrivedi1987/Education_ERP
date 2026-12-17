<?php

declare(strict_types=1);

namespace EducationERP\Core\Transport;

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

final class VehicleComplianceController
{
    public function __construct(
        private readonly PDO $db,
        private readonly TransportComplianceStorage $storage = new TransportComplianceStorage()
    ) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'transport.operations.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $canMaintenance=$this->allows($user,$context,'transport.maintenance.view')||$this->allows($user,$context,'transport.maintenance.manage');
        $canCompliance=$this->allows($user,$context,'transport.compliance.view')||$this->allows($user,$context,'transport.compliance.manage');
        $canVehicleManage=$this->allows($user,$context,'transport.vehicles.view')||$this->allows($user,$context,'transport.vehicles.manage')||$this->allows($user,$context,'transport.maintenance.manage')||$this->allows($user,$context,'transport.compliance.manage');
        $canDriverManage=$this->allows($user,$context,'transport.drivers.view')||$this->allows($user,$context,'transport.drivers.manage')||$this->allows($user,$context,'transport.compliance.manage');
        $vehicles=$canVehicleManage?$this->rows("SELECT vehicle_id,registration_number,vehicle_type,status FROM trn_vehicles WHERE tenant_id=? AND institution_id=? ORDER BY registration_number",[$tenant,$institution]):[];
        $drivers=$canDriverManage?$this->rows("SELECT driver_id,full_name,license_number,status FROM trn_drivers WHERE tenant_id=? AND institution_id=? ORDER BY full_name",[$tenant,$institution]):[];
        $body='<h1>Vehicle maintenance and compliance</h1><p>Maintenance work history, vehicle/driver certificates, expiry monitoring and private document storage.</p><p><a href="/transport?institution_id='.$institution.'">Transport fleet</a> · <a href="/transport/allocations?institution_id='.$institution.'">Student allocations</a> · <a href="/transport/fees?institution_id='.$institution.'">Transport fees</a></p>';

        if($canMaintenance){
            $records=$this->rows("SELECT m.*,v.registration_number FROM trn_vehicle_maintenance m INNER JOIN trn_vehicles v ON v.tenant_id=m.tenant_id AND v.institution_id=m.institution_id AND v.vehicle_id=m.vehicle_id WHERE m.tenant_id=? AND m.institution_id=? ORDER BY m.scheduled_date DESC,m.maintenance_id DESC LIMIT 500",[$tenant,$institution]);
            if($this->allows($user,$context,'transport.maintenance.manage')){
                $body.='<section><h2>Record maintenance</h2><form method="post" action="/transport/maintenance/create">'.$this->hidden($context).'<div class="grid"><label>Vehicle<select name="vehicle_id" required><option value="">Select vehicle</option>';
                foreach($vehicles as $v)if($v['status']!=='retired')$body.='<option value="'.(int)$v['vehicle_id'].'">'.$this->e($v['registration_number'].' · '.$v['vehicle_type']).'</option>';
                $body.='</select></label><label>Service type<select name="service_type"><option value="preventive">Preventive</option><option value="repair">Repair</option><option value="inspection">Inspection</option><option value="tyre">Tyre</option><option value="other">Other</option></select></label><label>Work description<input name="service_title" maxlength="190" required></label><label>Scheduled date<input type="date" name="scheduled_date" required></label><label>Completed date<input type="date" name="completed_date"></label><label>Odometer (km)<input type="number" name="odometer_km" min="0" max="9999999"></label><label>Next service due date<input type="date" name="next_service_due_date"></label><label>Next service odometer (km)<input type="number" name="next_service_odometer_km" min="0" max="9999999"></label><label>Workshop / vendor<input name="vendor_name" maxlength="190"></label><label>Invoice reference<input name="invoice_reference" maxlength="120"></label><label>Cost (INR)<input type="number" name="cost_amount" min="0" step="0.01" value="0.00" required></label><label>Status<select name="status"><option value="scheduled">Scheduled</option><option value="in_progress">In progress</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label></div><label>Notes<input name="notes" maxlength="1000"></label><button>Save maintenance record</button></form></section>';
            }
            $body.='<section><h2>Maintenance history</h2><table><tr><th>Vehicle</th><th>Service</th><th>Scheduled / completed</th><th>Odometer</th><th>Next service</th><th>Vendor</th><th>Cost</th><th>Status</th></tr>';
            foreach($records as $m){$body.='<tr><td>'.$this->e($m['registration_number']).'</td><td>'.$this->e($m['service_type'].' · '.$m['service_title']).'</td><td>'.$this->e($m['scheduled_date'].' / '.($m['completed_date']??'—')).'</td><td>'.$this->e((string)($m['odometer_km']??'—')).'</td><td>'.$this->e((string)($m['next_service_due_date']??'—')).'<br>'.$this->e((string)($m['next_service_odometer_km']??'—')).'</td><td>'.$this->e((string)($m['vendor_name']??'—')).'</td><td>'.$this->e($m['currency_code'].' '.$m['cost_amount']).'</td><td>'.$this->e($m['status']);
                if($this->allows($user,$context,'transport.maintenance.manage')&&in_array($m['status'],['scheduled','in_progress'],true))$body.='<form method="post" action="/transport/maintenance/status">'.$this->hidden($context).'<input type="hidden" name="maintenance_id" value="'.(int)$m['maintenance_id'].'"><select name="status"><option value="in_progress">In progress</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select><label>Completion date<input type="date" name="completed_date"></label><button>Update</button></form>';
                $body.='</td></tr>';}
            if($records===[])$body.='<tr><td colspan="8">No maintenance records yet.</td></tr>';
            $body.='</table></section>';
        }

        if($canCompliance){
            $documents=$this->rows("SELECT d.*,v.registration_number,dr.full_name,f.scan_status,f.original_filename,CASE WHEN d.status='revoked' THEN 'revoked' WHEN d.expiry_date IS NULL THEN 'no expiry' WHEN d.expiry_date<UTC_DATE() THEN 'expired' WHEN d.expiry_date<=DATE_ADD(UTC_DATE(),INTERVAL 30 DAY) THEN 'expiring soon' ELSE 'valid' END AS expiry_state FROM trn_compliance_documents d LEFT JOIN trn_vehicles v ON v.tenant_id=d.tenant_id AND v.institution_id=d.institution_id AND v.vehicle_id=d.vehicle_id LEFT JOIN trn_drivers dr ON dr.tenant_id=d.tenant_id AND dr.institution_id=d.institution_id AND dr.driver_id=d.driver_id LEFT JOIN sys_file_registry f ON f.tenant_id=d.tenant_id AND f.institution_id=d.institution_id AND f.storage_key=d.storage_key AND f.owner_module='transport' AND f.owner_record_id=d.document_id WHERE d.tenant_id=? AND d.institution_id=? ORDER BY d.expiry_date IS NULL,d.expiry_date,d.document_id DESC LIMIT 500",[$tenant,$institution]);
            if($this->allows($user,$context,'transport.compliance.manage')){
                $body.='<section><h2>Register compliance document</h2><form method="post" enctype="multipart/form-data" action="/transport/compliance/create">'.$this->hidden($context).'<div class="grid"><label>Record belongs to<select name="owner_type" required><option value="vehicle">Vehicle</option><option value="driver">Driver</option></select></label><label>Vehicle<select name="vehicle_id"><option value="">Select vehicle</option>';
                foreach($vehicles as $v)$body.='<option value="'.(int)$v['vehicle_id'].'">'.$this->e($v['registration_number']).'</option>';
                $body.='</select></label><label>Driver<select name="driver_id"><option value="">Select driver</option>';
                foreach($drivers as $d)$body.='<option value="'.(int)$d['driver_id'].'">'.$this->e($d['full_name']).'</option>';
                $body.='</select></label><label>Document type<select name="document_type" required><option value="vehicle_registration">Vehicle registration</option><option value="insurance">Insurance</option><option value="fitness_certificate">Fitness certificate</option><option value="route_permit">Route permit</option><option value="pollution_certificate">Pollution certificate</option><option value="driver_license">Driver licence</option><option value="other">Other</option></select></label><label>Document number<input name="document_number" maxlength="120"></label><label>Issuing authority<input name="issuing_authority" maxlength="190"></label><label>Issue date<input type="date" name="issue_date"></label><label>Expiry date<input type="date" name="expiry_date"></label><label>Attachment (PDF/JPEG/PNG/WEBP, max 10 MB)<input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"></label></div><label>Notes<input name="notes" maxlength="1000"></label><button>Save compliance record</button></form><p>Attachments are stored outside the public web root and remain unavailable for download until the configured security scanner marks them clean.</p></section>';
            }
            $body.='<section><h2>Compliance register and expiry alerts</h2><table><tr><th>Owner</th><th>Document</th><th>Number / authority</th><th>Issue / expiry</th><th>State</th><th>Attachment</th><th>Action</th></tr>';
            foreach($documents as $d){$owner=$d['vehicle_id']!==null?'Vehicle · '.$d['registration_number']:'Driver · '.$d['full_name'];$body.='<tr><td>'.$this->e($owner).'</td><td>'.$this->e(str_replace('_',' ',$d['document_type'])).'</td><td>'.$this->e((string)($d['document_number']??'—')).'<br>'.$this->e((string)($d['issuing_authority']??'—')).'</td><td>'.$this->e((string)($d['issue_date']??'—').' / '.(string)($d['expiry_date']??'—')).'</td><td>'.$this->e($d['expiry_state']).'</td><td>';
                if($d['storage_key']===null)$body.='—';elseif($d['scan_status']==='clean'&&$this->allows($user,$context,'transport.compliance.download'))$body.='<a href="/transport/compliance/download?institution_id='.$institution.'&document_id='.(int)$d['document_id'].'">'.$this->e((string)$d['original_filename']).'</a>';else $body.=$this->e((string)($d['scan_status']??'pending')).' · '.$this->e((string)($d['original_filename']??'file'));
                $body.='</td><td>';
                if($d['status']==='active'&&$this->allows($user,$context,'transport.compliance.manage'))$body.='<form method="post" action="/transport/compliance/revoke">'.$this->hidden($context).'<input type="hidden" name="document_id" value="'.(int)$d['document_id'].'"><button>Revoke</button></form>';
                $body.='</td></tr>';}
            if($documents===[])$body.='<tr><td colspan="7">No compliance documents registered.</td></tr>';
            $body.='</table></section>';
        }
        return $this->page($body,$context);
    }

    public function createMaintenance(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.maintenance.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$t=$user->tenantId;$i=(int)$context->institutionId;
        try{
            $vehicleId=$this->id($request,'vehicle_id');$service=$this->input($request,'service_type');VehicleMaintenancePolicy::validateServiceType($service);
            $title=$this->required($request,'service_title',190);$scheduled=$this->required($request,'scheduled_date',10);$completed=$this->date($request,'completed_date');$next=$this->date($request,'next_service_due_date');
            VehicleMaintenancePolicy::validateDates($scheduled,$completed,$next);
            $odometer=VehicleMaintenancePolicy::validateOdometer($this->input($request,'odometer_km'));$nextOdometer=VehicleMaintenancePolicy::validateOdometer($this->input($request,'next_service_odometer_km'));
            if($odometer!==null&&$nextOdometer!==null&&$nextOdometer<=$odometer)throw new \InvalidArgumentException('Next service odometer must be greater than the current reading.');
            $status=$this->input($request,'status');VehicleMaintenancePolicy::validateMaintenanceStatus($status);
            if($status==='completed'&&$completed===null)throw new \InvalidArgumentException('A completion date is required for completed work.');
            if($status!=='completed'&&$completed!==null)throw new \InvalidArgumentException('Only completed work may have a completion date.');
            $cost=VehicleMaintenancePolicy::validateCost($this->required($request,'cost_amount',30));
            $vehicle=$this->one("SELECT vehicle_id FROM trn_vehicles WHERE tenant_id=? AND institution_id=? AND vehicle_id=? AND status<>'retired'",[$t,$i,$vehicleId]);if(!$vehicle)throw new \InvalidArgumentException('Select an active institution vehicle.');
            $this->db->beginTransaction();
            $q=$this->db->prepare("INSERT INTO trn_vehicle_maintenance (tenant_id,institution_id,vehicle_id,service_type,service_title,scheduled_date,completed_date,odometer_km,next_service_due_date,next_service_odometer_km,vendor_name,invoice_reference,cost_amount,currency_code,status,notes,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'INR',?,?,?,?)");
            $q->execute([$t,$i,$vehicleId,$service,$title,$scheduled,$completed,$odometer,$next,$nextOdometer,$this->optional($request,'vendor_name',190),$this->optional($request,'invoice_reference',120),$cost,$status,$this->optional($request,'notes',1000),$user->userId,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($request,$t,$i,$user->userId,'transport.maintenance.created','trn_vehicle_maintenance',$id,['vehicle_id'=>$vehicleId,'status'=>$status]);$this->db->commit();
            return Response::redirect('/transport/maintenance?institution_id='.$i);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Transport maintenance creation failed: '.$e->getMessage());return Response::html('Unable to save maintenance record.',409);}
    }

    public function updateMaintenanceStatus(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.maintenance.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$t=$user->tenantId;$i=(int)$context->institutionId;$id=$this->id($request,'maintenance_id');$status=$this->input($request,'status');
        try{
            VehicleMaintenancePolicy::validateMaintenanceStatus($status);
            $row=$this->one("SELECT status,scheduled_date FROM trn_vehicle_maintenance WHERE tenant_id=? AND institution_id=? AND maintenance_id=?",[$t,$i,$id]);if(!$row)return Response::html('Maintenance record not found.',404);
            if($row['status']==='completed'||$row['status']==='cancelled')return Response::html('Completed or cancelled maintenance records cannot be reopened.',409);
            if(!in_array($status,['in_progress','completed','cancelled'],true))throw new \InvalidArgumentException('Choose a valid next maintenance state.');
            $completed=$this->date($request,'completed_date');
            if($status==='completed'&&($completed===null||$completed<$row['scheduled_date']))throw new \InvalidArgumentException('Enter a valid completion date on or after the scheduled date.');
            if($status!=='completed'&&$completed!==null)throw new \InvalidArgumentException('A completion date is allowed only when completing the work.');
            $this->db->beginTransaction();$q=$this->db->prepare("UPDATE trn_vehicle_maintenance SET status=?,completed_date=?,updated_by_user_id=? WHERE tenant_id=? AND institution_id=? AND maintenance_id=?");
            $q->execute([$status,$completed,$user->userId,$t,$i,$id]);$this->audit($request,$t,$i,$user->userId,'transport.maintenance.status_updated','trn_vehicle_maintenance',$id,['status'=>$status]);$this->db->commit();return Response::redirect('/transport/maintenance?institution_id='.$i);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Transport maintenance status update failed: '.$e->getMessage());return Response::html('Unable to update maintenance record.',409);}
    }

    public function createComplianceDocument(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.compliance.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$t=$user->tenantId;$i=(int)$context->institutionId;$stored=null;$committed=false;
        try{
            $ownerType=$this->input($request,'owner_type');$vehicleId=$this->id($request,'vehicle_id');$driverId=$this->id($request,'driver_id');$type=$this->input($request,'document_type');VehicleMaintenancePolicy::validateDocumentType($type);
            if($ownerType==='vehicle'&&$vehicleId>0&&$driverId===0){if($type==='driver_license')throw new \InvalidArgumentException('Driver licences must be attached to a driver.');$owner=$this->one('SELECT vehicle_id FROM trn_vehicles WHERE tenant_id=? AND institution_id=? AND vehicle_id=?',[$t,$i,$vehicleId]);if(!$owner)throw new \InvalidArgumentException('Select a vehicle in this institution.');$driverId=null;}
            elseif($ownerType==='driver'&&$driverId>0&&$vehicleId===0){if($type!=='driver_license'&&$type!=='other')throw new \InvalidArgumentException('Choose a driver licence or other driver document for a driver.');$owner=$this->one('SELECT driver_id FROM trn_drivers WHERE tenant_id=? AND institution_id=? AND driver_id=?',[$t,$i,$driverId]);if(!$owner)throw new \InvalidArgumentException('Select a driver in this institution.');$vehicleId=null;}
            else throw new \InvalidArgumentException('Choose exactly one vehicle or driver owner.');
            $issued=$this->date($request,'issue_date');$expires=$this->date($request,'expiry_date');VehicleMaintenancePolicy::validateDocumentDates($issued,$expires);
            $this->db->beginTransaction();
            $q=$this->db->prepare("INSERT INTO trn_compliance_documents (tenant_id,institution_id,vehicle_id,driver_id,document_type,document_number,issuing_authority,issue_date,expiry_date,notes,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
            $q->execute([$t,$i,$vehicleId,$driverId,$type,$this->optional($request,'document_number',120),$this->optional($request,'issuing_authority',190),$issued,$expires,$this->optional($request,'notes',1000),$user->userId,$user->userId]);
            $documentId=(int)$this->db->lastInsertId();$upload=$request->file('document');
            if($upload!==null&&($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                $stored=$this->storage->store($upload,$t,$i,$documentId);
                $q=$this->db->prepare("UPDATE trn_compliance_documents SET storage_key=? WHERE tenant_id=? AND institution_id=? AND document_id=?");$q->execute([$stored['storage_key'],$t,$i,$documentId]);
                $q=$this->db->prepare("INSERT INTO sys_file_registry (tenant_id,institution_id,storage_key,original_filename,detected_mime_type,file_extension,file_size_bytes,checksum_sha256,owner_module,owner_record_id,uploaded_by_user_id,scan_status) VALUES (?,?,?,?,?,?,?,?, 'transport',?,?, 'pending')");
                $q->execute([$t,$i,$stored['storage_key'],$stored['original_filename'],$stored['mime_type'],$stored['file_extension'],$stored['file_size_bytes'],$stored['checksum_sha256'],$documentId,$user->userId]);
            }
            $this->audit($request,$t,$i,$user->userId,'transport.compliance.document_created','trn_compliance_documents',$documentId,['document_type'=>$type,'vehicle_id'=>$vehicleId,'driver_id'=>$driverId,'has_attachment'=>$stored!==null]);
            $this->db->commit();$committed=true;
            return Response::redirect('/transport/maintenance?institution_id='.$i);
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();if($stored!==null&&!$committed)$this->storage->delete($stored['storage_key']);return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();if($stored!==null&&!$committed)$this->storage->delete($stored['storage_key']);error_log('Transport compliance document creation failed: '.$e->getMessage());return Response::html('Unable to save compliance document. Check file type and size.',409);}
    }

    public function revokeComplianceDocument(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.compliance.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$t=$user->tenantId;$i=(int)$context->institutionId;$id=$this->id($request,'document_id');
        $this->db->beginTransaction();try{$q=$this->db->prepare("UPDATE trn_compliance_documents SET status='revoked',updated_by_user_id=? WHERE tenant_id=? AND institution_id=? AND document_id=? AND status='active'");
        $q->execute([$user->userId,$t,$i,$id]);if($q->rowCount()!==1){$this->db->rollBack();return Response::html('Active compliance record not found.',404);}
        $this->audit($request,$t,$i,$user->userId,'transport.compliance.document_revoked','trn_compliance_documents',$id,['status'=>'revoked']);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Transport compliance revocation failed: '.$e->getMessage());return Response::html('Unable to revoke compliance record.',409);}
        return Response::redirect('/transport/maintenance?institution_id='.$i);
    }

    public function downloadComplianceDocument(Request $request): Response
    {
        $scope=$this->scope($request,'transport.compliance.download');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$t=$user->tenantId;$i=(int)$context->institutionId;$id=$this->id($request,'document_id');
        $row=$this->one("SELECT d.storage_key,f.original_filename,f.detected_mime_type,f.checksum_sha256 FROM trn_compliance_documents d INNER JOIN sys_file_registry f ON f.tenant_id=d.tenant_id AND f.institution_id=d.institution_id AND f.storage_key=d.storage_key AND f.owner_module='transport' AND f.owner_record_id=d.document_id AND f.scan_status='clean' WHERE d.tenant_id=? AND d.institution_id=? AND d.document_id=? AND d.status='active'",[$t,$i,$id]);
        if(!$row)return Response::html('Compliance file not found or not security-cleared.',404);
        $path=$this->storage->resolve((string)$row['storage_key']);if($path===null||!is_readable($path))return Response::html('Compliance file not found.',404);
        $expectedChecksum=(string)($row['checksum_sha256']??'');$actualChecksum=hash_file('sha256',$path);
        if(!preg_match('/^[a-f0-9]{64}$/D',$expectedChecksum)||!is_string($actualChecksum)||!hash_equals($expectedChecksum,$actualChecksum))return Response::html('Compliance file integrity verification failed.',409);
        $content=file_get_contents($path);if(!is_string($content))return Response::html('Compliance file could not be read.',500);
        return Response::download($content,(string)$row['original_filename'],(string)$row['detected_mime_type']);
    }

    private function scope(Request $request,string $permission):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);$auth=new AuthorizationService($this->db);
            if($permission==='transport.operations.view'){
                $allowed=false;foreach(['transport.maintenance.view','transport.maintenance.manage','transport.compliance.view','transport.compliance.manage'] as $candidate){if($auth->allows($user,$candidate,$context)){$allowed=true;break;}}
                if(!$allowed)return Response::html('You do not have permission for vehicle maintenance or compliance.',403);
            }elseif(!$auth->allows($user,$permission,$context))return Response::html('You do not have permission for this transport operation.',403);
        }catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        if(!(int)($this->one('SELECT is_enabled FROM trn_institution_settings WHERE tenant_id=? AND institution_id=?',[$user->tenantId,$institution])['is_enabled']??1))return Response::html('Transport is disabled for this institution.',403);
        return [$user,$context];
    }

    private function allows($user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{return $this->rows($sql,$params)[0]??null;}
    private function hidden(TenantContext $context):string{return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $request,string $key):string{$v=$request->input($key,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $request,string $key):int{$v=$request->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $request,string $key,int $max):string{$v=$this->input($request,$key);if($v===''||mb_strlen($v)>$max)throw new \InvalidArgumentException('A required field is missing or too long.');return $v;}
    private function optional(Request $request,string $key,int $max):?string{$v=$this->input($request,$key);if(mb_strlen($v)>$max)throw new \InvalidArgumentException('A field exceeds its allowed length.');return $v===''?null:$v;}
    private function date(Request $request,string $key):?string{$v=$this->input($request,$key);if($v==='')return null;if(!TransportPolicy::isValidIsoDate($v))throw new \InvalidArgumentException('Enter a valid date.');return $v;}
    private function csrf(Request $request):bool{return CsrfTokenManager::isValid($this->input($request,'csrf_token'));}
    private function audit(Request $request,int $tenant,int $institution,int $user,string $event,string $entity,int $id,array $data):void
    {
        $ip=$request->server('REMOTE_ADDR');if(!is_string($ip)||filter_var($ip,FILTER_VALIDATE_IP)===false)$ip=null;$agent=$request->header('user-agent');if($agent!==null)$agent=mb_substr($agent,0,500);
        $q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$tenant,$institution,$user,$event,'transport',$entity,(string)$id,$ip,$agent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $context):Response
    {
        $i=(int)$context->institutionId;$html='<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Transport maintenance and compliance</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1400px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:1.5rem;padding-top:1rem}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.5rem}label{display:flex;flex-direction:column;gap:.35rem;margin:.4rem 0}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.6rem .9rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/transport?institution_id='.$i.'">Transport</a><a href="/transport/maintenance?institution_id='.$i.'">Maintenance & compliance</a><a href="/transport/allocations?institution_id='.$i.'">Student allocations</a><a href="/transport/fees?institution_id='.$i.'">Transport fees</a><a href="/transport/reports?institution_id='.$i.'">Registers & reports</a></nav>'.$body.'</main></body></html>';
        return Response::html($html);
    }
}
