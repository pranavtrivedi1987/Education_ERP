<?php
declare(strict_types=1);

namespace EducationERP\Core\Inventory;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use InvalidArgumentException;
use PDO;

final class SupplierPayablesAgingController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');
        if($institution<1)return Response::html('Choose an institution first.',400);
        try{
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            $authorization=new AuthorizationService($this->db);
            $allowed=false;
            foreach(['inventory.purchases.view','inventory.purchases.manage','inventory.purchases.approve'] as $permission){
                if($authorization->allows($user,$permission,$context)){$allowed=true;break;}
            }
            if(!$allowed)return Response::html('You do not have permission to view supplier payables for this institution.',403);
        }catch(AuthorizationException){
            return Response::html('You are not authorized for this institution.',403);
        }
        $asOf=$this->input($request,'as_of')?:gmdate('Y-m-d');
        try{$asOf=SupplierPayablesAgingPolicy::asOfDate($asOf);}
        catch(InvalidArgumentException $exception){return Response::html($this->e($exception->getMessage()),422);}

        $sql="SELECT i.supplier_invoice_id,i.purchase_order_id,i.supplier_invoice_number,i.invoice_date,i.due_date,
                     i.invoice_amount,i.currency_code,s.supplier_code,s.supplier_name,p.order_number,
                     COALESCE(pay.paid_total,0) AS purchase_order_paid
              FROM inv_supplier_invoices i
              INNER JOIN inv_suppliers s ON s.tenant_id=i.tenant_id AND s.institution_id=i.institution_id AND s.supplier_id=i.supplier_id
              INNER JOIN inv_purchase_orders p ON p.tenant_id=i.tenant_id AND p.institution_id=i.institution_id AND p.purchase_order_id=i.purchase_order_id
              LEFT JOIN (
                  SELECT tenant_id,institution_id,purchase_order_id,SUM(amount) AS paid_total
                  FROM inv_supplier_payments WHERE tenant_id=? AND institution_id=? AND status='posted'
                  GROUP BY tenant_id,institution_id,purchase_order_id
              ) pay ON pay.tenant_id=i.tenant_id AND pay.institution_id=i.institution_id AND pay.purchase_order_id=i.purchase_order_id
              WHERE i.tenant_id=? AND i.institution_id=? AND i.status='verified' AND i.invoice_date<=?
              ORDER BY i.purchase_order_id,i.invoice_date,i.supplier_invoice_id LIMIT 1000";
        $query=$this->db->prepare($sql);
        $query->execute([$user->tenantId,(int)$context->institutionId,$user->tenantId,(int)$context->institutionId,$asOf]);
        $sourceRows=$query->fetchAll(PDO::FETCH_ASSOC);

        // Payments belong to purchase orders, not individual invoices. FIFO is a reporting allocation only.
        $paidRemaining=[];$rows=[];
        $totals=['invoiced'=>0.0,'paid_allocated'=>0.0,'outstanding'=>0.0,'not_due'=>0.0,'days_1_30'=>0.0,'days_31_60'=>0.0,'days_61_90'=>0.0,'days_over_90'=>0.0,'no_due_date'=>0.0,'invoice_count'=>0];
        foreach($sourceRows as $source){
            $po=(string)$source['purchase_order_id'];
            if(!array_key_exists($po,$paidRemaining))$paidRemaining[$po]=(float)$source['purchase_order_paid'];
            $amount=(float)$source['invoice_amount'];
            $allocated=min($amount,max(0.0,$paidRemaining[$po]));
            $paidRemaining[$po]=max(0.0,$paidRemaining[$po]-$allocated);
            $outstanding=max(0.0,$amount-$allocated);
            $due=$source['due_date'];$bucket='no_due_date';$days=null;
            if($due!==null&&$due!==''){
                $days=max(0,(int)(new \DateTimeImmutable((string)$due))->diff(new \DateTimeImmutable($asOf))->format('%r%a'));
                if($due >= $asOf)$bucket='not_due';
                elseif($days<=30)$bucket='days_1_30';
                elseif($days<=60)$bucket='days_31_60';
                elseif($days<=90)$bucket='days_61_90';
                else $bucket='days_over_90';
            }
            $source['allocated_paid']=number_format($allocated,2,'.','');
            $source['outstanding']=number_format($outstanding,2,'.','');
            $source['days_overdue']=$days;$source['aging_bucket']=$bucket;$rows[]=$source;
            $totals['invoice_count']++;$totals['invoiced']+=$amount;$totals['paid_allocated']+=$allocated;
            $totals['outstanding']+=$outstanding;$totals[$bucket]+=$outstanding;
        }
        if($this->input($request,'export')==='csv'){
            $csv="\xEF\xBB\xBF".$this->csvRow(['Supplier code','Supplier','Purchase order','Invoice number','Invoice date','Due date','Days overdue','Invoice amount','FIFO paid allocation','Outstanding','Ageing bucket','Currency']);
            foreach($rows as $row)$csv.=$this->csvRow([$row['supplier_code'],$row['supplier_name'],$row['order_number'],$row['supplier_invoice_number'],$row['invoice_date'],$row['due_date']??'',$row['days_overdue']??'',$row['invoice_amount'],$row['allocated_paid'],$row['outstanding'],$row['aging_bucket'],$row['currency_code']]);
            return Response::download($csv,'supplier-payables-aging-'.$asOf.'.csv','text/csv');
        }
        $labels=['not_due'=>'Not due','days_1_30'=>'1–30 days','days_31_60'=>'31–60 days','days_61_90'=>'61–90 days','days_over_90'=>'Over 90 days','no_due_date'=>'No due date'];
        $html='<h1>Supplier payables ageing</h1><p>Outstanding verified supplier invoices grouped by due-date age. Supplier payments are recorded against purchase orders, not individual invoices; this report allocates order payments FIFO by invoice date for presentation only. It does not create accounting allocations.</p>'
            .'<p><a href="/inventory?institution_id='.(int)$context->institutionId.'">Inventory</a> · <a href="/inventory/reports/supplier-gst?institution_id='.(int)$context->institutionId.'">Supplier GST register</a> · <a href="/dashboard">Dashboard</a></p>'
            .'<form method="get" action="/inventory/reports/supplier-payables-aging"><input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><label>Ageing as of <input type="date" name="as_of" value="'.$this->e($asOf).'" required></label><button>Apply</button></form>'
            .'<p><a href="/inventory/reports/supplier-payables-aging?institution_id='.(int)$context->institutionId.'&as_of='.$this->e($asOf).'&export=csv">Export CSV</a></p>'
            .'<section><h2>Summary as of '.$this->e($asOf).'</h2><p>Invoices: '.(int)$totals['invoice_count'].' · Invoiced: ₹'.number_format($totals['invoiced'],2).' · FIFO paid allocation: ₹'.number_format($totals['paid_allocated'],2).' · Outstanding: ₹'.number_format($totals['outstanding'],2).'</p><table><tr><th>Ageing bucket</th><th>Outstanding</th></tr>';
        foreach($labels as $key=>$label)$html.='<tr><td>'.$label.'</td><td>₹'.number_format($totals[$key],2).'</td></tr>';
        $html.='</table></section><p>Maximum 1,000 invoice rows are shown. Summary totals reflect the displayed rows.</p><div style="overflow-x:auto"><table><tr><th>Supplier</th><th>PO</th><th>Invoice</th><th>Invoice date</th><th>Due date</th><th>Days overdue</th><th>Invoice amount</th><th>Paid allocation</th><th>Outstanding</th><th>Ageing</th></tr>';
        foreach(array_slice($rows,0,1000) as $row)$html.='<tr><td>'.$this->e($row['supplier_code'].' — '.$row['supplier_name']).'</td><td>'.$this->e($row['order_number']).'</td><td>'.$this->e($row['supplier_invoice_number']).'</td><td>'.$this->e($row['invoice_date']).'</td><td>'.$this->e((string)($row['due_date']??'—')).'</td><td>'.($row['days_overdue']===null?'—':(int)$row['days_overdue']).'</td><td>₹'.number_format((float)$row['invoice_amount'],2).'</td><td>₹'.number_format((float)$row['allocated_paid'],2).'</td><td>₹'.number_format((float)$row['outstanding'],2).'</td><td>'.$labels[$row['aging_bucket']].'</td></tr>';
        if($rows===[])$html.='<tr><td colspan="10">No verified supplier invoices found.</td></tr>';
        $html.='</table></div>';
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Supplier payables ageing</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1500px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section,form{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem}input,button{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{background:#1d4ed8;color:#fff;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0;white-space:nowrap}</style></head><body><main>'.$html.'</main></body></html>');
    }

    private function input(Request $request,string $key): string
    {
        $value=$request->input($key,'');return is_scalar($value)?trim((string)$value):'';
    }
    private function id(Request $request,string $key): int
    {
        $value=$request->input($key,0);return is_scalar($value)&&ctype_digit((string)$value)?(int)$value:0;
    }
    private function csvRow(array $values): string
    {
        return implode(',',array_map(static function($value): string{$text=(string)($value??'');if(preg_match('/^[=+@\-\t\r]/',$text))$text="'".$text;return '"'.str_replace('"','""',$text).'"';},$values))."\r\n";
    }
    private function e(string $value): string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
