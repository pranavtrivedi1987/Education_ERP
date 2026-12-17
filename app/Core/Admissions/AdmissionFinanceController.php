<?php

declare(strict_types=1);

namespace EducationERP\Core\Admissions;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;
use Throwable;

final class AdmissionFinanceController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.finance.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $this->seedPaymentMethods($tenant, $institution);

        $applications = $this->rows(
            'SELECT a.application_id,a.application_number,a.application_status,s.first_name,s.last_name,y.year_name '
            . 'FROM adm_applications a '
            . 'INNER JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id '
            . 'INNER JOIN acad_academic_years y ON y.tenant_id=a.tenant_id AND y.institution_id=a.institution_id AND y.academic_year_id=a.academic_year_id '
            . 'WHERE a.tenant_id=? AND a.institution_id=? AND a.application_status IN (\'approved\',\'confirmed\',\'enrolled\') '
            . 'ORDER BY a.updated_at DESC LIMIT 300',
            [$tenant, $institution]
        );
        $body = '<h1>Admission finance and enrollment</h1><p>Configure fee schedules, issue admission demands, record received payments, print receipts, and confirm enrollment.</p>'
            . '<p><a href="/admissions/finance/reports?institution_id=' . $institution . '">Open finance reports</a> · <a href="/admissions/finance/installments?institution_id=' . $institution . '">Installment generation</a> · <a href="/admissions/refunds?institution_id=' . $institution . '">Refund register</a></p>'
            . '<section><h2>Approved applications</h2><table><thead><tr><th>Application</th><th>Prospective student</th><th>Academic year</th><th>Status</th><th>Finance</th></tr></thead><tbody>';
        foreach ($applications as $application) {
            $body .= '<tr><td>' . $this->e($application['application_number']) . '</td><td>' . $this->e(trim($application['first_name'] . ' ' . ($application['last_name'] ?? ''))) . '</td><td>' . $this->e($application['year_name']) . '</td><td>' . $this->e($application['application_status']) . '</td><td><a href="/admissions/finance/application?institution_id=' . $institution . '&application_id=' . (int) $application['application_id'] . '">Open</a></td></tr>';
        }
        if ($applications === []) $body .= '<tr><td colspan="5">No approved applications are ready for admission finance.</td></tr>';
        $body .= '</tbody></table></section>';

        if ($this->allows($user, $context, 'admission.finance.configure')) {
            $categories = $this->rows('SELECT fee_category_id,category_code,category_name FROM fin_fee_categories WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY category_name', [$tenant, $institution]);
            $offerings = $this->rows(
                'SELECT o.offering_id,o.offering_code,o.offering_name,y.year_name FROM acad_academic_offerings o '
                . 'INNER JOIN acad_academic_years y ON y.tenant_id=o.tenant_id AND y.institution_id=o.institution_id AND y.academic_year_id=o.academic_year_id '
                . 'WHERE o.tenant_id=? AND o.institution_id=? AND o.status=\'active\' ORDER BY y.start_date DESC,o.offering_name',
                [$tenant, $institution]
            );
            $structures = $this->rows(
                'SELECT f.fee_structure_id,f.structure_code,f.structure_name,f.status,f.currency_code,o.offering_name,y.year_name '
                . 'FROM fin_fee_structures f INNER JOIN acad_academic_offerings o ON o.tenant_id=f.tenant_id AND o.institution_id=f.institution_id AND o.academic_year_id=f.academic_year_id AND o.offering_id=f.offering_id '
                . 'INNER JOIN acad_academic_years y ON y.tenant_id=f.tenant_id AND y.institution_id=f.institution_id AND y.academic_year_id=f.academic_year_id '
                . 'WHERE f.tenant_id=? AND f.institution_id=? ORDER BY y.start_date DESC,f.structure_name',
                [$tenant, $institution]
            );
            $body .= '<section><h2>Fee setup</h2><p>Configure fee categories and fee structures for active academic offerings. Only mandatory fee items are automatically included in an admission demand.</p>'
                . '<h3>Fee categories</h3><table><tr><th>Code</th><th>Name</th></tr>';
            foreach ($categories as $category) $body .= '<tr><td>' . $this->e($category['category_code']) . '</td><td>' . $this->e($category['category_name']) . '</td></tr>';
            $body .= '</table><form method="post" action="/admissions/finance/category/create">' . $this->hidden($context)
                . '<div class="grid"><label>Category code<input name="category_code" maxlength="50" required></label><label>Category name<input name="category_name" maxlength="120" required></label><label>Description<input name="description" maxlength="1000"></label><label>Refundable<select name="is_refundable"><option value="0">No</option><option value="1">Yes</option></select></label></div><button>Create fee category</button></form>'
                . '<h3>Fee structures</h3><table><tr><th>Structure</th><th>Offering</th><th>Year</th><th>Status</th><th>Items</th></tr>';
            foreach ($structures as $structure) {
                $body .= '<tr><td>' . $this->e($structure['structure_code'] . ' — ' . $structure['structure_name']) . '</td><td>' . $this->e($structure['offering_name']) . '</td><td>' . $this->e($structure['year_name']) . '</td><td>' . $this->e($structure['status']) . '</td><td>'
                    . '<form method="post" action="/admissions/finance/structure/item">' . $this->hidden($context) . '<input type="hidden" name="fee_structure_id" value="' . (int) $structure['fee_structure_id'] . '">'
                    . '<select name="fee_category_id" required><option value="">Fee category</option>' . $this->options($categories, 'fee_category_id', static fn(array $x): string => $x['category_code'] . ' — ' . $x['category_name']) . '</select>'
                    . '<input name="item_name" maxlength="150" placeholder="Line item" required><input name="amount" type="number" min="0" step="0.01" placeholder="Amount" required>'
                    . '<select name="frequency"><option value="one_time">One time</option><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="term">Term</option><option value="annual" selected>Annual</option><option value="custom">Custom</option></select>'
                    . '<label><input type="checkbox" name="is_mandatory" value="1" checked> Mandatory</label><button>Add item</button></form>';
                if ($structure['status'] === 'draft') {
                    $body .= '<form method="post" action="/admissions/finance/structure/activate">' . $this->hidden($context) . '<input type="hidden" name="fee_structure_id" value="' . (int) $structure['fee_structure_id'] . '"><button>Activate structure</button></form>';
                }
                $structureItems = $this->rows('SELECT item_name,amount,frequency,is_mandatory FROM fin_fee_structure_items WHERE tenant_id=? AND institution_id=? AND fee_structure_id=? ORDER BY sort_order,fee_structure_item_id', [$tenant, $institution, (int) $structure['fee_structure_id']]);
                if ($structureItems !== []) {
                    $body .= '<small>Items: ';
                    foreach ($structureItems as $structureItem) $body .= $this->e($structureItem['item_name'] . ' ' . $structure['currency_code'] . ' ' . $structureItem['amount'] . ((int) $structureItem['is_mandatory'] === 1 ? ' (mandatory)' : ' (optional)')) . '; ';
                    $body .= '</small>';
                }
                $body .= '</td></tr>';
            }
            $body .= '</table><form method="post" action="/admissions/finance/structure/create">' . $this->hidden($context)
                . '<div class="grid"><label>Active offering<select name="offering_id" required><option value="">Select offering</option>';
            foreach ($offerings as $offering) $body .= '<option value="' . (int) $offering['offering_id'] . '">' . $this->e($offering['year_name'] . ' — ' . $offering['offering_name'] . ' (' . $offering['offering_code'] . ')') . '</option>';
            $body .= '</select></label><label>Structure code<input name="structure_code" maxlength="60" required></label><label>Structure name<input name="structure_name" maxlength="150" required></label><label>Effective from<input name="effective_from" type="date"></label><label>Effective to<input name="effective_to" type="date"></label></div><button>Create draft fee structure</button></form></section>';
        }

        return $this->page($body, $context, 'Admission finance');
    }

    public function application(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.finance.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $tenant = $user->tenantId;
        $institution = (int) $context->institutionId;
        $applicationId = $this->queryId($request, 'application_id');
        $this->seedPaymentMethods($tenant, $institution);
        $application = $this->applicationRow($tenant, $institution, $applicationId);
        if (!$application) return Response::html('Application not found.', 404);

        $body = '<h1>Admission finance — ' . $this->e($application['application_number']) . '</h1>'
            . '<p>Student: ' . $this->e(trim($application['first_name'] . ' ' . ($application['middle_name'] ?? '') . ' ' . ($application['last_name'] ?? '')))
            . ' · Academic year: ' . $this->e($application['year_name']) . ' · Application status: <strong>' . $this->e($application['application_status']) . '</strong></p>';

        $demands = $this->rows(
            'SELECT d.fee_demand_id,d.demand_number,d.demand_date,d.due_date,d.currency_code,d.gross_amount,d.concession_amount,d.net_amount,d.status,'
            . '(SELECT COALESCE(SUM(pa.allocated_amount),0.00) FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=d.tenant_id AND pa.institution_id=d.institution_id AND pa.fee_demand_id=d.fee_demand_id AND p.status=\'posted\') AS paid_amount '
            . 'FROM fin_fee_demands d WHERE d.tenant_id=? AND d.institution_id=? AND d.application_id=? ORDER BY d.created_at',
            [$tenant, $institution, $applicationId]
        );

        if ($demands === [] && $application['application_status'] === 'approved' && $this->allows($user, $context, 'admission.finance.demand')) {
            $structures = $this->matchingStructures($tenant, $institution, $application);
            $body .= '<section><h2>Issue admission fee demand</h2><p>Choose an active fee structure for the prospective student’s target class/program and academic year.</p>';
            if ($structures !== []) {
                $body .= '<form method="post" action="/admissions/finance/demand/create">' . $this->hidden($context) . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
                    . '<div class="grid"><label>Fee structure<select name="fee_structure_id" required><option value="">Select structure</option>';
                foreach ($structures as $structure) $body .= '<option value="' . (int) $structure['fee_structure_id'] . '">' . $this->e($structure['structure_name'] . ' — ' . $structure['offering_name'] . ' (' . $structure['currency_code'] . ')') . '</option>';
                $body .= '</select></label><label>Due date<input name="due_date" type="date"></label></div><button>Issue fee demand</button></form>';
            } else {
                $body .= '<p>No active fee structure matches this application’s target class/program and academic year. Configure the offering and fee structure first.</p>';
            }
            $body .= '</section>';
        }

        $body .= '<section><h2>Fee demands and payments</h2>';
        foreach ($demands as $demand) {
            $paidCents = $this->toCents((string) $demand['paid_amount']);
            $netCents = $this->toCents((string) $demand['net_amount']);
            $outstanding = max(0, $netCents - $paidCents);
            $body .= '<h3>' . $this->e($demand['demand_number']) . ' — ' . $this->e($demand['status']) . '</h3><p>Demanded: ' . $this->e($demand['currency_code'] . ' ' . $demand['net_amount']) . ' · Paid: ' . $this->e($this->money($paidCents)) . ' · Outstanding: ' . $this->e($this->money($outstanding)) . ' · Due: ' . $this->e((string) ($demand['due_date'] ?? '—')) . '</p>';
            $items = $this->rows('SELECT item_description,quantity,unit_amount,line_amount FROM fin_fee_demand_items WHERE tenant_id=? AND institution_id=? AND fee_demand_id=? ORDER BY fee_demand_item_id', [$tenant, $institution, (int) $demand['fee_demand_id']]);
            $body .= '<table><tr><th>Item</th><th>Qty</th><th>Unit amount</th><th>Line amount</th></tr>';
            foreach ($items as $item) $body .= '<tr><td>' . $this->e($item['item_description']) . '</td><td>' . $this->e((string) $item['quantity']) . '</td><td>' . $this->e((string) $item['unit_amount']) . '</td><td>' . $this->e((string) $item['line_amount']) . '</td></tr>';
            $body .= '</table>';

            $payments = $this->rows(
                'SELECT p.payment_id,p.payment_number,p.amount,p.paid_at,m.method_name,r.receipt_id,r.receipt_number '
                . 'FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id '
                . 'INNER JOIN fin_payment_methods m ON m.tenant_id=p.tenant_id AND m.institution_id=p.institution_id AND m.payment_method_id=p.payment_method_id '
                . 'LEFT JOIN fin_receipts r ON r.tenant_id=p.tenant_id AND r.institution_id=p.institution_id AND r.payment_id=p.payment_id '
                . 'WHERE pa.tenant_id=? AND pa.institution_id=? AND pa.fee_demand_id=? AND p.status=\'posted\' ORDER BY p.paid_at,p.payment_id',
                [$tenant, $institution, (int) $demand['fee_demand_id']]
            );
            $body .= '<table><tr><th>Payment</th><th>Method</th><th>Amount</th><th>Paid at</th><th>Receipt</th></tr>';
            foreach ($payments as $payment) $body .= '<tr><td>' . $this->e($payment['payment_number']) . '</td><td>' . $this->e($payment['method_name']) . '</td><td>' . $this->e((string) $payment['amount']) . '</td><td>' . $this->e((string) $payment['paid_at']) . '</td><td><a href="/admissions/finance/receipt?institution_id=' . $institution . '&receipt_id=' . (int) $payment['receipt_id'] . '">' . $this->e($payment['receipt_number']) . '</a></td></tr>';
            $body .= '</table>';

            if ($outstanding > 0 && in_array($demand['status'], ['issued', 'partially_paid', 'overdue'], true) && $this->allows($user, $context, 'admission.finance.collect')) {
                $methods = $this->rows('SELECT payment_method_id,method_code,method_name,requires_reference FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND is_active=1 ORDER BY method_name', [$tenant, $institution]);
                $body .= '<form method="post" action="/admissions/finance/payment">' . $this->hidden($context) . '<input type="hidden" name="fee_demand_id" value="' . (int) $demand['fee_demand_id'] . '">'
                    . '<div class="grid"><label>Payment method<select name="payment_method_id" required><option value="">Select method</option>';
                foreach ($methods as $method) $body .= '<option value="' . (int) $method['payment_method_id'] . '">' . $this->e($method['method_name'] . ((int) $method['requires_reference'] === 1 ? ' (reference required)' : '')) . '</option>';
                $body .= '</select></label><label>Amount<input name="amount" type="number" min="0.01" max="' . $this->e($this->money($outstanding)) . '" step="0.01" required></label><label>Transaction / cash voucher reference (required)<input name="external_transaction_reference" maxlength="190" required></label><label>Payer name<input name="payer_name" maxlength="190"></label><label>Payer phone<input name="payer_phone" maxlength="40"></label><label>Notes<input name="notes" maxlength="1000"></label></div><p>Record only funds actually received. Online gateway payments are not enabled in this milestone.</p><button>Record payment and issue receipt</button></form>';
            }
        }
        if ($demands === []) $body .= '<p>No fee demand has been issued for this application.</p>';
        $body .= '</section>';

        $paid = count($demands) > 0;
        foreach ($demands as $demand) {
            $paidCents = $this->toCents((string) $demand['paid_amount']);
            if ($demand['status'] !== 'paid' || $paidCents < $this->toCents((string) $demand['net_amount'])) $paid = false;
        }
        if ($application['application_status'] === 'approved' && $paid && $this->allows($user, $context, 'admission.enrollment.create')) {
            $existing = $this->rows('SELECT enrollment_number,status FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND student_id=(SELECT student_id FROM adm_inquiry_students WHERE tenant_id=? AND institution_id=? AND inquiry_student_id=?) AND academic_year_id=? AND status=\'active\'', [$tenant, $institution, $tenant, $institution, (int) $application['inquiry_student_id'], (int) $application['academic_year_id']]);
            if ($existing === []) {
                $body .= '<section><h2>Confirm enrollment</h2><p>Enrollment becomes available after approval and full payment of all admission fee demands.</p><form method="post" action="/admissions/enrollment/confirm">' . $this->hidden($context) . '<input type="hidden" name="application_id" value="' . $applicationId . '"><button>Confirm enrollment and create student record</button></form></section>';
            } else {
                $body .= '<p>Active enrollment already exists: ' . $this->e($existing[0]['enrollment_number']) . '.</p>';
            }
        }

        $body .= '<p><a href="/admissions/finance?institution_id=' . $institution . '">Back to admission finance</a> · <a href="/admissions/applications/view?institution_id=' . $institution . '&application_id=' . $applicationId . '">Application details</a></p>';
        return $this->page($body, $context, 'Admission finance details');
    }

    public function createCategory(Request $request): Response
    {
        return $this->mutate($request, 'admission.finance.configure', function (array $user, TenantContext $context) use ($request): void {
            $code = strtoupper($this->required($request, 'category_code', 50));
            $name = $this->required($request, 'category_name', 120);
            if (!preg_match('/^[A-Z0-9_-]+$/', $code)) throw new \InvalidArgumentException('Category code may contain only letters, numbers, underscores, and hyphens.');
            $description = $this->optional($request, 'description', 1000);
            $refundable = $this->flag($request, 'is_refundable');
            $q = $this->db->prepare('INSERT INTO fin_fee_categories (tenant_id,institution_id,category_code,category_name,description,is_refundable) VALUES (?,?,?,?,?,?)');
            $q->execute([$user['tenant'], $context->institutionId, $code, $name, $description, $refundable]);
        });
    }

    public function createStructure(Request $request): Response
    {
        return $this->mutate($request, 'admission.finance.configure', function (array $user, TenantContext $context) use ($request): void {
            $offeringId = $this->integer($request, 'offering_id');
            $code = strtoupper($this->required($request, 'structure_code', 60));
            $name = $this->required($request, 'structure_name', 150);
            if (!preg_match('/^[A-Z0-9_-]+$/', $code)) throw new \InvalidArgumentException('Structure code may contain only letters, numbers, underscores, and hyphens.');
            $offering = $this->rows('SELECT o.academic_year_id,i.currency_code FROM acad_academic_offerings o INNER JOIN org_institutions i ON i.tenant_id=o.tenant_id AND i.institution_id=o.institution_id WHERE o.tenant_id=? AND o.institution_id=? AND o.offering_id=? AND o.status=\'active\'', [$user['tenant'], $context->institutionId, $offeringId]);
            if ($offering === []) throw new \InvalidArgumentException('Choose an active offering from this institution.');
            $from = $this->date($request, 'effective_from');
            $to = $this->date($request, 'effective_to');
            if ($from !== null && $to !== null && $to < $from) throw new \InvalidArgumentException('Effective-to date cannot be earlier than effective-from date.');
            $q = $this->db->prepare('INSERT INTO fin_fee_structures (tenant_id,institution_id,academic_year_id,offering_id,structure_code,structure_name,currency_code,status,effective_from,effective_to) VALUES (?,?,?,?,?,?,?,\'draft\',?,?)');
            $q->execute([$user['tenant'], $context->institutionId, (int) $offering[0]['academic_year_id'], $offeringId, $code, $name, $offering[0]['currency_code'], $from, $to]);
        });
    }

    public function createStructureItem(Request $request): Response
    {
        return $this->mutate($request, 'admission.finance.configure', function (array $user, TenantContext $context) use ($request): void {
            $structureId = $this->integer($request, 'fee_structure_id');
            $categoryId = $this->integer($request, 'fee_category_id');
            $name = $this->required($request, 'item_name', 150);
            $amount = $this->moneyInput($request, 'amount');
            $frequency = $this->input($request, 'frequency');
            if (!in_array($frequency, ['one_time', 'monthly', 'quarterly', 'term', 'annual', 'custom'], true)) throw new \InvalidArgumentException('Choose a valid fee frequency.');
            $structure = $this->rows('SELECT status FROM fin_fee_structures WHERE tenant_id=? AND institution_id=? AND fee_structure_id=?', [$user['tenant'], $context->institutionId, $structureId]);
            if ($structure === [] || $structure[0]['status'] !== 'draft') throw new \InvalidArgumentException('Fee items can be added only to a draft structure.');
            $category = $this->rows('SELECT fee_category_id FROM fin_fee_categories WHERE tenant_id=? AND institution_id=? AND fee_category_id=? AND is_active=1', [$user['tenant'], $context->institutionId, $categoryId]);
            if ($category === []) throw new \InvalidArgumentException('Choose an active fee category from this institution.');
            $q = $this->db->prepare('INSERT INTO fin_fee_structure_items (tenant_id,institution_id,fee_structure_id,fee_category_id,item_name,amount,frequency,is_mandatory,sort_order) VALUES (?,?,?,?,?,?,?,?,0)');
            $q->execute([$user['tenant'], $context->institutionId, $structureId, $categoryId, $name, $amount, $frequency, $this->flag($request, 'is_mandatory')]);
        });
    }

    public function activateStructure(Request $request): Response
    {
        return $this->mutate($request, 'admission.finance.configure', function (array $user, TenantContext $context) use ($request): void {
            $id = $this->integer($request, 'fee_structure_id');
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT status FROM fin_fee_structures WHERE tenant_id=? AND institution_id=? AND fee_structure_id=? FOR UPDATE');
            $q->execute([$user['tenant'], $context->institutionId, $id]);
            if ($q->fetchColumn() !== 'draft') throw new \InvalidArgumentException('Only a draft fee structure can be activated.');
            $q = $this->db->prepare('SELECT COUNT(*) FROM fin_fee_structure_items WHERE tenant_id=? AND institution_id=? AND fee_structure_id=? AND is_mandatory=1');
            $q->execute([$user['tenant'], $context->institutionId, $id]);
            if ((int) $q->fetchColumn() < 1) throw new \InvalidArgumentException('Add at least one mandatory fee item before activation.');
            $q = $this->db->prepare('SELECT offering_id FROM fin_fee_structures WHERE tenant_id=? AND institution_id=? AND fee_structure_id=? FOR UPDATE');
            $q->execute([$user['tenant'], $context->institutionId, $id]);
            $offeringId = (int) $q->fetchColumn();
            $q = $this->db->prepare('UPDATE fin_fee_structures SET status=\'inactive\' WHERE tenant_id=? AND institution_id=? AND offering_id=? AND status=\'active\'');
            $q->execute([$user['tenant'], $context->institutionId, $offeringId]);
            $q = $this->db->prepare('UPDATE fin_fee_structures SET status=\'active\' WHERE tenant_id=? AND institution_id=? AND fee_structure_id=?');
            $q->execute([$user['tenant'], $context->institutionId, $id]);
            $this->db->commit();
        });
    }

    public function createDemand(Request $request): Response
    {
        return $this->mutateApplication($request, 'admission.finance.demand', function (array $user, TenantContext $context, int $applicationId) use ($request): void {
            $tenant = $user['tenant'];
            $institution = (int) $context->institutionId;
            $this->db->beginTransaction();
            $application = $this->applicationForUpdate($tenant, $institution, $applicationId);
            if ($application['application_status'] !== 'approved') throw new \InvalidArgumentException('Only approved applications can receive an admission fee demand.');
            $structureId = $this->integer($request, 'fee_structure_id');
            $structures = $this->matchingStructures($tenant, $institution, $application, $structureId);
            if ($structures === []) throw new \InvalidArgumentException('The selected active fee structure does not match the student target and academic year.');
            $existing = $this->rows('SELECT fee_demand_id FROM fin_fee_demands WHERE tenant_id=? AND institution_id=? AND application_id=? AND status<>\'cancelled\' FOR UPDATE', [$tenant, $institution, $applicationId]);
            if ($existing !== []) throw new \InvalidArgumentException('An active fee demand already exists for this application.');
            $items = $this->rows('SELECT fee_category_id,item_name,amount FROM fin_fee_structure_items WHERE tenant_id=? AND institution_id=? AND fee_structure_id=? AND is_mandatory=1 ORDER BY sort_order,fee_structure_item_id', [$tenant, $institution, $structureId]);
            if ($items === []) throw new \InvalidArgumentException('The selected fee structure has no mandatory fee items.');
            $gross = 0;
            foreach ($items as $item) $gross += $this->toCents((string) $item['amount']);
            if ($gross < 1) throw new \InvalidArgumentException('The admission demand total must be greater than zero.');
            $demandDate = gmdate('Y-m-d');
            $dueDate = $this->date($request, 'due_date');
            if ($dueDate !== null && $dueDate < $demandDate) throw new \InvalidArgumentException('Due date cannot be earlier than the demand date.');
            $q = $this->db->prepare('INSERT INTO fin_fee_demands (tenant_id,institution_id,fee_structure_id,application_id,demand_number,demand_date,due_date,currency_code,gross_amount,concession_amount,net_amount,status,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,0.00,?,\'issued\',?)');
            $q->execute([$tenant, $institution, $structureId, $applicationId, 'TMP-' . bin2hex(random_bytes(12)), $demandDate, $dueDate, $structures[0]['currency_code'], $this->money($gross), $this->money($gross), $user['id']]);
            $demandId = (int) $this->db->lastInsertId();
            $number = 'ADM-FEE-' . gmdate('Y') . '-' . str_pad((string) $demandId, 7, '0', STR_PAD_LEFT);
            $q = $this->db->prepare('UPDATE fin_fee_demands SET demand_number=? WHERE tenant_id=? AND institution_id=? AND fee_demand_id=?');
            $q->execute([$number, $tenant, $institution, $demandId]);
            $insert = $this->db->prepare('INSERT INTO fin_fee_demand_items (tenant_id,institution_id,fee_demand_id,fee_category_id,item_description,quantity,unit_amount,line_amount) VALUES (?,?,?,?,?,1.00,?,?)');
            foreach ($items as $item) $insert->execute([$tenant, $institution, $demandId, (int) $item['fee_category_id'], $item['item_name'], $item['amount'], $item['amount']]);
            $this->audit($request, $tenant, $institution, $user['id'], 'admission.finance.demand_issued', 'fee_demand', $demandId, ['demand_number' => $number, 'amount' => $this->money($gross)]);
            $this->db->commit();
        });
    }

    public function recordPayment(Request $request): Response
    {
        return $this->mutateDemand($request, 'admission.finance.collect', function (array $user, TenantContext $context, int $demandId) use ($request): int {
            $tenant = $user['tenant'];
            $institution = (int) $context->institutionId;
            $this->db->beginTransaction();
            $q = $this->db->prepare('SELECT d.* FROM fin_fee_demands d WHERE d.tenant_id=? AND d.institution_id=? AND d.fee_demand_id=? FOR UPDATE');
            $q->execute([$tenant, $institution, $demandId]);
            $demand = $q->fetch(PDO::FETCH_ASSOC);
            if (!$demand || !in_array($demand['status'], ['issued', 'partially_paid', 'overdue'], true)) throw new \InvalidArgumentException('This fee demand is not open for payment.');
            $methodId = $this->integer($request, 'payment_method_id');
            $methods = $this->rows('SELECT payment_method_id,requires_reference FROM fin_payment_methods WHERE tenant_id=? AND institution_id=? AND payment_method_id=? AND is_active=1', [$tenant, $institution, $methodId]);
            if ($methods === []) throw new \InvalidArgumentException('Choose an active payment method.');
            $reference = $this->optional($request, 'external_transaction_reference', 190);
            if ($reference === null) throw new \InvalidArgumentException('Enter a unique bank, UPI, card, cheque, or cash voucher reference.');
            $paid = $this->rows('SELECT COALESCE(SUM(pa.allocated_amount),0.00) AS paid FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=? AND pa.institution_id=? AND pa.fee_demand_id=? AND p.status=\'posted\'', [$tenant, $institution, $demandId]);
            $outstanding = $this->toCents((string) $demand['net_amount']) - $this->toCents((string) $paid[0]['paid']);
            $amount = $this->moneyInput($request, 'amount');
            $amountCents = $this->toCents($amount);
            if ($amountCents < 1 || $amountCents > $outstanding) throw new \InvalidArgumentException('Payment amount must be positive and cannot exceed the outstanding balance.');
            $payerName = $this->optional($request, 'payer_name', 190);
            $payerPhone = $this->optional($request, 'payer_phone', 40);
            $notes = $this->optional($request, 'notes', 1000);
            $q = $this->db->prepare('INSERT INTO fin_payments (tenant_id,institution_id,payment_method_id,payment_number,external_transaction_reference,amount,currency_code,status,paid_at,received_by_user_id,payer_name,payer_phone,notes) VALUES (?,?,?,?,?,?,?,\'posted\',UTC_TIMESTAMP(6),?,?,?,?)');
            $q->execute([$tenant, $institution, $methodId, 'TMP-' . bin2hex(random_bytes(12)), $reference, $amount, $demand['currency_code'], $user['id'], $payerName, $payerPhone, $notes]);
            $paymentId = (int) $this->db->lastInsertId();
            $paymentNumber = 'PAY-' . gmdate('Y') . '-' . str_pad((string) $paymentId, 8, '0', STR_PAD_LEFT);
            $q = $this->db->prepare('UPDATE fin_payments SET payment_number=? WHERE tenant_id=? AND institution_id=? AND payment_id=?');
            $q->execute([$paymentNumber, $tenant, $institution, $paymentId]);
            $q = $this->db->prepare('INSERT INTO fin_payment_allocations (tenant_id,institution_id,payment_id,fee_demand_id,allocated_amount) VALUES (?,?,?,?,?)');
            $q->execute([$tenant, $institution, $paymentId, $demandId, $amount]);
            $newPaid = $this->toCents((string) $paid[0]['paid']) + $amountCents;
            $newStatus = $newPaid >= $this->toCents((string) $demand['net_amount']) ? 'paid' : 'partially_paid';
            $q = $this->db->prepare('UPDATE fin_fee_demands SET status=? WHERE tenant_id=? AND institution_id=? AND fee_demand_id=?');
            $q->execute([$newStatus, $tenant, $institution, $demandId]);
            $q = $this->db->prepare('INSERT INTO fin_receipts (tenant_id,institution_id,payment_id,receipt_number,issued_by_user_id) VALUES (?,?,?,?,?)');
            $q->execute([$tenant, $institution, $paymentId, 'TMP-' . bin2hex(random_bytes(12)), $user['id']]);
            $receiptId = (int) $this->db->lastInsertId();
            $receiptNumber = 'RCT-' . gmdate('Y') . '-' . str_pad((string) $receiptId, 8, '0', STR_PAD_LEFT);
            $q = $this->db->prepare('UPDATE fin_receipts SET receipt_number=? WHERE tenant_id=? AND institution_id=? AND receipt_id=?');
            $q->execute([$receiptNumber, $tenant, $institution, $receiptId]);
            $this->audit($request, $tenant, $institution, $user['id'], 'admission.finance.payment_posted', 'payment', $paymentId, ['payment_number' => $paymentNumber, 'amount' => $amount, 'receipt_number' => $receiptNumber]);
            \\EducationERP\\Core\\Accounting\\AccountingSourcePoster::record($this->db,$tenant,$institution,$user['id'],'student_fee_collection',$paymentId,gmdate('Y-m-d'), 'Admission fee collection '.$paymentNumber, $amount, (string)$demand['currency_code']);
            $this->db->commit();
            return $receiptId;
        }, true);
    }

    public function receipt(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.finance.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $receiptId = $this->queryId($request, 'receipt_id');
        $rows = $this->rows(
            'SELECT r.receipt_id,r.receipt_number,r.issued_at,r.status,p.payment_number,p.amount,p.currency_code,p.paid_at,p.payer_name,p.payer_phone,p.external_transaction_reference,m.method_name,d.demand_number,a.application_number,e.enrollment_number,COALESCE(s.first_name,st.first_name) AS first_name,COALESCE(s.middle_name,st.middle_name) AS middle_name,COALESCE(s.last_name,st.last_name) AS last_name,i.institution_name '
            . 'FROM fin_receipts r INNER JOIN fin_payments p ON p.tenant_id=r.tenant_id AND p.institution_id=r.institution_id AND p.payment_id=r.payment_id '
            . 'INNER JOIN fin_payment_methods m ON m.tenant_id=p.tenant_id AND m.institution_id=p.institution_id AND m.payment_method_id=p.payment_method_id '
            . 'INNER JOIN fin_payment_allocations pa ON pa.tenant_id=p.tenant_id AND pa.institution_id=p.institution_id AND pa.payment_id=p.payment_id '
            . 'INNER JOIN fin_fee_demands d ON d.tenant_id=pa.tenant_id AND d.institution_id=pa.institution_id AND d.fee_demand_id=pa.fee_demand_id '
            . 'LEFT JOIN adm_applications a ON a.tenant_id=d.tenant_id AND a.institution_id=d.institution_id AND a.application_id=d.application_id '
            . 'LEFT JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id '
            . 'LEFT JOIN stu_student_enrollments e ON e.tenant_id=d.tenant_id AND e.institution_id=d.institution_id AND e.enrollment_id=d.enrollment_id '
            . 'LEFT JOIN stu_students st ON st.tenant_id=e.tenant_id AND st.student_id=e.student_id '
            . 'INNER JOIN org_institutions i ON i.tenant_id=r.tenant_id AND i.institution_id=r.institution_id '
            . 'WHERE r.tenant_id=? AND r.institution_id=? AND r.receipt_id=? AND r.status=\'issued\' AND p.status=\'posted\'',
            [$user->tenantId, $context->institutionId, $receiptId]
        );
        if ($rows === []) return Response::html('Receipt not found.', 404);
        $receipt = $rows[0];
        $body = '<article class="receipt"><h1>' . $this->e($receipt['institution_name']) . '</h1><h2>Fee receipt</h2><p><strong>Receipt:</strong> ' . $this->e($receipt['receipt_number']) . ' · <strong>Date:</strong> ' . $this->e($receipt['issued_at']) . '</p>'
            . '<p><strong>Student:</strong> ' . $this->e(trim($receipt['first_name'] . ' ' . ($receipt['middle_name'] ?? '') . ' ' . ($receipt['last_name'] ?? ''))) . '</p>'
            . '<p><strong>Application:</strong> ' . $this->e((string) ($receipt['application_number'] ?? '—')) . ' · <strong>Enrollment:</strong> ' . $this->e((string) ($receipt['enrollment_number'] ?? '—')) . ' · <strong>Demand:</strong> ' . $this->e($receipt['demand_number']) . '</p>'
            . '<p><strong>Payment no.:</strong> ' . $this->e($receipt['payment_number']) . ' · <strong>Method:</strong> ' . $this->e($receipt['method_name']) . '</p>'
            . '<p><strong>Payer:</strong> ' . $this->e((string) ($receipt['payer_name'] ?? '—')) . ' · <strong>Phone:</strong> ' . $this->e((string) ($receipt['payer_phone'] ?? '—')) . '</p>'
            . '<p><strong>Reference:</strong> ' . $this->e((string) ($receipt['external_transaction_reference'] ?? '—')) . '</p>'
            . '<h2>Amount received: ' . $this->e($receipt['currency_code'] . ' ' . $receipt['amount']) . '</h2><p>Payment recorded as received by the institution.</p><p><a href="/admissions/finance/receipt/pdf?institution_id=' . (int) $context->institutionId . '&receipt_id=' . $receiptId . '">Download PDF receipt</a></p><button onclick="window.print()">Print receipt</button></article>'
            . '<p><a href="/admissions/finance?institution_id=' . (int) $context->institutionId . '">Back to admission finance</a></p>';
        return $this->page($body, $context, 'Fee receipt');
    }

    public function downloadReceiptPdf(Request $request): Response
    {
        $scope = $this->scope($request, 'admission.finance.view');
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $receiptId = $this->queryId($request, 'receipt_id');
        $rows = $this->rows(
            'SELECT r.receipt_number,r.issued_at,p.payment_number,p.amount,p.currency_code,p.payer_name,p.payer_phone,p.external_transaction_reference,m.method_name,d.demand_number,a.application_number,e.enrollment_number,COALESCE(s.first_name,st.first_name) AS first_name,COALESCE(s.middle_name,st.middle_name) AS middle_name,COALESCE(s.last_name,st.last_name) AS last_name,i.institution_name '
            . 'FROM fin_receipts r INNER JOIN fin_payments p ON p.tenant_id=r.tenant_id AND p.institution_id=r.institution_id AND p.payment_id=r.payment_id '
            . 'INNER JOIN fin_payment_methods m ON m.tenant_id=p.tenant_id AND m.institution_id=p.institution_id AND m.payment_method_id=p.payment_method_id '
            . 'INNER JOIN fin_payment_allocations pa ON pa.tenant_id=p.tenant_id AND pa.institution_id=p.institution_id AND pa.payment_id=p.payment_id '
            . 'INNER JOIN fin_fee_demands d ON d.tenant_id=pa.tenant_id AND d.institution_id=pa.institution_id AND d.fee_demand_id=pa.fee_demand_id '
            . 'LEFT JOIN adm_applications a ON a.tenant_id=d.tenant_id AND a.institution_id=d.institution_id AND a.application_id=d.application_id '
            . 'LEFT JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id '
            . 'LEFT JOIN stu_student_enrollments e ON e.tenant_id=d.tenant_id AND e.institution_id=d.institution_id AND e.enrollment_id=d.enrollment_id '
            . 'LEFT JOIN stu_students st ON st.tenant_id=e.tenant_id AND st.student_id=e.student_id '
            . 'INNER JOIN org_institutions i ON i.tenant_id=r.tenant_id AND i.institution_id=r.institution_id '
            . 'WHERE r.tenant_id=? AND r.institution_id=? AND r.receipt_id=? AND r.status=\'issued\' AND p.status=\'posted\'',
            [$user->tenantId, $context->institutionId, $receiptId]
        );
        if ($rows === []) return Response::html('Receipt not found.', 404);
        $pdf = FeeReceiptPdf::render($rows[0]);
        $filename = 'fee-receipt-' . preg_replace('/[^A-Za-z0-9-]/', '-', (string) $rows[0]['receipt_number']) . '.pdf';
        return Response::download($pdf, $filename, 'application/pdf');
    }

    public function confirmEnrollment(Request $request): Response
    {
        return $this->mutateApplication($request, 'admission.enrollment.create', function (array $user, TenantContext $context, int $applicationId) use ($request): void {
            $tenant = $user['tenant'];
            $institution = (int) $context->institutionId;
            $this->db->beginTransaction();
            $application = $this->applicationForUpdate($tenant, $institution, $applicationId);
            if ($application['application_status'] !== 'approved') throw new \InvalidArgumentException('Only approved applications can be enrolled.');
            $demand = $this->rows('SELECT d.*,f.offering_id FROM fin_fee_demands d INNER JOIN fin_fee_structures f ON f.tenant_id=d.tenant_id AND f.institution_id=d.institution_id AND f.fee_structure_id=d.fee_structure_id WHERE d.tenant_id=? AND d.institution_id=? AND d.application_id=? AND d.status=\'paid\' FOR UPDATE', [$tenant, $institution, $applicationId]);
            if ($demand === []) throw new \InvalidArgumentException('Full payment of the admission fee demand is required before enrollment.');
            $inquiryStudent = $this->rows('SELECT * FROM adm_inquiry_students WHERE tenant_id=? AND institution_id=? AND inquiry_id=? AND inquiry_student_id=? FOR UPDATE', [$tenant, $institution, (int) $application['inquiry_id'], (int) $application['inquiry_student_id']]);
            if ($inquiryStudent === []) throw new \InvalidArgumentException('The prospective student record is unavailable.');
            $studentId = (int) ($inquiryStudent[0]['student_id'] ?? 0);
            if ($studentId < 1) {
                $contact = $this->rows('SELECT first_name,last_name,phone,email,contact_type,relationship_label FROM adm_inquiry_contacts WHERE tenant_id=? AND institution_id=? AND inquiry_id=? ORDER BY is_primary DESC,contact_id LIMIT 1', [$tenant, $institution, (int) $application['inquiry_id']]);
                $phone = $contact[0]['phone'] ?? null;
                $email = $contact[0]['email'] ?? null;
                $q = $this->db->prepare('INSERT INTO stu_students (tenant_id,student_number,first_name,middle_name,last_name,date_of_birth,gender,primary_phone,primary_email,status) VALUES (?,?,?,?,?,?,?,?,?,\'active\')');
                $q->execute([$tenant, 'TMP-' . bin2hex(random_bytes(12)), $inquiryStudent[0]['first_name'], $inquiryStudent[0]['middle_name'], $inquiryStudent[0]['last_name'], $inquiryStudent[0]['date_of_birth'], $inquiryStudent[0]['gender'], $phone, $email]);
                $studentId = (int) $this->db->lastInsertId();
                $studentNumber = 'STU-' . gmdate('Y') . '-' . str_pad((string) $studentId, 7, '0', STR_PAD_LEFT);
                $q = $this->db->prepare('UPDATE stu_students SET student_number=? WHERE tenant_id=? AND student_id=?');
                $q->execute([$studentNumber, $tenant, $studentId]);
                $q = $this->db->prepare('INSERT INTO stu_student_status_history (tenant_id,student_id,old_status,new_status,reason,changed_by_user_id) VALUES (?, ?, \'prospective\', \'active\', ?, ?)');
                $q->execute([$tenant, $studentId, 'Admission confirmed from application ' . $application['application_number'], $user['id']]);
                $q = $this->db->prepare('UPDATE adm_inquiry_students SET student_id=? WHERE tenant_id=? AND institution_id=? AND inquiry_id=? AND inquiry_student_id=?');
                $q->execute([$studentId, $tenant, $institution, (int) $application['inquiry_id'], (int) $application['inquiry_student_id']]);
                if ($contact !== []) {
                    $q = $this->db->prepare('INSERT INTO stu_guardians (tenant_id,first_name,last_name,phone,email) VALUES (?,?,?,?,?)');
                    $q->execute([$tenant, $contact[0]['first_name'], $contact[0]['last_name'], $contact[0]['phone'], $contact[0]['email']]);
                    $guardianId = (int) $this->db->lastInsertId();
                    $relationship = $contact[0]['relationship_label'] ?: $contact[0]['contact_type'];
                    $q = $this->db->prepare('INSERT INTO stu_student_guardians (tenant_id,student_id,guardian_id,relationship_type,is_primary_contact,is_financial_responsible) VALUES (?,?,?,?,1,1)');
                    $q->execute([$tenant, $studentId, $guardianId, mb_substr((string) $relationship, 0, 50)]);
                }
            } else {
                $q = $this->db->prepare('SELECT status FROM stu_students WHERE tenant_id=? AND student_id=? AND deleted_at IS NULL FOR UPDATE');
                $q->execute([$tenant, $studentId]);
                $oldStudentStatus = $q->fetchColumn();
                if ($oldStudentStatus === false || in_array($oldStudentStatus, ['archived', 'graduated', 'withdrawn'], true)) {
                    throw new \InvalidArgumentException('The linked student identity is not eligible for reactivation.');
                }
                if ($oldStudentStatus !== 'active') {
                    $q = $this->db->prepare('UPDATE stu_students SET status=\'active\' WHERE tenant_id=? AND student_id=?');
                    $q->execute([$tenant, $studentId]);
                    $q = $this->db->prepare('INSERT INTO stu_student_status_history (tenant_id,student_id,old_status,new_status,reason,changed_by_user_id) VALUES (?,?,?,?,?,?)');
                    $q->execute([$tenant, $studentId, $oldStudentStatus, 'active', 'Admission confirmed from application ' . $application['application_number'], $user['id']]);
                }
            }

            $paidRows = $this->rows('SELECT COALESCE(SUM(pa.allocated_amount),0.00) AS paid FROM fin_payment_allocations pa INNER JOIN fin_payments p ON p.tenant_id=pa.tenant_id AND p.institution_id=pa.institution_id AND p.payment_id=pa.payment_id WHERE pa.tenant_id=? AND pa.institution_id=? AND pa.fee_demand_id=? AND p.status=\'posted\'', [$tenant, $institution, (int) $demand[0]['fee_demand_id']]);
            if ($this->toCents((string) $paidRows[0]['paid']) < $this->toCents((string) $demand[0]['net_amount'])) throw new \InvalidArgumentException('The recorded posted payments do not cover the full admission demand.');
            $offeringId = (int) $demand[0]['offering_id'];
            $q = $this->db->prepare('SELECT offering_id FROM acad_academic_offerings WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND offering_id=? AND status=\'active\'');
            $q->execute([$tenant, $institution, (int) $application['academic_year_id'], $offeringId]);
            if ($q->fetchColumn() === false) throw new \InvalidArgumentException('The fee structure offering is no longer active for this academic year.');
            $q = $this->db->prepare('SELECT enrollment_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND academic_year_id=? AND student_id=? AND status=\'active\' FOR UPDATE');
            $q->execute([$tenant, $institution, (int) $application['academic_year_id'], $studentId]);
            if ($q->fetchColumn() !== false) throw new \InvalidArgumentException('This student already has an active enrollment for the academic year.');
            $q = $this->db->prepare('INSERT INTO stu_student_enrollments (tenant_id,institution_id,student_id,academic_year_id,offering_id,enrollment_number,enrollment_date,status) VALUES (?,?,?,?,?,?,UTC_DATE(),\'active\')');
            $q->execute([$tenant, $institution, $studentId, (int) $application['academic_year_id'], $offeringId, 'TMP-' . bin2hex(random_bytes(12))]);
            $enrollmentId = (int) $this->db->lastInsertId();
            $enrollmentNumber = 'ENR-' . gmdate('Y') . '-' . str_pad((string) $enrollmentId, 7, '0', STR_PAD_LEFT);
            $q = $this->db->prepare('UPDATE stu_student_enrollments SET enrollment_number=? WHERE tenant_id=? AND institution_id=? AND enrollment_id=?');
            $q->execute([$enrollmentNumber, $tenant, $institution, $enrollmentId]);
            $q = $this->db->prepare('INSERT INTO stu_student_enrollment_history (tenant_id,institution_id,enrollment_id,event_type,new_status,event_notes,changed_by_user_id) VALUES (?,?,?,\'created\',\'active\',?,?)');
            $q->execute([$tenant, $institution, $enrollmentId, 'Admission confirmed from application ' . $application['application_number'], $user['id']]);
            $q = $this->db->prepare('SELECT business_status_id FROM adm_business_statuses WHERE tenant_id=? AND institution_id=? AND status_code=\'enrolled\' AND is_active=1 LIMIT 1');
            $q->execute([$tenant, $institution]);
            $enrolledStatusId = $q->fetchColumn();
            if ($enrolledStatusId !== false) {
                $q = $this->db->prepare('UPDATE adm_inquiries SET business_status_id=? WHERE tenant_id=? AND institution_id=? AND inquiry_id=?');
                $q->execute([(int) $enrolledStatusId, $tenant, $institution, (int) $application['inquiry_id']]);
            }
            $q = $this->db->prepare('UPDATE adm_applications SET application_status=\'enrolled\' WHERE tenant_id=? AND institution_id=? AND application_id=?');
            $q->execute([$tenant, $institution, $applicationId]);
            $this->audit($request, $tenant, $institution, $user['id'], 'admission.enrollment.confirmed', 'student_enrollment', $enrollmentId, ['enrollment_number' => $enrollmentNumber, 'student_id' => $studentId, 'application_id' => $applicationId]);
            $this->db->commit();
        });
    }

    private function matchingStructures(int $tenant, int $institution, array $application, ?int $structureId = null): array
    {
        $target = $application['target_class_id'] !== null
            ? 'o.class_id=s.target_class_id'
            : 'o.program_id=s.target_program_id';
        $sql = 'SELECT f.fee_structure_id,f.structure_name,f.currency_code,o.offering_name FROM fin_fee_structures f '
            . 'INNER JOIN acad_academic_offerings o ON o.tenant_id=f.tenant_id AND o.institution_id=f.institution_id AND o.academic_year_id=f.academic_year_id AND o.offering_id=f.offering_id '
            . 'INNER JOIN adm_inquiry_students s ON s.tenant_id=? AND s.institution_id=? AND s.inquiry_student_id=? '
            . 'WHERE f.tenant_id=? AND f.institution_id=? AND f.academic_year_id=? AND f.status=\'active\' AND o.status=\'active\' AND (f.effective_from IS NULL OR f.effective_from<=UTC_DATE()) AND (f.effective_to IS NULL OR f.effective_to>=UTC_DATE()) AND (s.target_medium_id IS NULL OR o.medium_id=s.target_medium_id) AND (s.target_stream_id IS NULL OR o.stream_id=s.target_stream_id) AND ' . $target;
        $params = [$tenant, $institution, (int) $application['inquiry_student_id'], $tenant, $institution, (int) $application['academic_year_id']];
        if ($structureId !== null) {
            $sql .= ' AND f.fee_structure_id=?';
            $params[] = $structureId;
        }
        $sql .= ' ORDER BY f.structure_name';
        return $this->rows($sql, $params);
    }

    private function applicationRow(int $tenant, int $institution, int $id): ?array
    {
        $rows = $this->rows(
            'SELECT a.*,s.first_name,s.middle_name,s.last_name,s.date_of_birth,s.gender,s.target_class_id,s.target_program_id,s.inquiry_student_id,i.inquiry_id,y.year_name '
            . 'FROM adm_applications a INNER JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id '
            . 'INNER JOIN acad_academic_years y ON y.tenant_id=a.tenant_id AND y.institution_id=a.institution_id AND y.academic_year_id=a.academic_year_id '
            . 'INNER JOIN adm_inquiries i ON i.tenant_id=a.tenant_id AND i.institution_id=a.institution_id AND i.inquiry_id=a.inquiry_id '
            . 'WHERE a.tenant_id=? AND a.institution_id=? AND a.application_id=?',
            [$tenant, $institution, $id]
        );
        return $rows[0] ?? null;
    }

    private function applicationForUpdate(int $tenant, int $institution, int $id): array
    {
        $q = $this->db->prepare('SELECT a.application_id,a.application_number,a.application_status,a.academic_year_id,a.inquiry_id,a.inquiry_student_id,s.target_class_id,s.target_program_id FROM adm_applications a INNER JOIN adm_inquiry_students s ON s.tenant_id=a.tenant_id AND s.institution_id=a.institution_id AND s.inquiry_id=a.inquiry_id AND s.inquiry_student_id=a.inquiry_student_id WHERE a.tenant_id=? AND a.institution_id=? AND a.application_id=? FOR UPDATE');
        $q->execute([$tenant, $institution, $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new \InvalidArgumentException('Application not found.');
        return $row;
    }

    private function mutateApplication(Request $request, string $permission, callable $action): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, $permission);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $id = $this->inputId($request, 'application_id');
        if ($id < 1) return Response::html('Application not found.', 404);
        try {
            $action(['tenant' => $user->tenantId, 'id' => $user->userId], $context, $id);
        } catch (\InvalidArgumentException $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->error($context, $exception->getMessage(), 422, $id);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Admission finance workflow failed: ' . $exception->getMessage());
            return $this->error($context, 'The admission finance operation could not be completed. Check for duplicate references or existing records.', 409, $id);
        }
        return Response::redirect('/admissions/finance/application?institution_id=' . $context->institutionId . '&application_id=' . $id);
    }

    private function mutateDemand(Request $request, string $permission, callable $action, bool $returnReceipt = false): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, $permission);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        $id = $this->inputId($request, 'fee_demand_id');
        if ($id < 1) return Response::html('Fee demand not found.', 404);
        try {
            $result = $action(['tenant' => $user->tenantId, 'id' => $user->userId], $context, $id);
        } catch (\InvalidArgumentException $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->error($context, $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Admission payment failed: ' . $exception->getMessage());
            return $this->error($context, 'The payment could not be recorded. Verify the payment reference and outstanding balance.', 409);
        }
        if ($returnReceipt && is_int($result)) return Response::redirect('/admissions/finance/receipt?institution_id=' . $context->institutionId . '&receipt_id=' . $result);
        return Response::redirect('/admissions/finance?institution_id=' . $context->institutionId);
    }

    private function mutate(Request $request, string $permission, callable $action): Response
    {
        if (!$this->csrf($request)) return Response::html('Invalid session token.', 419);
        $scope = $this->scope($request, $permission);
        if ($scope instanceof Response) return $scope;
        [$user, $context] = $scope;
        try {
            $action(['tenant' => $user->tenantId, 'id' => $user->userId], $context);
        } catch (\InvalidArgumentException $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            return $this->error($context, $exception->getMessage(), 422);
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('Admission fee configuration failed: ' . $exception->getMessage());
            return $this->error($context, 'The fee configuration could not be saved. Check codes and duplicate fee categories.', 409);
        }
        return Response::redirect('/admissions/finance?institution_id=' . $context->institutionId);
    }

    private function scope(Request $request, string $permission): array|Response
    {
        $user = (new AuthenticationGuard($this->db))->user();
        if (!$user) return Response::redirect('/login');
        $institution = $this->queryId($request, 'institution_id');
        if ($institution < 1) return Response::html('Choose an institution first.', 400);
        try {
            $context = (new TenantContextResolver($this->db))->forInstitution($user, $institution);
            if (!(new AuthorizationService($this->db))->allows($user, $permission, $context)) return Response::html('You do not have permission or the admissions module is not enabled.', 403);
        } catch (AuthorizationException) {
            return Response::html('You are not authorized for this institution.', 403);
        }
        return [$user, $context];
    }

    private function allows($user, TenantContext $context, string $permission): bool
    {
        return (new AuthorizationService($this->db))->allows($user, $permission, $context);
    }

    private function seedPaymentMethods(int $tenant, int $institution): void
    {
        $q = $this->db->prepare('SELECT COUNT(*) FROM fin_payment_methods WHERE tenant_id=? AND institution_id=?');
        $q->execute([$tenant, $institution]);
        if ((int) $q->fetchColumn() === 0) {
            $insert = $this->db->prepare('INSERT IGNORE INTO fin_payment_methods (tenant_id,institution_id,method_code,method_name,requires_reference,is_active) VALUES (?,?,?,?,?,1)');
            foreach ([['CASH','Cash',1],['BANK','Bank transfer',1],['CHEQUE','Cheque',1],['CARD','Card terminal',1],['UPI','UPI',1]] as [$code,$name,$reference]) {
                $insert->execute([$tenant, $institution, $code, $name, $reference]);
            }
        }
        $requiredReference = $this->db->prepare('UPDATE fin_payment_methods SET requires_reference=1 WHERE tenant_id=? AND institution_id=? AND is_active=1');
        $requiredReference->execute([$tenant, $institution]);
    }

    private function audit(Request $request, int $tenant, int $institution, int $userId, string $event, string $entity, int $entityId, array $after): void
    {
        $ip = $request->server('REMOTE_ADDR');
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) $ip = null;
        $agent = $request->header('user-agent');
        if ($agent !== null) $agent = mb_substr($agent, 0, 500);
        $q = $this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id,ip_address,user_agent,after_data) VALUES (?,?,?,?,?,?,?,INET6_ATON(?),?,?)');
        $q->execute([$tenant, $institution, $userId, $event, 'admissions', $entity, (string) $entityId, $ip, $agent, json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    private function rows(string $sql, array $params): array
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hidden(TenantContext $context): string
    {
        return '<input type="hidden" name="institution_id" value="' . (int) $context->institutionId . '"><input type="hidden" name="_csrf" value="' . $this->e(CsrfTokenManager::token()) . '">';
    }

    private function page(string $body, TenantContext $context, string $title): Response
    {
        $institution = (int) $context->institutionId;
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $this->e($title) . '</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1200px;margin:2rem auto;padding:1.5rem;background:white;border-radius:12px}nav,.grid{display:flex;gap:1rem;flex-wrap:wrap}a{color:#1d4ed8}section{border-top:1px solid #dbe2ea;margin-top:2rem;padding-top:1rem}form{padding:1rem;border:1px solid #dbe2ea;border-radius:8px;margin:.7rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr))}label{display:flex;flex-direction:column;gap:.35rem}input,select,textarea{font:inherit;padding:.55rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.65rem 1rem;background:#1d4ed8;color:white;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.6rem;border-bottom:1px solid #e2e8f0}.receipt{max-width:760px;margin:1rem auto;padding:2rem;border:1px solid #9aa7b8}@media print{body{background:white}.receipt{border:0}button,nav,p a{display:none}}</style></head><body><main><nav><a href="/dashboard">Dashboard</a><a href="/admissions/inquiries?institution_id=' . $institution . '">Inquiries</a><a href="/admissions/applications?institution_id=' . $institution . '">Applications</a><a href="/admissions/finance?institution_id=' . $institution . '">Admission finance</a><a href="/admissions/finance/installments?institution_id=' . $institution . '">Installments</a><a href="/admissions/refunds?institution_id=' . $institution . '">Refunds</a><a href="/admissions/concessions?institution_id=' . $institution . '">Concessions</a></nav>' . $body . '</main></body></html>';
        return Response::html($html);
    }

    private function error(TenantContext $context, string $message, int $status, int $applicationId = 0): Response
    {
        $back = $applicationId > 0
            ? '/admissions/finance/application?institution_id=' . (int) $context->institutionId . '&application_id=' . $applicationId
            : '/admissions/finance?institution_id=' . (int) $context->institutionId;
        return Response::html('<h1>Unable to complete operation</h1><p>' . $this->e($message) . '</p><a href="' . $back . '">Return to admission finance</a>', $status);
    }

    private function options(array $rows, string $idField, callable $label): string
    {
        $html = '';
        foreach ($rows as $row) $html .= '<option value="' . (int) $row[$idField] . '">' . $this->e($label($row)) . '</option>';
        return $html;
    }

    private function integer(Request $request, string $key): int
    {
        $value = $request->input($key, '');
        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : throw new \InvalidArgumentException('Select a valid record.');
    }

    private function inputId(Request $request, string $key): int
    {
        $value = $request->input($key, '');
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function queryId(Request $request, string $key): int
    {
        $value = $request->input($key, 0);
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    private function input(Request $request, string $key): string
    {
        $value = $request->input($key, '');
        return is_scalar($value) ? (string) $value : '';
    }

    private function required(Request $request, string $key, int $max): string
    {
        $value = trim($this->input($request, $key));
        if ($value === '' || mb_strlen($value) > $max) throw new \InvalidArgumentException('Complete all required fields within the allowed length.');
        return $value;
    }

    private function optional(Request $request, string $key, int $max): ?string
    {
        $value = trim($this->input($request, $key));
        if (mb_strlen($value) > $max) throw new \InvalidArgumentException('A field exceeds its allowed length.');
        return $value === '' ? null : $value;
    }

    private function flag(Request $request, string $key): int
    {
        return $this->input($request, $key) === '1' ? 1 : 0;
    }

    private function moneyInput(Request $request, string $key): string
    {
        $value = trim($this->input($request, $key));
        if (!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/', $value)) throw new \InvalidArgumentException('Enter a valid amount with up to two decimal places.');
        preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $parts);
        return $parts[1] . '.' . str_pad($parts[2] ?? '', 2, '0');
    }

    private function toCents(string $value): int
    {
        if (!preg_match('/^(\d{1,11})(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new \InvalidArgumentException('A stored financial amount is invalid.');
        }
        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function date(Request $request, string $key): ?string
    {
        $value = trim($this->input($request, $key));
        if ($value === '') return null;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) throw new \InvalidArgumentException('Enter a valid date.');
        return $value;
    }

    private function csrf(Request $request): bool
    {
        $token = $request->input('_csrf');
        return is_string($token) && CsrfTokenManager::isValid($token);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
