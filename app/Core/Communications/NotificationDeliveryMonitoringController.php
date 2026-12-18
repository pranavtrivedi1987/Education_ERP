<?php

declare(strict_types=1);

namespace EducationERP\Core\Communications;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;
use RuntimeException;
use Throwable;

final class NotificationDeliveryMonitoringController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'notifications.delivery.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $status=$this->input($request,'status');$channel=$this->input($request,'channel');
        $filters=[];$params=[$tenant,$institution];
        if(in_array($status,['queued','processing','sent','failed'],true)){$filters[]='d.status=?';$params[]=$status;}
        if(in_array($channel,['email','sms','whatsapp'],true)){$filters[]='d.channel=?';$params[]=$channel;}
        $where=$filters===[]?'':' AND '.implode(' AND ',$filters);
        $summary=$this->rows("SELECT d.channel,d.status,COUNT(*) AS total FROM sys_notification_deliveries d INNER JOIN sys_notifications n ON n.tenant_id=d.tenant_id AND n.notification_id=d.notification_id WHERE d.tenant_id=? AND n.institution_id=? GROUP BY d.channel,d.status",[$tenant,$institution]);
        $totals=['queued'=>0,'processing'=>0,'sent'=>0,'failed'=>0];$channels=['email'=>['queued'=>0,'processing'=>0,'sent'=>0,'failed'=>0],'sms'=>['queued'=>0,'processing'=>0,'sent'=>0,'failed'=>0],'whatsapp'=>['queued'=>0,'processing'=>0,'sent'=>0,'failed'=>0]];
        foreach($summary as $row){$s=(string)$row['status'];$ch=(string)$row['channel'];$n=(int)$row['total'];if(isset($totals[$s]))$totals[$s]+=$n;if(isset($channels[$ch][$s]))$channels[$ch][$s]=$n;}
        $rows=$this->rows("SELECT d.delivery_id,d.channel,d.status,d.attempt_count,d.max_attempts,d.next_attempt_at,d.last_http_status,d.last_error,d.provider_message_id,d.sent_at,d.created_at,a.title,n.subject,(SELECT COUNT(*) FROM sys_notification_delivery_attempts x WHERE x.tenant_id=d.tenant_id AND x.delivery_id=d.delivery_id) AS attempt_history_count,(SELECT MAX(x.started_at) FROM sys_notification_delivery_attempts x WHERE x.tenant_id=d.tenant_id AND x.delivery_id=d.delivery_id) AS last_attempt_at FROM sys_notification_deliveries d INNER JOIN sys_notifications n ON n.tenant_id=d.tenant_id AND n.notification_id=d.notification_id LEFT JOIN sys_announcements a ON a.tenant_id=n.tenant_id AND a.institution_id=n.institution_id AND a.announcement_id=n.announcement_id WHERE d.tenant_id=? AND n.institution_id=?".$where." ORDER BY CASE d.status WHEN 'failed' THEN 0 WHEN 'processing' THEN 1 WHEN 'queued' THEN 2 ELSE 3 END,d.updated_at DESC LIMIT 300",$params);
        $html='<h1>External notification delivery monitoring</h1><p>Delivery outcomes, retry scheduling and provider responses for this institution. Recipient addresses are never displayed.</p><section><h2>Delivery summary</h2><table><tr><th>Channel</th><th>Queued</th><th>Processing</th><th>Sent</th><th>Failed</th></tr>';
        foreach($channels as $ch=>$counts)$html.='<tr><td>'.$this->e(ucfirst($ch)).'</td><td>'.$counts['queued'].'</td><td>'.$counts['processing'].'</td><td>'.$counts['sent'].'</td><td>'.$counts['failed'].'</td></tr>';
        $html.='<tr><th>All channels</th><th>'.$totals['queued'].'</th><th>'.$totals['processing'].'</th><th>'.$totals['sent'].'</th><th>'.$totals['failed'].'</th></tr></table></section>';
        $html.='<form method="get" action="/communications/deliveries"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Status<select name="status"><option value="">All statuses</option>';
        foreach(['queued','processing','sent','failed'] as $v)$html.='<option value="'.$v.'"'.($status===$v?' selected':'').'>'.ucfirst($v).'</option>';
        $html.='</select></label><label>Channel<select name="channel"><option value="">All channels</option>';
        foreach(['email','sms','whatsapp'] as $v)$html.='<option value="'.$v.'"'.($channel===$v?' selected':'').'>'.ucfirst($v).'</option>';
        $html.='</select></label><button>Apply filters</button></form><h2>Delivery register (latest 300)</h2><table><tr><th>Delivery</th><th>Announcement / message</th><th>Channel</th><th>Status</th><th>Attempts</th><th>Last attempt</th><th>HTTP</th><th>Provider message ID</th><th>Next retry / sent</th><th>Latest error</th><th>History / action</th></tr>';
        foreach($rows as $row){
            $html.='<tr><td>#'.(int)$row['delivery_id'].'</td><td>'.$this->e((string)($row['title']??$row['subject']??'Notification')).'</td><td>'.$this->e(ucfirst($row['channel'])).'</td><td>'.$this->e(ucfirst($row['status'])).'</td><td>'.(int)$row['attempt_count'].' / '.(int)$row['max_attempts'].'</td><td>'.$this->e((string)($row['last_attempt_at']??'—')).' ('.(int)$row['attempt_history_count'].')</td><td>'.$this->e((string)($row['last_http_status']??'—')).'</td><td>'.$this->e((string)($row['provider_message_id']??'—')).'</td><td>'.$this->e((string)($row['sent_at']??($row['next_attempt_at']??'—'))).'</td><td>'.$this->e((string)($row['last_error']??'—')).'</td><td><a href="/communications/deliveries/history?institution_id='.$institution.'&delivery_id='.(int)$row['delivery_id'].'">View attempts</a>';
            if($row['status']==='failed'&&$this->allows($user,$context,'notifications.delivery.retry'))$html.='<form method="post" action="/communications/deliveries/retry">'.$this->hidden($context).'<input type="hidden" name="delivery_id" value="'.(int)$row['delivery_id'].'"><button>Retry delivery</button></form>';
            $html.='</td></tr>';
        }
        if($rows===[])$html.='<tr><td colspan="11">No external notification deliveries match these filters.</td></tr>';$html.='</table>';
        return $this->page($html,$context);
    }

    public function history(Request $request): Response
    {
        $scope=$this->scope($request,'notifications.delivery.view');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->id($request,'delivery_id');
        $delivery=$this->one("SELECT d.delivery_id,d.channel,d.status,d.attempt_count,d.max_attempts,n.subject,a.title FROM sys_notification_deliveries d INNER JOIN sys_notifications n ON n.tenant_id=d.tenant_id AND n.notification_id=d.notification_id LEFT JOIN sys_announcements a ON a.tenant_id=n.tenant_id AND a.institution_id=n.institution_id AND a.announcement_id=n.announcement_id WHERE d.tenant_id=? AND n.institution_id=? AND d.delivery_id=?",[$user->tenantId,(int)$context->institutionId,$id]);
        if(!$delivery)return Response::html('Delivery not found in this institution.',404);
        $attempts=$this->rows("SELECT attempt_number,status,http_status,provider_message_id,error_message,started_at,finished_at FROM sys_notification_delivery_attempts WHERE tenant_id=? AND delivery_id=? ORDER BY attempt_number DESC LIMIT 50",[$user->tenantId,$id]);
        $html='<h1>Delivery attempt history — #'.(int)$id.'</h1><p>'.$this->e((string)($delivery['title']??$delivery['subject']??'Notification')).' · '.$this->e(ucfirst($delivery['channel'])).' · '.$this->e(ucfirst($delivery['status'])).'</p><p>Attempts used: '.(int)$delivery['attempt_count'].' / '.(int)$delivery['max_attempts'].'</p><table><tr><th>Attempt</th><th>Status</th><th>HTTP</th><th>Provider message ID</th><th>Error</th><th>Started</th><th>Finished</th></tr>';
        foreach($attempts as $a)$html.='<tr><td>'.(int)$a['attempt_number'].'</td><td>'.$this->e(ucfirst($a['status'])).'</td><td>'.$this->e((string)($a['http_status']??'—')).'</td><td>'.$this->e((string)($a['provider_message_id']??'—')).'</td><td>'.$this->e((string)($a['error_message']??'—')).'</td><td>'.$this->e($a['started_at']).'</td><td>'.$this->e((string)($a['finished_at']??'—')).'</td></tr>';
        if($attempts===[])$html.='<tr><td colspan="7">No provider attempts have been recorded yet.</td></tr>';$html.='</table><p><a href="/communications/deliveries?institution_id='.(int)$context->institutionId.'">Back to delivery monitoring</a></p>';
        return $this->page($html,$context);
    }

    public function retry(Request $request): Response
    {
        $scope=$this->scope($request,'notifications.delivery.retry',true);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$id=$this->id($request,'delivery_id');if($id<1)return Response::html('Select a valid delivery.',422);
        $this->db->beginTransaction();
        try{
            $row=$this->one("SELECT d.delivery_id,d.status FROM sys_notification_deliveries d INNER JOIN sys_notifications n ON n.tenant_id=d.tenant_id AND n.notification_id=d.notification_id WHERE d.tenant_id=? AND n.institution_id=? AND d.delivery_id=? FOR UPDATE",[$user->tenantId,(int)$context->institutionId,$id]);
            if(!$row||$row['status']!=='failed')throw new RuntimeException('Only a failed delivery in this institution can be retried.');
            $q=$this->db->prepare("UPDATE sys_notification_deliveries SET status='queued',attempt_count=0,next_attempt_at=UTC_TIMESTAMP(6),locked_until=NULL,last_error=NULL,last_http_status=NULL,provider_message_id=NULL,sent_at=NULL WHERE tenant_id=? AND delivery_id=? AND status='failed'");
            $q->execute([$user->tenantId,$id]);if($q->rowCount()!==1)throw new RuntimeException('Delivery changed before it could be retried.');
            $this->audit($user->tenantId,(int)$context->institutionId,$user->userId,'notification.delivery.retried',$id);$this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),409);}
        return Response::redirect('/communications/deliveries?institution_id='.(int)$context->institutionId);
    }

    private function scope(Request $r,string $permission,bool $post=false):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        if($post&&!CsrfTokenManager::isValid($this->input($r,'csrf_token')))return Response::html('Invalid session token.',419);
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access delivery monitoring.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function audit(int $tenant,int $institution,int $user,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)');$q->execute([$tenant,$institution,$user,$event,'communications','sys_notification_deliveries',(string)$id]);}
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{$q=$this->db->prepare($sql);$q->execute($params);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function hidden(TenantContext $context):string{return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $request,string $key):string{$v=$request->input($key,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $request,string $key):int{$v=$request->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function page(string $body,TenantContext $context):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Delivery monitoring</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1400px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px;overflow-x:auto}a{color:#1d4ed8}form{display:inline-flex;gap:.5rem;align-items:end;padding:.4rem;margin:.2rem;border:1px solid #dbe2ea;border-radius:8px}label{display:flex;flex-direction:column;gap:.3rem}input,select{font:inherit;padding:.45rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .8rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:1rem 0;font-size:.92rem}th,td{text-align:left;vertical-align:top;padding:.55rem;border-bottom:1px solid #e2e8f0;max-width:240px;overflow-wrap:anywhere}section{margin:1rem 0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/announcements?institution_id='.(int)$context->institutionId.'">Announcements</a> · <a href="/notifications?institution_id='.(int)$context->institutionId.'">My notifications</a></nav>'.$body.'</main></body></html>');}
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
