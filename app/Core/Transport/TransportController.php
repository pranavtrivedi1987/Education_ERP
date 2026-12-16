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
use InvalidArgumentException;
use Throwable;

final class TransportController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'transport.index');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $settings=$this->one('SELECT * FROM trn_institution_settings WHERE tenant_id=? AND institution_id=?',[$tenant,$institution])
            ?? ['is_enabled'=>1,'emergency_contact_name'=>null,'emergency_contact_phone'=>null,'notes'=>null];
        $canSettings=$this->allows($user,$context,'transport.settings.view')||$this->allows($user,$context,'transport.settings.manage');
        $canVehicles=$this->allows($user,$context,'transport.vehicles.view')||$this->allows($user,$context,'transport.vehicles.manage');
        $canDrivers=$this->allows($user,$context,'transport.drivers.view')||$this->allows($user,$context,'transport.drivers.manage');
        $canRoutes=$this->allows($user,$context,'transport.routes.view')||$this->allows($user,$context,'transport.routes.manage');
        $vehicles=$canVehicles?$this->rows('SELECT * FROM trn_vehicles WHERE tenant_id=? AND institution_id=? ORDER BY registration_number LIMIT 300',[$tenant,$institution]):[];
        $drivers=$canDrivers?$this->rows('SELECT * FROM trn_drivers WHERE tenant_id=? AND institution_id=? ORDER BY full_name LIMIT 300',[$tenant,$institution]):[];
        $routes=$canRoutes?$this->rows('SELECT r.*,COUNT(s.route_stop_id) AS stop_count FROM trn_routes r LEFT JOIN trn_route_stops s ON s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.route_id=r.route_id AND s.status=\'active\' WHERE r.tenant_id=? AND r.institution_id=? GROUP BY r.route_id ORDER BY r.route_name LIMIT 300',[$tenant,$institution]):[];
        $stops=$canRoutes?$this->rows('SELECT s.*,r.route_code,r.route_name FROM trn_route_stops s INNER JOIN trn_routes r ON r.tenant_id=s.tenant_id AND r.institution_id=s.institution_id AND r.route_id=s.route_id WHERE s.tenant_id=? AND s.institution_id=? ORDER BY r.route_name,s.stop_sequence LIMIT 1000',[$tenant,$institution]):[];
        $enabled=(int)$settings['is_enabled']===1;
        $html='<h1>Transport management</h1><p>Institution transport settings, fleet, drivers, routes, student allocations, billing, maintenance and compliance.</p>';
        if($canSettings && $this->allows($user,$context,'transport.settings.manage')){
            $html.='<section><h2>Transport settings</h2><form method="post" action="/transport/settings">'.$this->hidden($context)
                .'<label><input type="checkbox" name="is_enabled" value="1"'.($enabled?' checked':'').'> Enable transport module for this institution</label>'
                .'<div class="grid"><label>Emergency contact name<input name="emergency_contact_name" maxlength="150" value="'.$this->e((string)($settings['emergency_contact_name']??'')).'"></label>'
                .'<label>Emergency contact phone<input name="emergency_contact_phone" maxlength="40" value="'.$this->e((string)($settings['emergency_contact_phone']??'')).'"></label></div>'
                .'<label>Notes<input name="notes" maxlength="500" value="'.$this->e((string)($settings['notes']??'')).'"></label><button>Save settings</button></form></section>';
        }
        if($canSettings&&!$this->allows($user,$context,'transport.settings.manage')){
            $html.='<section><h2>Transport settings</h2><p>Status: '.($enabled?'Enabled':'Disabled').'</p><p>Emergency contact: '.$this->e((string)($settings['emergency_contact_name']??'—')).' · '.$this->e((string)($settings['emergency_contact_phone']??'—')).'</p><p>'.$this->e((string)($settings['notes']??'')).'</p></section>';
        }
        if(!$enabled){$html.='<p><strong>Transport is disabled for this institution.</strong> Enable it in settings to manage vehicles, drivers and routes.</p>';return $this->page($html,$context);}
        if($canVehicles){
        if($this->allows($user,$context,'transport.vehicles.manage')){
            $html.='<section><h2>Add vehicle</h2><form method="post" action="/transport/vehicle">'.$this->hidden($context)
                .'<label>Registration number<input name="registration_number" maxlength="40" required></label>'
                .'<label>Vehicle type<select name="vehicle_type"><option value="bus">Bus</option><option value="minibus">Minibus</option><option value="van">Van</option><option value="car">Car</option><option value="other">Other</option></select></label>'
                .'<label>Make<input name="make" maxlength="100"></label><label>Model<input name="model" maxlength="100"></label>'
                .'<label>Manufacture year<input type="number" name="manufacture_year" min="1900" max="2100"></label>'
                .'<label>Seating capacity<input type="number" name="seating_capacity" min="1" max="100" required></label>'
                .'<label>Insurance expiry<input type="date" name="insurance_expiry"></label><label>Fitness expiry<input type="date" name="fitness_expiry"></label><label>Permit expiry<input type="date" name="permit_expiry"></label>'
                .'<label>Notes<input name="notes" maxlength="500"></label><button>Add vehicle</button></form></section>';
        }
        $html.='<section><h2>Vehicles</h2><table><tr><th>Registration</th><th>Type</th><th>Make / model</th><th>Seats</th><th>Insurance</th><th>Fitness</th><th>Status</th></tr>';
        foreach($vehicles as $v)$html.='<tr><td>'.$this->e($v['registration_number']).'</td><td>'.$this->e($v['vehicle_type']).'</td><td>'.$this->e(trim(($v['make']??'').' '.($v['model']??''))).'</td><td>'.(int)$v['seating_capacity'].'</td><td>'.$this->e((string)($v['insurance_expiry']??'—')).'</td><td>'.$this->e((string)($v['fitness_expiry']??'—')).'</td><td>'.$this->e($v['status']).$this->statusForm($context,'vehicle',(int)$v['vehicle_id'],$v['status'],$user,$context).'</td></tr>';
        if($vehicles===[])$html.='<tr><td colspan="7">No vehicles recorded.</td></tr>';
        $html.='</table></section>';
        }
        if($canDrivers){
        if($this->allows($user,$context,'transport.drivers.manage')){
            $html.='<section><h2>Add driver</h2><form method="post" action="/transport/driver">'.$this->hidden($context)
                .'<label>Full name<input name="full_name" maxlength="190" required></label><label>Phone<input name="phone" maxlength="40" required></label>'
                .'<label>Email<input type="email" name="email" maxlength="190"></label><label>Driving licence number<input name="license_number" maxlength="80" required></label>'
                .'<label>Licence class<input name="license_class" maxlength="60"></label><label>Licence expiry<input type="date" name="license_expiry" required></label>'
                .'<label>Linked staff ID (optional)<input type="number" name="staff_id" min="1"></label>'
                .'<label>Emergency contact name<input name="emergency_contact_name" maxlength="150"></label><label>Emergency contact phone<input name="emergency_contact_phone" maxlength="40"></label>'
                .'<label>Notes<input name="notes" maxlength="500"></label><button>Add driver</button></form></section>';
        }
        $html.='<section><h2>Drivers</h2><table><tr><th>Name</th><th>Phone</th><th>Licence</th><th>Class</th><th>Expiry</th><th>Status</th></tr>';
        foreach($drivers as $d)$html.='<tr><td>'.$this->e($d['full_name']).'</td><td>'.$this->e($d['phone']).'</td><td>'.$this->e($d['license_number']).'</td><td>'.$this->e((string)($d['license_class']??'—')).'</td><td>'.$this->e($d['license_expiry']).'</td><td>'.$this->e($d['status']).$this->statusForm($context,'driver',(int)$d['driver_id'],$d['status'],$user,$context).'</td></tr>';
        if($drivers===[])$html.='<tr><td colspan="6">No drivers recorded.</td></tr>';
        $html.='</table></section>';
        }
        if($canRoutes){
        if($this->allows($user,$context,'transport.routes.manage')){
            $html.='<section><h2>Create route</h2><form method="post" action="/transport/route">'.$this->hidden($context)
                .'<label>Route code<input name="route_code" maxlength="40" required></label><label>Route name<input name="route_name" maxlength="150" required></label>'
                .'<label>Start location<input name="start_location" maxlength="190" required></label><label>End location<input name="end_location" maxlength="190" required></label>'
                .'<label>Estimated duration (minutes)<input type="number" name="estimated_duration_minutes" min="1" max="1440"></label><label>Notes<input name="notes" maxlength="500"></label><button>Create route</button></form></section>';
            $html.='<section><h2>Add route stop</h2><form method="post" action="/transport/stop">'.$this->hidden($context)
                .'<label>Route<select name="route_id" required><option value="">Select route</option>';
            foreach($routes as $r)if($r['status']==='active')$html.='<option value="'.(int)$r['route_id'].'">'.$this->e($r['route_code'].' — '.$r['route_name']).'</option>';
            $html.='</select></label><label>Stop sequence<input type="number" name="stop_sequence" min="1" max="500" required></label>'
                .'<label>Stop name<input name="stop_name" maxlength="190" required></label><label>Landmark<input name="landmark" maxlength="255"></label>'
                .'<label>Pickup time<input type="time" name="pickup_time"></label><label>Drop-off time<input type="time" name="dropoff_time"></label><button>Add stop</button></form></section>';
        }
        $html.='<section><h2>Routes</h2><table><tr><th>Code</th><th>Route</th><th>From</th><th>To</th><th>Duration</th><th>Stops</th><th>Status</th></tr>';
        foreach($routes as $r)$html.='<tr><td>'.$this->e($r['route_code']).'</td><td>'.$this->e($r['route_name']).'</td><td>'.$this->e($r['start_location']).'</td><td>'.$this->e($r['end_location']).'</td><td>'.$this->e((string)($r['estimated_duration_minutes']??'—')).'</td><td>'.(int)$r['stop_count'].'</td><td>'.$this->e($r['status']).$this->statusForm($context,'route',(int)$r['route_id'],$r['status'],$user,$context).'</td></tr>';
        if($routes===[])$html.='<tr><td colspan="7">No routes configured.</td></tr>';
        $html.='</table></section><section><h2>Route stops</h2><table><tr><th>Route</th><th>Order</th><th>Stop</th><th>Landmark</th><th>Pickup</th><th>Drop-off</th><th>Status</th></tr>';
        foreach($stops as $s)$html.='<tr><td>'.$this->e($s['route_code'].' — '.$s['route_name']).'</td><td>'.(int)$s['stop_sequence'].'</td><td>'.$this->e($s['stop_name']).'</td><td>'.$this->e((string)($s['landmark']??'—')).'</td><td>'.$this->e((string)($s['pickup_time']??'—')).'</td><td>'.$this->e((string)($s['dropoff_time']??'—')).'</td><td>'.$this->e($s['status']).$this->statusForm($context,'stop',(int)$s['route_stop_id'],$s['status'],$user,$context).'</td></tr>';
        if($stops===[])$html.='<tr><td colspan="7">No stops configured.</td></tr>';
        $html.='</table></section>';
        }
        return $this->page($html,$context);
    }

    public function saveSettings(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.settings.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $name=$this->optional($request,'emergency_contact_name',150);$phone=$this->optional($request,'emergency_contact_phone',40);$notes=$this->optional($request,'notes',500);
        $enabled=$this->input($request,'is_enabled')==='1'?1:0;
        $q=$this->db->prepare('INSERT INTO trn_institution_settings (tenant_id,institution_id,is_enabled,emergency_contact_name,emergency_contact_phone,notes,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE is_enabled=VALUES(is_enabled),emergency_contact_name=VALUES(emergency_contact_name),emergency_contact_phone=VALUES(emergency_contact_phone),notes=VALUES(notes),updated_by_user_id=VALUES(updated_by_user_id)');
        $q->execute([$tenant,$institution,$enabled,$name,$phone,$notes,$user->userId,$user->userId]);
        $this->audit($tenant,$institution,$user->userId,'transport.settings.updated','trn_institution_settings',$institution);
        return Response::redirect('/transport?institution_id='.$institution);
    }

    public function createVehicle(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.vehicles.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $reg=strtoupper($this->required($request,'registration_number',40));
            $type=$this->input($request,'vehicle_type');if(!in_array($type,['bus','minibus','van','car','other'],true))throw new InvalidArgumentException('Select a valid vehicle type.');
            $make=$this->optional($request,'make',100);$model=$this->optional($request,'model',100);
            $year=$this->optional($request,'manufacture_year',4);if($year!==null&&(!ctype_digit($year)||(int)$year<1900||(int)$year>2100))throw new InvalidArgumentException('Enter a valid manufacture year.');
            $capacity=$this->id($request,'seating_capacity');TransportPolicy::validateCapacity($capacity);
            $insurance=$this->date($request,'insurance_expiry');$fitness=$this->date($request,'fitness_expiry');$permit=$this->date($request,'permit_expiry');
            foreach(['insurance_expiry'=>$insurance,'fitness_expiry'=>$fitness,'permit_expiry'=>$permit] as $key=>$value)if($this->input($request,$key)!==''&&$value===null)throw new InvalidArgumentException('Enter valid vehicle document expiry dates.');
            $notes=$this->optional($request,'notes',500);
            $q=$this->db->prepare('INSERT INTO trn_vehicles (tenant_id,institution_id,registration_number,vehicle_type,make,model,manufacture_year,seating_capacity,insurance_expiry,fitness_expiry,permit_expiry,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$reg,$type,$make,$model,$year===null?null:(int)$year,$capacity,$insurance,$fitness,$permit,$notes,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($tenant,$institution,$user->userId,'transport.vehicle.created','trn_vehicles',$id);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Transport vehicle creation failed: '.$e->getMessage());return Response::html('Unable to add vehicle. Check its registration number is unique.',409);}
        return Response::redirect('/transport?institution_id='.$institution);
    }

    public function createDriver(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.drivers.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $name=$this->required($request,'full_name',190);$phone=$this->required($request,'phone',40);
            $email=$this->optional($request,'email',190);if($email!==null&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid email address.');
            $license=$this->required($request,'license_number',80);$class=$this->optional($request,'license_class',60);
            $expiry=$this->date($request,'license_expiry');if($expiry===null)throw new InvalidArgumentException('Enter a valid licence expiry date.');
            $staff=$this->id($request,'staff_id');if($staff>0&&!$this->one('SELECT staff_id FROM hr_staff_members WHERE tenant_id=? AND institution_id=? AND staff_id=?',[$tenant,$institution,$staff]))throw new InvalidArgumentException('Linked staff record was not found in this institution.');
            $emergencyName=$this->optional($request,'emergency_contact_name',150);$emergencyPhone=$this->optional($request,'emergency_contact_phone',40);$notes=$this->optional($request,'notes',500);
            $q=$this->db->prepare('INSERT INTO trn_drivers (tenant_id,institution_id,staff_id,full_name,phone,email,license_number,license_class,license_expiry,emergency_contact_name,emergency_contact_phone,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$staff?:null,$name,$phone,$email,$license,$class,$expiry,$emergencyName,$emergencyPhone,$notes,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($tenant,$institution,$user->userId,'transport.driver.created','trn_drivers',$id);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Transport driver creation failed: '.$e->getMessage());return Response::html('Unable to add driver. Check licence uniqueness and linked staff record.',409);}
        return Response::redirect('/transport?institution_id='.$institution);
    }

    public function createRoute(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.routes.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $code=strtoupper($this->required($request,'route_code',40));$name=$this->required($request,'route_name',150);
            $start=$this->required($request,'start_location',190);$end=$this->required($request,'end_location',190);
            $duration=$this->input($request,'estimated_duration_minutes');$minutes=null;
            if($duration!==''){if(!ctype_digit($duration)||(int)$duration<1||(int)$duration>1440)throw new InvalidArgumentException('Duration must be between 1 and 1440 minutes.');$minutes=(int)$duration;}
            $notes=$this->optional($request,'notes',500);
            $q=$this->db->prepare('INSERT INTO trn_routes (tenant_id,institution_id,route_code,route_name,start_location,end_location,estimated_duration_minutes,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$code,$name,$start,$end,$minutes,$notes,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($tenant,$institution,$user->userId,'transport.route.created','trn_routes',$id);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Transport route creation failed: '.$e->getMessage());return Response::html('Unable to create route. Check that its code is unique.',409);}
        return Response::redirect('/transport?institution_id='.$institution);
    }

    public function createStop(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'transport.routes.manage',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $route=$this->id($request,'route_id');$sequence=$this->id($request,'stop_sequence');
            if($route<1)throw new InvalidArgumentException('Select a route.');TransportPolicy::validateStopSequence($sequence);
            if(!$this->one("SELECT route_id FROM trn_routes WHERE tenant_id=? AND institution_id=? AND route_id=? AND status='active'",[$tenant,$institution,$route]))throw new InvalidArgumentException('Select an active route from this institution.');
            $name=$this->required($request,'stop_name',190);$landmark=$this->optional($request,'landmark',255);
            $pickup=$this->time($request,'pickup_time');$dropoff=$this->time($request,'dropoff_time');
            foreach(['pickup_time'=>$pickup,'dropoff_time'=>$dropoff] as $key=>$value)if($this->input($request,$key)!==''&&$value===null)throw new InvalidArgumentException('Enter valid stop times.');
            $q=$this->db->prepare('INSERT INTO trn_route_stops (tenant_id,institution_id,route_id,stop_sequence,stop_name,landmark,pickup_time,dropoff_time) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$route,$sequence,$name,$landmark,$pickup,$dropoff]);
            $id=(int)$this->db->lastInsertId();$this->audit($tenant,$institution,$user->userId,'transport.route_stop.created','trn_route_stops',$id);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Transport stop creation failed: '.$e->getMessage());return Response::html('Unable to add stop. Check route order uniqueness.',409);}
        return Response::redirect('/transport?institution_id='.$institution);
    }

    public function updateStatus(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $type=$this->input($request,'record_type');$map=['vehicle'=>['trn_vehicles','vehicle_id','transport.vehicles.manage',['active','maintenance','inactive','retired']],'driver'=>['trn_drivers','driver_id','transport.drivers.manage',['active','on_leave','suspended','inactive']],'route'=>['trn_routes','route_id','transport.routes.manage',['active','inactive']],'stop'=>['trn_route_stops','route_stop_id','transport.routes.manage',['active','inactive']]];
        if(!isset($map[$type]))return Response::html('Invalid transport record type.',422);
        [$table,$key,$permission,$allowed]=$map[$type];
        $scope=$this->scope($request,$permission,true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'record_id');$status=$this->input($request,'status');
        if($id<1||!in_array($status,$allowed,true))return Response::html('Select a valid record and status.',422);
        $q=$this->db->prepare("UPDATE {$table} SET status=? WHERE tenant_id=? AND institution_id=? AND {$key}=?");
        $q->execute([$status,$tenant,$institution,$id]);if($q->rowCount()!==1)return Response::html('Transport record not found or unchanged.',404);
        $this->audit($tenant,$institution,$user->userId,'transport.'.$type.'.status_updated',$table,$id);
        return Response::redirect('/transport?institution_id='.$institution);
    }

    private function scope(Request $r,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            $authorization=new AuthorizationService($this->db);
            if($permission==='transport.index'){
                $allowed=false;
                foreach(['transport.settings.view','transport.settings.manage','transport.vehicles.view','transport.vehicles.manage','transport.drivers.view','transport.drivers.manage','transport.routes.view','transport.routes.manage'] as $candidate){
                    if($authorization->allows($user,$candidate,$context)){$allowed=true;break;}
                }
                if(!$allowed)return Response::html('You do not have permission or the transport module is not enabled.',403);
            }elseif(!$authorization->allows($user,$permission,$context)){
                return Response::html('You do not have permission or the transport module is not enabled.',403);
            }
        }catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        if($permission!=='transport.index'&&!str_starts_with($permission,'transport.settings.')&&!(int)($this->one('SELECT is_enabled FROM trn_institution_settings WHERE tenant_id=? AND institution_id=?',[$user->tenantId,$institution])['is_enabled']??1))return Response::html('Transport is disabled for this institution.',403);
        return [$user,$context];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function statusForm(TenantContext $c,string $type,int $id,string $status,$u,TenantContext $ctx):string
    {
        $permission=['vehicle'=>'transport.vehicles.manage','driver'=>'transport.drivers.manage','route'=>'transport.routes.manage','stop'=>'transport.routes.manage'][$type];
        if(!$this->allows($u,$ctx,$permission))return '';
        $options=['vehicle'=>['active','maintenance','inactive','retired'],'driver'=>['active','on_leave','suspended','inactive'],'route'=>['active','inactive'],'stop'=>['active','inactive']][$type];
        $html='<form method="post" action="/transport/status" style="display:inline">'.$this->hidden($c).'<input type="hidden" name="record_type" value="'.$type.'"><input type="hidden" name="record_id" value="'.$id.'"><select name="status">';
        foreach($options as $option)$html.='<option value="'.$option.'"'.($status===$option?' selected':'').'>'.ucwords(str_replace('_',' ',$option)).'</option>';
        return $html.'</select><button>Save</button></form>';
    }
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{$rows=$this->rows($sql,$params);return $rows[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $key):string{$v=$r->input($key,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $key):int{$v=$r->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $r,string $key,int $max):string{$v=$this->input($r,$key);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$key);return $v;}
    private function optional(Request $r,string $key,int $max):?string{$v=$this->input($r,$key);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$key);return $v===''?null:$v;}
    private function date(Request $r,string $key):?string{$v=$this->input($r,$key);if($v==='')return null;return TransportPolicy::isValidIsoDate($v)?$v:null;}
    private function time(Request $r,string $key):?string{$v=$this->input($r,$key);if($v==='')return null;return TransportPolicy::normalizeTime($v);}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function audit(int $tenant,int $institution,int $user,string $event,string $entity,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$tenant,$institution,$user,$event,'transport',$entity,(string)$id]);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Transport</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav{margin-bottom:1rem}a{color:#1d4ed8}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:.5rem}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:180px}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/transport?institution_id='.$i.'">Transport</a> · <a href="/transport/allocations?institution_id='.$i.'">Student allocations</a> · <a href="/transport/fees?institution_id='.$i.'">Transport fees</a> · <a href="/transport/maintenance?institution_id='.$i.'">Maintenance & compliance</a> · <a href="/transport/reports?institution_id='.$i.'">Registers & reports</a></nav>'.$body.'</main></body></html>');}
}
