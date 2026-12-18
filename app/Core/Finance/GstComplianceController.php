<?php
declare(strict_types=1);

namespace EducationERP\Core\Finance;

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

final class GstComplianceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'finance.gst.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $returns=$this->rows("SELECT r.*,
            (SELECT COUNT(*) FROM fin_gst_outward_supply_lines l WHERE l.tenant_id=r.tenant_id AND l.institution_id=r.institution_id AND l.gst_return_id=r.gst_return_id) AS line_count,
            COALESCE((SELECT SUM(l.taxable_amount) FROM fin_gst_outward_supply_lines l WHERE l.tenant_id=r.tenant_id AND l.institution_id=r.institution_id AND l.gst_return_id=r.gst_return_id),0) AS outward_taxable,
            COALESCE((SELECT SUM(l.cgst_amount) FROM fin_gst_outward_supply_lines l WHERE l.tenant_id=r.tenant_id AND l.institution_id=r.institution_id AND l.gst_return_id=r.gst_return_id),0) AS output_cgst,
            COALESCE((SELECT SUM(l.sgst_amount) FROM fin_gst_outward_supply_lines l WHERE l.tenant_id=r.tenant_id AND l.institution_id=r.institution_id AND l.gst_return_id=r.gst_return_id),0) AS output_sgst,
            COALESCE((SELECT SUM(l.igst_amount) FROM fin_gst_outward_supply_lines l WHERE l.tenant_id=r.tenant_id AND l.institution_id=r.institution_id AND l.gst_return_id=r.gst_return_id),0) AS output_igst,
            CASE WHEN r.return_type='GSTR3B' THEN COALESCE((SELECT SUM(i.eligible_itc_amount) FROM inv_supplier_invoices i WHERE i.tenant_id=r.tenant_id AND i.institution_id=r.institution_id AND i.status='verified' AND i.itc_status='eligible' AND YEAR(i.invoice_date)=CAST(LEFT(r.financial_year,4) AS UNSIGNED)+IF(MONTH(i.invoice_date)<4,1,0) AND MONTH(i.invoice_date)=r.tax_period_month),0) ELSE 0 END AS eligible_itc
            FROM fin_gst_returns r WHERE r.tenant_id=? AND r.institution_id=? ORDER BY r.financial_year DESC,r.tax_period_month DESC,r.return_type LIMIT 200",[$tenant,$institution]);

        $canManage=$this->allows($user,$context,'finance.gst.manage');$canFile=$this->allows($user,$context,'finance.gst.file');
        $html='<h1>GST compliance and return workpapers</h1><p>Prepare institution-scoped GSTR-1 and GSTR-3B monthly workpapers, reconcile eligible input tax credit from verified supplier invoices, and record filing acknowledgements. This is a preparation register; it does not submit returns to the GST portal or provide a legal determination of taxability.</p>';
        $html.='<p><a href="/inventory/reports/supplier-gst?institution_id='.$institution.'">Supplier GST / ITC register</a> · <a href="/accounting?institution_id='.$institution.'">Accounting</a> · <a href="/dashboard">Dashboard</a></p>';
        if($canManage)$html.='<section><h2>Create monthly return workpaper</h2><form method="post" action="/finance/gst/create">'.$this->hidden($context)
            .'<label>Institution GSTIN <input name="gstin" minlength="15" maxlength="15" pattern="[0-9A-Z]{15}" required></label>'
            .'<label>Financial year <input name="financial_year" placeholder="2026-27" pattern="[0-9]{4}-[0-9]{2}" required></label>'
            .'<label>Tax month <select name="tax_period_month">'.$this->monthOptions().'</select></label>'
            .'<label>Return type <select name="return_type"><option value="GSTR1">GSTR-1</option><option value="GSTR3B">GSTR-3B</option></select></label><button>Create workpaper</button></form></section>';

        $html.='<h2>Return workpapers</h2><div style="overflow-x:auto"><table><thead><tr><th>Period / GSTIN</th><th>Return</th><th>Status</th><th>Outward taxable</th><th>Output GST</th><th>Eligible input ITC</th><th>Net indicative liability</th><th>Actions</th></tr></thead><tbody>';
        foreach($returns as $r){
            $lines=$this->rows('SELECT * FROM fin_gst_outward_supply_lines WHERE tenant_id=? AND institution_id=? AND gst_return_id=? ORDER BY gst_outward_line_id',[$tenant,$institution,$r['gst_return_id']]);
            $output=(float)$r['output_cgst']+(float)$r['output_sgst']+(float)$r['output_igst'];
            $net=max(0.0,$output-(float)$r['eligible_itc']);
            $html.='<tr><td>'.$this->e($r['financial_year'].' / '.str_pad((string)$r['tax_period_month'],2,'0',STR_PAD_LEFT).' · '.$r['gstin']).'</td><td>'.$this->e($r['return_type']).'</td><td>'.$this->e($r['status']).'</td><td>₹'.number_format((float)$r['outward_taxable'],2).'</td><td>₹'.number_format($output,2).'</td><td>₹'.number_format((float)$r['eligible_itc'],2).'</td><td>₹'.number_format($net,2).'</td><td>';
            if($r['status']==='draft'&&$canManage){
                $html.='<details><summary>Add outward summary line ('.(int)$r['line_count'].')</summary>';
                foreach($lines as $line)$html.='<p>'.$this->e($line['supply_category'].' · '.$line['tax_rate'].'% · taxable ₹'.$line['taxable_amount'].' · GST ₹'.((float)$line['cgst_amount']+(float)$line['sgst_amount']+(float)$line['igst_amount'])).'</p>';
                $html.='<form method="post" action="/finance/gst/line">'.$this->hidden($context).'<input type="hidden" name="gst_return_id" value="'.(int)$r['gst_return_id'].'">'
                    .'<label>Supply category <select name="supply_category"><option>b2b</option><option>b2c</option><option>export</option><option>exempt</option><option>nil_rated</option><option>non_gst</option><option>credit_note</option><option>debit_note</option></select></label>'
                    .'<label>Place of supply state code <input name="place_of_supply_state_code" maxlength="2" pattern="[0-9]{2}"></label><label>GST rate % <input name="tax_rate" type="number" min="0" max="100" step="0.01" value="18.00" required></label>'
                    .'<label>Taxable amount ₹ <input name="taxable_amount" type="number" min="0" step="0.01" required></label>'
                    .'<label>CGST ₹ <input name="cgst_amount" type="number" min="0" step="0.01" value="0.00"></label><label>SGST/UTGST ₹ <input name="sgst_amount" type="number" min="0" step="0.01" value="0.00"></label><label>IGST ₹ <input name="igst_amount" type="number" min="0" step="0.01" value="0.00"></label>'
                    .'<label>Notes <input name="notes" maxlength="500"></label><button>Add summary line</button></form></details>'
                    .'<form method="post" action="/finance/gst/review">'.$this->hidden($context).'<input type="hidden" name="gst_return_id" value="'.(int)$r['gst_return_id'].'"><button>Mark reviewed</button></form>';
            }
            if($r['status']==='reviewed'&&$canFile)$html.='<details><summary>Record filing</summary><form method="post" action="/finance/gst/file">'.$this->hidden($context).'<input type="hidden" name="gst_return_id" value="'.(int)$r['gst_return_id'].'"><label>GST portal ARN <input name="filing_arn" maxlength="30" required></label><label>Filed on <input type="date" name="filed_on" required></label><label>Tax paid ₹ <input type="number" name="tax_paid_amount" min="0" step="0.01" value="0.00" required></label><label>Payment reference <input name="payment_reference" maxlength="100"></label><button>Record filing acknowledgement</button></form></details>';
            if($r['status']==='filed')$html.='<p>ARN: '.$this->e((string)$r['filing_arn']).'<br>Filed: '.$this->e((string)$r['filed_on']).'<br>Paid: ₹'.number_format((float)$r['tax_paid_amount'],2).'</p>';
            $html.='</td></tr>';
        }
        if($returns===[])$html.='<tr><td colspan="8">No GST return workpapers created for this institution.</td></tr>';
        $html.='</tbody></table></div><p>Eligible ITC is a reconciliation figure from verified supplier invoices marked eligible for the calendar month/year mapped to the selected financial year. Review eligibility, reversals, restrictions, place of supply and statutory due dates with your tax professional before filing.</p>';
        return $this->page($html,$context);
    }

    public function create(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.gst.manage');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        try{
            $gstin=strtoupper($this->input($r,'gstin'));$fy=$this->input($r,'financial_year');$month=$this->id($r,'tax_period_month');$type=$this->input($r,'return_type');
            if(!preg_match('/^[0-9A-Z]{15}$/',$gstin))throw new InvalidArgumentException('Enter a valid 15-character GSTIN.');
            if(!preg_match('/^([0-9]{4})-([0-9]{2})$/',$fy,$m)||(int)$m[2]!==((int)$m[1]+1)%100)throw new InvalidArgumentException('Financial year must use consecutive years, for example 2026-27.');
            if($month<1||$month>12||!in_array($type,['GSTR1','GSTR3B'],true))throw new InvalidArgumentException('Select a valid month and return type.');
            $q=$this->db->prepare('INSERT INTO fin_gst_returns (tenant_id,institution_id,gstin,financial_year,tax_period_month,return_type,prepared_by_user_id) VALUES (?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$gstin,$fy,$month,$type,$u->userId]);$id=(int)$this->db->lastInsertId();
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'finance.gst.return_created',$id);
            return Response::redirect('/finance/gst?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){error_log('GST return creation failed: '.$e->getMessage());return Response::html('Unable to create the GST return workpaper. Check whether this return period already exists.',409);}
    }

    public function addLine(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.gst.manage');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        try{
            $id=$this->id($r,'gst_return_id');$category=$this->input($r,'supply_category');$state=$this->input($r,'place_of_supply_state_code');
            $rate=$this->money($this->input($r,'tax_rate'),10000);$taxable=$this->money($this->input($r,'taxable_amount'),100000000000);
            $cgst=$this->money($this->input($r,'cgst_amount'),100000000000);$sgst=$this->money($this->input($r,'sgst_amount'),100000000000);$igst=$this->money($this->input($r,'igst_amount'),100000000000);
            $allowed=['b2b','b2c','export','exempt','nil_rated','non_gst','credit_note','debit_note'];
            if(!in_array($category,$allowed,true)||$rate>10000||$taxable<0||$cgst<0||$sgst<0||$igst<0)throw new InvalidArgumentException('Invalid outward supply category, rate or amount.');
            if(($igst>0&&($cgst>0||$sgst>0))||$cgst!==$sgst)throw new InvalidArgumentException('Use either IGST or equal CGST and SGST amounts.');
            if($state!==''&&!preg_match('/^(0[1-9]|[1-2][0-9]|3[0-8]|97)$/',$state))throw new InvalidArgumentException('Enter a valid GST place-of-supply state code.');
            if(in_array($category,['exempt','nil_rated','non_gst'],true)&&($rate!==0||$cgst!==0||$sgst!==0||$igst!==0))throw new InvalidArgumentException('Exempt, nil-rated and non-GST lines must have zero GST rate and tax amounts.');
            $this->db->beginTransaction();
            $ret=$this->one('SELECT status FROM fin_gst_returns WHERE tenant_id=? AND institution_id=? AND gst_return_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$ret||$ret['status']!=='draft')throw new InvalidArgumentException('Only a draft return can receive outward supply lines.');
            $q=$this->db->prepare('INSERT INTO fin_gst_outward_supply_lines (tenant_id,institution_id,gst_return_id,supply_category,place_of_supply_state_code,tax_rate,taxable_amount,cgst_amount,sgst_amount,igst_amount,notes,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$u->tenantId,$c->institutionId,$id,$category,$state?:null,number_format($rate/100,2,'.',''),number_format($taxable/100,2,'.',''),number_format($cgst/100,2,'.',''),number_format($sgst/100,2,'.',''),number_format($igst/100,2,'.',''),$this->input($r,'notes')?:null,$u->userId]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'finance.gst.outward_line_added',$id);$this->db->commit();
            return Response::redirect('/finance/gst?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('GST outward line failed: '.$e->getMessage());return Response::html('Unable to add the GST outward supply line.',409);}
    }

    public function review(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.gst.manage');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        try{
            $id=$this->id($r,'gst_return_id');$this->db->beginTransaction();
            $x=$this->one('SELECT status FROM fin_gst_returns WHERE tenant_id=? AND institution_id=? AND gst_return_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$x||$x['status']!=='draft')throw new InvalidArgumentException('Only a draft GST return can be reviewed.');
            $this->db->prepare("UPDATE fin_gst_returns SET status='reviewed',reviewed_by_user_id=?,reviewed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND institution_id=? AND gst_return_id=?")->execute([$u->userId,$u->tenantId,$c->institutionId,$id]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'finance.gst.return_reviewed',$id);$this->db->commit();
            return Response::redirect('/finance/gst?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('GST review failed: '.$e->getMessage());return Response::html('Unable to review the GST return.',409);}
    }

    public function file(Request $r):Response
    {
        if(!$this->csrf($r))return Response::html('Invalid session token.',419);
        $scope=$this->scope($r,'finance.gst.file');if($scope instanceof Response)return $scope;[$u,$c]=$scope;
        try{
            $id=$this->id($r,'gst_return_id');$arn=$this->input($r,'filing_arn');$date=$this->input($r,'filed_on');$paid=$this->money($this->input($r,'tax_paid_amount'),100000000000);$reference=$this->input($r,'payment_reference');
            if(!preg_match('/^[A-Za-z0-9\/-]{8,30}$/',$arn))throw new InvalidArgumentException('Enter a valid GST portal acknowledgement reference.');
            $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$d||$d->format('Y-m-d')!==$date||$date>gmdate('Y-m-d'))throw new InvalidArgumentException('Enter a valid filing date not in the future.');
            if(mb_strlen($reference)>100)throw new InvalidArgumentException('Payment reference is too long.');
            $this->db->beginTransaction();
            $x=$this->one('SELECT status FROM fin_gst_returns WHERE tenant_id=? AND institution_id=? AND gst_return_id=? FOR UPDATE',[$u->tenantId,$c->institutionId,$id]);
            if(!$x||$x['status']!=='reviewed')throw new InvalidArgumentException('Only a reviewed GST return can be marked filed.');
            $this->db->prepare("UPDATE fin_gst_returns SET status='filed',filing_arn=?,filed_on=?,tax_paid_amount=?,payment_reference=?,filed_by_user_id=? WHERE tenant_id=? AND institution_id=? AND gst_return_id=?")->execute([$arn,$date,number_format($paid/100,2,'.',''),$reference?:null,$u->userId,$u->tenantId,$c->institutionId,$id]);
            $this->audit($u->tenantId,$c->institutionId,$u->userId,'finance.gst.return_filed',$id);$this->db->commit();
            return Response::redirect('/finance/gst?institution_id='.$c->institutionId);
        }catch(InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('GST filing record failed: '.$e->getMessage());return Response::html('Unable to record the GST filing acknowledgement.',409);}
    }

    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function scope(Request $r,string $permission):array|Response
    {
        $u=(new AuthenticationGuard($this->db))->user();if(!$u)return Response::redirect('/login');$i=$this->id($r,'institution_id');if($i<1)return Response::html('Choose an institution first.',400);
        try{$c=(new TenantContextResolver($this->db))->forInstitution($u,$i);if(!(new AuthorizationService($this->db))->allows($u,$permission,$c))return Response::html('You do not have permission to access GST compliance.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$u,$c];
    }
    private function allows($u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function audit(int $t,int $i,int $u,string $event,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$t,$i,$u,$event,'finance','fin_gst_returns',(string)$id]);}
    private function rows(string $sql,array $p=[]):array{$q=$this->db->prepare($sql);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $p=[]):?array{$a=$this->rows($sql,$p);return $a[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function money(string $v,int $max):int{if(!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/',$v))throw new InvalidArgumentException('Enter a valid non-negative amount with up to two decimals.');$parts=explode('.',$v);$cents=((int)$parts[0])*100+(int)str_pad($parts[1]??'0',2,'0');if($cents>$max)throw new InvalidArgumentException('Amount exceeds the supported limit.');return $cents;}
    private function monthOptions():string{$html='';for($m=1;$m<=12;$m++)$html.='<option value="'.$m.'">'.gmdate('F',gmmktime(0,0,0,$m,1,2020)).'</option>';return $html;}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private function page(string $body,TenantContext $c):Response{return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GST compliance</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1500px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}a{color:#1d4ed8}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:150px}input,select,button{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{background:#1d4ed8;color:#fff;cursor:pointer}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0;vertical-align:top}</style></head><body><main>'.$body.'</main></body></html>');}
}
