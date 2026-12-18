<?php

declare(strict_types=1);

namespace EducationERP\Core\Communications;

use PDO;
use Throwable;

final class NotificationDeliveryWorker
{
    public function __construct(private readonly PDO $db) {}

    public function run(int $limit=25): array
    {
        $limit=max(1,min(100,$limit));
        $channels=[];foreach(['email','sms','whatsapp'] as $channel)if(NotificationProviderAdapter::configuration($channel)!==null)$channels[]=$channel;
        if($channels===[])return ['claimed'=>0,'sent'=>0,'failed'=>0,'skipped_unconfigured'=>0];
        $rows=$this->claim($limit,$channels);$sent=0;$failed=0;$skipped=0;
        foreach($rows as $row){
            $config=NotificationProviderAdapter::configuration((string)$row['channel']);
            if($config===null){$this->release((int)$row['delivery_id']);$skipped++;continue;}
            if(!$this->consented($row)){$this->cancel((int)$row['delivery_id']);$skipped++;continue;}
            $attemptId=0;
            try{
                $attemptId=$this->startAttempt($row);
                $address=NotificationAddressCipher::decrypt($row['recipient_ciphertext']);
                [$status,$response,$providerId]=NotificationProviderAdapter::send((string)$row['channel'],$config,['to'=>$address,'subject'=>(string)($row['subject']??''),'text'=>(string)$row['body']]);
                if($status>=200&&$status<300){
                    $q=$this->db->prepare("UPDATE sys_notification_deliveries SET status='sent',sent_at=UTC_TIMESTAMP(6),locked_until=NULL,last_http_status=?,provider_message_id=?,last_error=NULL WHERE delivery_id=? AND status='processing'");
                    $q->execute([$status,$providerId===''?null:substr($providerId,0,190),(int)$row['delivery_id']]);
                    $this->finishAttempt($attemptId,'sent',(int)$status,$providerId,'');$sent++;
                }else{
                    $this->finishAttempt($attemptId,'failed',(int)$status,$providerId,'Provider rejected the delivery request.');
                    $this->fail($row,(int)$status,'Provider rejected the delivery request.');$failed++;
                }
            }catch(Throwable $e){
                if($attemptId>0)$this->finishAttempt($attemptId,'failed',null,'',substr($e->getMessage(),0,500));
                $this->fail($row,null,substr($e->getMessage(),0,500));$failed++;
            }
        }
        return ['claimed'=>count($rows),'sent'=>$sent,'failed'=>$failed,'skipped_unconfigured'=>$skipped];
    }

    private function claim(int $limit,array $channels):array
    {
        $this->db->beginTransaction();
        try{
            $expired=$this->db->prepare("UPDATE sys_notification_deliveries SET status='failed',locked_until=NULL,last_error=COALESCE(last_error,'Delivery worker lease expired after the final attempt') WHERE status='processing' AND locked_until<UTC_TIMESTAMP(6) AND attempt_count>=max_attempts");
            $expired->execute();
            $q=$this->db->prepare("SELECT d.delivery_id,d.tenant_id,d.notification_id,d.channel,d.recipient_ciphertext,d.attempt_count,d.max_attempts,n.institution_id,n.user_id,n.subject,n.body
                FROM sys_notification_deliveries d
                INNER JOIN sys_notifications n ON n.tenant_id=d.tenant_id AND n.notification_id=d.notification_id
                WHERE d.attempt_count<d.max_attempts AND d.channel IN (".implode(',',array_fill(0,count($channels),'?')).")
                  AND ((d.status='queued' AND d.next_attempt_at<=UTC_TIMESTAMP(6))
                   OR (d.status='processing' AND d.locked_until<UTC_TIMESTAMP(6)))
                ORDER BY d.next_attempt_at,d.delivery_id LIMIT ".$limit." FOR UPDATE SKIP LOCKED");
            $q->execute($channels);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $u=$this->db->prepare("UPDATE sys_notification_deliveries SET status='processing',locked_until=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE),attempt_count=attempt_count+1 WHERE delivery_id=?");
            foreach($rows as &$row){$u->execute([(int)$row['delivery_id']]);$row['attempt_count']=(int)$row['attempt_count']+1;}
            unset($row);$this->db->commit();return $rows;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    private function startAttempt(array $row):int
    {
        $q=$this->db->prepare('SELECT COALESCE(MAX(attempt_number),0)+1 FROM sys_notification_delivery_attempts WHERE tenant_id=? AND delivery_id=?');
        $q->execute([(int)$row['tenant_id'],(int)$row['delivery_id']]);$number=(int)$q->fetchColumn();
        $insert=$this->db->prepare("INSERT INTO sys_notification_delivery_attempts(tenant_id,delivery_id,attempt_number,status) VALUES(?,?,?,'processing')");
        $insert->execute([(int)$row['tenant_id'],(int)$row['delivery_id'],$number]);
        return (int)$this->db->lastInsertId();
    }

    private function finishAttempt(int $attemptId,string $status,?int $httpStatus,string $providerId,string $error):void
    {
        $q=$this->db->prepare("UPDATE sys_notification_delivery_attempts SET status=?,http_status=?,provider_message_id=?,error_message=?,finished_at=UTC_TIMESTAMP(6) WHERE delivery_attempt_id=? AND status='processing'");
        $q->execute([$status,$httpStatus,$providerId===''?null:substr($providerId,0,190),$error===''?null:substr($error,0,500),$attemptId]);
    }

    private function fail(array $row,?int $status,string $error):void
    {
        $attempt=(int)$row['attempt_count'];$terminal=NotificationDeliveryPolicy::attemptsExhausted($attempt,(int)$row['max_attempts']);
        $delay=min(3600,60*(2**min(6,max(0,$attempt-1))));
        $q=$this->db->prepare("UPDATE sys_notification_deliveries SET status=?,last_http_status=?,last_error=?,locked_until=NULL,next_attempt_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL ? SECOND) WHERE delivery_id=? AND status='processing'");
        $q->execute([$terminal?'failed':'queued',$status,$error,$delay,(int)$row['delivery_id']]);
    }

    private function consented(array $row):bool
    {
        $q=$this->db->prepare("SELECT 1 FROM sys_notification_channel_preferences WHERE tenant_id=? AND institution_id=? AND user_id=? AND channel=? AND is_enabled=1");
        $q->execute([(int)$row['tenant_id'],(int)$row['institution_id'],(int)$row['user_id'],$row['channel']]);
        return $q->fetchColumn()!==false;
    }

    private function cancel(int $id):void
    {
        $q=$this->db->prepare("UPDATE sys_notification_deliveries SET status='failed',locked_until=NULL,last_error='Recipient withdrew channel consent' WHERE delivery_id=? AND status='processing'");
        $q->execute([$id]);
    }

    private function release(int $id):void
    {
        $q=$this->db->prepare("UPDATE sys_notification_deliveries SET status='queued',locked_until=NULL,next_attempt_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE) WHERE delivery_id=? AND status='processing'");
        $q->execute([$id]);
    }
}
