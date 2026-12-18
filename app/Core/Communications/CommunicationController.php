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
use InvalidArgumentException;
use PDO;
use Throwable;

final class CommunicationController
{
    public function __construct(private readonly PDO $db) {}

    public function announcements(Request $r):Response
    {
        $s=$this->scope($r,'announcements.view');if($s instanceof Response)return $s;[$u,$c]=$s;
        $t=$u->tenantId;$i=(int)$c->institutionId;
        $rows=$this->rows("SELECT a.announcement_id,a.title,a.priority,a.status,a.expires_at,a.created_at,a.published_at,(SELECT COUNT(*) FROM sys_notifications n WHERE n.tenant_id=a.tenant_id AND n.institution_id=a.institution_id AND n.announcement_id=a.announcement_id) AS recipient_count,(SELECT COUNT(*) FROM sys_notifications n WHERE n.tenant_id=a.tenant_id AND n.institution_id=a.institution_id AND n.announcement_id=a.announcement_id AND n.status='read') AS read_count FROM sys_announcements a WHERE a.tenant_id=? AND a.institution_id=? ORDER BY a.created_at DESC LIMIT 200",[$t,$i]);
        $html='<h1>Announcements</h1><p>Institution notices are delivered to active institution accounts through the in-app notification inbox.</p>';
        if($this->allows($u,$c,'announcements.manage')){
            $html.='<h2>Create announcement draft</h2><form method="post" action="/announcements/create">'.$this->hidden($c)
                .'<label>Title <input name="title" maxlength="200" required></label>'
                .'<label>Message <textarea name="body" maxlength="10000" rows="6" required></textarea></label>'
                .'<label>Priority <select name="priority"><option value="normal">Normal</option><option value="important">Important</option><option value="urgent">Urgent</option></select></label>'
                .'<label>Expiry date (optional) <input type="date" name="expires_at"></label><button>Create draft</button></form>';
        }
        $html.='<h2>Announcement register</h2><table><tr><th>Title</th><th>Priority</th><th>Status</th><th>Recipients</th><th>Read</th><th>Created</th><th>Actions</th></tr>';
        foreach($rows as $a){
            $html.='<tr><td>'.$this->e($a['title']).'</td><td>'.$this->e(ucfirst($a['priority'])).'</td><td>'.$this->e(ucfirst($a['status'])).'</td><td>'.(int)$a['recipient_count'].'</td><td>'.(int)$a['read_count'].'</td><td>'.$this->e($a['created_at']).'</td><td>';
            if($this->allows($u,$c,'announcements.manage')&&$a['status']==='draft')$html.='<form method="post" action="/announcements/publish">'.$this->hidden($c).'<input type="hidden" name="announcement_id" value="'.(int)$a['announcement_id'].'"><button>Publish to all active accounts</button></form>';
            if($this->allows($u,$c,'announcements.manage')&&$a['status']!=='archived')$html.='<form method="post" action="/announcements/archive">'.$this->hidden($c).'<input type="hidden" name="announcement_id" value="'.(int)$a['announcement_id'].'"><button>Archive</button></form>';
            $html.='</td></tr>';
        }
        if(!$rows)$html.='<tr><td colspan="7">No announcements yet.</td></tr>';
        $html.='</table><p><a href="/notifications?institution_id='.$i.'">Open notification inbox</a></p>';
        if($this->allows($u,$c,'notifications.delivery.view'))$html.='<p><a href="/communications/deliveries?institution_id='.$i.'">External notification delivery monitoring</a></p>';
        return $this->page($html,$c);
    }

