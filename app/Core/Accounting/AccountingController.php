<?php
declare(strict_types=1);

namespace EducationERP\Core\Accounting;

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

final class AccountingController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'accounting.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $accounts=$this->rows('SELECT account_id,account_code,account_name,account_type,status FROM acc_accounts WHERE tenant_id=? AND institution_id=? ORDER BY account_code',[$tenant,$institution]);
        $journals=$this->rows('SELECT j.*,(SELECT COALESCE(SUM(l.debit_amount),0) FROM acc_journal_lines l WHERE l.tenant_id=j.tenant_id AND l.institution_id=j.institution_id AND l.journal_id=j.journal_id) AS total_amount FROM acc_journals j WHERE j.tenant_id=? AND j.institution_id=? ORDER BY j.journal_date DESC,j.journal_id DESC LIMIT 100',[$tenant,$institution]);
        // Only posted vouchers contribute to balances. A reversed source is paired with a posted reversal voucher.
        $trial=$this->rows("SELECT a.account_code,a.account_name,a.account_type,COALESCE(SUM(CASE WHEN j.status='posted' THEN l.debit_amount ELSE 0 END),0) AS debits,COALESCE(SUM(CASE WHEN j.status='posted' THEN l.credit_amount ELSE 0 END),0) AS credits FROM acc_accounts a LEFT JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id LEFT JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.status='active' GROUP BY a.account_id,a.account_code,a.account_name,a.account_type ORDER BY a.account_code",[$tenant,$institution]);
        $activity=$this->rows("SELECT j.voucher_number,j.journal_date,j.narration,a.account_code,a.account_name,l.debit_amount,l.credit_amount FROM acc_journal_lines l INNER JOIN acc_accounts a ON a.tenant_id=l.tenant_id AND a.institution_id=l.institution_id AND a.account_id=l.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE l.tenant_id=? AND l.institution_id=? AND j.status='posted' ORDER BY j.journal_date DESC,l.journal_line_id DESC LIMIT 200",[$tenant,$institution]);
        $canAccounts=$this->allows($user,$context,'accounting.accounts.manage');
        $canCreate=$this->allows($user,$context,'accounting.journals.create');
        $canPost=$this->allows($user,$context,'accounting.journals.post');
        $canReverse=$this->allows($user,$context,'accounting.journals.reverse');
        $canMappings=$this->allows($user,$context,'accounting.mappings.manage');
        $mappings=$this->rows('SELECT source_key,debit_account_id,credit_account_id,status FROM acc_source_mappings WHERE tenant_id=? AND institution_id=?',[$tenant,$institution]);
        $mappingByKey=[];foreach($mappings as $mapping)$mappingByKey[$mapping['source_key']]=$mapping;
        $canPayrollAccrual=$this->allows($user,$context,'accounting.payroll_accrual.manage');
        $payrollAccrualRows=$this->rows('SELECT salary_expense_account_id,salary_payable_account_id,deductions_payable_account_id FROM acc_payroll_accrual_mappings WHERE tenant_id=? AND institution_id=?',[$tenant,$institution]);
        $payrollAccrualMapping=$payrollAccrualRows[0]??[];
        $pending=(int)$this->rows("SELECT COUNT(*) AS total FROM acc_source_events WHERE tenant_id=? AND institution_id=? AND status='pending'",[$tenant,$institution])[0]['total'];
        $html='<h1>Accounting &amp; general ledger</h1><p>Institution-scoped chart of accounts, double-entry vouchers and trial balance.</p><p><a href="/dashboard">Dashboard</a> · <a href="/students/fees?institution_id='.$institution.'">Student fees</a> · <a href="/admissions/finance?institution_id='.$institution.'">Admission finance</a> · <a href="/accounting/bank-reconciliation?institution_id='.$institution.'">Bank reconciliation</a> · <a href="/accounting/cash-flow?institution_id='.$institution.'">Cash-flow statement</a> · <a href="/accounting/ledger?institution_id='.$institution.'">General ledger statements</a></p>';
        if($canAccounts){
            $html.='<section><h2>Create account</h2><form method="post" action="/accounting/accounts">'.$this->hidden($context).'<label>Account code <input name="account_code" maxlength="30" required></label><label>Account name <input name="account_name" maxlength="160" required></label><label>Type <select name="account_type" required><option value="asset">Asset</option><option value="liability">Liability</option><option value="equity">Equity</option><option value="income">Income</option><option value="expense">Expense</option></select></label><button>Create account</button></form></section>';
        }
        if($canMappings){
            $html.='<section><h2>Automatic posting mappings</h2><p>Map each operational transaction to the debit and credit accounts used by your institution. Collections and canteen sales debit an asset and credit income; canteen order payments debit cash/bank and credit receivables (both assets); inventory receipts debit inventory asset and credit supplier liability; supplier payments debit supplier liability and credit cash/bank; stock issues debit expense and credit inventory asset. Payroll payments debit salary-payable liability and credit an asset. Refunds debit income/expense and credit an asset. Eligible supplier input GST is reclassified from inventory asset to input GST receivable asset. Payroll payment events remain pending until their payroll run has a posted accrual.</p>';
            $sources=['student_fee_collection'=>'Student / admission fee collection','transport_fee_collection'=>'Transport fee collection','payroll_payment'=>'Payroll payment','fee_refund'=>'Processed fee refund','hostel_fee_collection'=>'Hostel fee collection','canteen_order_sale'=>'Canteen order sale (receivable)','canteen_order_payment'=>'Canteen order payment settlement','inventory_receipt'=>'Inventory purchase receipt','inventory_issue'=>'Inventory stock issue','inventory_supplier_payment'=>'Inventory supplier payment settlement','inventory_input_gst_credit'=>'Eligible supplier input GST credit (asset reclassification)'];
            foreach($sources as $key=>$label){
                $current=$mappingByKey[$key]??[];
                $html.='<form method="post" action="/accounting/mappings">'.$this->hidden($context).'<input type="hidden" name="source_key" value="'.$this->e($key).'"><strong>'.$this->e($label).'</strong><label>Debit account <select name="debit_account_id" required><option value="">Select account</option>';
                foreach($accounts as $a)if($a['status']==='active')$html.='<option value="'.(int)$a['account_id'].'"'.((int)($current['debit_account_id']??0)===(int)$a['account_id']?' selected':'').'>'.$this->e($a['account_code'].' — '.$a['account_name'].' ('.$a['account_type'].')').'</option>';
                $html.='</select></label><label>Credit account <select name="credit_account_id" required><option value="">Select account</option>';
                foreach($accounts as $a)if($a['status']==='active')$html.='<option value="'.(int)$a['account_id'].'"'.((int)($current['credit_account_id']??0)===(int)$a['account_id']?' selected':'').'>'.$this->e($a['account_code'].' — '.$a['account_name'].' ('.$a['account_type'].')').'</option>';
                $html.='</select></label><button>Save mapping and post pending entries</button></form>';
            }
            $html.='<p>Pending source transactions: <strong>'.$pending.'</strong>. Entries in currencies other than INR remain pending until multi-currency accounting is supported.</p></section>';
        }
        if($canPayrollAccrual){
            $selectedExpense=(int)($payrollAccrualMapping['salary_expense_account_id']??0);
            $selectedSalary=(int)($payrollAccrualMapping['salary_payable_account_id']??0);
            $selectedDeductions=(int)($payrollAccrualMapping['deductions_payable_account_id']??0);
            $options=static function(string $type,int $selected)use($accounts):string{
                $html='<option value="">Select '.$type.' account</option>';
                foreach($accounts as $account)if($account['status']==='active'&&$account['account_type']===$type)$html.='<option value="'.(int)$account['account_id'].'"'.((int)$account['account_id']===$selected?' selected':'').'>'.htmlspecialchars($account['account_code'].' — '.$account['account_name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</option>';
                return $html;
            };
            $html.='<section><h2>Payroll accrual accounts</h2><p>Configure one expense account and two separate liability accounts. Finalizing an INR payroll run posts earned salary expense against net salaries payable and base payroll deductions payable. Attendance-based reductions lower the expense; they are not treated as statutory liabilities. Configure this before finalizing payroll.</p><form method="post" action="/accounting/payroll-accrual-mapping">'.$this->hidden($context).'<label>Salary expense account <select name="salary_expense_account_id" required>'.$options('expense',$selectedExpense).'</select></label><label>Net salary payable account <select name="salary_payable_account_id" required>'.$options('liability',$selectedSalary).'</select></label><label>Payroll deductions payable account <select name="deductions_payable_account_id" required>'.$options('liability',$selectedDeductions).'</select></label><button>Save payroll accrual accounts</button></form></section>';
        }
        if($canCreate && count($accounts)>=2){
            $html.='<section><h2>New journal voucher</h2><form method="post" action="/accounting/journals">'.$this->hidden($context).'<label>Date <input type="date" name="journal_date" value="'.gmdate('Y-m-d').'" required></label><label>Narration <input name="narration" maxlength="500" required></label><p>Enter at least two lines. Use only one amount column on each line.</p><table><tr><th>Account</th><th>Description</th><th>Debit</th><th>Credit</th></tr>';
            for($n=0;$n<6;$n++){
                $html.='<tr><td><select name="lines['.$n.'][account_id]"><option value="">Select account</option>';
                foreach($accounts as $a)if($a['status']==='active')$html.='<option value="'.(int)$a['account_id'].'">'.$this->e($a['account_code'].' — '.$a['account_name']).'</option>';
                $html.='</select></td><td><input name="lines['.$n.'][description]" maxlength="255"></td><td><input type="number" min="0" step="0.01" name="lines['.$n.'][debit]"></td><td><input type="number" min="0" step="0.01" name="lines['.$n.'][credit]"></td></tr>';
            }
            $html.='</table><button>Save draft voucher</button></form></section>';
        }elseif($canCreate){$html.='<p>Create at least two accounts before entering a journal voucher.</p>';}
        $html.='<section><h2>Chart of accounts</h2><table><tr><th>Code</th><th>Account</th><th>Type</th><th>Status</th></tr>';
        foreach($accounts as $a)$html.='<tr><td>'.$this->e($a['account_code']).'</td><td>'.$this->e($a['account_name']).'</td><td>'.$this->e(ucfirst($a['account_type'])).'</td><td>'.$this->e($a['status']).'</td></tr>';
        $html.='</table></section><section><h2>Journal vouchers</h2><table><tr><th>Voucher</th><th>Date</th><th>Narration</th><th>Total</th><th>Status / action</th></tr>';
        foreach($journals as $j){
            $html.='<tr><td>'.$this->e($j['voucher_number']).'</td><td>'.$this->e($j['journal_date']).'</td><td>'.$this->e($j['narration']).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$j['total_amount'])).'</td><td>'.$this->e($j['status']);
            if($j['status']==='draft'&&$canPost)$html.='<form method="post" action="/accounting/journals/post">'.$this->hidden($context).'<input type="hidden" name="journal_id" value="'.(int)$j['journal_id'].'"><button>Post</button></form>';
            if($j['status']==='posted'&&$canReverse)$html.='<form method="post" action="/accounting/journals/reverse">'.$this->hidden($context).'<input type="hidden" name="journal_id" value="'.(int)$j['journal_id'].'"><button>Reverse</button></form>';
            $html.='</td></tr>';
        }
        $html.='</table></section><section><h2>Trial balance</h2><p>Only posted vouchers and their posted reversals affect balances.</p><table><tr><th>Code</th><th>Account</th><th>Type</th><th>Debit</th><th>Credit</th></tr>';
        $debits=0;$credits=0;
        foreach($trial as $v){$d=AccountingPolicy::signedAmountToCents((string)$v['debits']);$c=AccountingPolicy::signedAmountToCents((string)$v['credits']);$debits+=$d;$credits+=$c;$html.='<tr><td>'.$this->e($v['account_code']).'</td><td>'.$this->e($v['account_name']).'</td><td>'.$this->e(ucfirst($v['account_type'])).'</td><td>'.AccountingPolicy::formatCents($d).'</td><td>'.AccountingPolicy::formatCents($c).'</td></tr>';}
        $html.='<tr><th colspan="3">Totals</th><th>'.AccountingPolicy::formatCents($debits).'</th><th>'.AccountingPolicy::formatCents($credits).'</th></tr></table></section>';
        $html.='</table></section><section><h2>Recent ledger activity</h2><table><tr><th>Date</th><th>Voucher</th><th>Account</th><th>Narration</th><th>Debit</th><th>Credit</th></tr>';
        foreach($activity as $v)$html.='<tr><td>'.$this->e($v['journal_date']).'</td><td>'.$this->e($v['voucher_number']).'</td><td>'.$this->e($v['account_code'].' — '.$v['account_name']).'</td><td>'.$this->e($v['narration']).'</td><td>'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$v['debit_amount'])).'</td><td>'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$v['credit_amount'])).'</td></tr>';
        $html.='</table></section>';
        $rawFrom=$this->input($request,'report_from');$rawTo=$this->input($request,'report_to');
        $from=$rawFrom===''?gmdate('Y-01-01'):$rawFrom;
        $to=$rawTo===''?gmdate('Y-m-d'):$rawTo;
        try{AccountingPolicy::validateReportDateRange($from,$to);}
        catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        $incomeRows=$this->rows("SELECT a.account_code,a.account_name,a.account_type,COALESCE(SUM(l.credit_amount-l.debit_amount),0) AS net_amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type='income' AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date BETWEEN ? AND ? AND COALESCE(j.source_key,'')<>'year_end_closing' GROUP BY a.account_id,a.account_code,a.account_name HAVING ABS(net_amount)>0.0001 ORDER BY a.account_code",[$tenant,$institution,$to,$from,$to]);
        $expenseRows=$this->rows("SELECT a.account_code,a.account_name,a.account_type,COALESCE(SUM(l.debit_amount-l.credit_amount),0) AS net_amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type='expense' AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date BETWEEN ? AND ? AND COALESCE(j.source_key,'')<>'year_end_closing' GROUP BY a.account_id,a.account_code,a.account_name HAVING ABS(net_amount)>0.0001 ORDER BY a.account_code",[$tenant,$institution,$to,$from,$to]);
        $balanceRows=$this->rows("SELECT a.account_code,a.account_name,a.account_type,COALESCE(SUM(CASE WHEN a.account_type='asset' THEN l.debit_amount-l.credit_amount ELSE l.credit_amount-l.debit_amount END),0) AS net_amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type IN ('asset','liability','equity') AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date<=? GROUP BY a.account_id,a.account_code,a.account_name,a.account_type HAVING ABS(net_amount)>0.0001 ORDER BY FIELD(a.account_type,'asset','liability','equity'),a.account_code",[$tenant,$institution,$to,$to]);
        $retained=$this->rows("SELECT COALESCE(SUM(CASE WHEN a.account_type='income' THEN l.credit_amount-l.debit_amount ELSE l.debit_amount-l.credit_amount END),0) AS net_amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type IN ('income','expense') AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date<=?",[$tenant,$institution,$to,$to])[0]['net_amount']??0;
        $incomeTotal=array_sum(array_map(static fn($r)=>AccountingPolicy::signedAmountToCents((string)$r['net_amount']),$incomeRows));
        $expenseTotal=array_sum(array_map(static fn($r)=>AccountingPolicy::signedAmountToCents((string)$r['net_amount']),$expenseRows));
        $profit=$incomeTotal-$expenseTotal;
        $assetTotal=0;$liabilityTotal=0;$equityTotal=0;
        $html.='<section><h2>Financial statements</h2><p><a href="/accounting/reports/export?institution_id='.$institution.'&amp;report=trial_balance&amp;from='.rawurlencode($from).'&amp;to='.rawurlencode($to).'">Export trial balance</a> · <a href="/accounting/reports/export?institution_id='.$institution.'&amp;report=income_statement&amp;from='.rawurlencode($from).'&amp;to='.rawurlencode($to).'">Export income statement</a> · <a href="/accounting/reports/export?institution_id='.$institution.'&amp;report=balance_sheet&amp;from='.rawurlencode($from).'&amp;to='.rawurlencode($to).'">Export balance sheet</a></p><form method="get" action="/accounting"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Income statement from <input type="date" name="report_from" value="'.$this->e($from).'" required></label><label>To <input type="date" name="report_to" value="'.$this->e($to).'" required></label><button>Run reports</button></form>';
        $html.='<h3>Income statement</h3><p>Period: '.$this->e($from).' to '.$this->e($to).'</p><table><tr><th>Code</th><th>Account</th><th>Amount (₹)</th></tr><tr><th colspan="3">Income</th></tr>';
        foreach($incomeRows as $r){$amount=AccountingPolicy::signedAmountToCents((string)$r['net_amount']);$html.='<tr><td>'.$this->e($r['account_code']).'</td><td>'.$this->e($r['account_name']).'</td><td>'.AccountingPolicy::formatCents($amount).'</td></tr>';}
        $html.='<tr><th colspan="2">Total income</th><th>'.AccountingPolicy::formatCents($incomeTotal).'</th></tr><tr><th colspan="3">Expenses</th></tr>';
        foreach($expenseRows as $r)$html.='<tr><td>'.$this->e($r['account_code']).'</td><td>'.$this->e($r['account_name']).'</td><td>'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$r['net_amount'])).'</td></tr>';
        $html.='<tr><th colspan="2">Total expenses</th><th>'.AccountingPolicy::formatCents($expenseTotal).'</th></tr><tr><th colspan="2">Net profit / (loss)</th><th>'.AccountingPolicy::formatCents($profit).'</th></tr></table>';
        $html.='<h3>Balance sheet</h3><p>As at '.$this->e($to).'. Current and prior-period earnings are shown as accumulated earnings; no year-end closing entry is assumed.</p><table><tr><th>Code</th><th>Account</th><th>Category</th><th>Balance (₹)</th></tr>';
        foreach($balanceRows as $r){$amount=AccountingPolicy::signedAmountToCents((string)$r['net_amount']);if($r['account_type']==='asset')$assetTotal+=$amount;elseif($r['account_type']==='liability')$liabilityTotal+=$amount;else $equityTotal+=$amount;$html.='<tr><td>'.$this->e($r['account_code']).'</td><td>'.$this->e($r['account_name']).'</td><td>'.$this->e(ucfirst($r['account_type'])).'</td><td>'.AccountingPolicy::formatCents($amount).'</td></tr>';}
        $retainedCents=AccountingPolicy::signedAmountToCents((string)$retained);$equityWithEarnings=$equityTotal+$retainedCents;$balanceDifference=$assetTotal-$liabilityTotal-$equityWithEarnings;
        $html.='<tr><th colspan="3">Total assets</th><th>'.AccountingPolicy::formatCents($assetTotal).'</th></tr><tr><th colspan="3">Total liabilities</th><th>'.AccountingPolicy::formatCents($liabilityTotal).'</th></tr><tr><th colspan="3">Equity accounts</th><th>'.AccountingPolicy::formatCents($equityTotal).'</th></tr><tr><th colspan="3">Accumulated earnings (not closed)</th><th>'.AccountingPolicy::formatCents($retainedCents).'</th></tr><tr><th colspan="3">Total liabilities and equity</th><th>'.AccountingPolicy::formatCents($liabilityTotal+$equityWithEarnings).'</th></tr><tr><th colspan="3">Balance check (assets − liabilities − equity)</th><th>'.AccountingPolicy::formatCents($balanceDifference).'</th></tr></table></section>';
        // Supplier GST summary is a management report from verified invoice records, not a statutory return.
        $gstRows=$this->rows("SELECT itc_status,COALESCE(place_of_supply_state_code,'Not recorded') AS state_code,COUNT(*) AS invoice_count,SUM(taxable_amount) AS taxable_total,SUM(cgst_amount) AS cgst_total,SUM(sgst_amount) AS sgst_total,SUM(igst_amount) AS igst_total,SUM(eligible_itc_amount) AS eligible_itc_total FROM inv_supplier_invoices WHERE tenant_id=? AND institution_id=? AND invoice_date BETWEEN ? AND ? GROUP BY itc_status,COALESCE(place_of_supply_state_code,'Not recorded') ORDER BY itc_status,state_code",[$tenant,$institution,$from,$to]);
        $gstTotals=$this->rows("SELECT COUNT(*) AS invoice_count,COALESCE(SUM(taxable_amount),0) AS taxable_total,COALESCE(SUM(cgst_amount),0) AS cgst_total,COALESCE(SUM(sgst_amount),0) AS sgst_total,COALESCE(SUM(igst_amount),0) AS igst_total,COALESCE(SUM(eligible_itc_amount),0) AS eligible_itc_total,SUM(CASE WHEN itc_status='pending' THEN 1 ELSE 0 END) AS pending_count,SUM(CASE WHEN itc_status='eligible' THEN 1 ELSE 0 END) AS eligible_count,SUM(CASE WHEN itc_status='ineligible' THEN 1 ELSE 0 END) AS ineligible_count FROM inv_supplier_invoices WHERE tenant_id=? AND institution_id=? AND invoice_date BETWEEN ? AND ?",[$tenant,$institution,$from,$to])[0];
        $html.='<section><h2>Supplier GST and input-credit summary</h2><p>Verified supplier invoices dated '.$this->e($from).' to '.$this->e($to).'. This is an internal management summary, not a GST return or legal determination of input-tax-credit eligibility.</p>';
        $html.='<p>Invoices: '.(int)$gstTotals['invoice_count'].' · Taxable value: ₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gstTotals['taxable_total'])).' · CGST: ₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gstTotals['cgst_total'])).' · SGST: ₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gstTotals['sgst_total'])).' · IGST: ₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gstTotals['igst_total'])).' · Classified eligible ITC: ₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gstTotals['eligible_itc_total'])).'</p>';
        $html.='<p>ITC classification: Pending '.(int)$gstTotals['pending_count'].' · Eligible '.(int)$gstTotals['eligible_count'].' · Ineligible '.(int)$gstTotals['ineligible_count'].'</p>';
        $html.='<table><tr><th>ITC status</th><th>Place of supply</th><th>Invoices</th><th>Taxable value</th><th>CGST</th><th>SGST</th><th>IGST</th><th>Eligible ITC</th></tr>';
        foreach($gstRows as $gst)$html.='<tr><td>'.$this->e(ucfirst($gst['itc_status'])).'</td><td>'.$this->e($gst['state_code']).'</td><td>'.(int)$gst['invoice_count'].'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gst['taxable_total'])).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gst['cgst_total'])).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gst['sgst_total'])).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gst['igst_total'])).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$gst['eligible_itc_total'])).'</td></tr>';
        $html.='</table><p>Pending classifications should be reviewed before using these figures for reconciliation. Confirm supplier documents, place of supply, tax treatment and statutory eligibility with your tax professional.</p></section>';
        $canYearEndClose=$this->allows($user,$context,'accounting.year_end.close');
        $closingRows=$this->rows('SELECT c.period_start,c.period_end,c.income_total,c.expense_total,c.net_result,j.voucher_number FROM acc_year_end_closings c INNER JOIN acc_journals j ON j.tenant_id=c.tenant_id AND j.institution_id=c.institution_id AND j.journal_id=c.journal_id WHERE c.tenant_id=? AND c.institution_id=? ORDER BY c.period_end DESC',[$tenant,$institution]);
        if($canYearEndClose){
            $html.='<section><h2>Year-end closing</h2><p>Close a completed period once its transactions and bank reconciliations are finalized. The closing voucher transfers income and expense balances to retained earnings. Closed periods reject new back-dated ledger postings.</p><form method="post" action="/accounting/year-end-close">'.$this->hidden($context).'<label>Period start <input type="date" name="period_start" required></label><label>Period end <input type="date" name="period_end" required></label><label>Retained earnings account <select name="retained_earnings_account_id" required><option value="">Select equity account</option>';
            foreach($accounts as $a)if($a['status']==='active'&&$a['account_type']==='equity')$html.='<option value="'.(int)$a['account_id'].'">'.$this->e($a['account_code'].' — '.$a['account_name']).'</option>';
            $html.='</select></label><button>Post year-end closing</button></form></section>';
        }
        $html.='<section><h2>Completed year-end closings</h2><table><tr><th>Period</th><th>Income</th><th>Expenses</th><th>Net result</th><th>Closing voucher</th></tr>';
        foreach($closingRows as $close)$html.='<tr><td>'.$this->e($close['period_start'].' to '.$close['period_end']).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$close['income_total'])).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$close['expense_total'])).'</td><td>₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$close['net_result'])).'</td><td>'.$this->e($close['voucher_number']).'</td></tr>';
        $html.='</table></section>';
        return $this->page($html);

    }

    public function exportFinancialReport(Request $request): Response
    {
        $scope=$this->scope($request,'accounting.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        try{
            $report=AccountingReportExportPolicy::report($this->input($request,'report'));
            $from=$this->input($request,'from')?:gmdate('Y-01-01');
            $to=$this->input($request,'to')?:gmdate('Y-m-d');
            AccountingPolicy::validateReportDateRange($from,$to);
            $tenant=$user->tenantId;$institution=(int)$context->institutionId;
            $stream=fopen('php://temp','r+');
            if($stream===false)return Response::html('Unable to prepare accounting export.',500);
            fwrite($stream,"\xEF\xBB\xBF");
            if($report==='trial_balance'){
                fputcsv($stream,['Trial balance','As at '.$to]);
                fputcsv($stream,['Account code','Account name','Account type','Debit balance (INR)','Credit balance (INR)']);
                $rows=$this->rows("SELECT a.account_code,a.account_name,a.account_type,COALESCE(SUM(l.debit_amount),0) AS debits,COALESCE(SUM(l.credit_amount),0) AS credits FROM acc_accounts a LEFT JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id LEFT JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id AND ((j.status='posted' AND j.journal_date<=?) OR (j.status='reversed' AND j.journal_date<=? AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) WHERE a.tenant_id=? AND a.institution_id=? GROUP BY a.account_id,a.account_code,a.account_name,a.account_type ORDER BY a.account_code",[$to,$to,$to,$tenant,$institution]);
                $debitTotal=0;$creditTotal=0;
                foreach($rows as $row){
                    $debit=max(AccountingPolicy::signedAmountToCents((string)$row['debits'])-AccountingPolicy::signedAmountToCents((string)$row['credits']),0);
                    $credit=max(AccountingPolicy::signedAmountToCents((string)$row['credits'])-AccountingPolicy::signedAmountToCents((string)$row['debits']),0);
                    $debitTotal+=$debit;$creditTotal+=$credit;
                    fputcsv($stream,[AccountingReportExportPolicy::safeText((string)$row['account_code']),AccountingReportExportPolicy::safeText((string)$row['account_name']),AccountingReportExportPolicy::safeText((string)$row['account_type']),AccountingPolicy::formatCents($debit),AccountingPolicy::formatCents($credit)]);
                }
                fputcsv($stream,['','','TOTAL',AccountingPolicy::formatCents($debitTotal),AccountingPolicy::formatCents($creditTotal)]);
            }elseif($report==='income_statement'){
                fputcsv($stream,['Income statement','From '.$from.' to '.$to]);
                fputcsv($stream,['Account code','Account name','Income (INR)']);
                $income=$this->rows("SELECT a.account_code,a.account_name,COALESCE(SUM(l.credit_amount-l.debit_amount),0) AS amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type='income' AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date BETWEEN ? AND ? AND COALESCE(j.source_key,'')<>'year_end_closing' GROUP BY a.account_id,a.account_code,a.account_name HAVING ABS(amount)>0.0001 ORDER BY a.account_code",[$tenant,$institution,$to,$from,$to]);
                $expense=$this->rows("SELECT a.account_code,a.account_name,COALESCE(SUM(l.debit_amount-l.credit_amount),0) AS amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type='expense' AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date BETWEEN ? AND ? AND COALESCE(j.source_key,'')<>'year_end_closing' GROUP BY a.account_id,a.account_code,a.account_name HAVING ABS(amount)>0.0001 ORDER BY a.account_code",[$tenant,$institution,$to,$from,$to]);
                $incomeTotal=0;$expenseTotal=0;
                foreach($income as $row){$amount=AccountingPolicy::signedAmountToCents((string)$row['amount']);$incomeTotal+=$amount;fputcsv($stream,[AccountingReportExportPolicy::safeText((string)$row['account_code']),AccountingReportExportPolicy::safeText((string)$row['account_name']),AccountingPolicy::formatCents($amount)]);}
                fputcsv($stream,['','TOTAL INCOME',AccountingPolicy::formatCents($incomeTotal)]);
                fputcsv($stream,[]);
                fputcsv($stream,['Account code','Account name','Expenses (INR)']);
                foreach($expense as $row){$amount=AccountingPolicy::signedAmountToCents((string)$row['amount']);$expenseTotal+=$amount;fputcsv($stream,[AccountingReportExportPolicy::safeText((string)$row['account_code']),AccountingReportExportPolicy::safeText((string)$row['account_name']),AccountingPolicy::formatCents($amount)]);}
                fputcsv($stream,['','TOTAL EXPENSES',AccountingPolicy::formatCents($expenseTotal)]);
                fputcsv($stream,['','NET PROFIT / (LOSS)',AccountingPolicy::formatCents($incomeTotal-$expenseTotal)]);
            }else{
                fputcsv($stream,['Balance sheet','As at '.$to]);
                fputcsv($stream,['Account code','Account name','Category','Balance (INR)']);
                $balances=$this->rows("SELECT a.account_code,a.account_name,a.account_type,COALESCE(SUM(CASE WHEN a.account_type='asset' THEN l.debit_amount-l.credit_amount ELSE l.credit_amount-l.debit_amount END),0) AS amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type IN ('asset','liability','equity') AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date<=? GROUP BY a.account_id,a.account_code,a.account_name,a.account_type HAVING ABS(amount)>0.0001 ORDER BY FIELD(a.account_type,'asset','liability','equity'),a.account_code",[$tenant,$institution,$to,$to]);
                $retained=AccountingPolicy::signedAmountToCents((string)($this->rows("SELECT COALESCE(SUM(CASE WHEN a.account_type='income' THEN l.credit_amount-l.debit_amount ELSE l.debit_amount-l.credit_amount END),0) AS amount FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=? AND a.institution_id=? AND a.account_type IN ('income','expense') AND (j.status='posted' OR (j.status='reversed' AND EXISTS (SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?))) AND j.journal_date<=?",[$tenant,$institution,$to,$to])[0]['amount']??'0'));
                $assets=0;$liabilities=0;$equity=0;
                foreach($balances as $row){$amount=AccountingPolicy::signedAmountToCents((string)$row['amount']);if($row['account_type']==='asset')$assets+=$amount;elseif($row['account_type']==='liability')$liabilities+=$amount;else $equity+=$amount;fputcsv($stream,[AccountingReportExportPolicy::safeText((string)$row['account_code']),AccountingReportExportPolicy::safeText((string)$row['account_name']),AccountingReportExportPolicy::safeText((string)$row['account_type']),AccountingPolicy::formatCents($amount)]);}
                fputcsv($stream,['','Accumulated earnings','equity',AccountingPolicy::formatCents($retained)]);
                fputcsv($stream,[]);
                fputcsv($stream,['TOTAL ASSETS','','',AccountingPolicy::formatCents($assets)]);
                fputcsv($stream,['TOTAL LIABILITIES','','',AccountingPolicy::formatCents($liabilities)]);
                fputcsv($stream,['TOTAL EQUITY INCLUDING EARNINGS','','',AccountingPolicy::formatCents($equity+$retained)]);
                fputcsv($stream,['BALANCE CHECK (ASSETS - LIABILITIES - EQUITY)','','',AccountingPolicy::formatCents($assets-$liabilities-$equity-$retained)]);
            }
            rewind($stream);$csv=stream_get_contents($stream);fclose($stream);
            if(!is_string($csv))return Response::html('Unable to prepare accounting export.',500);
            return Response::download($csv,'accounting_'.$report.'_'.str_replace('-','',$to).'.csv','text/csv');
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Accounting report export failed: '.$e->getMessage());return Response::html('Unable to export accounting report.',409);}
    }

    public function closeYearEnd(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.year_end.close');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $from=$this->input($request,'period_start');$to=$this->input($request,'period_end');$retained=$this->id($request,'retained_earnings_account_id');
        try{
            $this->db->beginTransaction();
            $result=YearEndClosingPoster::close($this->db,$user->tenantId,(int)$context->institutionId,$user->userId,$from,$to,$retained);
            $this->db->commit();
            return Response::html('<p>Year-end closing posted: '.$this->e($result['voucher']).'. Net result: ₹'.AccountingPolicy::formatCents(AccountingPolicy::signedAmountToCents((string)$result['net_result'])).'. '.$result['line_count'].' closing lines recorded.</p><p><a href="/accounting?institution_id='.(int)$context->institutionId.'">Return to accounting</a></p>');
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Accounting year-end close failed: '.$e->getMessage());return Response::html('Unable to complete year-end closing.',409);}
    }

    public function createAccount(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.accounts.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        try{
            $account=AccountingPolicy::validateAccount($this->input($request,'account_code'),$this->input($request,'account_name'),$this->input($request,'account_type'));
            $q=$this->db->prepare('INSERT INTO acc_accounts(tenant_id,institution_id,account_code,account_name,account_type,created_by_user_id) VALUES(?,?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$account['account_code'],$account['account_name'],$account['account_type'],$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.account.created','acc_accounts',$id);
            return $this->back($context);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('Accounting account create failed: '.$e->getMessage());return Response::html('Unable to create account. Check that the account code is unique.',409);}
    }

    public function saveMapping(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.mappings.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $source=$this->input($request,'source_key');$debit=$this->id($request,'debit_account_id');$credit=$this->id($request,'credit_account_id');
        $allowed=['student_fee_collection','transport_fee_collection','payroll_payment','fee_refund','hostel_fee_collection','canteen_order_sale','canteen_order_payment','inventory_receipt','inventory_issue','inventory_supplier_payment'];
        if(!in_array($source,$allowed,true)||$debit<1||$credit<1||$debit===$credit)return Response::html('Choose a supported source and two different accounts.',422);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare("SELECT account_id,account_type FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND status='active' AND account_id IN (?,?)");
            $q->execute([$user->tenantId,$context->institutionId,$debit,$credit]);$rows=$q->fetchAll(PDO::FETCH_KEY_PAIR);
            if(count($rows)!==2)throw new InvalidArgumentException('Both accounts must be active and belong to this institution.');
            $debitType=$rows[$debit]??null;$creditType=$rows[$credit]??null;
            $valid=AccountingSourcePolicy::validMapping($source,(string)$debitType,(string)$creditType);
            if(!$valid)throw new InvalidArgumentException('The selected account types do not match this transaction type.');
            $q=$this->db->prepare("INSERT INTO acc_source_mappings(tenant_id,institution_id,source_key,debit_account_id,credit_account_id,status,created_by_user_id,updated_by_user_id) VALUES(?,?,?,?,?,'active',?,?) ON DUPLICATE KEY UPDATE debit_account_id=VALUES(debit_account_id),credit_account_id=VALUES(credit_account_id),status='active',updated_by_user_id=VALUES(updated_by_user_id)");
            $q->execute([$user->tenantId,$context->institutionId,$source,$debit,$credit,$user->userId,$user->userId]);
            $posted=AccountingSourcePoster::postPending($this->db,$user->tenantId,(int)$context->institutionId);
            $mappingId=(int)$this->rows('SELECT mapping_id FROM acc_source_mappings WHERE tenant_id=? AND institution_id=? AND source_key=?',[$user->tenantId,$context->institutionId,$source])[0]['mapping_id'];
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.source_mapping.saved','acc_source_mappings',$mappingId);
            $this->db->commit();
            return Response::html('<p>Mapping saved. '.$posted.' pending source entries posted.</p><p><a href="/accounting?institution_id='.(int)$context->institutionId.'">Return to accounting</a></p>');
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Accounting source mapping failed: '.$e->getMessage());return Response::html('Unable to save accounting mapping.',409);}
    }

    public function savePayrollAccrualMapping(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.payroll_accrual.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $expense=$this->id($request,'salary_expense_account_id');
        $salary=$this->id($request,'salary_payable_account_id');
        $deductions=$this->id($request,'deductions_payable_account_id');
        if($expense<1||$salary<1||$deductions<1||count(array_unique([$expense,$salary,$deductions]))!==3)return Response::html('Choose three different accounts for salary expense, salary payable, and deductions payable.',422);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare("SELECT account_id,account_type,status FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND account_id IN (?,?,?) FOR UPDATE");
            $q->execute([$user->tenantId,$context->institutionId,$expense,$salary,$deductions]);
            $accounts=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $account)$accounts[(int)$account['account_id']]=$account;
            if(count($accounts)!==3
                ||$accounts[$expense]['account_type']!=='expense'
                ||$accounts[$salary]['account_type']!=='liability'
                ||$accounts[$deductions]['account_type']!=='liability'
                ||array_filter($accounts,static fn(array $account):bool=>$account['status']!=='active')!==[]){
                throw new InvalidArgumentException('Choose active accounts from this institution: one expense account and two liability accounts.');
            }
            $q=$this->db->prepare('INSERT INTO acc_payroll_accrual_mappings (tenant_id,institution_id,salary_expense_account_id,salary_payable_account_id,deductions_payable_account_id,created_by_user_id,updated_by_user_id) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE salary_expense_account_id=VALUES(salary_expense_account_id),salary_payable_account_id=VALUES(salary_payable_account_id),deductions_payable_account_id=VALUES(deductions_payable_account_id),updated_by_user_id=VALUES(updated_by_user_id)');
            $q->execute([$user->tenantId,$context->institutionId,$expense,$salary,$deductions,$user->userId,$user->userId]);
            $mappingId=(int)$this->rows('SELECT mapping_id FROM acc_payroll_accrual_mappings WHERE tenant_id=? AND institution_id=?',[$user->tenantId,$context->institutionId])[0]['mapping_id'];
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.payroll_accrual_mapping.saved','acc_payroll_accrual_mappings',$mappingId);
            $this->db->commit();return $this->back($context);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Payroll accrual mapping save failed: '.$e->getMessage());return Response::html('Unable to save payroll accrual accounts.',409);}
    }

    public function createJournal(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.journals.create');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        try{
            $date=AccountingPolicy::validateDate($this->input($request,'journal_date'));
            $narration=$this->input($request,'narration');if($narration===''||mb_strlen($narration)>500)throw new InvalidArgumentException('Enter a journal narration up to 500 characters.');
            $raw=$request->input('lines',[]);if(!is_array($raw))throw new InvalidArgumentException('Invalid journal lines.');
            $lines=array_values(array_filter($raw,static fn($line)=>is_array($line)&&((string)($line['account_id']??'')!==''||(string)($line['debit']??'')!==''||(string)($line['credit']??'')!=='')));
            $validated=AccountingPolicy::validateJournal($lines);
            $this->db->beginTransaction();
            AccountingPeriodGuard::assertOpen($this->db,$user->tenantId,(int)$context->institutionId,$date);
            $check=$this->db->prepare("SELECT account_id FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND status='active' AND account_id IN (".implode(',',array_fill(0,count($validated['lines']),'?')).")");
            $check->execute(array_merge([$user->tenantId,$context->institutionId],array_column($validated['lines'],'account_id')));
            if(count($check->fetchAll(PDO::FETCH_COLUMN))!==count(array_unique(array_column($validated['lines'],'account_id'))))throw new InvalidArgumentException('Every journal line must use an active account from this institution.');
            $voucher='JV-'.gmdate('YmdHis').'-'.strtoupper(bin2hex(random_bytes(3)));
            $q=$this->db->prepare("INSERT INTO acc_journals(tenant_id,institution_id,voucher_number,journal_date,narration,created_by_user_id) VALUES(?,?,?,?,?,?)");
            $q->execute([$user->tenantId,$context->institutionId,$voucher,$date,$narration,$user->userId]);$id=(int)$this->db->lastInsertId();
            $lineInsert=$this->db->prepare('INSERT INTO acc_journal_lines(tenant_id,institution_id,journal_id,account_id,line_description,debit_amount,credit_amount) VALUES(?,?,?,?,?,?,?)');
            foreach($validated['lines'] as $line)$lineInsert->execute([$user->tenantId,$context->institutionId,$id,$line['account_id'],$line['description'],$line['debit'],$line['credit']]);
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.journal.draft_created','acc_journals',$id);
            $this->db->commit();return $this->back($context);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Accounting journal create failed: '.$e->getMessage());return Response::html('Unable to save journal voucher.',409);}
    }

    public function postJournal(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.journals.post');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $id=$this->id($request,'journal_id');if($id<1)return Response::html('Invalid journal voucher.',422);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT status,journal_date FROM acc_journals WHERE tenant_id=? AND institution_id=? AND journal_id=? FOR UPDATE');
            $q->execute([$user->tenantId,$context->institutionId,$id]);$journal=$q->fetch(PDO::FETCH_ASSOC);
            if(!$journal)throw new InvalidArgumentException('Journal voucher was not found.');
            AccountingPeriodGuard::assertOpen($this->db,$user->tenantId,(int)$context->institutionId,(string)$journal['journal_date']);
            $bankAccounts=$this->rows('SELECT DISTINCT account_id FROM acc_journal_lines WHERE tenant_id=? AND institution_id=? AND journal_id=?',[$user->tenantId,$context->institutionId,$id]);
            BankReconciliationGuard::lockAndAssertPostingAllowed($this->db,$user->tenantId,(int)$context->institutionId,(string)$journal['journal_date'],array_map('intval',array_column($bankAccounts,'account_id')));
            AccountingPolicy::validateTransition((string)$journal['status'],'posted');
            $totals=$this->db->prepare('SELECT COUNT(*) line_count,COALESCE(SUM(debit_amount),0) debits,COALESCE(SUM(credit_amount),0) credits FROM acc_journal_lines WHERE tenant_id=? AND institution_id=? AND journal_id=?');
            $totals->execute([$user->tenantId,$context->institutionId,$id]);$v=$totals->fetch(PDO::FETCH_ASSOC);
            if((int)$v['line_count']<2||AccountingPolicy::signedAmountToCents((string)$v['debits'])<1||AccountingPolicy::signedAmountToCents((string)$v['debits'])!==AccountingPolicy::signedAmountToCents((string)$v['credits']))throw new InvalidArgumentException('Only a balanced journal voucher can be posted.');
            $q=$this->db->prepare("UPDATE acc_journals SET status='posted',posted_by_user_id=?,posted_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND journal_id=? AND status='draft'");
            $q->execute([$user->userId,$user->tenantId,$context->institutionId,$id]);if($q->rowCount()!==1)throw new InvalidArgumentException('Journal voucher status changed. Refresh and try again.');
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.journal.posted','acc_journals',$id);
            $this->db->commit();return $this->back($context);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Accounting journal post failed: '.$e->getMessage());return Response::html('Unable to post journal voucher.',409);}
    }

    public function reverseJournal(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.journals.reverse');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $id=$this->id($request,'journal_id');if($id<1)return Response::html('Invalid journal voucher.',422);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT * FROM acc_journals WHERE tenant_id=? AND institution_id=? AND journal_id=? FOR UPDATE');
            $q->execute([$user->tenantId,$context->institutionId,$id]);$original=$q->fetch(PDO::FETCH_ASSOC);
            if(!$original)throw new InvalidArgumentException('Journal voucher was not found.');
            AccountingPolicy::assertGenericReversalAllowed(isset($original['source_key']) ? (string)$original['source_key'] : null);
            AccountingPolicy::validateTransition((string)$original['status'],'reversed');
            // A reversal is a new posting in the current open period; it must not rewrite the original voucher date.
            $reversalDate=gmdate('Y-m-d');
            AccountingPeriodGuard::assertOpen($this->db,$user->tenantId,(int)$context->institutionId,$reversalDate);
            BankReconciliationGuard::lockAndAssertReversalAllowed($this->db,$user->tenantId,(int)$context->institutionId,$id);
            $lines=$this->rows('SELECT account_id,line_description,debit_amount,credit_amount FROM acc_journal_lines WHERE tenant_id=? AND institution_id=? AND journal_id=? ORDER BY journal_line_id',[$user->tenantId,$context->institutionId,$id]);
            if(count($lines)<2)throw new InvalidArgumentException('The original journal has no valid lines to reverse.');
            $voucher='REV-'.gmdate('YmdHis').'-'.strtoupper(bin2hex(random_bytes(3)));
            $q=$this->db->prepare("INSERT INTO acc_journals(tenant_id,institution_id,voucher_number,journal_date,narration,status,created_by_user_id,posted_by_user_id,posted_at) VALUES(?,?,?,?,?,'posted',?,?,UTC_TIMESTAMP(6))");
            $q->execute([$user->tenantId,$context->institutionId,$voucher,$reversalDate,'Reversal of '.$original['voucher_number'].': '.$original['narration'],$user->userId,$user->userId]);$reverseId=(int)$this->db->lastInsertId();
            $insert=$this->db->prepare('INSERT INTO acc_journal_lines(tenant_id,institution_id,journal_id,account_id,line_description,debit_amount,credit_amount) VALUES(?,?,?,?,?,?,?)');
            foreach($lines as $line)$insert->execute([$user->tenantId,$context->institutionId,$reverseId,$line['account_id'],'Reversal: '.(string)($line['line_description']??''),$line['credit_amount'],$line['debit_amount']]);
            $q=$this->db->prepare("UPDATE acc_journals SET status='reversed',reversal_journal_id=? WHERE tenant_id=? AND institution_id=? AND journal_id=? AND status='posted'");
            $q->execute([$reverseId,$user->tenantId,$context->institutionId,$id]);if($q->rowCount()!==1)throw new InvalidArgumentException('Journal voucher was already changed.');
            if($original['source_key']!==null&&$original['source_id']!==null){
                $eventUpdate=$this->db->prepare("UPDATE acc_source_events SET status='reversed' WHERE tenant_id=? AND institution_id=? AND source_key=? AND source_id=? AND status='posted' AND journal_id=?");
                $eventUpdate->execute([$user->tenantId,$context->institutionId,(string)$original['source_key'],(int)$original['source_id'],$id]);
                if($eventUpdate->rowCount()!==1)throw new InvalidArgumentException('The linked accounting source event changed during journal reversal.');
            }
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.journal.reversed','acc_journals',$id);
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.journal.reversal_posted','acc_journals',$reverseId);
            $this->db->commit();return $this->back($context);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Accounting journal reversal failed: '.$e->getMessage());return Response::html('Unable to reverse journal voucher.',409);}
    }

    private function scope(Request $r,string $permission):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access accounting.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,string $entity,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'accounting',$entity,(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function back(TenantContext $c):Response{return Response::redirect('/accounting?institution_id='.(int)$c->institutionId);}
    private function page(string $body):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Accounting - Education ERP</title></head><body><main>'.$body.'</main></body></html>');}
}
