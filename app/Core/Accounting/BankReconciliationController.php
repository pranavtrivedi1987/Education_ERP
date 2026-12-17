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

final class BankReconciliationController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'accounting.bank_reconciliation.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $accounts=$this->rows("SELECT account_id,account_code,account_name FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND status='active' AND account_type='asset' ORDER BY account_code",[$tenant,$institution]);
        $reconciliations=$this->rows("SELECT r.*,a.account_code,a.account_name,(SELECT COUNT(*) FROM acc_bank_statement_lines s WHERE s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.reconciliation_id=r.reconciliation_id) AS statement_count,(SELECT COUNT(*) FROM acc_bank_statement_lines s WHERE s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.reconciliation_id=r.reconciliation_id AND s.status='matched') AS matched_count FROM acc_bank_reconciliations r INNER JOIN acc_accounts a ON a.tenant_id=r.tenant_id AND a.institution_id=r.institution_id AND a.account_id=r.account_id WHERE r.tenant_id=? AND r.institution_id=? ORDER BY r.period_end DESC,r.reconciliation_id DESC LIMIT 100",[$tenant,$institution]);
        $canManage=$this->allows($user,$context,'accounting.bank_reconciliation.manage');
        $selected=$this->id($request,'reconciliation_id');
        $current=null;
        foreach($reconciliations as $r)if((int)$r['reconciliation_id']===$selected)$current=$r;
        if(!$current&&$reconciliations)$current=$reconciliations[0];
        $html='<h1>Bank reconciliation</h1><p>Match statement transactions to posted ledger entries for the selected institution. Reconciliation does not create or modify journal vouchers.</p><p><a href="/accounting?institution_id='.$institution.'">Return to general ledger</a></p>';
        if($canManage&&$accounts){
            $html.='<section><h2>Start statement period</h2><form method="post" action="/accounting/bank-reconciliation/create">'.$this->hidden($context).'<label>Bank / cash ledger account <select name="account_id" required><option value="">Select asset account</option>';
            foreach($accounts as $a)$html.='<option value="'.(int)$a['account_id'].'">'.$this->e($a['account_code'].' — '.$a['account_name']).'</option>';
            $html.='</select></label><label>Period from <input type="date" name="period_start" required></label><label>To <input type="date" name="period_end" required></label><label>Opening balance (₹) <input type="number" name="opening_balance" min="0" step="0.01" required></label><label>Closing balance (₹) <input type="number" name="closing_balance" min="0" step="0.01" required></label><button>Create reconciliation</button></form></section>';
        }elseif($canManage){$html.='<p>Create an active asset account in the chart of accounts before starting a reconciliation.</p>';}
        $html.='<section><h2>Statement periods</h2><table><tr><th>Account</th><th>Period</th><th>Statement lines</th><th>Matched</th><th>Status</th><th>Open</th></tr>';
        foreach($reconciliations as $r)$html.='<tr><td>'.$this->e($r['account_code'].' — '.$r['account_name']).'</td><td>'.$this->e($r['period_start'].' to '.$r['period_end']).'</td><td>'.(int)$r['statement_count'].'</td><td>'.(int)$r['matched_count'].'</td><td>'.$this->e($r['status']).'</td><td><a href="/accounting/bank-reconciliation?institution_id='.$institution.'&reconciliation_id='.(int)$r['reconciliation_id'].'">Open</a></td></tr>';
        $html.='</table></section>';
        if($current){
            $id=(int)$current['reconciliation_id'];
            $lines=$this->rows("SELECT s.*,m.match_id,(SELECT COALESCE(SUM(a.allocated_amount),0) FROM acc_bank_match_allocations a WHERE a.tenant_id=s.tenant_id AND a.institution_id=s.institution_id AND a.statement_line_id=s.statement_line_id) AS allocated_total,(SELECT GROUP_CONCAT(CONCAT(j.voucher_number,' · ',j.journal_date,' · ',j.narration,' (',FORMAT(a.allocated_amount,2),')') ORDER BY j.journal_date SEPARATOR '; ') FROM acc_bank_match_allocations a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.journal_line_id=a.journal_line_id INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE a.tenant_id=s.tenant_id AND a.institution_id=s.institution_id AND a.statement_line_id=s.statement_line_id) AS match_details FROM acc_bank_statement_lines s LEFT JOIN acc_bank_matches m ON m.tenant_id=s.tenant_id AND m.institution_id=s.institution_id AND m.statement_line_id=s.statement_line_id WHERE s.tenant_id=? AND s.institution_id=? AND s.reconciliation_id=? ORDER BY s.transaction_date,s.statement_line_id",[$tenant,$institution,$id]);
            $html.='<section><h2>Reconciliation #'.$id.' — '.$this->e($current['account_code'].' '.$current['account_name']).'</h2><p>Opening: ₹'.BankReconciliationPolicy::formatCents(BankReconciliationPolicy::signedAmountToCents((string)$current['opening_balance'])).' · Statement closing: ₹'.BankReconciliationPolicy::formatCents(BankReconciliationPolicy::signedAmountToCents((string)$current['closing_balance'])).' · Status: '.$this->e($current['status']).'</p>';
            if($canManage&&$current['status']==='draft'){
                $html.='<h3>Add statement transaction</h3><form method="post" action="/accounting/bank-reconciliation/line">'.$this->hidden($context).'<input type="hidden" name="reconciliation_id" value="'.$id.'"><label>Date <input type="date" name="transaction_date" required></label><label>Description <input name="description" maxlength="255" required></label><label>Bank reference (optional) <input name="bank_reference" maxlength="100"></label><label>Signed amount (₹): deposits positive, withdrawals negative <input type="number" name="signed_amount" step="0.01" required></label><button>Add statement line</button></form>';
                $html.='<h3>Import statement CSV</h3><p>Upload a CSV with headers <code>transaction_date,description,signed_amount,bank_reference</code>. Dates must use YYYY-MM-DD; deposits are positive and withdrawals negative. Up to 5,000 rows are imported atomically.</p><form method="post" enctype="multipart/form-data" action="/accounting/bank-reconciliation/import-csv">'.$this->hidden($context).'<input type="hidden" name="reconciliation_id" value="'.$id.'"><label>CSV file <input type="file" name="statement_csv" accept=".csv,text/csv" required></label><button>Import CSV</button></form>';
            }
            $html.='<h3>Statement transactions and matching</h3><table><tr><th>Date</th><th>Description / reference</th><th>Amount (₹)</th><th>Match</th><th>Action</th></tr>';
            foreach($lines as $line){
                $remainingCents=BankReconciliationPolicy::signedAmountToCents((string)$line['signed_amount'])-BankReconciliationPolicy::signedAmountToCents((string)$line['allocated_total']);
                $remainingAmount=BankReconciliationPolicy::formatCents($remainingCents);
                $html.='<tr><td>'.$this->e($line['transaction_date']).'</td><td>'.$this->e($line['description'].' '.(string)$line['bank_reference']).'</td><td>'.BankReconciliationPolicy::formatCents(BankReconciliationPolicy::signedAmountToCents((string)$line['signed_amount'])).'</td><td>';
                if($line['match_details']!==null)$html.='<strong>'.($line['status']==='matched'?'Fully allocated':'Partially allocated').':</strong> '.$this->e((string)$line['match_details']);
                else $html.='Unmatched';
                $html.='</td><td>';
                if($canManage&&$current['status']==='draft'&&$remainingCents>0){
                    $direction=BankReconciliationPolicy::signedAmountToCents((string)$line['signed_amount'])>0?1:-1;
                    $candidates=$this->rows("SELECT l.journal_line_id,j.voucher_number,j.journal_date,j.narration,ROUND((l.debit_amount-l.credit_amount)-COALESCE(SUM(a.allocated_amount),0),2) AS remaining_amount FROM acc_journal_lines l INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id LEFT JOIN acc_bank_match_allocations a ON a.tenant_id=l.tenant_id AND a.institution_id=l.institution_id AND a.journal_line_id=l.journal_line_id WHERE l.tenant_id=? AND l.institution_id=? AND l.account_id=? AND j.status='posted' AND j.journal_date BETWEEN ? AND ? GROUP BY l.journal_line_id,j.voucher_number,j.journal_date,j.narration,l.debit_amount,l.credit_amount HAVING ABS(remaining_amount)>0.001 AND SIGN(remaining_amount)=? ORDER BY j.journal_date,l.journal_line_id LIMIT 30",[$tenant,$institution,$current['account_id'],$current['period_start'],$current['period_end'],$direction]);
                    if($candidates){
                        $firstAvailable=min(abs(BankReconciliationPolicy::signedAmountToCents((string)$candidates[0]['remaining_amount'])),$remainingCents);
                        $defaultAllocation=BankReconciliationPolicy::formatCents($firstAvailable);
                        $html.='<form method="post" action="/accounting/bank-reconciliation/match">'.$this->hidden($context).'<input type="hidden" name="reconciliation_id" value="'.$id.'"><input type="hidden" name="statement_line_id" value="'.(int)$line['statement_line_id'].'"><label>Ledger entry <select name="journal_line_id" required><option value="">Select entry</option>';
                        foreach($candidates as $candidate){
                            $availableCents=abs(BankReconciliationPolicy::signedAmountToCents((string)$candidate['remaining_amount']));
                            $html.='<option value="'.(int)$candidate['journal_line_id'].'">'.$this->e($candidate['journal_date'].' · '.$candidate['voucher_number'].' · '.$candidate['narration'].' · remaining ₹'.BankReconciliationPolicy::formatCents($availableCents)).'</option>';
                        }
                        $html.='</select></label><label>Allocate amount (₹) <input type="number" name="allocated_amount" min="0.01" max="'.$remainingAmount.'" step="0.01" value="'.$defaultAllocation.'" required></label><button>Allocate match</button></form>';
                    }else $html.='No remaining posted ledger entry with the same transaction direction was found.';
                }
                if($canManage&&$current['status']==='draft'&&$line['match_id']!==null){
                    $html.='<form method="post" action="/accounting/bank-reconciliation/unmatch">'.$this->hidden($context).'<input type="hidden" name="reconciliation_id" value="'.$id.'"><input type="hidden" name="statement_line_id" value="'.(int)$line['statement_line_id'].'"><button>Remove all allocations</button></form>';
                }
                $html.='</td></tr>';
            }
            $html.='</table>';
            $unmatchedLedger=$this->rows("SELECT l.journal_line_id,j.voucher_number,j.journal_date,j.narration,ROUND((l.debit_amount-l.credit_amount)-COALESCE(SUM(a.allocated_amount),0),2) AS remaining_amount FROM acc_journal_lines l INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id LEFT JOIN acc_bank_match_allocations a ON a.tenant_id=l.tenant_id AND a.institution_id=l.institution_id AND a.journal_line_id=l.journal_line_id WHERE l.tenant_id=? AND l.institution_id=? AND l.account_id=? AND j.status='posted' AND j.journal_date BETWEEN ? AND ? GROUP BY l.journal_line_id,j.voucher_number,j.journal_date,j.narration,l.debit_amount,l.credit_amount HAVING ABS(remaining_amount)>0.001 ORDER BY j.journal_date,l.journal_line_id",[$tenant,$institution,$current['account_id'],$current['period_start'],$current['period_end']]);
            $html.='<h3>Unallocated posted ledger entries</h3><table><tr><th>Date</th><th>Voucher</th><th>Narration</th><th>Remaining amount (₹)</th></tr>';
            foreach($unmatchedLedger as $entry)$html.='<tr><td>'.$this->e($entry['journal_date']).'</td><td>'.$this->e($entry['voucher_number']).'</td><td>'.$this->e($entry['narration']).'</td><td>'.BankReconciliationPolicy::formatCents(BankReconciliationPolicy::signedAmountToCents((string)$entry['remaining_amount'])).'</td></tr>';
            $html.='</table>';
            if($canManage&&$current['status']==='draft')$html.='<form method="post" action="/accounting/bank-reconciliation/complete">'.$this->hidden($context).'<input type="hidden" name="reconciliation_id" value="'.$id.'"><button>Complete reconciliation</button></form>';
            $html.='</section>';
        }
        return $this->page($html);
    }

    public function create(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.bank_reconciliation.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        try{
            $period=BankReconciliationPolicy::validatePeriod($this->input($request,'period_start'),$this->input($request,'period_end'));
            $opening=BankReconciliationPolicy::validateBalance($this->input($request,'opening_balance'));
            $closing=BankReconciliationPolicy::validateBalance($this->input($request,'closing_balance'));
            $account=$this->id($request,'account_id');if($account<1)throw new InvalidArgumentException('Select an asset ledger account.');
            $this->db->beginTransaction();
            // Lock the account row so concurrent period creation for this account is serialized.
            $q=$this->db->prepare("SELECT account_id FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND account_id=? AND account_type='asset' AND status='active' FOR UPDATE");
            $q->execute([$user->tenantId,$context->institutionId,$account]);if(!$q->fetchColumn())throw new InvalidArgumentException('Select an active asset account from this institution.');
            $overlap=$this->db->prepare('SELECT COUNT(*) FROM acc_bank_reconciliations WHERE tenant_id=? AND institution_id=? AND account_id=? AND period_start<=? AND period_end>=?');
            $overlap->execute([$user->tenantId,$context->institutionId,$account,$period['to'],$period['from']]);
            if((int)$overlap->fetchColumn()>0)throw new InvalidArgumentException('This bank account already has a reconciliation overlapping the selected period.');
            $q=$this->db->prepare('INSERT INTO acc_bank_reconciliations(tenant_id,institution_id,account_id,period_start,period_end,opening_balance,closing_balance,created_by_user_id) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$user->tenantId,$context->institutionId,$account,$period['from'],$period['to'],$opening,$closing,$user->userId]);
            $id=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.bank_reconciliation.created','acc_bank_reconciliations',$id);
            $this->db->commit();
            return Response::redirect('/accounting/bank-reconciliation?institution_id='.(int)$context->institutionId.'&reconciliation_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Bank reconciliation create failed: '.$e->getMessage());return Response::html('Unable to create reconciliation. Check for an existing period for this account.',409);}
    }

    public function addLine(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.bank_reconciliation.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        try{
            $line=BankReconciliationPolicy::validateStatementLine($this->input($request,'transaction_date'),$this->input($request,'description'),$this->input($request,'signed_amount'),$this->input($request,'bank_reference'));
            $id=$this->id($request,'reconciliation_id');
            if($id<1)throw new InvalidArgumentException('Select a valid draft reconciliation.');
            $this->db->beginTransaction();
            // Serialize line insertion with completion, matching, unmatching, and CSV import.
            $q=$this->db->prepare("SELECT period_start,period_end,status FROM acc_bank_reconciliations WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? FOR UPDATE");
            $q->execute([$user->tenantId,$context->institutionId,$id]);$recon=$q->fetch(PDO::FETCH_ASSOC);
            if(!$recon||$recon['status']!=='draft')throw new InvalidArgumentException('The draft reconciliation was not found.');
            if($line['date']<$recon['period_start']||$line['date']>$recon['period_end'])throw new InvalidArgumentException('Statement transaction date must be within the reconciliation period.');
            $q=$this->db->prepare("INSERT INTO acc_bank_statement_lines(tenant_id,institution_id,reconciliation_id,transaction_date,description,bank_reference,signed_amount) VALUES(?,?,?,?,?,?,?)");
            $q->execute([$user->tenantId,$context->institutionId,$id,$line['date'],$line['description'],$line['reference'],$line['amount']]);
            $lineId=(int)$this->db->lastInsertId();$this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.bank_statement_line.created','acc_bank_statement_lines',$lineId);
            $this->db->commit();
            return Response::redirect('/accounting/bank-reconciliation?institution_id='.(int)$context->institutionId.'&reconciliation_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Bank statement line create failed: '.$e->getMessage());return Response::html('Unable to add statement line. Check the bank reference is unique.',409);}
    }

    public function importCsv(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.bank_reconciliation.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $id=$this->id($request,'reconciliation_id');
        try{
            if($id<1)throw new InvalidArgumentException('Select a valid draft reconciliation.');
            $upload=$request->file('statement_csv');
            if(!is_array($upload)||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('Choose a CSV file that uploaded successfully.');
            $path=$upload['tmp_name']??null;
            if(!is_string($path)||$path===''||!is_uploaded_file($path))throw new InvalidArgumentException('The uploaded CSV could not be validated.');
            $size=$upload['size']??0;
            if(!is_int($size)||$size<1||$size>BankStatementCsvImporter::MAX_BYTES)throw new InvalidArgumentException('CSV files must be between 1 byte and 2 MB.');
            $csv=file_get_contents($path);
            if(!is_string($csv))throw new InvalidArgumentException('The uploaded CSV could not be read.');
            $lines=BankStatementCsvImporter::parse($csv);
            $this->db->beginTransaction();
            $q=$this->db->prepare("SELECT period_start,period_end,status FROM acc_bank_reconciliations WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? FOR UPDATE");
            $q->execute([$user->tenantId,$context->institutionId,$id]);$recon=$q->fetch(PDO::FETCH_ASSOC);
            if(!$recon||$recon['status']!=='draft')throw new InvalidArgumentException('The draft reconciliation was not found.');
            foreach($lines as $line)if($line['date']<$recon['period_start']||$line['date']>$recon['period_end'])throw new InvalidArgumentException('CSV row '.$line['row'].': transaction date must be within the reconciliation period.');
            $q=$this->db->prepare('INSERT INTO acc_bank_statement_lines(tenant_id,institution_id,reconciliation_id,transaction_date,description,bank_reference,signed_amount) VALUES(?,?,?,?,?,?,?)');
            foreach($lines as $line)$q->execute([$user->tenantId,$context->institutionId,$id,$line['date'],$line['description'],$line['reference'],$line['amount']]);
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.bank_statement_csv.imported','acc_bank_reconciliations',$id);
            $this->db->commit();
            return Response::redirect('/accounting/bank-reconciliation?institution_id='.(int)$context->institutionId.'&reconciliation_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Bank statement CSV import failed: '.$e->getMessage());return Response::html('Unable to import CSV. Check for duplicate bank references and valid statement data.',409);}
    }

    public function match(Request $request): Response
    {
        return $this->changeMatch($request,true);
    }

    public function unmatch(Request $request): Response
    {
        return $this->changeMatch($request,false);
    }

    private function changeMatch(Request $request,bool $match): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.bank_reconciliation.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $id=$this->id($request,'reconciliation_id');$lineId=$this->id($request,'statement_line_id');$journalLineId=$this->id($request,'journal_line_id');
        if($id<1||$lineId<1)return Response::html('Invalid reconciliation or statement line.',422);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare("SELECT r.account_id,r.period_start,r.period_end,r.status,s.signed_amount,s.status AS line_status FROM acc_bank_reconciliations r INNER JOIN acc_bank_statement_lines s ON s.tenant_id=r.tenant_id AND s.institution_id=r.institution_id AND s.reconciliation_id=r.reconciliation_id WHERE r.tenant_id=? AND r.institution_id=? AND r.reconciliation_id=? AND s.statement_line_id=? FOR UPDATE");
            $q->execute([$user->tenantId,$context->institutionId,$id,$lineId]);$recon=$q->fetch(PDO::FETCH_ASSOC);
            if(!$recon||$recon['status']!=='draft')throw new InvalidArgumentException('Only a statement line in a draft reconciliation can be changed.');
            $header=$this->db->prepare('SELECT match_id FROM acc_bank_matches WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? AND statement_line_id=? FOR UPDATE');
            $header->execute([$user->tenantId,$context->institutionId,$id,$lineId]);$matchId=$header->fetchColumn();
            if($match){
                if($journalLineId<1)throw new InvalidArgumentException('Select a ledger entry to allocate.');
                $ledger=$this->db->prepare("SELECT l.debit_amount,l.credit_amount,j.journal_date,j.status FROM acc_journal_lines l INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id WHERE l.tenant_id=? AND l.institution_id=? AND l.journal_line_id=? AND l.account_id=? FOR UPDATE");
                $ledger->execute([$user->tenantId,$context->institutionId,$journalLineId,$recon['account_id']]);$entry=$ledger->fetch(PDO::FETCH_ASSOC);
                if(!$entry||$entry['status']!=='posted'||$entry['journal_date']<$recon['period_start']||$entry['journal_date']>$recon['period_end'])throw new InvalidArgumentException('The ledger entry is not eligible for this reconciliation period.');
                $statementUsed=BankReconciliationPolicy::signedAmountToCents((string)$this->rows('SELECT COALESCE(SUM(allocated_amount),0) total FROM acc_bank_match_allocations WHERE tenant_id=? AND institution_id=? AND statement_line_id=?',[$user->tenantId,$context->institutionId,$lineId])[0]['total']);
                $ledgerUsed=BankReconciliationPolicy::signedAmountToCents((string)$this->rows('SELECT COALESCE(SUM(allocated_amount),0) total FROM acc_bank_match_allocations WHERE tenant_id=? AND institution_id=? AND journal_line_id=?',[$user->tenantId,$context->institutionId,$journalLineId])[0]['total']);
                $statementRemaining=BankReconciliationPolicy::signedAmountToCents((string)$recon['signed_amount'])-$statementUsed;
                $ledgerRemaining=AccountingPolicy::moneyToCents((string)$entry['debit_amount'])-AccountingPolicy::moneyToCents((string)$entry['credit_amount'])-$ledgerUsed;
                $allocation=BankReconciliationPolicy::validateAllocation(
                    $this->input($request,'allocated_amount'),
                    $statementRemaining,
                    $ledgerRemaining
                );
                $signedAmount=$allocation['signed_amount'];
                if($matchId===false){
                    $q=$this->db->prepare('INSERT INTO acc_bank_matches(tenant_id,institution_id,reconciliation_id,statement_line_id,journal_line_id,matched_by_user_id) VALUES(?,?,?,?,NULL,?)');
                    $q->execute([$user->tenantId,$context->institutionId,$id,$lineId,$user->userId]);$matchId=(int)$this->db->lastInsertId();
                }
                $q=$this->db->prepare('INSERT INTO acc_bank_match_allocations(tenant_id,institution_id,match_id,statement_line_id,journal_line_id,allocated_amount,created_by_user_id) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE allocated_amount=allocated_amount+VALUES(allocated_amount),created_by_user_id=VALUES(created_by_user_id)');
                $q->execute([$user->tenantId,$context->institutionId,(int)$matchId,$lineId,$journalLineId,$signedAmount,$user->userId]);
                $newUsed=BankReconciliationPolicy::signedAmountToCents((string)$this->rows('SELECT COALESCE(SUM(allocated_amount),0) total FROM acc_bank_match_allocations WHERE tenant_id=? AND institution_id=? AND statement_line_id=?',[$user->tenantId,$context->institutionId,$lineId])[0]['total']);
                $newStatus=BankReconciliationPolicy::signedAmountToCents((string)$recon['signed_amount'])===$newUsed?'matched':'partially_matched';
                $q=$this->db->prepare('UPDATE acc_bank_statement_lines SET status=? WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? AND statement_line_id=?');
                $q->execute([$newStatus,$user->tenantId,$context->institutionId,$id,$lineId]);
                $event='accounting.bank_statement_line.allocation_added';
            }else{
                if($matchId!==false){
                    $q=$this->db->prepare('DELETE FROM acc_bank_match_allocations WHERE tenant_id=? AND institution_id=? AND match_id=?');
                    $q->execute([$user->tenantId,$context->institutionId,(int)$matchId]);
                    $q=$this->db->prepare('DELETE FROM acc_bank_matches WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? AND statement_line_id=?');
                    $q->execute([$user->tenantId,$context->institutionId,$id,$lineId]);
                }
                $q=$this->db->prepare("UPDATE acc_bank_statement_lines SET status='unmatched' WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? AND statement_line_id=?");
                $q->execute([$user->tenantId,$context->institutionId,$id,$lineId]);
                $event='accounting.bank_statement_line.allocations_removed';
            }
            $this->audit($user->tenantId,$context->institutionId,$user->userId,$event,'acc_bank_statement_lines',$lineId);
            $this->db->commit();
            return Response::redirect('/accounting/bank-reconciliation?institution_id='.(int)$context->institutionId.'&reconciliation_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Bank reconciliation allocation failed: '.$e->getMessage());return Response::html('Unable to update reconciliation allocation.',409);}
    }

    public function complete(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'accounting.bank_reconciliation.manage');if($scope instanceof Response)return $scope;[$user,$context]=$scope;
        $id=$this->id($request,'reconciliation_id');if($id<1)return Response::html('Invalid reconciliation.',422);
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT * FROM acc_bank_reconciliations WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? FOR UPDATE');
            $q->execute([$user->tenantId,$context->institutionId,$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
            if(!$r||$r['status']!=='draft')throw new InvalidArgumentException('Only a draft reconciliation can be completed.');
            $unmatchedStatement=(int)$this->rows("SELECT COUNT(*) total FROM acc_bank_statement_lines WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? AND status<>'matched'",[$user->tenantId,$context->institutionId,$id])[0]['total'];
            $unmatchedLedger=(int)$this->rows("SELECT COUNT(*) total FROM (SELECT l.journal_line_id,ROUND((l.debit_amount-l.credit_amount)-COALESCE(SUM(a.allocated_amount),0),2) AS remaining_amount FROM acc_journal_lines l INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id LEFT JOIN acc_bank_match_allocations a ON a.tenant_id=l.tenant_id AND a.institution_id=l.institution_id AND a.journal_line_id=l.journal_line_id WHERE l.tenant_id=? AND l.institution_id=? AND l.account_id=? AND j.status='posted' AND j.journal_date BETWEEN ? AND ? GROUP BY l.journal_line_id,l.debit_amount,l.credit_amount HAVING ABS(remaining_amount)>0.001) remaining_ledger",[$user->tenantId,$context->institutionId,$r['account_id'],$r['period_start'],$r['period_end']])[0]['total'];
            $netCents=BankReconciliationPolicy::signedAmountToCents((string)$this->rows('SELECT COALESCE(SUM(signed_amount),0) total FROM acc_bank_statement_lines WHERE tenant_id=? AND institution_id=? AND reconciliation_id=?',[$user->tenantId,$context->institutionId,$id])[0]['total']);
            $openingCents=AccountingPolicy::moneyToCents((string)$r['opening_balance']);$closingCents=AccountingPolicy::moneyToCents((string)$r['closing_balance']);
            if(!BankReconciliationPolicy::canComplete($unmatchedStatement,$unmatchedLedger,$openingCents,$closingCents,$netCents))throw new InvalidArgumentException('Cannot complete: fully allocate every statement and ledger amount, and ensure opening balance plus statement transactions equals closing balance.');
            $q=$this->db->prepare("UPDATE acc_bank_reconciliations SET status='completed',completed_by_user_id=?,completed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND reconciliation_id=? AND status='draft'");
            $q->execute([$user->userId,$user->tenantId,$context->institutionId,$id]);if($q->rowCount()!==1)throw new InvalidArgumentException('Reconciliation status changed. Refresh and retry.');
            $this->audit($user->tenantId,$context->institutionId,$user->userId,'accounting.bank_reconciliation.completed','acc_bank_reconciliations',$id);
            $this->db->commit();
            return Response::redirect('/accounting/bank-reconciliation?institution_id='.(int)$context->institutionId.'&reconciliation_id='.$id);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Bank reconciliation completion failed: '.$e->getMessage());return Response::html('Unable to complete reconciliation.',409);}
    }

    private function scope(Request $request,string $permission):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access bank reconciliation.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($user,TenantContext $context,string $permission):bool{return (new AuthorizationService($this->db))->allows($user,$permission,$context);}
    private function rows(string $sql,array $params=[]):array{$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function audit(int $tenant,int $institution,int $user,string $event,string $entity,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,?,?,?,?)');$q->execute([$tenant,$institution,$user,$event,'accounting',$entity,(string)$id]);}
    private function hidden(TenantContext $context):string{return '<input type="hidden" name="institution_id" value="'.(int)$context->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $request,string $key):string{$value=$request->input($key,'');return is_scalar($value)?trim((string)$value):'';}
    private function id(Request $request,string $key):int{$value=$request->input($key,0);return is_scalar($value)&&ctype_digit((string)$value)?(int)$value:0;}
    private function csrf(Request $request):bool{return CsrfTokenManager::isValid($this->input($request,'csrf_token'));}
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Bank reconciliation - Education ERP</title></head><body><main>'.$body.'</main></body></html>');}
}
