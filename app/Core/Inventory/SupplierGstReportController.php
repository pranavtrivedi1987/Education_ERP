<?php
declare(strict_types=1);

namespace EducationERP\\Core\\Inventory;

use EducationERP\\Core\\Auth\\AuthenticationGuard;
use EducationERP\\Core\\Auth\\AuthorizationException;
use EducationERP\\Core\\Auth\\AuthorizationService;
use EducationERP\\Core\\Http\\Request;
use EducationERP\\Core\\Http\\Response;
use EducationERP\\Core\\MultiTenancy\\TenantContext;
use EducationERP\\Core\\MultiTenancy\\TenantContextResolver;
use InvalidArgumentException;
use PDO;

final class SupplierGstReportController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->id($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            $authorization = new AuthorizationService($this->db);
            $allowed = false;
            foreach (['inventory.purchases.view', 'inventory.purchases.manage', 'inventory.purchases.approve'] as $permission) {
                if ($authorization->allows($user, $permission, $context)) { $allowed = true; break; }
            }
            if (!$allowed) return Response::html('You do not have permission to view supplier GST reports for this institution.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }

        $tenant = $user->tenantId;
        $institutionId = (int) $context->institutionId;
        $today = gmdate('Y-m-d');
        $from = $this->input($request, 'from') ?: gmdate('Y-m-01');
        $to = $this->input($request, 'to') ?: $today;
        $status = $this->input($request, 'itc_status') ?: 'all';
        try {
            $range = SupplierGstReportPolicy::dateRange($from, $to, $today);
            $status = SupplierGstReportPolicy::status($status);
        } catch (InvalidArgumentException $exception) {
            return Response::html($this->e($exception->getMessage()), 422);
        }

        $sql = "SELECT i.supplier_invoice_id,i.supplier_invoice_number,i.invoice_date,i.due_date,
                       i.supplier_gstin,i.place_of_supply_state_code,i.taxable_amount,
                       i.cgst_amount,i.sgst_amount,i.igst_amount,i.invoice_amount,
                       i.itc_status,i.eligible_itc_amount,i.currency_code,
                       s.supplier_code,s.supplier_name,p.order_number,
                       COALESCE((SELECT SUM(sl.quantity * sl.unit_cost)
                         FROM inv_stock_transactions st
                         INNER JOIN inv_stock_transaction_lines sl
                           ON sl.tenant_id=st.tenant_id AND sl.institution_id=st.institution_id
                          AND sl.transaction_id=st.transaction_id
                         WHERE st.tenant_id=i.tenant_id AND st.institution_id=i.institution_id
                           AND st.purchase_order_id=i.purchase_order_id
                           AND st.transaction_type='receipt' AND st.status='posted'),0) AS received_value,
                       COALESCE((SELECT SUM(sp.amount)
                         FROM inv_supplier_payments sp
                         WHERE sp.tenant_id=i.tenant_id AND sp.institution_id=i.institution_id
                           AND sp.purchase_order_id=i.purchase_order_id AND sp.status='posted'),0) AS paid_value
                FROM inv_supplier_invoices i
                INNER JOIN inv_suppliers s
                  ON s.tenant_id=i.tenant_id AND s.institution_id=i.institution_id AND s.supplier_id=i.supplier_id
                INNER JOIN inv_purchase_orders p
                  ON p.tenant_id=i.tenant_id AND p.institution_id=i.institution_id AND p.purchase_order_id=i.purchase_order_id
                WHERE i.tenant_id=? AND i.institution_id=? AND i.status='verified'
                  AND i.invoice_date BETWEEN ? AND ?";
        $params = [$tenant, $institutionId, $range['from'], $range['to']];
        if ($status !== 'all') { $sql .= ' AND i.itc_status=?'; $params[] = $status; }
        $sql .= ' ORDER BY i.invoice_date DESC,i.supplier_invoice_id DESC LIMIT 1000';
        $query = $this->db->prepare($sql);
        $query->execute($params);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);

        $totals = ['invoice_count'=>count($rows),'taxable'=>0.0,'cgst'=>0.0,'sgst'=>0.0,'igst'=>0.0,'invoice'=>0.0,'eligible'=>0.0,'pending'=>0];
        foreach ($rows as $row) {
            $totals['taxable'] += (float)$row['taxable_amount'];
            $totals['cgst'] += (float)$row['cgst_amount'];
            $totals['sgst'] += (float)$row['sgst_amount'];
            $totals['igst'] += (float)$row['igst_amount'];
            $totals['invoice'] += (float)$row['invoice_amount'];
            $totals['eligible'] += (float)$row['eligible_itc_amount'];
            if ($row['itc_status'] === 'pending') $totals['pending']++;
        }

        if ($this->input($request, 'export') === 'csv') {
            $csv = "\xEF\xBB\xBF";
            $headers = ['Invoice date','Supplier','Supplier GSTIN','Place of supply','Purchase order','Invoice number','Taxable amount','CGST','SGST/UTGST','IGST','Invoice total','ITC status','Eligible ITC','Received value','Paid value','Currency'];
            $csv .= $this->csvRow($headers);
            foreach ($rows as $row) {
                $csv .= $this->csvRow([
                    $row['invoice_date'],$row['supplier_name'],$row['supplier_gstin'],$row['place_of_supply_state_code'],
                    $row['order_number'],$row['supplier_invoice_number'],$row['taxable_amount'],$row['cgst_amount'],
                    $row['sgst_amount'],$row['igst_amount'],$row['invoice_amount'],$row['itc_status'],
                    $row['eligible_itc_amount'],$row['received_value'],$row['paid_value'],$row['currency_code']
                ]);
            }
            return Response::download($csv, 'supplier-gst-register-'.$range['from'].'-'.$range['to'].'.csv', 'text/csv');
        }

        $html = '<h1>Supplier GST register and ITC reconciliation</h1>'
            .'<p>Verified supplier invoices, GST split, input-tax-credit classification, and purchase-order receipt/payment context. Figures are limited to the selected institution.</p>'
            .'<p><a href="/inventory?institution_id='.$institutionId.'">Inventory</a> · <a href="/dashboard">Dashboard</a></p>'
            .'<form method="get" action="/inventory/reports/supplier-gst"><input type="hidden" name="institution_id" value="'.$institutionId.'">'
            .'<label>Invoice date from <input type="date" name="from" value="'.$this->e($range['from']).'" required></label>'
            .'<label>To <input type="date" name="to" value="'.$this->e($range['to']).'" required></label>'
            .'<label>ITC classification <select name="itc_status">';
        foreach (['all'=>'All classifications','pending'=>'Pending review','eligible'=>'Eligible','ineligible'=>'Ineligible'] as $key=>$label) {
            $html .= '<option value="'.$key.'"'.($status===$key?' selected':'').'>'.$label.'</option>';
        }
        $html .= '</select></label><button type="submit">Apply filters</button></form>'
            .'<p><a href="/inventory/reports/supplier-gst?institution_id='.$institutionId.'&from='.$this->e($range['from']).'&to='.$this->e($range['to']).'&itc_status='.$this->e($status).'&export=csv">Export CSV</a></p>'
            .'<section><h2>Period totals</h2><p>Invoices: '.(int)$totals['invoice_count']
            .' · Taxable: ₹'.number_format($totals['taxable'],2)
            .' · CGST: ₹'.number_format($totals['cgst'],2)
            .' · SGST/UTGST: ₹'.number_format($totals['sgst'],2)
            .' · IGST: ₹'.number_format($totals['igst'],2)
            .' · Invoice value: ₹'.number_format($totals['invoice'],2)
            .' · Eligible ITC recorded: ₹'.number_format($totals['eligible'],2)
            .' · Pending ITC review: '.(int)$totals['pending'].'</p></section>'
            .'<p>Maximum 1,000 invoice rows per export. Totals reflect the displayed filtered rows.</p>'
            .'<div style="overflow-x:auto"><table><thead><tr><th>Date / invoice</th><th>Supplier / GSTIN</th><th>Place of supply</th><th>PO</th><th>Taxable</th><th>CGST</th><th>SGST</th><th>IGST</th><th>Total</th><th>ITC</th><th>Eligible ITC</th><th>Received</th><th>Paid</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td>'.$this->e($row['invoice_date'].' / '.$row['supplier_invoice_number']).'</td>'
                .'<td>'.$this->e($row['supplier_name'].' / '.($row['supplier_gstin'] ?: 'Unregistered')).'</td>'
                .'<td>'.$this->e($row['place_of_supply_state_code'] ?: '—').'</td>'
                .'<td>'.$this->e($row['order_number']).'</td>'
                .'<td>₹'.number_format((float)$row['taxable_amount'],2).'</td>'
                .'<td>₹'.number_format((float)$row['cgst_amount'],2).'</td>'
                .'<td>₹'.number_format((float)$row['sgst_amount'],2).'</td>'
                .'<td>₹'.number_format((float)$row['igst_amount'],2).'</td>'
                .'<td>₹'.number_format((float)$row['invoice_amount'],2).'</td>'
                .'<td>'.$this->e($row['itc_status']).'</td>'
                .'<td>₹'.number_format((float)$row['eligible_itc_amount'],2).'</td>'
                .'<td>₹'.number_format((float)$row['received_value'],2).'</td>'
                .'<td>₹'.number_format((float)$row['paid_value'],2).'</td></tr>';
        }
        if ($rows === []) $html .= '<tr><td colspan="13">No verified supplier invoices match these filters.</td></tr>';
        $html .= '</tbody></table></div>';
        return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Supplier GST register</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1500px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section,form{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:160px}input,select,button{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{background:#1d4ed8;color:#fff;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0;white-space:nowrap}</style></head><body><main>'.$html.'</main></body></html>');
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? trim((string)$value) : '';
    }

    private function id(Request $request, string $key): int
    {
        $value = $request->input($key, 0);
        return is_scalar($value) && ctype_digit((string)$value) ? (int)$value : 0;
    }

    private function csvRow(array $values): string
    {
        return implode(',', array_map(static function ($value): string {
            $text = (string)($value ?? '');
            if (preg_match('/^[=+@\\-\\t\\r]/', $text)) $text = "'".$text;
            return '"'.str_replace('"', '""', $text).'"';
        }, $values))."\r\n";
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
