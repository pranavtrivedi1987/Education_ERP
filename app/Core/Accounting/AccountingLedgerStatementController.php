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
use InvalidArgumentException;
use PDO;
use Throwable;

final class AccountingLedgerStatementController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request);
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $accounts=$this->rows('SELECT account_id,account_code,account_name,account_type,status FROM acc_accounts WHERE tenant_id=? AND institution_id=? ORDER BY account_code',[$tenant,$institution]);
        $accountId=$this->input($request,'account_id');
        $from=$this->input($request,'from')?:gmdate('Y-01-01');
        $to=$this->input($request,'to')?:gmdate('Y-m-d');
        $html='<h1>General ledger account statement</h1><p>Account-wise ledger with brought-forward balance, dated voucher activity and a running balance. Reversals are reflected according to their effective journal dates.</p><p><a href="/accounting?institution_id='.$institution.'">Accounting &amp; general ledger</a> · <a href="/accounting/bank-reconciliation?institution_id='.$institution.'">Bank reconciliation</a></p>';
        $html.='<section><form method="get" action="/accounting/ledger"><input type="hidden" name="institution_id" value="'.$institution.'"><label>Account <select name="account_id" required><option value="">Select account</option>';
        foreach($accounts as $a)$html.='<option value="'.(int)$a['account_id'].'"'.($accountId===(string)$a['account_id']?' selected':'').'>'.$this->e($a['account_code'].' — '.$a['account_name'].' ('.$a['account_type'].')').'</option>';
        $html.='</select></label><label>From <input type="date" name="from" value="'.$this->e($from).'" required></label><label>To <input type="date" name="to" value="'.$this->e($to).'" required></label><button>Run ledger</button></form></section>';
        if($accountId==='')return $this->page($html);
        try{
            $data=$this->statementData($tenant,$institution,$accountId,$from,$to);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('General ledger statement failed: '.$e->getMessage());return Response::html('Unable to prepare the general ledger statement.',409);}
        $account=$data['account'];$type=(string)$account['account_type'];
        $html.='<section><h2>'.$this->e($account['account_code'].' — '.$account['account_name']).'</h2><p>Period: '.$this->e($from).' to '.$this->e($to).'</p><p><a href="/accounting/ledger/export?institution_id='.$institution.'&amp;account_id='.(int)$account['account_id'].'&amp;from='.rawurlencode($from).'&amp;to='.rawurlencode($to).'">Download ledger as CSV</a></p>';
        $html.='<table><tr><th colspan="5">Opening balance</th><th>'.AccountingLedgerStatementPolicy::formatBalance($data['opening'],$type).'</th></tr><tr><th>Date</th><th>Voucher</th><th>Narration</th><th>Line description</th><th>Debit (₹)</th><th>Credit (₹)</th><th>Running balance</th></tr>';
        $html=str_replace('<tr><th>Date</th><th>Voucher</th><th>Narration</th><th>Line description</th><th>Debit (₹)</th><th>Credit (₹)</th><th>Running balance</th></tr>','<tr><th>Date</th><th>Voucher</th><th>Narration</th><th>Line description</th><th>Debit (₹)</th><th>Credit (₹)</th><th>Running balance</th></tr>',$html);
        $running=$data['opening'];
        foreach($data['rows'] as $row){
            $debit=AccountingLedgerStatementPolicy::signedCents((string)$row['debits']);
            $credit=AccountingLedgerStatementPolicy::signedCents((string)$row['credits']);
            $running=AccountingLedgerStatementPolicy::runningBalance($running,$type,$debit,$credit);
            $html.='<tr><td>'.$this->e($row['journal_date']).'</td><td>'.$this->e($row['voucher_number']).'</td><td>'.$this->e($row['narration']).'</td><td>'.$this->e((string)$row['line_descriptions']).'</td><td>'.number_format($debit/100,2).'</td><td>'.number_format($credit/100,2).'</td><td>'.AccountingLedgerStatementPolicy::formatBalance($running,$type).'</td></tr>';
        }
        $html.='<tr><th colspan="6">Closing balance</th><th>'.AccountingLedgerStatementPolicy::formatBalance($running,$type).'</th></tr></table></section>';
        return $this->page($html);
    }

    public function export(Request $request): Response
    {
        $scope=$this->scope($request);
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;
        $accountId=$this->input($request,'account_id');
        $from=$this->input($request,'from')?:gmdate('Y-01-01');
        $to=$this->input($request,'to')?:gmdate('Y-m-d');
        try{
            $data=$this->statementData($user->tenantId,(int)$context->institutionId,$accountId,$from,$to);
            $account=$data['account'];$type=(string)$account['account_type'];
            $stream=fopen('php://temp','r+');
            if($stream===false)return Response::html('Unable to prepare ledger export.',500);
            fwrite($stream,"\xEF\xBB\xBF");
            fputcsv($stream,['General ledger account statement',AccountingLedgerStatementPolicy::safeCsvText((string)$account['account_code'].' — '.$account['account_name'])]);
            fputcsv($stream,['Period',$from,'to',$to]);
            fputcsv($stream,['Opening balance',AccountingLedgerStatementPolicy::formatBalance($data['opening'],$type)]);
            fputcsv($stream,['Date','Voucher','Narration','Line description','Debit (INR)','Credit (INR)','Running balance']);
            $running=$data['opening'];
            foreach($data['rows'] as $row){
                $debit=AccountingLedgerStatementPolicy::signedCents((string)$row['debits']);
                $credit=AccountingLedgerStatementPolicy::signedCents((string)$row['credits']);
                $running=AccountingLedgerStatementPolicy::runningBalance($running,$type,$debit,$credit);
                fputcsv($stream,[$row['journal_date'],AccountingLedgerStatementPolicy::safeCsvText((string)$row['voucher_number']),AccountingLedgerStatementPolicy::safeCsvText((string)$row['narration']),AccountingLedgerStatementPolicy::safeCsvText((string)$row['line_descriptions']),number_format($debit/100,2,'.',''),number_format($credit/100,2,'.',''),AccountingLedgerStatementPolicy::formatBalance($running,$type)]);
            }
            fputcsv($stream,['Closing balance',AccountingLedgerStatementPolicy::formatBalance($running,$type)]);
            rewind($stream);$csv=stream_get_contents($stream);fclose($stream);
            if(!is_string($csv))return Response::html('Unable to prepare ledger export.',500);
            return Response::download($csv,'general_ledger_'.preg_replace('/[^A-Za-z0-9_-]/','_',strtolower((string)$account['account_code'])).'_'.str_replace('-','',$to).'.csv','text/csv');
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('General ledger CSV export failed: '.$e->getMessage());return Response::html('Unable to export the general ledger statement.',409);}
    }

    private function statementData(int $tenant,int $institution,string $accountId,string $from,string $to):array
    {
        $filters=AccountingLedgerStatementPolicy::filters($accountId,$from,$to);
        $accountRows=$this->rows('SELECT account_id,account_code,account_name,account_type FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND account_id=?',[$tenant,$institution,$filters['account_id']]);
        if($accountRows===[])throw new InvalidArgumentException('The selected account does not belong to this institution.');
        $account=$accountRows[0];
        $openingDate=(new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
        $openingRows=$this->rows(
            "SELECT CAST(COALESCE(SUM(CASE WHEN a.account_type IN ('asset','expense') THEN l.debit_amount-l.credit_amount ELSE l.credit_amount-l.debit_amount END),0) AS CHAR) AS balance
             FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id
             INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id
             WHERE a.tenant_id=? AND a.institution_id=? AND a.account_id=? AND j.journal_date<=?
               AND (j.status='posted' OR (j.status='reversed' AND NOT EXISTS (
                   SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id
                     AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date<=?)))",
            [$tenant,$institution,$filters['account_id'],$openingDate,$openingDate]
        );
        $opening=AccountingLedgerStatementPolicy::signedCents((string)$openingRows[0]['balance']);
        $rows=$this->rows(
            "SELECT j.journal_id,j.journal_date,j.voucher_number,j.narration,
                    CAST(SUM(l.debit_amount) AS CHAR) AS debits,
                    CAST(SUM(l.credit_amount) AS CHAR) AS credits,
                    COALESCE(GROUP_CONCAT(DISTINCT l.line_description ORDER BY l.journal_line_id SEPARATOR '; '),'') AS line_descriptions
             FROM acc_accounts a INNER JOIN acc_journal_lines l ON l.tenant_id=a.tenant_id AND l.institution_id=a.institution_id AND l.account_id=a.account_id
             INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id
             WHERE a.tenant_id=? AND a.institution_id=? AND a.account_id=? AND j.journal_date BETWEEN ? AND ?
               AND (j.status='posted' OR (j.status='reversed' AND NOT EXISTS (
                   SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id
                     AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date<=?)))
             GROUP BY j.journal_id,j.journal_date,j.voucher_number,j.narration
             ORDER BY j.journal_date,j.journal_id",
            [$tenant,$institution,$filters['account_id'],$from,$to,$to]
        );
        return ['account'=>$account,'opening'=>$opening,'rows'=>$rows];
    }

    private function scope(Request $request):array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        $institution=$this->id($request,'institution_id');
        if($institution<1)return Response::html('Choose an institution first.',400);
        try{
            $context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);
            if(!(new AuthorizationService($this->db))->allows($user,'accounting.view',$context))return Response::html('You do not have permission to view accounting.',403);
        }catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }

    private function rows(string $sql,array $params=[]):array
    {
        $query=$this->db->prepare($sql);$query->execute($params);return $query->fetchAll(PDO::FETCH_ASSOC);
    }
    private function input(Request $request,string $key):string{$value=$request->input($key,'');return is_scalar($value)?trim((string)$value):'';}
    private function id(Request $request,string $key):int{$value=$request->input($key,0);return is_scalar($value)&&ctype_digit((string)$value)?(int)$value:0;}
    private function e(string $value):string{return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>General ledger - Education ERP</title></head><body><main>'.$body.'</main></body></html>');}
}
