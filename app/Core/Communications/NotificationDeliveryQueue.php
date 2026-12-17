<?php

declare(strict_types=1);

namespace EducationERP\\Core\\Communications;

use PDO;

final class NotificationDeliveryQueue
{
    public function __construct(private readonly PDO $db) {}

    public function queueConsentedRecipients(int $tenantId,int $institutionId,int $announcementId): int
    {
        $q=$this->db->prepare("SELECT n.notification_id,p.channel,u.email,u.phone
            FROM sys_notifications n
            INNER JOIN sys_notification_channel_preferences p
                ON p.tenant_id=n.tenant_id AND p.institution_id=n.institution_id AND p.user_id=n.user_id AND p.is_enabled=1
            INNER JOIN auth_users u ON u.tenant_id=n.tenant_id AND u.user_id=n.user_id
            WHERE n.tenant_id=? AND n.institution_id=? AND n.announcement_id=? AND u.status='active' AND u.deleted_at IS NULL
              AND ((p.channel='email' AND u.email IS NOT NULL AND u.email<>'')
                OR (p.channel IN ('sms','whatsapp') AND u.phone IS NOT NULL AND u.phone<>''))");
        $q->execute([$tenantId,$institutionId,$announcementId]);$count=0;
        $insert=$this->db->prepare("INSERT INTO sys_notification_deliveries(tenant_id,notification_id,channel,recipient_ciphertext,recipient_hash)
            VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE delivery_id=delivery_id");
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            $address=(string)(($row['channel']==='email')?$row['email']:$row['phone']);
            if($row['channel']==='email'&&!filter_var($address,FILTER_VALIDATE_EMAIL))continue;
            if($row['channel']!=='email'&&!preg_match('/^\\+?[1-9][0-9]{7,14}$/',preg_replace('/[\\s().-]/','',$address)))continue;
            $address=preg_replace('/[\\s().-]/','',$address);
            $insert->execute([$tenantId,(int)$row['notification_id'],$row['channel'],NotificationAddressCipher::encrypt($address),NotificationAddressCipher::fingerprint($address)]);
            $count+=$insert->rowCount();
        }
        return $count;
    }
}