    public function createDraft(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'announcements.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
        try{
            $v=CommunicationPolicy::validateAnnouncement($this->input($r,'title'),$this->input($r,'body'),$this->input($r,'priority')?:'normal',$this->optional($r,'expires_at',10));
            $q=$this->db->prepare('INSERT INTO sys_announcements(tenant_id,institution_id,title,body,priority,expires_at,created_by_user_id) VALUES(?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$v['title'],$v['body'],$v['priority'],$v['expires_at'],$u->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($u->tenantId,$c->institutionId,$u->userId,'announcement.created',$id);
            return $this->back($c);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Announcement draft failed: '.$e->getMessage());return Response::html('Unable to create announcement draft.',409);}
    }

    public function publish(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'announcements.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
        $id=$this->id($r,'announcement_id');if($id<1)return Response::html('Select a valid announcement.',422);
        try{
            $this->db->beginTransaction();
            $a=$this->one("SELECT announcement_id,title,body,status,expires_at FROM sys_announcements WHERE tenant_id=? AND institution_id=? AND announcement_id=? FOR UPDATE",[$u->tenantId,$c->institutionId,$id]);
            if(!$a||$a['status']!=='draft')throw new InvalidArgumentException('Only an existing draft can be published.');
            if($a['expires_at']!==null&&$a['expires_at']<gmdate('Y-m-d H:i:s'))throw new InvalidArgumentException('This announcement has expired and cannot be published.');
            $q=$this->db->prepare("INSERT INTO sys_notifications(tenant_id,institution_id,user_id,announcement_id,notification_type,subject,body,action_url,status,sent_at)
                SELECT ui.tenant_id,ui.institution_id,ui.user_id,?, 'announcement', ?, ?, NULL, 'sent', UTC_TIMESTAMP(6)
                FROM auth_user_institutions ui INNER JOIN auth_users u ON u.tenant_id=ui.tenant_id AND u.user_id=ui.user_id
                WHERE ui.tenant_id=? AND ui.institution_id=? AND ui.status='active' AND u.status='active' AND u.deleted_at IS NULL
                ");
            $q->execute([$id,$a['title'],$a['body'],$u->tenantId,$c->institutionId]);$recipients=$q->rowCount();
            $up=$this->db->prepare("UPDATE sys_announcements SET status='published',published_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND announcement_id=? AND status='draft'");
            $up->execute([$u->tenantId,$c->institutionId,$id]);
            (new NotificationDeliveryQueue($this->db))->queueConsentedRecipients($u->tenantId,(int)$c->institutionId,$id);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'announcement.published',$id);
            $this->db->commit();
            return $this->back($c);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Announcement publish failed: '.$e->getMessage());return Response::html('Unable to publish announcement.',409);}
    }

    public function archive(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,'announcements.manage');if($s instanceof Response)return $s;[$u,$c]=$s;
        $id=$this->id($r,'announcement_id');if($id<1)return Response::html('Select a valid announcement.',422);
        $q=$this->db->prepare("UPDATE sys_announcements SET status='archived',archived_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND announcement_id=? AND status IN ('draft','published')");
        $q->execute([$u->tenantId,$c->institutionId,$id]);
        if($q->rowCount()!==1)return Response::html('Active announcement not found.',404);
        $this->audit($u->tenantId,$c->institutionId,$u->userId,'announcement.archived',$id);
        return $this->back($c);
    }

    public function inbox(Request $r):Response
    {
        $s=$this->scope($r,null);if($s instanceof Response)return $s;[$u,$c]=$s;
        $rows=$this->rows("SELECT notification_id,subject,body,status,sent_at,created_at,read_at FROM sys_notifications WHERE tenant_id=? AND institution_id=? AND user_id=? ORDER BY created_at DESC,notification_id DESC LIMIT 250",[$u->tenantId,$c->institutionId,$u->userId]);
        $preferences=$this->rows("SELECT channel,is_enabled FROM sys_notification_channel_preferences WHERE tenant_id=? AND institution_id=? AND user_id=? ORDER BY channel",[$u->tenantId,$c->institutionId,$u->userId]);
        $enabled=[];foreach($preferences as $p)$enabled[$p['channel']]=(bool)$p['is_enabled'];
        $unread=count(array_filter($rows,static fn($x)=>$x['status']!=='read'));
        $html='<h1>My notifications</h1><p>Unread: '.$unread.'</p><p><a href="/announcements?institution_id='.(int)$c->institutionId.'">Announcement register</a></p>';
        $html.='<h2>External notification preferences</h2><p>Email, SMS and WhatsApp are optional. Each channel is off until you enable it. Contact details must be present on your account. Your choices apply only to this institution.</p>';
        $html.='<form method="post" action="/notifications/preferences">'.$this->hidden($c);
        foreach(['email'=>'Email','sms'=>'SMS','whatsapp'=>'WhatsApp'] as $channel=>$label){
            $checked=($enabled[$channel]??false)?' checked':'';
            $html.='<label><input type="checkbox" name="channels[]" value="'.$channel.'"'.$checked.'> '.$label.'</label> ';
        }
        $html.='<button>Save preferences</button></form>';
        $html.='<h2>Notification inbox</h2><table><tr><th>Subject</th><th>Message</th><th>Status</th><th>Received</th><th>Action</th></tr>';
        foreach($rows as $n){
            $html.='<tr><td>'.$this->e($n['subject']??'Notification').'</td><td>'.$this->e($n['body']).'</td><td>'.$this->e(ucfirst($n['status'])).'</td><td>'.$this->e($n['sent_at']??$n['created_at']).'</td><td>';
            if($n['status']!=='read')$html.='<form method="post" action="/notifications/read">'.$this->hidden($c).'<input type="hidden" name="notification_id" value="'.(int)$n['notification_id'].'"><button>Mark read</button></form>';
            $html.='</td></tr>';
        }
        if(!$rows)$html.='<tr><td colspan="5">Your inbox is empty.</td></tr>';
        return $this->page($html,$c);
    }

    public function updatePreferences(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,null);if($s instanceof Response)return $s;[$u,$c]=$s;
        $channels=$r->input('channels',[]);
        if(!is_array($channels))$channels=[];
        $allowed=['email','sms','whatsapp'];
        foreach($channels as $channel)if(!is_string($channel)||!in_array($channel,$allowed,true))return Response::html('Invalid notification channel preference.',422);
        $channels=array_values(array_unique($channels));
        if($channels!==[]&&!NotificationAddressCipher::isConfigured())return Response::html('External notification preferences require a configured application encryption key. Contact your system administrator.',503);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare("INSERT INTO sys_notification_channel_preferences(tenant_id,institution_id,user_id,channel,is_enabled,consented_at)
                VALUES(?,?,?,?,?,IF(?=1,UTC_TIMESTAMP(6),NULL))
                ON DUPLICATE KEY UPDATE is_enabled=VALUES(is_enabled),consented_at=VALUES(consented_at)");
            foreach($allowed as $channel){
                $enabled=in_array($channel,$channels,true)?1:0;
                $q->execute([$u->tenantId,$c->institutionId,$u->userId,$channel,$enabled,$enabled]);
                if($enabled===0){
                    $cancel=$this->db->prepare("UPDATE sys_notification_deliveries d INNER JOIN sys_notifications n ON n.tenant_id=d.tenant_id AND n.notification_id=d.notification_id SET d.status='failed',d.locked_until=NULL,d.last_error='Recipient withdrew channel consent' WHERE n.tenant_id=? AND n.institution_id=? AND n.user_id=? AND d.channel=? AND d.status IN ('queued','processing')");
                    $cancel->execute([$u->tenantId,$c->institutionId,$u->userId,$channel]);
                }
            }
            $this->db->commit();return $this->backInbox($c);
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Notification preferences update failed: '.$e->getMessage());return Response::html('Unable to save notification preferences.',409);}
    }

    public function markRead(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $s=$this->scope($r,null);if($s instanceof Response)return $s;[$u,$c]=$s;
        $id=$this->id($r,'notification_id');if($id<1)return Response::html('Select a valid notification.',422);
        $q=$this->db->prepare("UPDATE sys_notifications SET status='read',read_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND user_id=? AND notification_id=? AND status<>'read'");
        $q->execute([$u->tenantId,$c->institutionId,$u->userId,$id]);
        if($q->rowCount()!==1)return Response::html('Unread notification not found.',404);
        return $this->backInbox($c);
    }

    private function scope(Request $r,?string $permission,bool $post=false):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');
        if($post&&!$this->csrf($r))return Response::html('Invalid session token.',419);
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$institution);if($permission!==null&&!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access communications.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'communications','sys_announcements',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$r=$this->rows($sql,$p);return $r[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function optional(Request $r,string $k,int $max):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$k);return $v===''?null:$v;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function back(TenantContext $c):Response{return Response::redirect('/announcements?institution_id='.(int)$c->institutionId);}
    private function backInbox(TenantContext $c):Response{return Response::redirect('/notifications?institution_id='.(int)$c->institutionId);}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Communications</title></head><body><main><p><a href="/dashboard">Dashboard</a> · <a href="/announcements?institution_id='.(int)$c->institutionId.'">Announcements</a> · <a href="/notifications?institution_id='.(int)$c->institutionId.'">My notifications</a></p>'.$body.'</main></body></html>');}
}
