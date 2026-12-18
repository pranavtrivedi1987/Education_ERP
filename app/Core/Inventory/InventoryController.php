<?php

declare(strict_types=1);

namespace EducationERP\Core\Inventory;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Accounting\AccountingSourcePoster;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use InvalidArgumentException;
use PDO;
use Throwable;

final class InventoryController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, ['inventory.catalog.view','inventory.catalog.manage','inventory.purchases.view','inventory.purchases.manage','inventory.purchases.approve','inventory.stock.view','inventory.stock.adjust','inventory.stock.issue','inventory.stock.return']);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $canCatalog = $this->allows($user, $context, 'inventory.catalog.view') || $this->allows($user, $context, 'inventory.catalog.manage');
        $canCatalogManage = $this->allows($user, $context, 'inventory.catalog.manage');
        $canPurchases = $this->allows($user, $context, 'inventory.purchases.view')
            || $this->allows($user, $context, 'inventory.purchases.manage')
            || $this->allows($user, $context, 'inventory.purchases.approve');
        $canPurchaseManage = $this->allows($user, $context, 'inventory.purchases.manage');
        $canPurchaseApprove = $this->allows($user, $context, 'inventory.purchases.approve');
        $canStock = $this->allows($user, $context, 'inventory.stock.view') || $this->allows($user, $context, 'inventory.stock.adjust') || $this->allows($user, $context, 'inventory.stock.issue') || $this->allows($user, $context, 'inventory.stock.return');

        $suppliers = ($canCatalog || $canPurchases) ? $this->rows("SELECT supplier_id,supplier_code,supplier_name,status FROM inv_suppliers WHERE tenant_id=? AND institution_id=? ORDER BY supplier_name LIMIT 500", [$tenant,$institution]) : [];
        $categories = $canCatalog ? $this->rows("SELECT category_id,category_code,category_name,status FROM inv_categories WHERE tenant_id=? AND institution_id=? ORDER BY category_name LIMIT 500", [$tenant,$institution]) : [];
        $items = $canCatalog || $canStock || $canPurchases ? $this->rows(
            "SELECT i.item_id,i.sku,i.item_name,i.unit_of_measure,i.reorder_level,i.default_unit_cost,i.status,c.category_name,
             COALESCE(SUM(CASE WHEN t.transaction_type IN ('opening','receipt','adjustment_in','return') THEN l.quantity WHEN t.transaction_type IN ('adjustment_out','issue') THEN -l.quantity ELSE 0 END),0) AS on_hand
             FROM inv_items i LEFT JOIN inv_categories c ON c.tenant_id=i.tenant_id AND c.institution_id=i.institution_id AND c.category_id=i.category_id
             LEFT JOIN inv_stock_transaction_lines l ON l.tenant_id=i.tenant_id AND l.institution_id=i.institution_id AND l.item_id=i.item_id
             LEFT JOIN inv_stock_transactions t ON t.tenant_id=l.tenant_id AND t.institution_id=l.institution_id AND t.transaction_id=l.transaction_id AND t.status='posted'
             WHERE i.tenant_id=? AND i.institution_id=? GROUP BY i.item_id,i.sku,i.item_name,i.unit_of_measure,i.reorder_level,i.default_unit_cost,i.status,c.category_name ORDER BY i.item_name LIMIT 1000",
            [$tenant,$institution]
        ) : [];
        $locations = $canStock || $canCatalog || $canPurchases ? $this->rows("SELECT location_id,location_code,location_name,location_type,status FROM inv_locations WHERE tenant_id=? AND institution_id=? ORDER BY location_name LIMIT 300", [$tenant,$institution]) : [];

        $html = '<h1>Inventory management</h1><p>Institution-scoped suppliers, item catalogue, purchasing, receiving, stock movements and low-stock monitoring. Posted stock movements are retained as an append-only register.</p>';
        $html .= '<p><a href="/dashboard">Dashboard</a> · <a href="/library?institution_id='.$institution.'">Library</a></p>';

        if ($canCatalog) {
            $html .= '<section><h2>Suppliers and catalogue</h2>';
            if ($canCatalogManage) {
                $html .= '<h3>Add supplier</h3><form method="post" action="/inventory/supplier">'.$this->hidden($context)
                    .'<label>Supplier code<input name="supplier_code" maxlength="40" required></label><label>Supplier name<input name="supplier_name" maxlength="190" required></label>'
                    .'<label>Contact person<input name="contact_name" maxlength="150"></label><label>Phone<input name="phone" maxlength="40"></label><label>Email<input type="email" name="email" maxlength="190"></label>'
                    .'<label>GST / tax registration<input name="tax_registration_number" maxlength="40"></label><label>Address<input name="address" maxlength="1000"></label><button>Add supplier</button></form>';
                $html .= '<h3>Add category</h3><form method="post" action="/inventory/category">'.$this->hidden($context)
                    .'<label>Category code<input name="category_code" maxlength="40" required></label><label>Category name<input name="category_name" maxlength="150" required></label><button>Add category</button></form>';
                $html .= '<h3>Add stock item</h3><form method="post" action="/inventory/item">'.$this->hidden($context)
                    .'<label>SKU<input name="sku" maxlength="80" required></label><label>Item name<input name="item_name" maxlength="190" required></label><label>Category<select name="category_id"><option value="">Uncategorised</option>';
                foreach ($categories as $c) if ($c['status']==='active') $html .= '<option value="'.(int)$c['category_id'].'">'.$this->e($c['category_code'].' — '.$c['category_name']).'</option>';
                $html .= '</select></label><label>Unit of measure<input name="unit_of_measure" maxlength="30" value="unit" required></label><label>Reorder level<input type="number" name="reorder_level" min="0" step="0.001" value="0.000" required></label><label>Default unit cost<input type="number" name="default_unit_cost" min="0" step="0.01" value="0.00" required></label><label>Description<input name="description" maxlength="1000"></label><button>Add item</button></form>';
                $html .= '<h3>Add stock location</h3><form method="post" action="/inventory/location">'.$this->hidden($context)
                    .'<label>Location code<input name="location_code" maxlength="40" required></label><label>Location name<input name="location_name" maxlength="150" required></label><label>Type<select name="location_type"><option value="store">Store</option><option value="warehouse">Warehouse</option><option value="laboratory">Laboratory</option><option value="library">Library</option><option value="office">Office</option><option value="other">Other</option></select></label><button>Add location</button></form>';
            }
            $html .= '<h3>Suppliers</h3>'.$this->table($suppliers,['supplier_code'=>'Code','supplier_name'=>'Supplier','status'=>'Status']);
            $html .= '<h3>Categories</h3>'.$this->table($categories,['category_code'=>'Code','category_name'=>'Category','status'=>'Status']);
            $html .= '</section>';
        }

        if ($canStock || $canCatalog) {
            $html .= '<section><h2>Stock catalogue and balances</h2><p>On-hand quantities are calculated from posted receipt, adjustment, issue and return movements.</p>'
                .$this->table($items,$canStock?['sku'=>'SKU','item_name'=>'Item','category_name'=>'Category','unit_of_measure'=>'Unit','on_hand'=>'On hand','reorder_level'=>'Reorder level','status'=>'Status']:['sku'=>'SKU','item_name'=>'Item','category_name'=>'Category','unit_of_measure'=>'Unit','reorder_level'=>'Reorder level','status'=>'Status'])
                .'<h3>Locations</h3>'.$this->table($locations,['location_code'=>'Code','location_name'=>'Location','location_type'=>'Type','status'=>'Status']).'</section>';
        }

        if ($canPurchases) {
            $html .= '<p><a href="/inventory/reports/supplier-gst?institution_id='.$institution.'">Supplier GST register and ITC reconciliation</a> · <a href="/finance/gst?institution_id='.$institution.'">GST return workpapers</a> · <a href="/inventory/reports/supplier-payables-aging?institution_id='.$institution.'">Supplier payables ageing</a></p>';
            $orders = $this->rows(
                "SELECT p.purchase_order_id,p.order_number,p.order_date,p.expected_date,p.status,s.supplier_name,COUNT(l.purchase_order_line_id) AS line_count,COALESCE(SUM(l.line_total),0) AS order_total,
                 COALESCE((SELECT SUM(sl.quantity*sl.unit_cost) FROM inv_stock_transactions st INNER JOIN inv_stock_transaction_lines sl ON sl.tenant_id=st.tenant_id AND sl.institution_id=st.institution_id AND sl.transaction_id=st.transaction_id WHERE st.tenant_id=p.tenant_id AND st.institution_id=p.institution_id AND st.purchase_order_id=p.purchase_order_id AND st.transaction_type='receipt' AND st.status='posted'),0) AS received_value,
                 COALESCE((SELECT SUM(sp.amount) FROM inv_supplier_payments sp WHERE sp.tenant_id=p.tenant_id AND sp.institution_id=p.institution_id AND sp.purchase_order_id=p.purchase_order_id AND sp.status='posted'),0) AS paid_value,
                 COALESCE((SELECT SUM(si.invoice_amount) FROM inv_supplier_invoices si WHERE si.tenant_id=p.tenant_id AND si.institution_id=p.institution_id AND si.purchase_order_id=p.purchase_order_id AND si.status='verified'),0) AS invoiced_value,
                 (SELECT COUNT(*) FROM inv_supplier_invoices si WHERE si.tenant_id=p.tenant_id AND si.institution_id=p.institution_id AND si.purchase_order_id=p.purchase_order_id AND si.status='verified') AS invoice_count
                 FROM inv_purchase_orders p INNER JOIN inv_suppliers s ON s.tenant_id=p.tenant_id AND s.institution_id=p.institution_id AND s.supplier_id=p.supplier_id
                 LEFT JOIN inv_purchase_order_lines l ON l.tenant_id=p.tenant_id AND l.institution_id=p.institution_id AND l.purchase_order_id=p.purchase_order_id
                 WHERE p.tenant_id=? AND p.institution_id=? GROUP BY p.purchase_order_id,p.order_number,p.order_date,p.expected_date,p.status,s.supplier_name ORDER BY p.created_at DESC LIMIT 300",
                [$tenant,$institution]
            );
            $paymentMethods = $canPurchaseManage ? $this->rows("SELECT payment_method_id,method_name,requires_reference FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY method_name",[$tenant,$institution]) : [];
            $html .= '<section><h2>Purchase requests and supplier orders</h2><p>Supplier balances are based on stock actually received, not the unreceived purchase-order value.</p>';
            if ($canPurchaseManage && $suppliers !== [] && $items !== []) {
                $html .= '<h3>Create purchase request</h3><form method="post" action="/inventory/purchase-order">'.$this->hidden($context)
                    .'<label>Supplier<select name="supplier_id" required><option value="">Select supplier</option>';
                foreach ($suppliers as $s) if ($s['status']==='active') $html .= '<option value="'.(int)$s['supplier_id'].'">'.$this->e($s['supplier_code'].' — '.$s['supplier_name']).'</option>';
                $html .= '</select></label><label>Order date<input type="date" name="order_date" value="'.gmdate('Y-m-d').'" required></label><label>Expected delivery<input type="date" name="expected_date"></label><label>Notes<input name="notes" maxlength="1000"></label><h4>Requested items (up to 8 lines)</h4>';
                for ($i=0;$i<8;$i++) {
                    $html .= '<div><label>Item<select name="lines['.$i.'][item_id]"><option value="">—</option>';
                    foreach ($items as $item) if ($item['status']==='active') $html .= '<option value="'.(int)$item['item_id'].'">'.$this->e($item['sku'].' — '.$item['item_name']).'</option>';
                    $html .= '</select></label><label>Quantity<input type="number" name="lines['.$i.'][quantity]" min="0.001" step="0.001"></label><label>Unit cost<input type="number" name="lines['.$i.'][unit_cost]" min="0" step="0.01"></label></div>';
                }
                $html .= '<button>Create purchase request</button></form>';
            }
            $html .= '<table><tr><th>Request / order</th><th>Supplier</th><th>Date</th><th>Expected</th><th>Lines</th><th>Order total</th><th>Received</th><th>Invoiced</th><th>Paid</th><th>Uninvoiced received</th><th>Outstanding</th><th>Status / action</th></tr>';
            foreach ($orders as $o) {
                $receivedCents=(int)round((float)$o['received_value']*100);
                $invoicedCents=(int)round((float)$o['invoiced_value']*100);
                $paidCents=(int)round((float)$o['paid_value']*100);
                $uninvoicedCents=max(0,$receivedCents-$invoicedCents);
                $outstandingCents=max(0,$receivedCents-$paidCents);
                $html .= '<tr><td>'.$this->e($o['order_number']).'</td><td>'.$this->e($o['supplier_name']).'</td><td>'.$this->e($o['order_date']).'</td><td>'.$this->e((string)($o['expected_date']??'—')).'</td><td>'.(int)$o['line_count'].'</td><td>'.number_format((float)$o['order_total'],2).'</td><td>'.number_format($receivedCents/100,2).'</td><td>'.number_format($invoicedCents/100,2).' ('.(int)$o['invoice_count'].')</td><td>'.number_format($paidCents/100,2).'</td><td>'.number_format($uninvoicedCents/100,2).'</td><td>'.number_format($outstandingCents/100,2).'</td><td>'.$this->e($o['status']);
                if ($o['status']==='requested' && $canPurchaseApprove) $html .= '<form method="post" action="/inventory/purchase-order/approve">'.$this->hidden($context).'<input type="hidden" name="purchase_order_id" value="'.(int)$o['purchase_order_id'].'"><button>Approve request</button></form>';
                if ($canPurchaseManage && $uninvoicedCents>0 && $receivedCents>0) {
                    $html .= '<form method="post" action="/inventory/purchase-order/invoice">'.$this->hidden($context).'<input type="hidden" name="purchase_order_id" value="'.(int)$o['purchase_order_id'].'"><strong>Register supplier invoice</strong><label>Invoice number<input name="supplier_invoice_number" maxlength="100" required></label><label>Supplier GSTIN (optional)<input name="supplier_gstin" maxlength="15" pattern="[0-9A-Za-z]{15}"></label><label>Place-of-supply state code<input name="place_of_supply_state_code" inputmode="numeric" pattern="(0[1-9]|[1-2][0-9]|3[0-8]|97)" maxlength="2" required></label><label>Invoice date<input type="date" name="invoice_date" value="'.gmdate('Y-m-d').'" required></label><label>Due date<input type="date" name="due_date"></label><label>Invoice total (INR)<input type="number" name="invoice_amount" min="0.01" max="'.number_format($uninvoicedCents/100,2,'.','').'" step="0.01" required></label><label>Taxable value (INR)<input type="number" name="taxable_amount" min="0.01" step="0.01" required></label><label>CGST (INR)<input type="number" name="cgst_amount" min="0" step="0.01" value="0.00" required></label><label>SGST/UTGST (INR)<input type="number" name="sgst_amount" min="0" step="0.01" value="0.00" required></label><label>IGST (INR)<input type="number" name="igst_amount" min="0" step="0.01" value="0.00" required></label><label>Notes<input name="notes" maxlength="500"></label><p>Taxable value plus the applicable GST components must equal the invoice total. Enter either IGST or equal CGST and SGST/UTGST amounts.</p><button>Verify invoice against received value</button></form>';
                }
                if ($canPurchaseManage && $outstandingCents>0 && $paymentMethods!==[]) {
                    $html .= '<form method="post" action="/inventory/purchase-order/payment">'.$this->hidden($context).'<input type="hidden" name="purchase_order_id" value="'.(int)$o['purchase_order_id'].'"><label>Payment method<select name="payment_method_id" required>';
                    foreach($paymentMethods as $method) $html .= '<option value="'.(int)$method['payment_method_id'].'">'.$this->e($method['method_name']).'</option>';
                    $html .= '</select></label><label>Amount<input type="number" name="amount" min="0.01" max="'.number_format($outstandingCents/100,2,'.','').'" step="0.01" value="'.number_format($outstandingCents/100,2,'.','').'" required></label><label>Reference<input name="reference" maxlength="190"></label><button>Record supplier payment</button></form>';
                } elseif ($canPurchaseManage && $outstandingCents===0 && $receivedCents>0) $html .= '<p>Settled</p>';
                elseif ($canPurchaseManage && $outstandingCents>0 && $paymentMethods===[]) $html .= '<p>Configure an active payment method first.</p>';
                $paymentsToAllocate=$this->rows("SELECT p.supplier_payment_id,p.payment_number,p.amount,COALESCE((SELECT SUM(a.amount) FROM inv_supplier_payment_allocations a WHERE a.tenant_id=p.tenant_id AND a.institution_id=p.institution_id AND a.supplier_payment_id=p.supplier_payment_id),0) AS allocated FROM inv_supplier_payments p WHERE p.tenant_id=? AND p.institution_id=? AND p.purchase_order_id=? AND p.status='posted' ORDER BY p.paid_at,p.supplier_payment_id",[$tenant,$institution,(int)$o['purchase_order_id']]);
                $invoicesForAllocation=$this->rows("SELECT i.supplier_invoice_id,i.supplier_invoice_number,i.invoice_amount,COALESCE((SELECT SUM(a.amount) FROM inv_supplier_payment_allocations a WHERE a.tenant_id=i.tenant_id AND a.institution_id=i.institution_id AND a.supplier_invoice_id=i.supplier_invoice_id),0) AS allocated FROM inv_supplier_invoices i WHERE i.tenant_id=? AND i.institution_id=? AND i.purchase_order_id=? AND i.status='verified' ORDER BY i.invoice_date,i.supplier_invoice_id",[$tenant,$institution,(int)$o['purchase_order_id']]);
                $allocationForms='';
                foreach($paymentsToAllocate as $paymentRow){
                    $paymentRemaining=(int)round((float)$paymentRow['amount']*100)-(int)round((float)$paymentRow['allocated']*100);
                    if($paymentRemaining<1)continue;
                    foreach($invoicesForAllocation as $invoiceRow){
                        $invoiceRemaining=(int)round((float)$invoiceRow['invoice_amount']*100)-(int)round((float)$invoiceRow['allocated']*100);
                        if($invoiceRemaining<1)continue;
                        $maxCents=min($paymentRemaining,$invoiceRemaining);
                        $allocationForms.='<form method="post" action="/inventory/supplier-payment/allocate">'.$this->hidden($context)
                            .'<input type="hidden" name="supplier_payment_id" value="'.(int)$paymentRow['supplier_payment_id'].'"><input type="hidden" name="supplier_invoice_id" value="'.(int)$invoiceRow['supplier_invoice_id'].'">'
                            .'<label>Allocate payment '.$this->e($paymentRow['payment_number']).' to invoice '.$this->e($invoiceRow['supplier_invoice_number']).' (remaining ₹'.number_format($maxCents/100,2).') <input type="number" name="amount" min="0.01" max="'.number_format($maxCents/100,2,'.','').'" step="0.01" required></label><button>Allocate</button></form>';
                    }
                }
                if($allocationForms!=='')$html.='<details><summary>Allocate existing supplier payments to invoices</summary>'.$allocationForms.'</details>';
                $html .= '</td></tr>';
            }
            if ($orders===[]) $html .= '<tr><td colspan="12">No purchase requests yet.</td></tr>';
            $html .= '</table></section>';

            $supplierInvoices = $this->rows(
                "SELECT si.supplier_invoice_id,si.supplier_invoice_number,si.supplier_gstin,si.place_of_supply_state_code,si.invoice_date,si.due_date,si.invoice_amount,si.taxable_amount,si.cgst_amount,si.sgst_amount,si.igst_amount,si.itc_status,si.eligible_itc_amount,si.status,s.supplier_name,p.order_number
                 FROM inv_supplier_invoices si
                 INNER JOIN inv_suppliers s ON s.tenant_id=si.tenant_id AND s.institution_id=si.institution_id AND s.supplier_id=si.supplier_id
                 INNER JOIN inv_purchase_orders p ON p.tenant_id=si.tenant_id AND p.institution_id=si.institution_id AND p.purchase_order_id=si.purchase_order_id
                 WHERE si.tenant_id=? AND si.institution_id=? ORDER BY si.invoice_date DESC,si.supplier_invoice_id DESC LIMIT 500",
                [$tenant,$institution]
            );
            $html .= '<section><h2>Supplier invoice register</h2><p>Classify input GST credit only after checking the supplier invoice and your institution\'s eligibility. Eligible credit is reclassified from inventory asset to input GST receivable; pending or ineligible tax remains in inventory cost. This assumes the receipt value already includes GST; confirm the institution\'s inventory valuation and credit eligibility before classifying an invoice.</p><div style="overflow-x:auto"><table><tr><th>Supplier</th><th>Invoice</th><th>GSTIN</th><th>POS</th><th>Purchase order</th><th>Invoice date</th><th>Due date</th><th>Taxable</th><th>CGST</th><th>SGST/UTGST</th><th>IGST</th><th>Total</th><th>ITC status</th><th>Eligible ITC</th></tr>';
            foreach ($supplierInvoices as $invoice) {
                $html .= '<tr><td>'.$this->e((string)$invoice['supplier_name']).'</td><td>'.$this->e((string)$invoice['supplier_invoice_number']).'</td><td>'.$this->e((string)($invoice['supplier_gstin']??'—')).'</td><td>'.$this->e((string)($invoice['place_of_supply_state_code']??'—')).'</td><td>'.$this->e((string)$invoice['order_number']).'</td><td>'.$this->e((string)$invoice['invoice_date']).'</td><td>'.$this->e((string)($invoice['due_date']??'—')).'</td><td>'.$this->e((string)$invoice['taxable_amount']).'</td><td>'.$this->e((string)$invoice['cgst_amount']).'</td><td>'.$this->e((string)$invoice['sgst_amount']).'</td><td>'.$this->e((string)$invoice['igst_amount']).'</td><td>'.$this->e((string)$invoice['invoice_amount']).'</td><td>'.$this->e((string)$invoice['itc_status']).'</td><td>'.$this->e((string)$invoice['eligible_itc_amount']).'</td></tr>';
                $gstTotal=(int)round(((float)$invoice['cgst_amount']+(float)$invoice['sgst_amount']+(float)$invoice['igst_amount'])*100);
                if ($canPurchaseManage && $invoice['itc_status']==='pending' && $gstTotal>0) {
                    $html .= '<tr><td colspan="14"><form method="post" action="/inventory/supplier-invoice/itc">'.$this->hidden($context).'<input type="hidden" name="supplier_invoice_id" value="'.(int)$invoice['supplier_invoice_id'].'"><strong>Classify input GST credit for invoice '.$this->e((string)$invoice['supplier_invoice_number']).'</strong><label>Eligibility<select name="itc_status" required><option value="eligible">Eligible for input credit</option><option value="ineligible">Not eligible</option></select></label><label>Eligible credit amount (INR; enter 0.00 if ineligible)<input type="number" name="eligible_itc_amount" min="0" max="'.number_format($gstTotal/100,2,'.','').'" step="0.01" value="'.number_format($gstTotal/100,2,'.','').'" required></label><button>Save classification and post eligible credit</button></form></td></tr>';
                }
            }
            if ($supplierInvoices===[]) $html .= '<tr><td colspan="14">No supplier invoices registered.</td></tr>';
            $html .= '</table></div></section>';

            if ($canPurchaseManage) {
                $receivable = $this->rows(
                    "SELECT l.purchase_order_line_id,p.order_number,p.status,s.supplier_name,i.sku,i.item_name,l.quantity,l.received_quantity,(l.quantity-l.received_quantity) AS outstanding,l.unit_cost
                     FROM inv_purchase_order_lines l INNER JOIN inv_purchase_orders p ON p.tenant_id=l.tenant_id AND p.institution_id=l.institution_id AND p.purchase_order_id=l.purchase_order_id
                     INNER JOIN inv_suppliers s ON s.tenant_id=p.tenant_id AND s.institution_id=p.institution_id AND s.supplier_id=p.supplier_id
                     INNER JOIN inv_items i ON i.tenant_id=l.tenant_id AND i.institution_id=l.institution_id AND i.item_id=l.item_id
                     WHERE l.tenant_id=? AND l.institution_id=? AND p.status IN ('approved','ordered','partially_received') AND l.received_quantity<l.quantity ORDER BY p.order_date,l.purchase_order_line_id",
                    [$tenant,$institution]
                );
                if ($receivable!==[] && $locations!==[]) {
                    $html .= '<section><h2>Receive purchased stock</h2><form method="post" action="/inventory/receive">'.$this->hidden($context).'<label>Purchase order line<select name="purchase_order_line_id" required><option value="">Select outstanding line</option>';
                    foreach ($receivable as $line) $html .= '<option value="'.(int)$line['purchase_order_line_id'].'">'.$this->e($line['order_number'].' — '.$line['sku'].' '.$line['item_name'].' (outstanding '.$line['outstanding'].')').'</option>';
                    $html .= '</select></label><label>Receiving location<select name="location_id" required><option value="">Select location</option>';
                    foreach ($locations as $loc) if ($loc['status']==='active') $html .= '<option value="'.(int)$loc['location_id'].'">'.$this->e($loc['location_code'].' — '.$loc['location_name']).'</option>';
                    $html .= '</select></label><label>Quantity received<input type="number" name="quantity" min="0.001" step="0.001" required></label><label>Receipt date<input type="date" name="transaction_date" value="'.gmdate('Y-m-d').'" required></label><label>Delivery note / reference<input name="source_reference" maxlength="120"></label><button>Post receipt</button></form></section>';
                }
            }
        }

        if ($canStock) {
            if ($this->allows($user,$context,'inventory.stock.adjust') || $this->allows($user,$context,'inventory.stock.issue')) {
                $html .= '<section><h2>Stock adjustment or issue</h2><form method="post" action="/inventory/movement">'.$this->hidden($context)
                    .'<label>Movement<select name="movement_type" required>';
                if ($this->allows($user,$context,'inventory.stock.adjust')) $html .= '<option value="opening">Opening balance</option><option value="adjustment_in">Adjustment in</option><option value="adjustment_out">Adjustment out</option>';
                if ($this->allows($user,$context,'inventory.stock.issue')) $html .= '<option value="issue">Issue stock</option>';
                $html .= '</select></label><label>Item<select name="item_id" required><option value="">Select item</option>';
                foreach ($items as $item) if ($item['status']==='active') $html .= '<option value="'.(int)$item['item_id'].'">'.$this->e($item['sku'].' — '.$item['item_name']).'</option>';
                $html .= '</select></label><label>Location<select name="location_id" required><option value="">Select location</option>';
                foreach ($locations as $loc) if ($loc['status']==='active') $html .= '<option value="'.(int)$loc['location_id'].'">'.$this->e($loc['location_code'].' — '.$loc['location_name']).'</option>';
                $html .= '</select></label><label>Quantity<input type="number" name="quantity" min="0.001" step="0.001" required></label><label>Transaction date<input type="date" name="transaction_date" value="'.gmdate('Y-m-d').'" required></label><label>Department / purpose / reference<input name="source_reference" maxlength="120"></label><label>Notes<input name="notes" maxlength="500"></label><button>Post movement</button></form></section>';
            }
            $issueLines = $this->rows(
                "SELECT l.transaction_line_id,t.transaction_number,i.sku,i.item_name,loc.location_name,l.quantity,
                 l.quantity-COALESCE((SELECT SUM(rl.quantity) FROM inv_stock_transaction_lines rl INNER JOIN inv_stock_transactions rt ON rt.tenant_id=rl.tenant_id AND rt.institution_id=rl.institution_id AND rt.transaction_id=rl.transaction_id AND rt.transaction_type='return' WHERE rl.tenant_id=l.tenant_id AND rl.institution_id=l.institution_id AND rl.related_transaction_line_id=l.transaction_line_id),0) AS outstanding
                 FROM inv_stock_transaction_lines l INNER JOIN inv_stock_transactions t ON t.tenant_id=l.tenant_id AND t.institution_id=l.institution_id AND t.transaction_id=l.transaction_id
                 INNER JOIN inv_items i ON i.tenant_id=l.tenant_id AND i.institution_id=l.institution_id AND i.item_id=l.item_id
                 INNER JOIN inv_locations loc ON loc.tenant_id=l.tenant_id AND loc.institution_id=l.institution_id AND loc.location_id=l.location_id
                 WHERE l.tenant_id=? AND l.institution_id=? AND t.transaction_type='issue' HAVING outstanding>0 ORDER BY t.created_at DESC LIMIT 300",
                [$tenant,$institution]
            );
            if ($this->allows($user,$context,'inventory.stock.return') && $issueLines!==[]) {
                $html .= '<section><h2>Return previously issued stock</h2><form method="post" action="/inventory/return">'.$this->hidden($context)
                    .'<label>Original issue line<select name="related_transaction_line_id" required><option value="">Select issue</option>';
                foreach ($issueLines as $line) $html .= '<option value="'.(int)$line['transaction_line_id'].'">'.$this->e($line['transaction_number'].' — '.$line['sku'].' '.$line['item_name'].' (returnable '.$line['outstanding'].')').'</option>';
                $html .= '</select></label><label>Quantity returned<input type="number" name="quantity" min="0.001" step="0.001" required></label><label>Return date<input type="date" name="transaction_date" value="'.gmdate('Y-m-d').'" required></label><label>Reason<input name="notes" maxlength="500"></label><button>Record return</button></form></section>';
            }
            $lowStock = $this->rows(
                "SELECT i.sku,i.item_name,i.unit_of_measure,i.reorder_level,COALESCE(SUM(CASE WHEN t.transaction_type IN ('opening','receipt','adjustment_in','return') THEN l.quantity WHEN t.transaction_type IN ('adjustment_out','issue') THEN -l.quantity ELSE 0 END),0) AS on_hand
                 FROM inv_items i LEFT JOIN inv_stock_transaction_lines l ON l.tenant_id=i.tenant_id AND l.institution_id=i.institution_id AND l.item_id=i.item_id
                 LEFT JOIN inv_stock_transactions t ON t.tenant_id=l.tenant_id AND t.institution_id=l.institution_id AND t.transaction_id=l.transaction_id AND t.status='posted'
                 WHERE i.tenant_id=? AND i.institution_id=? AND i.status='active' GROUP BY i.item_id,i.sku,i.item_name,i.unit_of_measure,i.reorder_level HAVING on_hand<=i.reorder_level ORDER BY i.item_name LIMIT 500",
                [$tenant,$institution]
            );
            $html .= '<section><h2>Low-stock alerts</h2>'.$this->table($lowStock,['sku'=>'SKU','item_name'=>'Item','on_hand'=>'On hand','reorder_level'=>'Reorder level','unit_of_measure'=>'Unit']).'</section>';
            $movements = $this->rows(
                "SELECT t.transaction_number,t.transaction_type,t.transaction_date,t.source_reference,t.notes,i.sku,i.item_name,loc.location_name,l.quantity,l.unit_cost
                 FROM inv_stock_transactions t INNER JOIN inv_stock_transaction_lines l ON l.tenant_id=t.tenant_id AND l.institution_id=t.institution_id AND l.transaction_id=t.transaction_id
                 INNER JOIN inv_items i ON i.tenant_id=l.tenant_id AND i.institution_id=l.institution_id AND i.item_id=l.item_id
                 INNER JOIN inv_locations loc ON loc.tenant_id=l.tenant_id AND loc.institution_id=l.institution_id AND loc.location_id=l.location_id
                 WHERE t.tenant_id=? AND t.institution_id=? ORDER BY t.created_at DESC,l.transaction_line_id DESC LIMIT 300",
                [$tenant,$institution]
            );
            $html .= '<section><h2>Stock movement register</h2>'.$this->table($movements,['transaction_number'=>'Reference','transaction_type'=>'Type','transaction_date'=>'Date','sku'=>'SKU','item_name'=>'Item','location_name'=>'Location','quantity'=>'Quantity','unit_cost'=>'Unit cost','source_reference'=>'Source / purpose']).'</section>';
        }
        return $this->page($html,$context);
    }

    public function createSupplier(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.catalog.manage'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try {
            $code=$this->required($request,'supplier_code',40);$name=$this->required($request,'supplier_name',190);
            $contact=$this->optional($request,'contact_name',150);$phone=$this->optional($request,'phone',40);$email=$this->optional($request,'email',190);
            $tax=$this->optional($request,'tax_registration_number',40);$address=$this->optional($request,'address',1000);
            if($email!==null&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid supplier email address.');
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO inv_suppliers (tenant_id,institution_id,supplier_code,supplier_name,contact_name,phone,email,tax_registration_number,address,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$code,$name,$contact,$phone,$email,$tax,$address,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'inventory.supplier.created','inv_suppliers',$id);$this->db->commit();
        } catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory supplier create failed: '.$e->getMessage());return Response::html('Unable to create supplier. Check that its code is unique.',409);}
        return $this->redirect($context);
    }

    public function createCategory(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.catalog.manage'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try {
            $code=$this->required($request,'category_code',40);$name=$this->required($request,'category_name',150);
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO inv_categories (tenant_id,institution_id,category_code,category_name,created_by_user_id) VALUES (?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$code,$name,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'inventory.category.created','inv_categories',$id);$this->db->commit();
        } catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory category create failed: '.$e->getMessage());return Response::html('Unable to create category. Check that its code is unique.',409);}
        return $this->redirect($context);
    }

    public function createItem(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.catalog.manage'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try {
            $sku=$this->required($request,'sku',80);$name=$this->required($request,'item_name',190);
            $unit=$this->required($request,'unit_of_measure',30);$category=$this->id($request,'category_id');
            $reorder=InventoryPolicy::validateQuantityOrZero($this->input($request,'reorder_level'));
            $cost=InventoryPolicy::validateMoney($this->input($request,'default_unit_cost'));
            $description=$this->optional($request,'description',1000);
            if($category>0&&!$this->one("SELECT category_id FROM inv_categories WHERE tenant_id=? AND institution_id=? AND category_id=? AND status='active'",[$user->tenantId,$context->institutionId,$category]))throw new InvalidArgumentException('Select an active category from this institution.');
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO inv_items (tenant_id,institution_id,category_id,sku,item_name,unit_of_measure,reorder_level,default_unit_cost,description,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$category?:null,$sku,$name,$unit,$reorder,$cost,$description,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'inventory.item.created','inv_items',$id);$this->db->commit();
        } catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory item create failed: '.$e->getMessage());return Response::html('Unable to create item. Check its SKU and category.',409);}
        return $this->redirect($context);
    }

    public function createLocation(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.catalog.manage'); if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try {
            $code=$this->required($request,'location_code',40);$name=$this->required($request,'location_name',150);
            $type=$this->input($request,'location_type');if(!in_array($type,['store','warehouse','laboratory','library','office','other'],true))throw new InvalidArgumentException('Choose a supported stock location type.');
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO inv_locations (tenant_id,institution_id,location_code,location_name,location_type,created_by_user_id) VALUES (?,?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$code,$name,$type,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'inventory.location.created','inv_locations',$id);$this->db->commit();
        } catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory location create failed: '.$e->getMessage());return Response::html('Unable to create location. Check that its code is unique.',409);}
        return $this->redirect($context);
    }

    public function createPurchaseOrder(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $supplier=$this->id($request,'supplier_id');$orderDate=$this->required($request,'order_date',10);$expected=$this->optional($request,'expected_date',10);
            InventoryPolicy::validateDateRange($orderDate,$expected);
            if(!$this->one("SELECT supplier_id FROM inv_suppliers WHERE tenant_id=? AND institution_id=? AND supplier_id=? AND status='active'",[$tenant,$institution,$supplier]))throw new InvalidArgumentException('Select an active supplier from this institution.');
            $lines=$request->input('lines',[]);if(!is_array($lines))throw new InvalidArgumentException('Enter at least one purchase item.');
            $valid=[];
            foreach($lines as $line){if(!is_array($line))continue;$item=isset($line['item_id'])&&is_scalar($line['item_id'])?(int)$line['item_id']:0;if($item<1)continue;
                $quantity=InventoryPolicy::validateQuantity((string)($line['quantity']??''));$cost=InventoryPolicy::validateMoney((string)($line['unit_cost']??''));
                if(!$this->one("SELECT item_id FROM inv_items WHERE tenant_id=? AND institution_id=? AND item_id=? AND status='active'",[$tenant,$institution,$item]))throw new InvalidArgumentException('Every purchase item must be active and belong to this institution.');
                $valid[$item]=['quantity'=>$quantity,'unit_cost'=>$cost];
            }
            if($valid===[]||count($valid)>8)throw new InvalidArgumentException('Add between one and eight different purchase items.');
            $notes=$this->optional($request,'notes',1000);
            $this->db->beginTransaction();
            $number=$this->number('PO');
            $q=$this->db->prepare('INSERT INTO inv_purchase_orders (tenant_id,institution_id,supplier_id,order_number,order_date,expected_date,status,notes,created_by_user_id) VALUES (?,?,?,?,?,?,"requested",?,?)');
            $q->execute([$tenant,$institution,$supplier,$number,$orderDate,$expected,$notes,$user->userId]);$po=(int)$this->db->lastInsertId();
            $insert=$this->db->prepare('INSERT INTO inv_purchase_order_lines (tenant_id,institution_id,purchase_order_id,item_id,quantity,unit_cost) VALUES (?,?,?,?,?,?)');
            foreach($valid as $item=>$line)$insert->execute([$tenant,$institution,$po,$item,$line['quantity'],$line['unit_cost']]);
            $this->audit($tenant,$institution,$user->userId,'inventory.purchase.requested','inv_purchase_orders',$po);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory purchase request failed: '.$e->getMessage());return Response::html('Unable to create purchase request. Verify supplier and item details.',409);}
        return $this->redirect($context);
    }

    public function approvePurchaseOrder(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.approve');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$id=$this->id($request,'purchase_order_id');
        try {
            $this->db->beginTransaction();
            $order=$this->one("SELECT purchase_order_id,status FROM inv_purchase_orders WHERE tenant_id=? AND institution_id=? AND purchase_order_id=? FOR UPDATE",[$tenant,$institution,$id]);
            if(!$order||$order['status']!=='requested')throw new InvalidArgumentException('Only a requested purchase order can be approved.');
            $this->db->prepare("UPDATE inv_purchase_orders SET status='approved',approved_by_user_id=?,approved_at=CURRENT_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND purchase_order_id=? AND status='requested'")->execute([$user->userId,$tenant,$institution,$id]);
            $this->audit($tenant,$institution,$user->userId,'inventory.purchase.approved','inv_purchase_orders',$id);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory purchase approval failed: '.$e->getMessage());return Response::html('Unable to approve this purchase request.',409);}
        return $this->redirect($context);
    }

    public function recordSupplierInvoice(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $orderId=$this->id($request,'purchase_order_id');
            $invoiceNumber=$this->required($request,'supplier_invoice_number',100);
            $invoiceDate=$this->required($request,'invoice_date',10);
            $dueDate=$this->optional($request,'due_date',10);
            $amountRaw=$this->required($request,'invoice_amount',20);
            $taxableRaw=$this->required($request,'taxable_amount',20);
            $cgstRaw=$this->required($request,'cgst_amount',20);
            $sgstRaw=$this->required($request,'sgst_amount',20);
            $igstRaw=$this->required($request,'igst_amount',20);
            $stateCode=$this->required($request,'place_of_supply_state_code',2);
            $supplierGstin=$this->optional($request,'supplier_gstin',15);
            $notes=$this->optional($request,'notes',500);
            $dates=InventorySupplierInvoicePolicy::validateDates($invoiceDate,$dueDate);
            $tax=InventorySupplierInvoicePolicy::validateTaxBreakdown($amountRaw,$taxableRaw,$cgstRaw,$sgstRaw,$igstRaw,$stateCode,$supplierGstin);
            $this->db->beginTransaction();
            $order=$this->one("SELECT p.purchase_order_id,p.order_number,p.supplier_id,p.status FROM inv_purchase_orders p WHERE p.tenant_id=? AND p.institution_id=? AND p.purchase_order_id=? FOR UPDATE",[$tenant,$institution,$orderId]);
            if(!$order||in_array($order['status'],['requested','cancelled'],true))throw new InvalidArgumentException('Select an approved supplier order with received stock.');
            $received=$this->one("SELECT COALESCE(SUM(l.quantity*l.unit_cost),0) AS total FROM inv_stock_transactions t INNER JOIN inv_stock_transaction_lines l ON l.tenant_id=t.tenant_id AND l.institution_id=t.institution_id AND l.transaction_id=t.transaction_id WHERE t.tenant_id=? AND t.institution_id=? AND t.purchase_order_id=? AND t.transaction_type='receipt' AND t.status='posted'",[$tenant,$institution,$orderId]);
            $invoiced=$this->one("SELECT COALESCE(SUM(invoice_amount),0) AS total FROM inv_supplier_invoices WHERE tenant_id=? AND institution_id=? AND purchase_order_id=? AND status='verified'",[$tenant,$institution,$orderId]);
            $available=(int)round((float)$received['total']*100)-(int)round((float)$invoiced['total']*100);
            $amount=InventorySupplierInvoicePolicy::validateAmount($amountRaw,$available);
            $invoiceNumber=trim($invoiceNumber);
            $q=$this->db->prepare("INSERT INTO inv_supplier_invoices(tenant_id,institution_id,supplier_id,purchase_order_id,supplier_invoice_number,supplier_gstin,place_of_supply_state_code,invoice_date,due_date,invoice_amount,taxable_amount,cgst_amount,sgst_amount,igst_amount,currency_code,status,notes,verified_by_user_id,verified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,'INR','verified',?,?,UTC_TIMESTAMP(6))");
            $q->execute([$tenant,$institution,(int)$order['supplier_id'],$orderId,$invoiceNumber,$tax['supplier_gstin'],$tax['place_of_supply_state_code'],$dates['invoice_date'],$dates['due_date'],$amount,$tax['taxable_amount'],$tax['cgst_amount'],$tax['sgst_amount'],$tax['igst_amount'],$notes,$user->userId]);
            $invoiceId=(int)$this->db->lastInsertId();
            $this->audit($tenant,$institution,$user->userId,'inventory.supplier.invoice.verified','inv_supplier_invoices',$invoiceId);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory supplier invoice failed: '.$e->getMessage());return Response::html('Unable to register supplier invoice. Check that its number is unique for this supplier.',409);}
        return $this->redirect($context);
    }

    public function classifySupplierInvoiceItc(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $invoiceId=$this->id($request,'supplier_invoice_id');
            $status=$this->required($request,'itc_status',20);
            $eligibleRaw=$this->required($request,'eligible_itc_amount',20);
            $this->db->beginTransaction();
            $invoice=$this->one("SELECT supplier_invoice_id,supplier_invoice_number,invoice_date,status,itc_status,cgst_amount,sgst_amount,igst_amount FROM inv_supplier_invoices WHERE tenant_id=? AND institution_id=? AND supplier_invoice_id=? FOR UPDATE",[$tenant,$institution,$invoiceId]);
            if(!$invoice || $invoice['status']!=='verified') throw new InvalidArgumentException('Select a verified supplier invoice.');
            if($invoice['itc_status']!=='pending') throw new InvalidArgumentException('Input GST credit has already been classified and cannot be changed.');
            $classification=InventorySupplierInvoicePolicy::validateItcEligibility($status,$eligibleRaw,(string)$invoice['cgst_amount'],(string)$invoice['sgst_amount'],(string)$invoice['igst_amount']);
            $update=$this->db->prepare("UPDATE inv_supplier_invoices SET itc_status=?,eligible_itc_amount=? WHERE tenant_id=? AND institution_id=? AND supplier_invoice_id=? AND itc_status='pending'");
            $update->execute([$classification['itc_status'],$classification['eligible_itc_amount'],$tenant,$institution,$invoiceId]);
            if($update->rowCount()!==1) throw new InvalidArgumentException('Input GST credit was concurrently classified. Refresh and try again.');
            if($classification['itc_status']==='eligible') {
                AccountingSourcePoster::record($this->db,$tenant,$institution,$user->userId,'inventory_input_gst_credit',$invoiceId,(string)$invoice['invoice_date'],'Eligible input GST credit on supplier invoice '.$invoice['supplier_invoice_number'],$classification['eligible_itc_amount'],'INR');
            }
            $this->audit($tenant,$institution,$user->userId,'inventory.supplier.invoice.itc_classified','inv_supplier_invoices',$invoiceId);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Supplier invoice input GST classification failed: '.$e->getMessage());return Response::html('Unable to classify input GST credit.',409);}
        return $this->redirect($context);
    }

    public function recordSupplierPayment(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $orderId=$this->id($request,'purchase_order_id');$methodId=$this->id($request,'payment_method_id');
            $amountRaw=$this->required($request,'amount',20);$reference=$this->optional($request,'reference',190);
            $this->db->beginTransaction();
            $order=$this->one("SELECT purchase_order_id,order_number,status FROM inv_purchase_orders WHERE tenant_id=? AND institution_id=? AND purchase_order_id=? FOR UPDATE",[$tenant,$institution,$orderId]);
            if(!$order||$order['status']==='cancelled'||$order['status']==='requested')throw new InvalidArgumentException('Select an approved supplier order with received stock.');
            $received=$this->one("SELECT COALESCE(SUM(l.quantity*l.unit_cost),0) AS total FROM inv_stock_transactions t INNER JOIN inv_stock_transaction_lines l ON l.tenant_id=t.tenant_id AND l.institution_id=t.institution_id AND l.transaction_id=t.transaction_id WHERE t.tenant_id=? AND t.institution_id=? AND t.purchase_order_id=? AND t.transaction_type='receipt' AND t.status='posted'",[$tenant,$institution,$orderId]);
            $paid=$this->one("SELECT COALESCE(SUM(amount),0) AS total FROM inv_supplier_payments WHERE tenant_id=? AND institution_id=? AND purchase_order_id=? AND status='posted'",[$tenant,$institution,$orderId]);
            $outstanding=(int)round((float)$received['total']*100)-(int)round((float)$paid['total']*100);
            $amount=InventorySupplierPaymentPolicy::validateAmount($amountRaw,$outstanding);
            $methodRow=$this->one("SELECT payment_method_id,requires_reference FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND payment_method_id=? AND is_active=1",[$tenant,$institution,$methodId]);
            if(!$methodRow)throw new InvalidArgumentException('Select an active payment method.');
            if((int)$methodRow['requires_reference']===1&&$reference===null)throw new InvalidArgumentException('This payment method requires a transaction reference.');
            $paymentNumber=$this->number('INVP');
            $q=$this->db->prepare("INSERT INTO inv_supplier_payments(tenant_id,institution_id,purchase_order_id,payment_method_id,payment_number,external_transaction_reference,amount,currency_code,status,paid_at,paid_by_user_id,notes) VALUES(?,?,?,?,?,?,?,'INR','posted',UTC_TIMESTAMP(6),?,'Inventory supplier settlement')");
            $q->execute([$tenant,$institution,$orderId,$methodId,$paymentNumber,$reference,$amount,$user->userId]);$paymentId=(int)$this->db->lastInsertId();
            $this->audit($tenant,$institution,$user->userId,'inventory.supplier.payment.posted','inv_supplier_payments',$paymentId);
            AccountingSourcePoster::record($this->db,$tenant,$institution,$user->userId,'inventory_supplier_payment',$paymentId,gmdate('Y-m-d'),'Inventory supplier settlement '.$order['order_number'].' / '.$paymentNumber,$amount,'INR');
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory supplier payment failed: '.$e->getMessage());return Response::html('Unable to record supplier payment.',409);}
        return $this->redirect($context);
    }

    public function allocateSupplierPayment(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $paymentId=$this->id($request,'supplier_payment_id');$invoiceId=$this->id($request,'supplier_invoice_id');
            $amountRaw=$this->required($request,'amount',20);
            $this->db->beginTransaction();
            $payment=$this->one("SELECT supplier_payment_id,purchase_order_id,amount,status FROM inv_supplier_payments WHERE tenant_id=? AND institution_id=? AND supplier_payment_id=? FOR UPDATE",[$tenant,$institution,$paymentId]);
            $invoice=$this->one("SELECT supplier_invoice_id,purchase_order_id,invoice_amount,status FROM inv_supplier_invoices WHERE tenant_id=? AND institution_id=? AND supplier_invoice_id=? FOR UPDATE",[$tenant,$institution,$invoiceId]);
            if(!$payment||$payment['status']!=='posted'||!$invoice||$invoice['status']!=='verified'||(int)$payment['purchase_order_id']!==(int)$invoice['purchase_order_id'])throw new InvalidArgumentException('Select a posted payment and a verified invoice belonging to the same purchase order.');
            $paymentAllocated=$this->one("SELECT COALESCE(SUM(amount),0) AS total FROM inv_supplier_payment_allocations WHERE tenant_id=? AND institution_id=? AND supplier_payment_id=?",[$tenant,$institution,$paymentId]);
            $invoiceAllocated=$this->one("SELECT COALESCE(SUM(amount),0) AS total FROM inv_supplier_payment_allocations WHERE tenant_id=? AND institution_id=? AND supplier_invoice_id=?",[$tenant,$institution,$invoiceId]);
            $paymentRemaining=(int)round((float)$payment['amount']*100)-(int)round((float)$paymentAllocated['total']*100);
            $invoiceRemaining=(int)round((float)$invoice['invoice_amount']*100)-(int)round((float)$invoiceAllocated['total']*100);
            $amount=SupplierPaymentAllocationPolicy::validateAmount($amountRaw,min($paymentRemaining,$invoiceRemaining));
            $insert=$this->db->prepare("INSERT INTO inv_supplier_payment_allocations(tenant_id,institution_id,supplier_payment_id,supplier_invoice_id,amount,allocated_by_user_id) VALUES(?,?,?,?,?,?)");
            $insert->execute([$tenant,$institution,$paymentId,$invoiceId,$amount,$user->userId]);
            $allocationId=(int)$this->db->lastInsertId();
            $this->audit($tenant,$institution,$user->userId,'inventory.supplier.payment.allocated','inv_supplier_payment_allocations',$allocationId);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Supplier payment allocation failed: '.$e->getMessage());return Response::html('Unable to allocate supplier payment. Refresh and try again.',409);}
        return $this->redirect($context);
    }

    public function receive(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.purchases.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $lineId=$this->id($request,'purchase_order_line_id');$locationId=$this->id($request,'location_id');
            $quantityInput=$this->required($request,'quantity',20);$date=$this->required($request,'transaction_date',10);InventoryPolicy::validateDateRange($date,null);
            $reference=$this->optional($request,'source_reference',120);
            $this->db->beginTransaction();
            $line=$this->one("SELECT l.*,p.status AS order_status,p.purchase_order_id,p.supplier_id,i.item_name FROM inv_purchase_order_lines l
                INNER JOIN inv_purchase_orders p ON p.tenant_id=l.tenant_id AND p.institution_id=l.institution_id AND p.purchase_order_id=l.purchase_order_id
                INNER JOIN inv_items i ON i.tenant_id=l.tenant_id AND i.institution_id=l.institution_id AND i.item_id=l.item_id
                WHERE l.tenant_id=? AND l.institution_id=? AND l.purchase_order_line_id=? FOR UPDATE",[$tenant,$institution,$lineId]);
            if(!$line||!in_array($line['order_status'],['approved','ordered','partially_received'],true))throw new InvalidArgumentException('Select an approved purchase order line with outstanding quantity.');
            $receiptItem=$this->one("SELECT item_id FROM inv_items WHERE tenant_id=? AND institution_id=? AND item_id=? AND status='active' FOR UPDATE",[$tenant,$institution,(int)$line['item_id']]);
            if(!$receiptItem)throw new InvalidArgumentException('The purchased item is no longer active.');
            $location=$this->one("SELECT location_id FROM inv_locations WHERE tenant_id=? AND institution_id=? AND location_id=? AND status='active' FOR UPDATE",[$tenant,$institution,$locationId]);
            if(!$location)throw new InvalidArgumentException('Select an active stock location from this institution.');
            $outstanding=number_format((float)$line['quantity']-(float)$line['received_quantity'],3,'.','');
            $quantity=InventoryPolicy::validateReceiptQuantity($quantityInput,$outstanding);
            $receiptTransactionId=$this->postTransaction($tenant,$institution,$user->userId,'receipt',$date,$reference,'Supplier delivery received',$line['purchase_order_id'],[
                ['item_id'=>(int)$line['item_id'],'location_id'=>$locationId,'quantity'=>$quantity,'unit_cost'=>$line['unit_cost'],'purchase_order_line_id'=>$lineId,'related_transaction_line_id'=>null,'is_opening_balance'=>0,'notes'=>'Purchase receipt']
            ]);
            $receiptAmount=number_format((float)$quantity*(float)$line['unit_cost'],2,'.','');
            if((float)$receiptAmount>0)AccountingSourcePoster::record($this->db,$tenant,$institution,$user->userId,'inventory_receipt',$receiptTransactionId,$date,'Inventory supplier receipt '.$receiptTransactionId,$receiptAmount,'INR');
            $newReceived=number_format((float)$line['received_quantity']+(float)$quantity,3,'.','');
            $this->db->prepare('UPDATE inv_purchase_order_lines SET received_quantity=? WHERE tenant_id=? AND institution_id=? AND purchase_order_line_id=?')->execute([$newReceived,$tenant,$institution,$lineId]);
            $counts=$this->one("SELECT COUNT(*) AS total_lines,SUM(received_quantity>=quantity) AS complete_lines FROM inv_purchase_order_lines WHERE tenant_id=? AND institution_id=? AND purchase_order_id=?",[$tenant,$institution,$line['purchase_order_id']]);
            $status=(int)$counts['complete_lines']===(int)$counts['total_lines']?'received':'partially_received';
            $this->db->prepare('UPDATE inv_purchase_orders SET status=? WHERE tenant_id=? AND institution_id=? AND purchase_order_id=?')->execute([$status,$tenant,$institution,$line['purchase_order_id']]);
            $this->audit($tenant,$institution,$user->userId,'inventory.stock.received','inv_stock_transactions',$receiptTransactionId);
            $this->audit($tenant,$institution,$user->userId,'inventory.purchase.received','inv_purchase_orders',(int)$line['purchase_order_id']);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory receipt failed: '.$e->getMessage());return Response::html('Unable to post receipt. Check the purchase line and available location.',409);}
        return $this->redirect($context);
    }

    public function movement(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $type=$this->input($request,'movement_type');
        $permission=match($type){'adjustment_in','adjustment_out'=>'inventory.stock.adjust','issue'=>'inventory.stock.issue',default=>''};
        if($permission==='')return Response::html('Unsupported stock movement.',422);
        $scope=$this->scope($request,$permission);if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            InventoryPolicy::validateMovementType($type);
            $item=$this->id($request,'item_id');$location=$this->id($request,'location_id');
            $quantity=InventoryPolicy::validateQuantity($this->required($request,'quantity',20));
            $date=$this->required($request,'transaction_date',10);InventoryPolicy::validateDateRange($date,null);
            $reference=$this->optional($request,'source_reference',120);$notes=$this->optional($request,'notes',500);
            $this->db->beginTransaction();
            $stockItem=$this->one("SELECT item_id,default_unit_cost FROM inv_items WHERE tenant_id=? AND institution_id=? AND item_id=? AND status='active' FOR UPDATE",[$tenant,$institution,$item]);
            if(!$stockItem)throw new InvalidArgumentException('Select an active item from this institution.');
            $loc=$this->one("SELECT location_id FROM inv_locations WHERE tenant_id=? AND institution_id=? AND location_id=? AND status='active' FOR UPDATE",[$tenant,$institution,$location]);
            if(!$loc)throw new InvalidArgumentException('Select an active stock location from this institution.');
            if($type==='opening'){
                $existing=$this->one('SELECT COUNT(*) AS movements FROM inv_stock_transaction_lines WHERE tenant_id=? AND institution_id=? AND item_id=? AND location_id=?',[$tenant,$institution,$item,$location]);
                if((int)$existing['movements']>0)throw new InvalidArgumentException('Opening stock can only be recorded before the first movement for this item and location.');
            }
            $issueUnitCost=(string)$stockItem['default_unit_cost'];
            if(in_array($type,['adjustment_out','issue'],true)){
                $balance=$this->balance($tenant,$institution,$item,$location);
                if((float)$quantity>(float)$balance+0.000001)throw new InvalidArgumentException('Insufficient stock at the selected location.');
                if($type==='issue'){
                    $valuation=$this->one("SELECT
                        COALESCE(SUM(CASE WHEN t.transaction_type IN ('opening','receipt','adjustment_in','return') THEN l.quantity*l.unit_cost WHEN t.transaction_type IN ('adjustment_out','issue') THEN -l.quantity*l.unit_cost ELSE 0 END),0) AS inventory_value,
                        COALESCE(SUM(CASE WHEN t.transaction_type IN ('opening','receipt','adjustment_in','return') THEN l.quantity WHEN t.transaction_type IN ('adjustment_out','issue') THEN -l.quantity ELSE 0 END),0) AS on_hand
                        FROM inv_stock_transaction_lines l INNER JOIN inv_stock_transactions t ON t.tenant_id=l.tenant_id AND t.institution_id=l.institution_id AND t.transaction_id=l.transaction_id
                        WHERE l.tenant_id=? AND l.institution_id=? AND l.item_id=? AND l.location_id=? AND t.status='posted'",[$tenant,$institution,$item,$location]);
                    if((float)$valuation['on_hand']>0)$issueUnitCost=number_format(max(0,(float)$valuation['inventory_value']/(float)$valuation['on_hand']),2,'.','');
                }
            }
            $transactionId=$this->postTransaction($tenant,$institution,$user->userId,$type,$date,$reference,$notes,null,[
                ['item_id'=>$item,'location_id'=>$location,'quantity'=>$quantity,'unit_cost'=>$issueUnitCost,'purchase_order_line_id'=>null,'related_transaction_line_id'=>null,'is_opening_balance'=>$type==='opening' ? 1 : 0,'notes'=>$notes]
            ]);
            $event=match($type){'opening'=>'inventory.stock.opening_posted','adjustment_in'=>'inventory.stock.adjusted_in','adjustment_out'=>'inventory.stock.adjusted_out','issue'=>'inventory.stock.issued'};
            if($type==='issue'){
                $issueAmount=number_format((float)$quantity*(float)$issueUnitCost,2,'.','');
                if((float)$issueAmount>0)AccountingSourcePoster::record($this->db,$tenant,$institution,$user->userId,'inventory_issue',$transactionId,$date,'Inventory stock issue '.$transactionId,$issueAmount,'INR');
            }
            $this->audit($tenant,$institution,$user->userId,$event,'inv_stock_transactions',$transactionId);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory movement failed: '.$e->getMessage());return Response::html('Unable to post stock movement. Verify item, location and quantity.',409);}
        return $this->redirect($context);
    }

    public function returnStock(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'inventory.stock.return');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try {
            $issueLineId=$this->id($request,'related_transaction_line_id');$quantityInput=$this->required($request,'quantity',20);
            $date=$this->required($request,'transaction_date',10);InventoryPolicy::validateDateRange($date,null);$notes=$this->optional($request,'notes',500);
            $this->db->beginTransaction();
            $issue=$this->one("SELECT l.transaction_line_id,l.item_id,l.location_id,l.quantity,l.unit_cost FROM inv_stock_transaction_lines l
                INNER JOIN inv_stock_transactions t ON t.tenant_id=l.tenant_id AND t.institution_id=l.institution_id AND t.transaction_id=l.transaction_id
                WHERE l.tenant_id=? AND l.institution_id=? AND l.transaction_line_id=? AND t.transaction_type='issue' FOR UPDATE",[$tenant,$institution,$issueLineId]);
            if(!$issue)throw new InvalidArgumentException('Select a valid previously issued stock line.');
            $returned=$this->one("SELECT COALESCE(SUM(rl.quantity),0) AS quantity FROM inv_stock_transaction_lines rl
                INNER JOIN inv_stock_transactions rt ON rt.tenant_id=rl.tenant_id AND rt.institution_id=rl.institution_id AND rt.transaction_id=rl.transaction_id AND rt.transaction_type='return'
                WHERE rl.tenant_id=? AND rl.institution_id=? AND rl.related_transaction_line_id=?",[$tenant,$institution,$issueLineId]);
            $outstanding=number_format((float)$issue['quantity']-(float)$returned['quantity'],3,'.','');
            $quantity=InventoryPolicy::validateReturnQuantity($quantityInput,$outstanding);
            $transactionId=$this->postTransaction($tenant,$institution,$user->userId,'return',$date,null,$notes,null,[
                ['item_id'=>(int)$issue['item_id'],'location_id'=>(int)$issue['location_id'],'quantity'=>$quantity,'unit_cost'=>$issue['unit_cost'],'purchase_order_line_id'=>null,'related_transaction_line_id'=>$issueLineId,'is_opening_balance'=>0,'notes'=>$notes]
            ]);
            $this->audit($tenant,$institution,$user->userId,'inventory.stock.returned','inv_stock_transactions',$transactionId);
            $this->db->commit();
        } catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Inventory return failed: '.$e->getMessage());return Response::html('Unable to record stock return.',409);}
        return $this->redirect($context);
    }

    private function postTransaction(int $tenant,int $institution,int $user,string $type,string $date,?string $reference,?string $notes,?int $purchaseOrder,array $lines):int
    {
        $number=$this->number('STK');
        $q=$this->db->prepare('INSERT INTO inv_stock_transactions (tenant_id,institution_id,transaction_number,transaction_type,transaction_date,purchase_order_id,source_reference,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?)');
        $q->execute([$tenant,$institution,$number,$type,$date,$purchaseOrder,$reference,$notes,$user]);$transaction=(int)$this->db->lastInsertId();
        $insert=$this->db->prepare('INSERT INTO inv_stock_transaction_lines (tenant_id,institution_id,transaction_id,item_id,location_id,quantity,unit_cost,purchase_order_line_id,related_transaction_line_id,is_opening_balance,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach($lines as $line)$insert->execute([$tenant,$institution,$transaction,$line['item_id'],$line['location_id'],$line['quantity'],$line['unit_cost'],$line['purchase_order_line_id'],$line['related_transaction_line_id'],$line['is_opening_balance']??0,$line['notes']]);
        return $transaction;
    }

    private function balance(int $tenant,int $institution,int $item,int $location):string
    {
        $row=$this->one("SELECT COALESCE(SUM(CASE WHEN t.transaction_type IN ('opening','receipt','adjustment_in','return') THEN l.quantity WHEN t.transaction_type IN ('adjustment_out','issue') THEN -l.quantity ELSE 0 END),0) AS balance
            FROM inv_stock_transaction_lines l INNER JOIN inv_stock_transactions t ON t.tenant_id=l.tenant_id AND t.institution_id=l.institution_id AND t.transaction_id=l.transaction_id
            WHERE l.tenant_id=? AND l.institution_id=? AND l.item_id=? AND l.location_id=? AND t.status='posted'",[$tenant,$institution,$item,$location]);
        return number_format((float)($row['balance']??0),3,'.','');
    }

    private function scope(Request $request,string|array $permission):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);$permissions=is_array($permission)?$permission:[$permission];$allowed=false;$authorization=new AuthorizationService($this->db);foreach($permissions as $candidate){if($authorization->allows($user,$candidate,$context)){$allowed=true;break;}}if(!$allowed)return Response::html('You do not have permission to access inventory for this institution.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }

    private function allows(object $user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $params=[]):?array{$r=$this->rows($sql,$params);return $r[0]??null;}
    private function input(Request $request,string $key):string{$v=$request->input($key,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $request,string $key):int{$v=$request->input($key,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function required(Request $request,string $key,int $max):string{$v=$this->input($request,$key);if($v===''||mb_strlen($v)>$max)throw new InvalidArgumentException('A required field is missing or too long: '.$key);return $v;}
    private function optional(Request $request,string $key,int $max):?string{$v=$this->input($request,$key);if(mb_strlen($v)>$max)throw new InvalidArgumentException('Field is too long: '.$key);return $v===''?null:$v;}
    private function csrf(Request $request):bool{return CsrfTokenManager::isValid($this->input($request,'csrf_token'));}
    private function hidden(TenantContext $context):string{return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function number(string $prefix):string{return $prefix.'-'.gmdate('Ymd').'-'.strtoupper(bin2hex(random_bytes(4)));}
    private function audit(int $tenant,int $institution,int $user,string $event,string $entity,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$tenant,$institution,$user,$event,'inventory',$entity,(string)$id]);}
    private function redirect(TenantContext $context):Response{return Response::redirect('/inventory?institution_id='.(int)$context->institutionId);}
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function table(array $rows,array $columns):string{$html='<div style="overflow-x:auto"><table><tr>';foreach($columns as $label)$html.='<th>'.$this->e($label).'</th>';$html.='</tr>';foreach($rows as $row){$html.='<tr>';foreach(array_keys($columns) as $key)$html.='<td>'.$this->e((string)($row[$key]??'—')).'</td>';$html.='</tr>';}if($rows===[])$html.='<tr><td colspan="'.count($columns).'">No records found.</td></tr>';return $html.'</table></div>';}
    private function page(string $body,TenantContext $context):Response{$i=(int)$context->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Inventory</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1450px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:160px}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0;white-space:nowrap}</style></head><body><main>'.$body.'</main></body></html>');}
}
