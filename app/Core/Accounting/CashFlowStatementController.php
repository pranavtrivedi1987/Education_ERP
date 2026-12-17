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

final class CashFlowStatementController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'accounting.view');
        if ($scope instanceof Response) return $scope;
        [$user,$context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int)$context->institutionId;
        $from = $this->input($request,'report_from') ?: gmdate('Y-01-01');
        $to = $this->input($request,'report_to') ?: gmdate('Y-m-d');
        try { AccountingPolicy::validateReportDateRange($from,$to); }
        catch (InvalidArgumentException $e) { return Response::html($this->e($e->getMessage()),422); }

        $accounts = $this->rows(
            'SELECT a.account_id,a.account_code,a.account_name,a.account_type,a.status,c.flow_category
             FROM acc_accounts a LEFT JOIN acc_cash_flow_classifications c
               ON c.tenant_id=a.tenant_id AND c.institution_id=a.institution_id AND c.account_id=a.account_id
             WHERE a.tenant_id=? AND a.institution_id=? ORDER BY a.account_code',
            [$tenant,$institution]
        );
        $canManage = $this->allows($user,$context,'accounting.cash_flow.manage');
        $html = '<h1>Cash-flow statement</h1><p>Classification-based cash-flow report built from posted general-ledger journals. Classify cash/bank accounts and counterpart accounts before relying on the statement.</p>';
        $html .= '<p><a href="/accounting?institution_id='.$institution.'">Accounting &amp; general ledger</a> · <a href="/accounting/bank-reconciliation?institution_id='.$institution.'">Bank reconciliation</a></p>';
        if ($canManage) {
            $html .= '<section><h2>Account classifications</h2><p>Mark every bank, cash-on-hand and cash-equivalent account as Cash / bank. Classify other accounts by the nature of their cash transactions. Unclassified counterpart accounts appear separately and prevent a full reconciliation.</p>';
            foreach ($accounts as $account) {
                $selected = (string)($account['flow_category'] ?? '');
                $html .= '<form method="post" action="/accounting/cash-flow/classification">'.$this->hidden($context)
                    .'<input type="hidden" name="account_id" value="'.(int)$account['account_id'].'"><strong>'
                    .$this->e($account['account_code'].' — '.$account['account_name']).'</strong> '
                    .'<select name="flow_category" required><option value="">Select classification</option>';
                foreach (['cash'=>'Cash / bank','operating'=>'Operating','investing'=>'Investing','financing'=>'Financing','excluded'=>'Exclude (non-cash / not cash flow)'] as $value=>$label) {
                    $html .= '<option value="'.$value.'"'.($selected===$value?' selected':'').'>'.$label.'</option>';
                }
                $html .= '</select><button>Save</button></form>';
            }
            $html .= '</section>';
        }

        $cashAccounts = array_values(array_filter($accounts,static fn(array $a):bool => ($a['flow_category']??'')==='cash'));
        if ($cashAccounts === []) {
            $html .= '<p><strong>Setup required:</strong> classify at least one cash or bank account to generate a cash-flow statement.</p>';
            return $this->page($html);
        }
        $cashIds = array_map(static fn(array $a):int => (int)$a['account_id'],$cashAccounts);
        $lines = $this->rows(
            "SELECT j.journal_id,j.journal_date,l.account_id,l.debit_amount,l.credit_amount,
                    COALESCE(c.flow_category,'') AS flow_category
             FROM acc_journals j
             INNER JOIN acc_journal_lines l ON l.tenant_id=j.tenant_id AND l.institution_id=j.institution_id AND l.journal_id=j.journal_id
             LEFT JOIN acc_cash_flow_classifications c ON c.tenant_id=l.tenant_id AND c.institution_id=l.institution_id AND c.account_id=l.account_id
             WHERE j.tenant_id=? AND j.institution_id=? AND j.journal_date BETWEEN ? AND ?
               AND (j.status='posted' OR (j.status='reversed' AND EXISTS (
                   SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id
                     AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?)))
             ORDER BY j.journal_id,l.journal_line_id",
            [$tenant,$institution,$from,$to,$to]
        );
        $byJournal = [];
        foreach ($lines as $line) $byJournal[(int)$line['journal_id']][] = $line;
        $totals = ['operating'=>0,'investing'=>0,'financing'=>0,'unclassified'=>0];
        foreach ($byJournal as $journalLines) {
            $classified = CashFlowStatementPolicy::classifyJournal($journalLines);
            foreach ($totals as $key=>$_) $totals[$key] += $classified[$key];
        }
        $opening = $this->cashBalance($tenant,$institution,$cashIds,$from,true);
        $closing = $this->cashBalance($tenant,$institution,$cashIds,$to,false);
        $netFlow = $totals['operating']+$totals['investing']+$totals['financing']+$totals['unclassified'];
        $movement = $closing-$opening;
        $difference = $movement-$netFlow;
        $html .= '<section><h2>Statement period</h2><form method="get" action="/accounting/cash-flow"><input type="hidden" name="institution_id" value="'.$institution.'"><label>From <input type="date" name="report_from" value="'.$this->e($from).'" required></label><label>To <input type="date" name="report_to" value="'.$this->e($to).'" required></label><button>Run statement</button></form>';
        $html .= '<p>Period: '.$this->e($from).' to '.$this->e($to).'</p><table><tr><th>Cash flow category</th><th>Amount (₹)</th></tr>';
        foreach (['operating'=>'Operating activities','investing'=>'Investing activities','financing'=>'Financing activities','unclassified'=>'Unclassified movements'] as $key=>$label) {
            $html .= '<tr><td>'.$label.'</td><td>'.CashFlowStatementPolicy::formatCents($totals[$key]).'</td></tr>';
        }
        $html .= '<tr><th>Net change in cash</th><th>'.CashFlowStatementPolicy::formatCents($netFlow).'</th></tr></table>';
        $html .= '<h3>Cash reconciliation</h3><table><tr><th>Opening cash and bank</th><td>'.CashFlowStatementPolicy::formatCents($opening).'</td></tr><tr><th>Net cash movement from statement</th><td>'.CashFlowStatementPolicy::formatCents($netFlow).'</td></tr><tr><th>Expected closing cash</th><td>'.CashFlowStatementPolicy::formatCents($opening+$netFlow).'</td></tr><tr><th>Ledger closing cash</th><td>'.CashFlowStatementPolicy::formatCents($closing).'</td></tr><tr><th>Unexplained difference</th><td>'.CashFlowStatementPolicy::formatCents($difference).'</td></tr></table>';
        if ($totals['unclassified'] !== 0) $html .= '<p><strong>Action required:</strong> classify counterpart accounts currently producing unclassified cash movements.</p>';
        if ($difference !== 0) $html .= '<p><strong>Reconciliation warning:</strong> the categorized movements do not equal the change in classified cash/bank balances. Review journals, account classifications, and transactions that transfer between cash accounts.</p>';
        else $html .= '<p>Cash movement reconciles to the classified cash/bank ledger balance.</p>';
        $html .= '</section>';
        return $this->page($html);
    }

    public function saveClassification(Request $request): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.',419);
        $scope = $this->scope($request,'accounting.cash_flow.manage');
        if ($scope instanceof Response) return $scope;
        [$user,$context] = $scope;
        $accountId = $this->id($request,'account_id');
        try {
            $category = CashFlowStatementPolicy::validateClassification($this->input($request,'flow_category'));
            if ($accountId < 1) throw new InvalidArgumentException('Choose a valid account.');
            $check = $this->db->prepare('SELECT account_type FROM acc_accounts WHERE tenant_id=? AND institution_id=? AND account_id=? AND status=\'active\'');
            $check->execute([$user->tenantId,$context->institutionId,$accountId]);
            $accountType = $check->fetchColumn();
            if (!$accountType) throw new InvalidArgumentException('Choose an active account belonging to this institution.');
            if ($category === 'cash' && $accountType !== 'asset') throw new InvalidArgumentException('Only an asset account can be classified as cash or bank.');
            $q = $this->db->prepare('INSERT INTO acc_cash_flow_classifications(tenant_id,institution_id,account_id,flow_category,updated_by_user_id) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE flow_category=VALUES(flow_category),updated_by_user_id=VALUES(updated_by_user_id)');
            $q->execute([$user->tenantId,$context->institutionId,$accountId,$category,$user->userId]);
            $this->audit($user->tenantId,(int)$context->institutionId,$user->userId,$accountId);
            return Response::redirect('/accounting/cash-flow?institution_id='.(int)$context->institutionId);
        } catch (InvalidArgumentException $e) { return Response::html($this->e($e->getMessage()),422); }
        catch (Throwable $e) { error_log('Cash-flow classification save failed: '.$e->getMessage()); return Response::html('Unable to save cash-flow classification.',409); }
    }

    private function cashBalance(int $tenant,int $institution,array $cashIds,string $date,bool $before): int
    {
        $operator = $before ? '<' : '<=';
        $sql = "SELECT CAST(COALESCE(SUM(l.debit_amount-l.credit_amount),0) AS CHAR) AS balance
                FROM acc_journal_lines l INNER JOIN acc_journals j ON j.tenant_id=l.tenant_id AND j.institution_id=l.institution_id AND j.journal_id=l.journal_id
                WHERE l.tenant_id=? AND l.institution_id=? AND l.account_id IN (".implode(',',array_fill(0,count($cashIds),'?')).")
                  AND j.journal_date {$operator} ? AND (j.status='posted' OR (j.status='reversed' AND EXISTS (
                    SELECT 1 FROM acc_journals rv WHERE rv.tenant_id=j.tenant_id AND rv.institution_id=j.institution_id
                    AND rv.journal_id=j.reversal_journal_id AND rv.status='posted' AND rv.journal_date>?)))";
        $params = array_merge([$tenant,$institution],$cashIds,[$date,$date]);
        $q=$this->db->prepare($sql);$q->execute($params);
        $balance = (string)$q->fetchColumn();
        if ($balance === '') return 0;
        return CashFlowStatementPolicy::signedAmountToCents($balance);
    }

    private function scope(Request $r,string $permission): array|Response
    {
        $user=(new AuthenticationGuard($this->db))->user();
        if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');
        if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission to access accounting.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,int $account):void{$q=$this->db->prepare("INSERT INTO sys_audit_logs(tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES(?,?,?,'accounting.cash_flow.classification_saved','accounting','acc_cash_flow_classifications',?)");$q->execute([$t,$i,$u,(string)$account]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Cash-flow statement - Education ERP</title></head><body><main>'.$body.'</main></body></html>');}
}
