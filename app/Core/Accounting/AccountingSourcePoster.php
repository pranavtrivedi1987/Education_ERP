<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

use PDO;
use RuntimeException;

/**
 * Captures operational finance events and posts them once a source mapping exists.
 * Call inside the source transaction so the event cannot become detached from its source.
 */
final class AccountingSourcePoster
{
    public static function record(PDO $db, int $tenant, int $institution, int $actor, string $sourceKey, int $sourceId, string $date, string $narration, string $amount, string $currency = 'INR'): void
    {
        if (!in_array($sourceKey, ['student_fee_collection','transport_fee_collection','payroll_payment','fee_refund','hostel_fee_collection','canteen_order_sale','inventory_receipt','inventory_issue'], true)) {
            throw new RuntimeException('Unsupported accounting source type.');
        }
        if ($sourceId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{1,12}\.\d{2}$/', $amount) || (float)$amount <= 0) {
            throw new RuntimeException('Invalid accounting source event.');
        }
        $q = $db->prepare('INSERT INTO acc_source_events(tenant_id,institution_id,source_key,source_id,event_date,narration,amount,currency_code,created_by_user_id) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE event_id=event_id');
        $q->execute([$tenant,$institution,$sourceKey,$sourceId,$date,mb_substr($narration,0,500),$amount,strtoupper($currency),$actor]);
        self::postEvent($db,$tenant,$institution,$sourceKey,$sourceId);
    }

    public static function postPending(PDO $db, int $tenant, int $institution): int
    {
        $q=$db->prepare("SELECT source_key,source_id FROM acc_source_events WHERE tenant_id=? AND institution_id=? AND status='pending' AND currency_code='INR' ORDER BY event_date,event_id");
        $q->execute([$tenant,$institution]);
        $events=$q->fetchAll(PDO::FETCH_ASSOC);
        $posted=0;
        foreach($events as $event) if(self::postEvent($db,$tenant,$institution,(string)$event['source_key'],(int)$event['source_id'])) $posted++;
        return $posted;
    }

    private static function postEvent(PDO $db,int $tenant,int $institution,string $sourceKey,int $sourceId): bool
    {
        $event=$db->prepare("SELECT * FROM acc_source_events WHERE tenant_id=? AND institution_id=? AND source_key=? AND source_id=? FOR UPDATE");
        $event->execute([$tenant,$institution,$sourceKey,$sourceId]);
        $row=$event->fetch(PDO::FETCH_ASSOC);
        if(!$row || $row['status']==='posted' || $row['currency_code']!=='INR') return false;

        // Never debit salary payable for a legacy payment unless its payroll run has an accrual.
        if($sourceKey==='payroll_payment'){
            $accrual=$db->prepare("SELECT a.accrual_id FROM hr_payroll_payments p INNER JOIN hr_payroll_items i ON i.tenant_id=p.tenant_id AND i.institution_id=p.institution_id AND i.payroll_item_id=p.payroll_item_id INNER JOIN acc_payroll_accruals a ON a.tenant_id=i.tenant_id AND a.institution_id=i.institution_id AND a.payroll_run_id=i.payroll_run_id AND a.status='posted' WHERE p.tenant_id=? AND p.institution_id=? AND p.payroll_payment_id=? LIMIT 1");
            $accrual->execute([$tenant,$institution,$sourceId]);
            if(!$accrual->fetchColumn()) return false;
        }

        $mapping=$db->prepare("SELECT m.debit_account_id,m.credit_account_id,da.account_type AS debit_type,da.status AS debit_status,ca.account_type AS credit_type,ca.status AS credit_status FROM acc_source_mappings m INNER JOIN acc_accounts da ON da.tenant_id=m.tenant_id AND da.institution_id=m.institution_id AND da.account_id=m.debit_account_id INNER JOIN acc_accounts ca ON ca.tenant_id=m.tenant_id AND ca.institution_id=m.institution_id AND ca.account_id=m.credit_account_id WHERE m.tenant_id=? AND m.institution_id=? AND m.source_key=? AND m.status='active'");
        $mapping->execute([$tenant,$institution,$sourceKey]);
        $map=$mapping->fetch(PDO::FETCH_ASSOC);
        if(!$map || $map['debit_status']!=='active' || $map['credit_status']!=='active') return false;

        $valid = match($sourceKey) {
            'student_fee_collection','transport_fee_collection','hostel_fee_collection','canteen_order_sale' => $map['debit_type']==='asset' && $map['credit_type']==='income',
            'inventory_receipt' => $map['debit_type']==='asset' && $map['credit_type']==='liability',
            'inventory_issue' => $map['debit_type']==='expense' && $map['credit_type']==='asset',
            'payroll_payment' => $map['debit_type']==='liability' && $map['credit_type']==='asset',
            'fee_refund' => in_array($map['debit_type'],['income','expense'],true) && $map['credit_type']==='asset',
            default => false,
        };
        if(!$valid) return false;

        try {
            AccountingPeriodGuard::assertOpen($db,$tenant,$institution,(string)$row['event_date']);
        } catch (\InvalidArgumentException) {
            return false;
        }
        $voucher='SRC-'.strtoupper(substr(hash('sha256',$sourceKey.':'.$sourceId.':'.$tenant.':'.$institution),0,24));
        $insert=$db->prepare("INSERT INTO acc_journals(tenant_id,institution_id,voucher_number,journal_date,narration,source_key,source_id,status,created_by_user_id,posted_by_user_id,posted_at) VALUES(?,?,?,?,?,?,?,'posted',?,?,UTC_TIMESTAMP(6))");
        $insert->execute([$tenant,$institution,$voucher,$row['event_date'],$row['narration'],$sourceKey,$sourceId,(int)$row['created_by_user_id'],(int)$row['created_by_user_id']]);
        $journalId=(int)$db->lastInsertId();
        $line=$db->prepare('INSERT INTO acc_journal_lines(tenant_id,institution_id,journal_id,account_id,line_description,debit_amount,credit_amount) VALUES(?,?,?,?,?,?,?)');
        $line->execute([$tenant,$institution,$journalId,(int)$map['debit_account_id'],$row['narration'],$row['amount'],'0.00']);
        $line->execute([$tenant,$institution,$journalId,(int)$map['credit_account_id'],$row['narration'],'0.00',$row['amount']]);
        $update=$db->prepare("UPDATE acc_source_events SET status='posted',journal_id=?,posted_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND event_id=? AND status='pending'");
        $update->execute([$journalId,$tenant,$institution,(int)$row['event_id']]);
        if($update->rowCount()!==1) throw new RuntimeException('Accounting source event was concurrently processed.');
        $audit=$db->prepare("INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)");
        $audit->execute([$tenant,$institution,(int)$row['created_by_user_id'],'accounting.source.posted','accounting','acc_journals',(string)$journalId]);
        return true;
    }
}
