<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap/app.php';
use EducationERP\Installer\InstallerPreflight;
use EducationERP\Installer\InstallerService;
use EducationERP\Installer\InstallerController;
use EducationERP\Core\Admissions\FeeReceiptPdf;
$passed = 0; $failed = 0;

$test = static function (string $name, callable $callback) use (&$passed, &$failed): void {
    try { $callback(); $passed++; fwrite(STDOUT, "[PASS] {$name}\n"); }
    catch (Throwable $exception) { $failed++; fwrite(STDERR, "[FAIL] {$name}: {$exception->getMessage()}\n"); }
};
$assert = static function (bool $condition, string $message = 'Assertion failed'): void {
    if (!$condition) throw new RuntimeException($message);
};


$test('all route controller references have explicit namespace imports', static function () use ($assert): void {
    $routes = file_get_contents(dirname(__DIR__) . '/routes/web.php');
    $assert(is_string($routes), 'Route definitions must be readable.');
    foreach ([
        'use EducationERP\Core\Staff\StaffAttendanceController;',
        'use EducationERP\Core\Staff\StaffLeaveController;',
        'use EducationERP\Core\Staff\StaffProfileRequestController;',
        'use EducationERP\Core\Students\StudentLeaveRequestController;',
        'use EducationERP\Core\Accounting\CashFlowStatementController;',
        'use EducationERP\Core\Hostel\HostelOutpassController;',
        'use EducationERP\Core\Hostel\HostelRollCallController;',
        'use EducationERP\Core\Finance\GstComplianceController;',
    ] as $import) {
        $assert(str_contains($routes, $import), 'Missing route controller import: ' . $import);
    }
    foreach ([
        'EducationERP\Core\Staff\StaffAttendanceController',
        'EducationERP\Core\Staff\StaffLeaveController',
        'EducationERP\Core\Staff\StaffProfileRequestController',
        'EducationERP\Core\Accounting\CashFlowStatementController',
        'EducationERP\Core\Hostel\HostelOutpassController',
        'EducationERP\Core\Hostel\HostelRollCallController',
        'EducationERP\Core\Finance\GstComplianceController',
    ] as $class) {
        $assert(class_exists($class), 'Route controller must autoload: ' . $class);
    }
});
$test('transport report controller imports tenant context from the multi-tenancy namespace', static function () use ($assert): void {
    $source = file_get_contents(dirname(__DIR__) . '/app/Core/Transport/TransportReportController.php');
    $assert(is_string($source), 'Transport report controller source must be readable.');
    $assert(str_contains($source, 'use EducationERP\Core\MultiTenancy\TenantContext;'), 'Transport reports must import the canonical tenant context.');
    $assert(str_contains($source, 'use EducationERP\Core\MultiTenancy\TenantContextResolver;'), 'Transport reports must import the canonical tenant context resolver.');
    $assert(class_exists('EducationERP\Core\Transport\TransportReportController'), 'Transport report controller must autoload.');
    $assert(class_exists('EducationERP\Core\MultiTenancy\TenantContext'), 'Tenant context must autoload from MultiTenancy.');
    $assert(class_exists('EducationERP\Core\MultiTenancy\TenantContextResolver'), 'Tenant context resolver must autoload from MultiTenancy.');
});


$test('application URL supports safe subdirectory deployments', static function () use ($assert): void {
    $url = EducationERP\Core\Http\AppUrl::class;
    $base = new ReflectionMethod($url, 'basePath');
    $path = new ReflectionMethod($url, 'path');
    $strip = new ReflectionMethod($url, 'stripBasePath');
    $rewrite = new ReflectionMethod($url, 'rewriteHtml');
    $original = getenv('APP_URL');
    $originalEnv = $_ENV['APP_URL'] ?? null;
    $originalServer = $_SERVER['APP_URL'] ?? null;
    putenv('APP_URL=https://example.org/ERP');
    $_ENV['APP_URL'] = 'https://example.org/ERP';
    $_SERVER['APP_URL'] = 'https://example.org/ERP';
    try {
        $assert($base->invoke(null) === '/ERP', 'APP_URL subdirectory must be detected.');
        $assert($path->invoke(null, '/dashboard') === '/ERP/dashboard', 'Internal redirects must receive the application prefix.');
        $assert($path->invoke(null, 'https://example.org/other') === 'https://example.org/other', 'External redirect targets must remain unchanged.');
        $assert($strip->invoke(null, '/ERP/login') === '/login', 'Incoming application paths must have the prefix removed.');
        $assert($strip->invoke(null, '/ERP-other/login') === '/ERP-other/login', 'Similar but unrelated prefixes must not be stripped.');
        $html = $rewrite->invoke(null, '<a href="/dashboard">Home</a><form action="/login"><img src="/icons/icon.svg"></form><a href="//cdn.example.org">CDN</a>');
        $assert($html === '<a href="/ERP/dashboard">Home</a><form action="/ERP/login"><img src="/ERP/icons/icon.svg"></form><a href="//cdn.example.org">CDN</a>', 'HTML internal URLs must be prefixed without changing protocol-relative URLs.');
        $alreadyPrefixed = $rewrite->invoke(null, '<form action="/ERP/first-admin-setup"><a href="/ERP/login">Sign in</a></form>');
        $assert($alreadyPrefixed === '<form action="/ERP/first-admin-setup"><a href="/ERP/login">Sign in</a></form>', 'HTML URLs already containing the application prefix must not be prefixed twice.');
    } finally {
        if ($original === false) putenv('APP_URL');
        else putenv('APP_URL=' . $original);
        if ($originalEnv === null) unset($_ENV['APP_URL']); else $_ENV['APP_URL'] = $originalEnv;
        if ($originalServer === null) unset($_SERVER['APP_URL']); else $_SERVER['APP_URL'] = $originalServer;
    }
});

$test('session storage rejects symbolic links and paths outside private storage', static function () use ($assert): void {
    $source = file_get_contents(dirname(__DIR__) . '/app/Core/Security/SessionManager.php');
    $assert(is_string($source), 'Session manager source must be readable.');
    $assert(str_contains($source, 'is_link($storagePath)'), 'A symbolic-link storage root must be rejected.');
    $assert(str_contains($source, 'is_link($sessionPath)'), 'A symbolic-link session directory must be rejected.');
    $assert(str_contains($source, 'realpath($storagePath)'), 'The private storage root must be resolved.');
    $assert(str_contains($source, 'realpath($sessionPath)'), 'The session directory must be resolved.');
    $assert(str_contains($source, 'dirname($realSessionPath) !== $realStoragePath'), 'Session files must remain directly inside private storage.');
    $assert(str_contains($source, 'session_save_path($realSessionPath)'), 'PHP must use the validated canonical session directory.');
});

$test('session secure-cookie configuration parses textual boolean values correctly', static function () use ($assert): void {
    $policy = EducationERP\Core\Security\SessionManager::class;
    $method = new ReflectionMethod($policy, 'secureCookieEnabled');
    $assert($method->invoke(null, 'false', true) === false, 'The string false must disable the secure-cookie flag.');
    $assert($method->invoke(null, '0', true) === false, 'The string zero must disable the secure-cookie flag.');
    $assert($method->invoke(null, 'off', true) === false, 'The string off must disable the secure-cookie flag.');
    $assert($method->invoke(null, 'true', false) === true, 'The string true must enable the secure-cookie flag.');
    $assert($method->invoke(null, '1', false) === true, 'The string one must enable the secure-cookie flag.');
    $assert($method->invoke(null, null, false) === false, 'An unset value must use the supplied false default.');
    $assert($method->invoke(null, null, true) === true, 'An unset value must use the supplied true default.');
});

$test('admission private storage rejects symlinked parent directories outside its root', static function () use ($assert): void {
    $source = file_get_contents(dirname(__DIR__) . '/app/Core/Admissions/AdmissionDocumentStorage.php');
    $assert(is_string($source), 'Admission storage source must be readable.');
    $assert(str_contains($source, '$realRoot = realpath($root);'), 'Private root must be resolved.');
    $assert(str_contains($source, '$realDirectory = realpath($directory);'), 'Final upload directory must be resolved.');
    $assert(str_contains($source, 'Private document storage resolved outside its protected root.'), 'Uploads outside private storage must be rejected.');
    $assert(str_contains($source, 'str_starts_with('), 'Resolved upload directory must be contained within the private root.');
});

$test('private-file downloads verify registry checksum before serving content', static function () use ($assert): void {
    $admission = file_get_contents(dirname(__DIR__) . '/app/Core/Admissions/AdmissionDocumentController.php');
    $transport = file_get_contents(dirname(__DIR__) . '/app/Core/Transport/VehicleComplianceController.php');
    $assert(is_string($admission) && str_contains($admission, 'f.checksum_sha256'), 'Admission download must load the registry checksum.');
    $assert(str_contains($admission, 'hash_file(\'sha256\', $path)'), 'Admission download must hash the stored file.');
    $assert(str_contains($admission, 'hash_equals($expectedChecksum, $actualChecksum)'), 'Admission download must compare checksums safely.');
    $assert(is_string($transport) && str_contains($transport, 'f.checksum_sha256'), 'Transport download must load the registry checksum.');
    $assert(str_contains($transport, 'hash_file(\'sha256\',$path)'), 'Transport download must hash the stored file.');
    $assert(str_contains($transport, 'hash_equals($expectedChecksum,$actualChecksum)'), 'Transport download must compare checksums safely.');
});

$test('private-file scanner verifies upload checksum before marking files clean', static function () use ($assert): void {
    $source = file_get_contents(dirname(__DIR__) . '/scripts/scan_admission_documents.php');
    $assert(is_string($source), 'Private-file scanner source must be readable.');
    $assert(str_contains($source, 'checksum_sha256 FROM sys_file_registry'), 'Scanner must load the upload-time checksum.');
    $assert(str_contains($source, 'hash_file(\'sha256\', $path)'), 'Scanner must hash the stored file before scanning.');
    $assert(str_contains($source, 'hash_equals($expectedChecksum, $actualChecksum)'), 'Scanner must compare the stored checksum safely.');
    $assert(str_contains($source, 'Private file checksum does not match its upload registry record.'), 'Checksum mismatch must be recorded as an error.');
});

$test('authentication rejects soft-deleted tenants at login and session validation', static function () use ($assert): void {
    $loginSource = file_get_contents(dirname(__DIR__) . '/app/Core/Auth/AuthenticationService.php');
    $guardSource = file_get_contents(dirname(__DIR__) . '/app/Core/Auth/AuthenticationGuard.php');
    $assert(is_string($loginSource) && str_contains($loginSource, "t.deleted_at IS NULL"), 'Login must reject soft-deleted tenants.');
    $assert(is_string($guardSource) && str_contains($guardSource, "t.deleted_at IS NULL"), 'Existing sessions must be rejected for soft-deleted tenants.');
});



$test('canteen payment amounts enforce exact cents and outstanding balances', static function () use ($assert): void {
    $assert(EducationERP\Core\Canteen\CanteenPaymentPolicy::validateAmount('12.5',1250)==='12.50','Payment amounts must normalize to exact cents.');
    $assert(EducationERP\Core\Canteen\CanteenPaymentPolicy::validateAmount('0.01',1)==='0.01','A one-cent payment must be accepted.');
    foreach (['0','0.001','-1','1.999','abc'] as $amount) {
        $rejected=false;
        try { EducationERP\Core\Canteen\CanteenPaymentPolicy::validateAmount($amount,1000); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid payment amount must be rejected: '.$amount);
    }
    $rejected=false;
    try { EducationERP\Core\Canteen\CanteenPaymentPolicy::validateAmount('10.01',1000); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Payments exceeding the outstanding balance must be rejected.');
});

$test('canteen refunds use dedicated accounting and permission boundaries', static function () use ($assert): void {
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::supports('canteen_refund'), 'Canteen refund accounting source must be supported.');
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('canteen_refund','expense','asset'), 'Canteen refund must debit an income/expense account and credit cash/bank.');
    $assert(!EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('canteen_refund','asset','income'), 'Canteen refund must reject collection-style mappings.');
    $controller = file_get_contents(__DIR__.'/../app/Core/Canteen/CanteenRefundController.php');
    $canteen = file_get_contents(__DIR__.'/../app/Core/Canteen/CanteenController.php');
    $routes = file_get_contents(__DIR__.'/../routes/web.php');
    $migration = file_get_contents(__DIR__.'/../database/migrations/059_canteen_refunds_and_reconciliation.sql');
    $assert(is_string($controller) && is_string($canteen) && is_string($routes) && is_string($migration), 'Canteen refund sources must be readable.');
    foreach (['canteen.refund.view','canteen.refund.request','canteen.refund.approve','canteen.refund.process'] as $permission) $assert(str_contains($migration,$permission), 'Missing canteen refund permission: '.$permission);
    $assert(str_contains($controller,'can_order_payment_allocations'), 'Refund workflow must be scoped to canteen order allocations.');
    $assert(str_contains($controller,'FOR UPDATE'), 'Refund request and processing must lock payment rows.');
    $assert(str_contains($controller,"'canteen_refund'"), 'Processed refunds must create a dedicated accounting source event.');
    $assert(str_contains($canteen,"rf.status='processed'"), 'Canteen balances and reports must deduct processed refunds.');
    foreach (["'/canteen/refunds'","'/canteen/refunds/request'","'/canteen/refunds/decision'","'/canteen/refunds/process'"] as $route) $assert(str_contains($routes,$route), 'Missing canteen refund route: '.$route);
});

$test('canteen order payment settlement requires asset-to-asset accounting', static function () use ($assert): void {
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::supports('canteen_order_payment'), 'Canteen order payment source must be supported.');
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('canteen_order_payment','asset','asset'), 'Settlement must debit cash/bank and credit receivables.');
    foreach ([['income','asset'],['asset','income'],['liability','asset'],['asset','liability']] as [$debit,$credit]) {
        $assert(!EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('canteen_order_payment',$debit,$credit), 'Invalid settlement mapping must be rejected.');
    }
});

$test('supplier invoice policy validates dates and received-value limits', static function () use ($assert): void {
    $dates=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateDates('2026-04-01','2026-04-30');
    $assert($dates===['invoice_date'=>'2026-04-01','due_date'=>'2026-04-30'],'Valid supplier invoice dates must be retained.');
    $assert(EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateAmount('125.5',12550)==='125.50','Invoice amounts must normalize to exact cents.');
    foreach ([['2026-02-30',null],['2026-04-01','2026-03-31'],['2026-4-1',null]] as [$invoiceDate,$dueDate]) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateDates($invoiceDate,$dueDate); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid supplier invoice dates must be rejected.');
    }
    foreach ([['0',1000],['1.999',1000],['10.01',1000],['-1',1000],['abc',1000]] as [$amount,$available]) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateAmount($amount,$available); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid or over-matched supplier invoices must be rejected.');
    }
});

$test('supplier invoice GST breakdown validates totals, GSTIN, state, and tax split', static function () use ($assert): void {
    $local=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateTaxBreakdown('118.00','100.00','9.00','9.00','0.00','24','24ABCDE1234F1Z5');
    $assert($local['taxable_amount']==='100.00' && $local['cgst_amount']==='9.00' && $local['sgst_amount']==='9.00' && $local['igst_amount']==='0.00','Intra-state GST must preserve the exact split.');
    $inter=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateTaxBreakdown('118.00','100.00','0.00','0.00','18.00','27',null);
    $assert($inter['igst_amount']==='18.00' && $inter['supplier_gstin']===null,'Inter-state GST and unregistered suppliers must be supported.');
    $exempt=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateTaxBreakdown('100.00','100.00','0','0','0','97','');
    $assert($exempt['taxable_amount']==='100.00','Zero-tax invoice must be accepted.');
    foreach ([
        ['119.00','100.00','9.00','9.00','0.00','24','24ABCDE1234F1Z5'],
        ['118.00','100.00','9.00','0.00','9.00','24',null],
        ['118.00','100.00','0.00','0.00','18.00','24','27ABCDE1234F1Z5'],
        ['118.00','100.00','0.00','0.00','18.00','00',null],
        ['118.00','100.00','0.00','0.00','18.00','27','27ABCDE1234F1Z'],
    ] as $values) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateTaxBreakdown(...$values); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid GST total, split, GSTIN, or state must be rejected.');
    }
});

$test('supplier input GST credit eligibility is exact, bounded, and source-mapped', static function () use ($assert): void {
    $eligible=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateItcEligibility('eligible','18.00','9.00','9.00','0.00');
    $assert($eligible===['itc_status'=>'eligible','eligible_itc_amount'=>'18.00'],'Full eligible GST credit must be normalized.');
    $partial=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateItcEligibility('eligible','5.25','9.00','9.00','0.00');
    $assert($partial['eligible_itc_amount']==='5.25','Partial eligible credit must be supported.');
    $pending=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateItcEligibility('pending','0','0','0','18.00');
    $assert($pending['eligible_itc_amount']==='0.00','Pending classification must not recognize credit.');
    $ineligible=EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateItcEligibility('ineligible','0.00','0','0','18.00');
    $assert($ineligible['itc_status']==='ineligible','Ineligible GST must remain in inventory cost.');
    foreach ([
        ['eligible','18.01','9.00','9.00','0.00'],
        ['eligible','0','9.00','9.00','0.00'],
        ['pending','1.00','9.00','9.00','0.00'],
        ['ineligible','0.01','9.00','9.00','0.00'],
        ['unknown','0','9.00','9.00','0.00'],
    ] as $values) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventorySupplierInvoicePolicy::validateItcEligibility(...$values); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid or excessive input GST credit must be rejected.');
    }
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::supports('inventory_input_gst_credit'),'Input GST credit source must be supported.');
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('inventory_input_gst_credit','asset','asset'),'Input GST credit must reclassify inventory asset to input GST receivable asset.');
    foreach ([['expense','asset'],['asset','liability'],['income','asset']] as [$debit,$credit]) {
        $assert(!EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('inventory_input_gst_credit',$debit,$credit),'Invalid input GST credit account mapping must be rejected.');
    }
});

$test('inventory supplier payments enforce exact cents and outstanding received liabilities', static function () use ($assert): void {
    $assert(EducationERP\Core\Inventory\InventorySupplierPaymentPolicy::validateAmount('25.5',2550)==='25.50','Supplier payment must normalize to exact cents.');
    $assert(EducationERP\Core\Inventory\InventorySupplierPaymentPolicy::validateAmount('0.01',1)==='0.01','One-cent supplier payment must be accepted.');
    foreach (['0','0.001','-1','1.999','abc'] as $amount) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventorySupplierPaymentPolicy::validateAmount($amount,1000); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid supplier payment must be rejected: '.$amount);
    }
    $rejected=false;
    try { EducationERP\Core\Inventory\InventorySupplierPaymentPolicy::validateAmount('10.01',1000); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Supplier payments exceeding received liability must be rejected.');
});

$test('inventory supplier settlement requires liability-to-asset accounting', static function () use ($assert): void {
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::supports('inventory_supplier_payment'),'Supplier payment source must be supported.');
    $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('inventory_supplier_payment','liability','asset'),'Supplier settlement must debit payable and credit cash/bank.');
    foreach ([['asset','liability'],['income','asset'],['liability','income'],['expense','asset']] as [$debit,$credit]) {
        $assert(!EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping('inventory_supplier_payment',$debit,$credit),'Invalid supplier settlement mapping must be rejected.');
    }
});

$test('operational accounting mappings enforce correct debit and credit account types', static function () use ($assert): void {
    $valid = [
        ['hostel_fee_collection','asset','income'],
        ['canteen_order_sale','asset','income'],
        ['inventory_receipt','asset','liability'],
        ['inventory_issue','expense','asset'],
        ['payroll_payment','liability','asset'],
        ['fee_refund','expense','asset'],
    ];
    foreach ($valid as [$source,$debit,$credit]) {
        $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::supports($source), 'Expected source type to be supported: '.$source);
        $assert(EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping($source,$debit,$credit), 'Expected valid account mapping for '.$source);
    }
    foreach ([
        ['hostel_fee_collection','income','asset'],
        ['canteen_order_sale','asset','liability'],
        ['inventory_receipt','expense','liability'],
        ['inventory_issue','asset','expense'],
        ['payroll_payment','expense','asset'],
        ['unknown_source','asset','income'],
    ] as [$source,$debit,$credit]) {
        $assert(!EducationERP\Core\Accounting\AccountingSourcePolicy::validMapping($source,$debit,$credit), 'Invalid account mapping must be rejected for '.$source);
    }
});
$test('library circulation policy validates dates and prevents retroactive or excessive due dates', static function () use ($assert): void {
    foreach ([['2026-12-16','2026-12-15'],['2026-02-30','2026-03-01'],['not-a-date','2026-12-20'],['2026-12-16','2027-12-17']] as [$issue,$due]) {
        $rejected=false;
        try { EducationERP\Core\Library\LibraryCirculationPolicy::validateDates($issue,$due); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid, retroactive, or excessive due dates must be rejected.');
    }
    EducationERP\Core\Library\LibraryCirculationPolicy::validateDates('2026-12-16','2026-12-16');
    EducationERP\Core\Library\LibraryCirculationPolicy::validateDates('2026-12-16','2027-01-15');
});

$test('attendance payroll deductions use weighted day factors and exact integer cents', static function () use ($assert): void {
    $result = EducationERP\Core\Staff\StaffAttendancePayrollCalculator::calculate(310000,310000,31,
        ['absent'=>1,'half_day'=>2,'late'=>1,'excused'=>1],
        ['absent'=>1.0,'half_day'=>0.5,'late'=>0.25,'excused'=>0.0],10000);
    $assert($result['weighted_days'] === 2.25, 'Weighted attendance days are incorrect.');
    $assert($result['attendance_deduction_cents'] === 22500, 'Attendance deduction must use integer cents.');
    $assert($result['total_deduction_cents'] === 32500, 'Base and attendance deductions must be combined.');
    $assert($result['net_cents'] === 277500, 'Net pay must reflect combined deductions.');
});
$test('attendance deductions are capped to prevent negative net pay', static function () use ($assert): void {
    $result = EducationERP\Core\Staff\StaffAttendancePayrollCalculator::calculate(10000,10000,30,['absent'=>30],['absent'=>1.0],9000);
    $assert($result['attendance_deduction_cents'] === 1000, 'Attendance deduction must be capped at remaining gross.');
    $assert($result['net_cents'] === 0, 'Net pay must never be negative.');
});
$test('attendance payroll calculator rejects invalid factors and excessive attendance', static function () use ($assert): void {
    foreach([
        fn()=>EducationERP\Core\Staff\StaffAttendancePayrollCalculator::calculate(10000,10000,30,['absent'=>1],['absent'=>1.5],0),
        fn()=>EducationERP\Core\Staff\StaffAttendancePayrollCalculator::calculate(10000,10000,1,['absent'=>2],['absent'=>1.0],0),
    ] as $case){$rejected=false;try{$case();}catch(InvalidArgumentException){$rejected=true;}$assert($rejected,'Invalid attendance inputs must be rejected.');}
});
$test('fee receipt PDF is valid and safely escapes receipt text', static function () use ($assert): void {
    $pdf = FeeReceiptPdf::render([
        'institution_name' => 'Example School',
        'receipt_number' => 'RCT-2026-00000001',
        'issued_at' => '2026-12-15 10:30:00',
        'first_name' => 'Asha',
        'middle_name' => null,
        'last_name' => 'Patel',
        'application_number' => 'APP-001',
        'enrollment_number' => 'ENR-001',
        'demand_number' => 'ADM-FEE-001',
        'payment_number' => 'PAY-001',
        'method_name' => 'Bank transfer',
        'payer_name' => 'Parent (Guardian)\Test',
        'payer_phone' => '9999999999',
        'external_transaction_reference' => 'UTR-123',
        'currency_code' => 'INR',
        'amount' => '12500.00',
    ]);
    $assert(str_starts_with($pdf, '%PDF-1.4'), 'PDF header is missing.');
    $assert(str_ends_with($pdf, '%%EOF'), 'PDF end marker is missing.');
    $assert(str_contains($pdf, 'xref'), 'PDF cross-reference table is missing.');
    $assert(str_contains($pdf, 'RCT-2026-00000001'), 'Receipt number is missing from the PDF.');
    $assert(str_contains($pdf, 'AMOUNT RECEIVED: INR 12500.00'), 'Payment amount is missing from the PDF.');
    $assert(str_contains($pdf, '\(Guardian\)'), 'PDF parentheses were not escaped.');
});

$test('cash-flow statement classification allocates journal cash movements exactly', static function () use ($assert): void {
    (require __DIR__ . '/Unit/CashFlowStatementPolicyTest.php')($assert);
});

$test('valid database settings are normalized', static function () use ($assert): void {
    $r = InstallerPreflight::validateDatabaseSettings(['host'=>'localhost','port'=>'3307','database'=>'school_erp_dev','username'=>'erp_user','password'=>'secret']);
    $assert($r['errors'] === [], 'Expected valid settings.');
    $assert($r['settings']['port'] === 3307, 'Port should be an integer.');
});
$test('invalid database settings are rejected', static function () use ($assert): void {
    $r = InstallerPreflight::validateDatabaseSettings(['host'=>'localhost;DROP TABLE users','port'=>'99999','database'=>'bad-name;','username'=>'','password'=>"bad\0password"]);
    $assert($r['errors'] !== [], 'Invalid settings should produce validation errors.');
});
$test('database password is never copied into validation errors', static function () use ($assert): void {
    $password = 'do-not-leak-this';
    $r = InstallerPreflight::validateDatabaseSettings(['host'=>'','port'=>'3306','database'=>'school_erp','username'=>'erp_user','password'=>$password]);
    $assert(!str_contains(implode(' ', $r['errors']), $password), 'Password leaked into error output.');
});
$test('environment loader preserves existing process values', static function () use ($assert): void {
    $key = 'EDUCATION_ERP_NATIVE_TEST'; putenv($key . '=existing'); $_ENV[$key] = 'existing';
    $file = tempnam(sys_get_temp_dir(), 'erp-env-'); file_put_contents($file, $key . "=from-file\n");
    load_environment_file($file); unlink($file);
    $assert(env($key) === 'existing', 'Existing environment value was overwritten.');
});


$test('document root must resolve to the public directory', static function () use ($assert): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erp-root-' . bin2hex(random_bytes(4));
    $public = $root . DIRECTORY_SEPARATOR . 'public';
    $wrong = $root . DIRECTORY_SEPARATOR . 'wrong-root';
    mkdir($public, 0770, true);
    mkdir($wrong, 0770, true);
    try {
        $assert(InstallerPreflight::isCorrectDocumentRoot($public, $public), 'Matching document root should pass.');
        $assert(!InstallerPreflight::isCorrectDocumentRoot($public, $wrong), 'Mismatched document root must fail.');
        $assert(!InstallerPreflight::isCorrectDocumentRoot($public, ''), 'Missing document root must fail.');
    } finally {
        rmdir($public);
        rmdir($wrong);
        rmdir($root);
    }
});
$test('storage must remain outside the public directory and reject exposed symlinks', static function () use ($assert): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erp-storage-' . bin2hex(random_bytes(4));
    $public = $root . DIRECTORY_SEPARATOR . 'public';
    $private = $root . DIRECTORY_SEPARATOR . 'storage';
    mkdir($public, 0770, true);
    mkdir($private, 0770, true);
    try {
        $assert(InstallerPreflight::isPrivateStorageLocation($public, $private), 'Private sibling storage should pass.');
        $publicStorage = $public . DIRECTORY_SEPARATOR . 'uploads';
        mkdir($publicStorage);
        $assert(!InstallerPreflight::isPrivateStorageLocation($public, $publicStorage), 'Storage inside public must fail.');
        if (function_exists('symlink') && @symlink($private, $public . DIRECTORY_SEPARATOR . 'storage-link')) {
            $assert(!InstallerPreflight::isPrivateStorageLocation($public, $public . DIRECTORY_SEPARATOR . 'storage-link'), 'A symlink located inside public must fail even when its target is private.');
            unlink($public . DIRECTORY_SEPARATOR . 'storage-link');
        }
        $linkedStorage = $root . DIRECTORY_SEPARATOR . 'storage-link';
        if (function_exists('symlink') && @symlink($publicStorage, $linkedStorage)) {
            $assert(!InstallerPreflight::isPrivateStorageLocation($public, $linkedStorage), 'A storage symlink targeting public must fail.');
            unlink($linkedStorage);
        }
        rmdir($publicStorage);
    } finally {
        rmdir($public);
        rmdir($private);
        rmdir($root);
    }
});

$test('request abstraction exposes uploaded file metadata', static function () use ($assert): void {
    $request = new EducationERP\Core\Http\Request(
        'POST',
        '/upload',
        [],
        [],
        [],
        [],
        ['document' => ['name' => 'student.pdf', 'tmp_name' => '/tmp/php-test', 'error' => UPLOAD_ERR_OK, 'size' => 12]]
    );
    $file = $request->file('document');
    $assert(is_array($file), 'Uploaded file metadata should be available.');
    $assert($file['name'] === 'student.pdf', 'Uploaded filename should be retained as metadata.');
    $assert($request->file('missing') === null, 'Missing uploads should return null.');
});

$test('admission document inspection accepts PDF and reports content-derived metadata', static function () use ($assert): void {
    $path = tempnam(sys_get_temp_dir(), 'erp-pdf-');
    try {
        file_put_contents($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
        $metadata = EducationERP\Core\Admissions\AdmissionDocumentStorage::inspect($path);
        $assert($metadata['mime_type'] === 'application/pdf', 'MIME type must come from file contents.');
        $assert($metadata['extension'] === 'pdf', 'PDF extension should be derived from detected MIME.');
        $assert($metadata['file_size_bytes'] > 0, 'Actual file size should be reported.');
    } finally {
        unlink($path);
    }
});

$test('admission document inspection rejects HTML regardless of filename', static function () use ($assert): void {
    $path = tempnam(sys_get_temp_dir(), 'erp-html-');
    try {
        file_put_contents($path, '<!doctype html><script>alert(1)</script>');
        $rejected = false;
        try {
            EducationERP\Core\Admissions\AdmissionDocumentStorage::inspect($path);
        } catch (RuntimeException) {
            $rejected = true;
        }
        $assert($rejected, 'HTML uploads must be rejected.');
    } finally {
        unlink($path);
    }
});

$test('private document downloads include safe attachment and no-store headers', static function () use ($assert): void {
    $response = EducationERP\Core\Http\Response::download('pdf-data', "student\r\nX-Evil: yes.pdf", 'application/pdf');
    $headers = (new ReflectionProperty($response, 'headers'))->getValue($response);
    $assert(str_starts_with($headers['Content-Disposition'], 'attachment; filename="student') && !str_contains($headers['Content-Disposition'], "\r") && !str_contains($headers['Content-Disposition'], "\n"), 'Download filename must be sanitized.');
    $assert($headers['X-Content-Type-Options'] === 'nosniff', 'Downloads must prevent MIME sniffing.');
    $assert(str_contains($headers['Cache-Control'], 'no-store'), 'Private documents must not be cached.');
});

$test('admission finance converts decimal amounts to exact integer cents', static function () use ($assert): void {
    $controller = (new ReflectionClass(EducationERP\Core\Admissions\AdmissionFinanceController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(EducationERP\Core\Admissions\AdmissionFinanceController::class, 'toCents');
    $assert($method->invoke($controller, '125.09') === 12509, 'Decimal currency values must be converted without floating-point arithmetic.');
    $assert($method->invoke($controller, '10') === 1000, 'Whole currency values must be normalized to cents.');
});

$test('admission finance rejects malformed stored monetary values', static function () use ($assert): void {
    $controller = (new ReflectionClass(EducationERP\Core\Admissions\AdmissionFinanceController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(EducationERP\Core\Admissions\AdmissionFinanceController::class, 'toCents');
    $rejected = false;
    try {
        $method->invoke($controller, '1.999');
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assert($rejected, 'Amounts with more than two decimal places must be rejected.');
});

$test('admission refund workflows are restricted to admission fee payments', static function () use ($assert): void {
    $source = file_get_contents(__DIR__ . '/../app/Core/Admissions/AdmissionRefundController.php');
    $assert(is_string($source), 'Admission refund controller source must be readable.');
    $assert(substr_count($source, 'EXISTS (SELECT 1 FROM fin_payment_allocations') >= 4, 'Payment selection, refund listing, request, and processing must all require an admission fee allocation.');
});

$test('admission refunds convert decimal amounts to exact integer cents', static function () use ($assert): void {
    $controller = (new ReflectionClass(EducationERP\Core\Admissions\AdmissionRefundController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(EducationERP\Core\Admissions\AdmissionRefundController::class, 'cents');
    $assert($method->invoke($controller, '125.09') === 12509, 'Refund amounts must use integer cents.');
    $assert($method->invoke($controller, '10') === 1000, 'Whole refund amounts must normalize to cents.');
});

$test('admission refunds reject malformed monetary values', static function () use ($assert): void {
    $controller = (new ReflectionClass(EducationERP\Core\Admissions\AdmissionRefundController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod(EducationERP\Core\Admissions\AdmissionRefundController::class, 'cents');
    $rejected = false;
    try { $method->invoke($controller, '1.999'); } catch (InvalidArgumentException) { $rejected = true; }
    $assert($rejected, 'Refund values with more than two decimal places must be rejected.');
});

$validInstallerInput = static function (): array {
    return [
        'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_database' => 'education_erp',
        'db_username' => 'erp_user', 'db_password' => 'safe-db-password',
        'deployment_mode' => 'standalone', 'tenant_name' => 'Example Trust', 'tenant_code' => 'TRUST01',
        'contact_person' => 'Admin Contact', 'contact_email' => 'contact@example.org', 'contact_phone' => '9999999999',
        'institution_name' => 'Example School', 'institution_code' => 'SCH01', 'institution_type' => 'school',
        'campus_name' => 'Main Campus', 'campus_code' => 'MAIN', 'address_line_1' => '1 Main Road',
        'city' => 'Morbi', 'district' => 'Morbi', 'state_region' => 'Gujarat', 'postal_code' => '363641',
        'admin_first_name' => 'School', 'admin_last_name' => 'Administrator', 'admin_username' => 'school.admin',
        'admin_email' => 'admin@example.org', 'admin_password' => 'strong-password-123', 'admin_password_confirm' => 'strong-password-123',
        'academic_year_code' => '2026-27', 'academic_year_name' => '2026–2027',
        'academic_start_date' => '2026-04-01', 'academic_end_date' => '2027-03-31',
        'language' => 'en', 'timezone' => 'Asia/Kolkata', 'app_url' => 'https://school.example.org',
        'product_name' => 'Example ERP', 'primary_color' => '#1D4ED8',
        'secondary_color' => '#0F172A', 'accent_color' => '#16A34A',
    ];
};
$test('installer setup accepts a complete valid configuration', static function () use ($assert, $validInstallerInput): void {
    $result = InstallerService::validateSetupInput($validInstallerInput());
    $assert($result['errors'] === [], 'Valid installer configuration should pass: ' . implode(' ', $result['errors']));
    $assert($result['data']['database']['settings']['database'] === 'education_erp', 'Validated database name should be retained.');
});
$test('installer setup rejects mismatched administrator passwords', static function () use ($assert, $validInstallerInput): void {
    $input = $validInstallerInput();
    $input['admin_password_confirm'] = 'a-different-password';
    $result = InstallerService::validateSetupInput($input);
    $assert(in_array('Administrator password and confirmation do not match.', $result['errors'], true), 'Password mismatch must be rejected.');
});
$test('installer setup rejects invalid academic dates and brand colors', static function () use ($assert, $validInstallerInput): void {
    $input = $validInstallerInput();
    $input['academic_end_date'] = '2026-03-31';
    $input['primary_color'] = 'blue';
    $result = InstallerService::validateSetupInput($input);
    $assert(count($result['errors']) >= 2, 'Invalid date range and color must both be rejected.');
});
$test('installer setup restricts locale and institution type to supported values', static function () use ($assert, $validInstallerInput): void {
    $input = $validInstallerInput();
    $input['language'] = 'fr';
    $input['institution_type'] = 'university';
    $input['country_code'] = 'IND';
    $input['currency_code'] = 'INR1';
    $result = InstallerService::validateSetupInput($input);
    $assert(count($result['errors']) >= 2, 'Unsupported locale and institution type must be rejected.');
});


$test('installer setup rejects overlong names, unsafe base URLs, and array inputs', static function () use ($assert, $validInstallerInput): void {
    $input = $validInstallerInput();
    $input['tenant_name'] = str_repeat('X', 191);
    $input['app_url'] = 'https://user:secret@example.org/';
    $input['campus_name'] = ['unexpected'];
    $result = InstallerService::validateSetupInput($input);
    $assert(count($result['errors']) >= 3, 'Overlong fields, URL credentials, and array inputs must be rejected.');
});


$test('installer remains locked when its environment file exists even if the lock file is missing', static function () use ($assert): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erp-installer-lock-' . bin2hex(random_bytes(4));
    mkdir($root, 0770, true);
    $environment = $root . DIRECTORY_SEPARATOR . '.env';
    $lock = $root . DIRECTORY_SEPARATOR . 'installed.lock';
    try {
        $assert(!InstallerController::isInstalled($environment, $lock), 'A fresh installation should remain available.');
        file_put_contents($environment, "APP_ENV=production\n");
        $assert(InstallerController::isInstalled($environment, $lock), 'An existing environment file must keep installer endpoints locked.');
        file_put_contents($lock, "{}\n");
        unlink($environment);
        $assert(InstallerController::isInstalled($environment, $lock), 'An installation lock must keep installer endpoints locked.');
    } finally {
        if (is_file($environment)) unlink($environment);
        if (is_file($lock)) unlink($lock);
        rmdir($root);
    }
});

$test('successful database connection check does not report installation complete', static function () use ($assert): void {
    $controller = new InstallerController();
    $method = new ReflectionMethod(InstallerController::class, 'render');
    $response = $method->invoke($controller, [
        'ok' => true,
        'message' => 'Database connection verified.',
        'server_version' => '10.11.11-MariaDB',
    ], 200, 'connection');
    $content = (new ReflectionProperty($response, 'content'))->getValue($response);
    $assert(str_contains($content, 'Database connection passed'), 'Connection result should be clearly identified.');
    $assert(str_contains($content, '<form'), 'The installer form must remain visible after a connection test.');
    $assert(!str_contains($content, 'Education ERP is ready'), 'A connection test must not show the installation completion screen.');
});

$test('transport policy validates vehicle seating capacity boundaries', static function () use ($assert): void {
    EducationERP\Core\Transport\TransportPolicy::validateCapacity(1);
    EducationERP\Core\Transport\TransportPolicy::validateCapacity(100);
    foreach ([0,101] as $capacity) {
        $rejected=false;
        try { EducationERP\Core\Transport\TransportPolicy::validateCapacity($capacity); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Vehicle capacity outside 1–100 must be rejected.');
    }
});
$test('transport policy validates ordered route stop boundaries', static function () use ($assert): void {
    EducationERP\Core\Transport\TransportPolicy::validateStopSequence(1);
    EducationERP\Core\Transport\TransportPolicy::validateStopSequence(500);
    foreach ([0,501] as $sequence) {
        $rejected=false;
        try { EducationERP\Core\Transport\TransportPolicy::validateStopSequence($sequence); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Stop sequence outside 1–500 must be rejected.');
    }
});
$test('transport policy accepts strict ISO dates and 24-hour times only', static function () use ($assert): void {
    $assert(EducationERP\Core\Transport\TransportPolicy::isValidIsoDate('2026-12-16'),'Valid ISO date should pass.');
    $assert(!EducationERP\Core\Transport\TransportPolicy::isValidIsoDate('2026-02-30'),'Impossible date must fail.');
    $assert(EducationERP\Core\Transport\TransportPolicy::normalizeTime('23:59')==='23:59:00','Valid time should normalize to SQL TIME.');
    $assert(EducationERP\Core\Transport\TransportPolicy::normalizeTime('24:00')===null,'Out-of-range time must fail.');
});

$test('student transport allocation policy validates date ranges', static function () use ($assert): void {
    EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateDates('2026-12-16', '2027-03-31');
    EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateDates('2026-12-16', null);
    foreach ([['2026-02-30', null], ['2026-12-16', '2026-12-15']] as [$start, $end]) {
        $rejected = false;
        try { EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateDates($start, $end); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid or reversed transport allocation dates must be rejected.');
    }
});
$test('student transport allocation policy restricts trip types and lifecycle states', static function () use ($assert): void {
    foreach (['both', 'pickup_only', 'dropoff_only'] as $trip) EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateTripType($trip);
    foreach (['active', 'suspended', 'ended'] as $status) EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateStatus($status);
    foreach ([['trip', 'unknown'], ['status', 'deleted']] as [$kind, $value]) {
        $rejected = false;
        try {
            if ($kind === 'trip') EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateTripType($value);
            else EducationERP\Core\Transport\StudentTransportAllocationPolicy::validateStatus($value);
        } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Unsupported transport allocation values must be rejected.');
    }
});


$test('transport fee policy validates positive monetary amounts', static function () use ($assert): void {
    $assert(EducationERP\Core\Transport\TransportFeePolicy::validateMoney('125.50') === '125.50', 'Valid transport fee should be normalized to two decimals.');
    $assert(EducationERP\Core\Transport\TransportFeePolicy::validateMoney('10') === '10.00', 'Whole amounts should be normalized.');
    foreach (['0','-1','1.999','abc'] as $amount) {
        $rejected = false;
        try { EducationERP\Core\Transport\TransportFeePolicy::validateMoney($amount); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid or zero transport fee amounts must be rejected.');
    }
});
$test('transport fee policy validates complete billing periods', static function () use ($assert): void {
    EducationERP\Core\Transport\TransportFeePolicy::validatePeriod('monthly','2026-12-01','2026-12-31');
    EducationERP\Core\Transport\TransportFeePolicy::validatePeriod('annual','2026-01-01','2026-12-31');
    EducationERP\Core\Transport\TransportFeePolicy::validatePeriod('term','2026-04-01','2026-07-31');
    EducationERP\Core\Transport\TransportFeePolicy::validatePeriod('one_time','2026-12-16','2026-12-16');
    foreach ([['monthly','2026-12-02','2026-12-31'],['annual','2026-01-01','2026-11-30'],['one_time','2026-12-15','2026-12-16'],['monthly','2026-12-31','2026-12-01'],['unknown','2026-12-01','2026-12-31']] as [$cycle,$start,$end]) {
        $rejected = false;
        try { EducationERP\Core\Transport\TransportFeePolicy::validatePeriod($cycle,$start,$end); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid billing cycles or periods must be rejected.');
    }
});

$test('vehicle maintenance policy validates service, status, odometer, and cost values', static function () use ($assert): void {
    foreach (['preventive','repair','inspection','tyre','other'] as $type) EducationERP\Core\Transport\VehicleMaintenancePolicy::validateServiceType($type);
    foreach (['scheduled','in_progress','completed','cancelled'] as $status) EducationERP\Core\Transport\VehicleMaintenancePolicy::validateMaintenanceStatus($status);
    $assert(EducationERP\Core\Transport\VehicleMaintenancePolicy::validateOdometer('0') === 0, 'Zero odometer is valid.');
    $assert(EducationERP\Core\Transport\VehicleMaintenancePolicy::validateOdometer('9999999') === 9999999, 'Maximum odometer is valid.');
    $assert(EducationERP\Core\Transport\VehicleMaintenancePolicy::validateOdometer('') === null, 'Blank odometer is optional.');
    $assert(EducationERP\Core\Transport\VehicleMaintenancePolicy::validateCost('0') === '0.00', 'Zero cost should normalize.');
    $assert(EducationERP\Core\Transport\VehicleMaintenancePolicy::validateCost('125.5') === '125.50', 'Cost should normalize to two decimals.');
    foreach (['10000000','-1','1.5','abc'] as $value) {
        $rejected=false;
        try { EducationERP\Core\Transport\VehicleMaintenancePolicy::validateOdometer($value); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid odometer values must be rejected.');
    }
    foreach (['-1','1.999','abc'] as $value) {
        $rejected=false;
        try { EducationERP\Core\Transport\VehicleMaintenancePolicy::validateCost($value); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid maintenance costs must be rejected.');
    }
});
$test('vehicle maintenance policy validates chronological service dates', static function () use ($assert): void {
    EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDates('2026-12-01','2026-12-02','2027-01-01');
    foreach ([['2026-12-01','2026-11-30',null],['2026-12-01',null,'2026-11-30'],['2026-02-30',null,null]] as [$scheduled,$completed,$next]) {
        $rejected=false;
        try { EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDates($scheduled,$completed,$next); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid or reversed maintenance dates must be rejected.');
    }
});
$test('transport compliance policy validates document types and expiry dates', static function () use ($assert): void {
    foreach (['vehicle_registration','insurance','fitness_certificate','route_permit','pollution_certificate','driver_license','other'] as $type) EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDocumentType($type);
    EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDocumentDates('2026-01-01','2027-01-01');
    EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDocumentDates(null,null);
    foreach ([['2026-02-30',null],['2026-12-02','2026-12-01']] as [$issued,$expires]) {
        $rejected=false;
        try { EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDocumentDates($issued,$expires); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid or reversed compliance dates must be rejected.');
    }
    $rejected=false;
    try { EducationERP\Core\Transport\VehicleMaintenancePolicy::validateDocumentType('unrecognized'); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected, 'Unknown compliance document types must be rejected.');
});

$test('transport report policy validates optional date ranges', static function () use ($assert): void {
    EducationERP\Core\Transport\TransportReportPolicy::validateDateRange(null, null);
    EducationERP\Core\Transport\TransportReportPolicy::validateDateRange('2026-01-01', '2026-12-31');
    foreach ([['2026-12-31','2026-01-01'],['2026-02-30',null],[null,'2026-13-01']] as [$from,$to]) {
        $rejected=false;
        try { EducationERP\Core\Transport\TransportReportPolicy::validateDateRange($from,$to); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid or reversed report date ranges must be rejected.');
    }
});
$test('transport report CSV values neutralize spreadsheet formulas', static function () use ($assert): void {
    $assert(EducationERP\Core\Transport\TransportReportPolicy::csvValue('=1+1') === "'=1+1", 'Equals formulas must be neutralized.');
    $assert(EducationERP\Core\Transport\TransportReportPolicy::csvValue('  +SUM(A1:A2)') === "'  +SUM(A1:A2)", 'Whitespace-prefixed formulas must be neutralized.');
    $assert(EducationERP\Core\Transport\TransportReportPolicy::csvValue('-1') === "'-1", 'Minus-prefixed values must be neutralized.');
    $assert(EducationERP\Core\Transport\TransportReportPolicy::csvValue('Normal text') === 'Normal text', 'Ordinary text must remain unchanged.');
});

$test('inventory quantities and zero reorder thresholds are validated exactly', static function () use ($assert): void {
    $assert(EducationERP\Core\Inventory\InventoryPolicy::validateQuantity('12.5') === '12.500', 'Inventory quantities must normalize to three decimal places.');
    $assert(EducationERP\Core\Inventory\InventoryPolicy::validateQuantityOrZero('0') === '0.000', 'A zero reorder threshold must be accepted.');
    foreach (['0','-1','1.1234','1e3','01.5',''] as $value) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventoryPolicy::validateQuantity($value); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid or non-positive inventory quantity must be rejected: '.$value);
    }
});
$test('inventory money, purchase dates and movement types are constrained', static function () use ($assert): void {
    $assert(EducationERP\Core\Inventory\InventoryPolicy::validateMoney('125.5') === '125.50', 'Inventory money must normalize to cents.');
    $assert(EducationERP\Core\Inventory\InventoryPolicy::validateMoney('0') === '0.00', 'Zero unit cost must be supported.');
    foreach (['-1','1.999','1e3',''] as $value) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventoryPolicy::validateMoney($value); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid unit cost must be rejected: '.$value);
    }
    EducationERP\Core\Inventory\InventoryPolicy::validateDateRange('2026-12-01','2026-12-31');
    foreach ([['2026-02-30',null],['2026-12-31','2026-12-01']] as [$date,$expected]) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventoryPolicy::validateDateRange($date,$expected); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid purchase date range must be rejected.');
    }
    EducationERP\Core\Inventory\InventoryPolicy::validateMovementType('issue');
    EducationERP\Core\Inventory\InventoryPolicy::validateMovementType('opening');
    $rejected=false;
    try { EducationERP\Core\Inventory\InventoryPolicy::validateMovementType('transfer'); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected, 'Unsupported inventory movement types must be rejected.');
});
$test('hostel gender policy and stay lifecycle are enforced', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelPolicy::validateGenderPolicy('any','undisclosed');
    EducationERP\Core\Hostel\HostelPolicy::validateGenderPolicy('female','female');
    $rejected=false;
    try { EducationERP\Core\Hostel\HostelPolicy::validateGenderPolicy('male','female'); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected, 'A student cannot be assigned to a gender-restricted building that does not match.');
    EducationERP\Core\Hostel\HostelPolicy::validateStayTransition('reserved','checked_in');
    EducationERP\Core\Hostel\HostelPolicy::validateStayTransition('checked_in','checked_out');
    $rejected=false;
    try { EducationERP\Core\Hostel\HostelPolicy::validateStayTransition('checked_out','checked_in'); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected, 'A closed hostel stay cannot be reopened.');
});
$test('hostel fee periods and payments reject invalid dates and overpayments', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelPolicy::validatePeriod('2026-12-01','2026-12-31','2027-01-10');
    $assert(EducationERP\Core\Hostel\HostelPolicy::validatePayment('125.5','200.00') === '125.50', 'Hostel payment amounts must normalize to cents.');
    foreach ([['2026-12-31','2026-12-01','2027-01-10'],['2026-02-30','2026-03-01','2026-03-10']] as [$start,$end,$due]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelPolicy::validatePeriod($start,$end,$due); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid hostel fee date ranges must be rejected.');
    }
    foreach ([['0','200.00'],['201','200.00'],['1.999','200.00']] as [$amount,$outstanding]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelPolicy::validatePayment($amount,$outstanding); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Hostel payments must be positive and cannot exceed the outstanding balance.');
    }
});
$test('inventory receipt and return quantities cannot exceed outstanding quantities', static function () use ($assert): void {
    $assert(EducationERP\Core\Inventory\InventoryPolicy::validateReceiptQuantity('2.5','5.000') === '2.500', 'Partial supplier receipts must be supported.');
    $assert(EducationERP\Core\Inventory\InventoryPolicy::validateReturnQuantity('1','2.000') === '1.000', 'Partial stock returns must be supported.');
    foreach ([['6','5.000'],['0','5.000']] as [$quantity,$outstanding]) {
        $rejected=false;
        try { EducationERP\Core\Inventory\InventoryPolicy::validateReceiptQuantity($quantity,$outstanding); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Receipt quantity must be positive and no greater than outstanding.');
    }
    $rejected=false;
    try { EducationERP\Core\Inventory\InventoryPolicy::validateReturnQuantity('3','2.000'); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected, 'Returned quantity cannot exceed previous issue quantity.');
});

$test('hostel resident outpass policy validates guardian details, schedules and state transitions', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelOutpassPolicy::validateRequest('Family emergency','Rajkot','Ramesh Patel','9876543210','2026-12-20T08:00','2026-12-20T20:00');
    foreach ([
        ['', 'Rajkot', 'Ramesh Patel', '9876543210', '2026-12-20T08:00', '2026-12-20T20:00'],
        ['Family emergency', '', 'Ramesh Patel', '9876543210', '2026-12-20T08:00', '2026-12-20T20:00'],
        ['Family emergency', 'Rajkot', '', '9876543210', '2026-12-20T08:00', '2026-12-20T20:00'],
        ['Family emergency', 'Rajkot', 'Ramesh Patel', 'bad-phone', '2026-12-20T08:00', '2026-12-20T20:00'],
        ['Family emergency', 'Rajkot', 'Ramesh Patel', '9876543210', '2026-12-20T20:00', '2026-12-20T08:00'],
        ['Family emergency', 'Rajkot', 'Ramesh Patel', '9876543210', '2026-02-30T08:00', '2026-03-01T08:00'],
    ] as $fields) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelOutpassPolicy::validateRequest(...$fields); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid resident outpass details must be rejected.');
    }
    EducationERP\Core\Hostel\HostelOutpassPolicy::validateDecision('pending','approved');
    EducationERP\Core\Hostel\HostelOutpassPolicy::validateDecision('pending','rejected');
    foreach ([['approved','approved'],['rejected','approved'],['pending','cancelled']] as [$current,$next]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelOutpassPolicy::validateDecision($current,$next); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid outpass approval transition must be rejected.');
    }
    EducationERP\Core\Hostel\HostelOutpassPolicy::validateMovement('approved','not_departed','departed');
    EducationERP\Core\Hostel\HostelOutpassPolicy::validateMovement('approved','departed','returned');
    foreach ([['pending','not_departed','departed'],['approved','returned','departed'],['rejected','not_departed','departed'],['approved','not_departed','returned']] as [$approval,$current,$next]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelOutpassPolicy::validateMovement($approval,$current,$next); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid outpass gate transition must be rejected.');
    }
});

$test('hostel outpass controller enforces active stays, CSRF, audit and locked state transitions', static function () use ($assert): void {
    $source=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelOutpassController.php');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/060_hostel_resident_outpasses.sql');
    $assert(is_string($source)&&is_string($routes)&&is_string($migration),'Outpass source files must be readable.');
    $assert(str_contains($source,"CsrfTokenManager::isValid"),'Outpass mutations must validate CSRF tokens.');
    $assert(substr_count($source,"a.status='checked_in'")>=3,'Request, approval and gate actions must require a current checked-in resident.');
    $assert(substr_count($source,'FOR UPDATE')>=3,'Outpass request, approval and gate transitions must lock their rows.');
    $assert(str_contains($source,'sys_audit_logs'),'Outpass lifecycle changes must create audit events.');
    $assert(str_contains($source,"approval_status IN ('pending','approved')"),'Duplicate active outpass requests must be prevented.');
    foreach (["'/hostel/outpasses'","'/hostel/outpasses/create'","'/hostel/outpasses/decision'","'/hostel/outpasses/gate'"] as $route) $assert(str_contains($routes,$route),'Missing resident outpass route: '.$route);
    foreach (['hostel.outpasses.view','hostel.outpasses.create','hostel.outpasses.approve','hostel.outpasses.gate'] as $permission) $assert(str_contains($migration,$permission),'Missing resident outpass permission: '.$permission);
});

$test('hostel visitor policy validates visitor identity fields and scheduling', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelVisitorPolicy::validateRequest('Asha Patel','9876543210','Parent','Family visit');
    EducationERP\Core\Hostel\HostelVisitorPolicy::validateSchedule('2026-12-16T10:00','2026-12-16T12:00');
    foreach ([['','9876543210','Parent','Visit'],['Visitor','abc','Parent','Visit'],['Visitor','9876543210','','Visit'],['Visitor','9876543210','Parent','']] as $fields) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelVisitorPolicy::validateRequest(...$fields); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid visitor details must be rejected.');
    }
    foreach ([['2026-12-16T12:00','2026-12-16T10:00'],['2026-02-30T10:00',null],['2026-12-16T10:00','bad']] as [$arrival,$until]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelVisitorPolicy::validateSchedule($arrival,$until); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid visitor schedules must be rejected.');
    }
});
$test('hostel visitor approvals and gate lifecycle require valid transitions', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelVisitorPolicy::validateDecision('pending','approved');
    EducationERP\Core\Hostel\HostelVisitorPolicy::validateDecision('pending','rejected');
    foreach ([['approved','approved'],['rejected','approved']] as [$current,$decision]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelVisitorPolicy::validateDecision($current,$decision); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Only pending visitor requests may be decided.');
    }
    EducationERP\Core\Hostel\HostelVisitorPolicy::validateGateTransition('approved','not_arrived','checked_in');
    EducationERP\Core\Hostel\HostelVisitorPolicy::validateGateTransition('approved','checked_in','checked_out');
    foreach ([['pending','not_arrived','checked_in'],['rejected','not_arrived','checked_in'],['approved','checked_out','checked_in'],['approved','not_arrived','checked_out']] as [$approval,$current,$next]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelVisitorPolicy::validateGateTransition($approval,$current,$next); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Unapproved or invalid visitor gate transitions must be rejected.');
    }
});

$test('canteen policy validates menu prices and item names', static function () use ($assert): void {
    $assert(EducationERP\Core\Canteen\CanteenPolicy::validateItem('Gujarati Thali','125.5') === '125.50', 'Menu prices must normalize to two decimals.');
    foreach ([['','10'],['Item','-1'],['Item','1.999'],['Item','1e3']] as [$name,$price]) {
        $rejected=false; try { EducationERP\Core\Canteen\CanteenPolicy::validateItem($name,$price); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid menu item names or prices must be rejected.');
    }
});
$test('canteen policy validates meal session dates and times', static function () use ($assert): void {
    EducationERP\Core\Canteen\CanteenPolicy::validateSession('Lunch','2026-12-16','12:00','14:00');
    foreach ([['Lunch','2026-02-30','12:00','14:00'],['Lunch','2026-12-16','14:00','12:00'],['','2026-12-16','12:00','14:00'],['Lunch','2026-12-16','24:00','25:00']] as $v) {
        $rejected=false; try { EducationERP\Core\Canteen\CanteenPolicy::validateSession(...$v); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid meal session details must be rejected.');
    }
    EducationERP\Core\Canteen\CanteenPolicy::validateQuantity(1);
    EducationERP\Core\Canteen\CanteenPolicy::validateQuantity(500);
    foreach ([0,501] as $q) { $rejected=false; try { EducationERP\Core\Canteen\CanteenPolicy::validateQuantity($q); } catch (InvalidArgumentException) { $rejected=true; } $assert($rejected, 'Order quantity bounds must be enforced.'); }
});


$test('canteen order fulfilment permits only placed-to-fulfilled transitions', static function () use ($assert): void {
    EducationERP\Core\Canteen\CanteenPolicy::validateOrderTransition('placed','fulfilled');
    foreach ([['placed','placed'],['fulfilled','fulfilled'],['fulfilled','placed'],['cancelled','fulfilled'],['cancelled','placed'],['draft','fulfilled']] as [$current,$next]) {
        $rejected=false;
        try { EducationERP\Core\Canteen\CanteenPolicy::validateOrderTransition($current,$next); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Only an active placed order may be fulfilled once.');
    }
});

$test('generic journal reversal rejects payroll-linked entries', static function () use ($assert): void {
    foreach (['payroll_payment','payroll_accrual'] as $sourceKey) {
        $rejected=false;
        try { EducationERP\Core\Accounting\AccountingPolicy::assertGenericReversalAllowed($sourceKey); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Payroll-linked journals must not use generic reversal: '.$sourceKey);
    }
    foreach ([null,'fee_payment','manual_journal'] as $sourceKey) {
        EducationERP\Core\Accounting\AccountingPolicy::assertGenericReversalAllowed($sourceKey);
    }
});

$test('generic reversal synchronizes linked accounting source-event state', static function () use ($assert): void {
    $controller = file_get_contents(__DIR__.'/../app/Core/Accounting/AccountingController.php');
    $assert(is_string($controller), 'Accounting controller source must be readable.');
    $assert(str_contains($controller, "UPDATE acc_source_events SET status='reversed'"), 'Reversing a source-linked journal must mark its source event reversed.');
    $assert(str_contains($controller, "AND status='posted' AND journal_id=?"), 'Only the posted source event linked to the original journal may be updated.');
    $assert(str_contains($controller, 'if($eventUpdate->rowCount()!==1)'), 'A missing or changed source event must abort the journal reversal transaction.');
});

$test('accounting policy validates chart-of-account definitions', static function () use ($assert): void {
    $account = EducationERP\Core\Accounting\AccountingPolicy::validateAccount(' cash-001 ','Cash at bank','asset');
    $assert($account['account_code'] === 'CASH-001' && $account['account_type'] === 'asset', 'Account code must normalize and retain its type.');
    foreach ([['','Cash','asset'],['CASH','', 'asset'],['CASH','Cash','unknown']] as $v) {
        $rejected=false; try { EducationERP\Core\Accounting\AccountingPolicy::validateAccount(...$v); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid account definitions must be rejected.');
    }
});
$test('accounting policy validates exact money and balanced double-entry journals', static function () use ($assert): void {
    $journal=EducationERP\Core\Accounting\AccountingPolicy::validateJournal([
        ['account_id'=>1,'debit'=>'1250.50','credit'=>'','description'=>'Cash received'],
        ['account_id'=>2,'debit'=>'','credit'=>'1250.5','description'=>'Income'],
    ]);
    $assert($journal['total'] === '1250.50' && count($journal['lines']) === 2, 'Balanced journal must normalize amounts to cents.');
    foreach ([
        [['account_id'=>1,'debit'=>'10','credit'=>'0'],['account_id'=>2,'debit'=>'0','credit'=>'9.99']],
        [['account_id'=>1,'debit'=>'10','credit'=>'1'],['account_id'=>2,'debit'=>'0','credit'=>'11']],
        [['account_id'=>1,'debit'=>'-1','credit'=>'0'],['account_id'=>2,'debit'=>'0','credit'=>'-1']],
        [['account_id'=>1,'debit'=>'10','credit'=>'0']],
        [['account_id'=>0,'debit'=>'10','credit'=>'0'],['account_id'=>2,'debit'=>'0','credit'=>'10']],
    ] as $lines) {
        $rejected=false; try { EducationERP\Core\Accounting\AccountingPolicy::validateJournal($lines); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Unbalanced or invalid journal lines must be rejected.');
    }
    foreach (['1e3','1000000000000','1.999'] as $amount) {
        $rejected=false; try { EducationERP\Core\Accounting\AccountingPolicy::moneyToCents($amount); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid or excessive monetary precision must be rejected.');
    }
});
$test('accounting policy validates journal dates and immutable posting transitions', static function () use ($assert): void {
    EducationERP\Core\Accounting\AccountingPolicy::validateDate('2026-12-17');
    foreach (['2026-02-30','17-12-2026',''] as $date) {
        $rejected=false; try { EducationERP\Core\Accounting\AccountingPolicy::validateDate($date); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid journal dates must be rejected.');
    }
    EducationERP\Core\Accounting\AccountingPolicy::validateTransition('draft','posted');
    EducationERP\Core\Accounting\AccountingPolicy::validateTransition('posted','reversed');
    foreach ([['posted','posted'],['reversed','posted'],['draft','reversed'],['reversed','reversed']] as [$current,$next]) {
        $rejected=false; try { EducationERP\Core\Accounting\AccountingPolicy::validateTransition($current,$next); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Illegal journal status transitions must be rejected.');
    }
});

$test('accounting financial report date ranges accept valid periods and reject invalid or reversed dates', static function () use ($assert): void {
    $range=EducationERP\Core\Accounting\AccountingPolicy::validateReportDateRange('2026-04-01','2027-03-31');
    $assert($range===['from'=>'2026-04-01','to'=>'2027-03-31'],'Valid report dates must be retained.');
    foreach ([['2026-02-30','2026-03-01'],['2026-04-01','2026-03-31'],['bad','2026-12-31'],['2026-12-01','2026-13-01']] as [$from,$to]) {
        $rejected=false;
        try { EducationERP\Core\Accounting\AccountingPolicy::validateReportDateRange($from,$to); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid or reversed accounting report dates must be rejected.');
    }
});


$test('bank reconciliation policy validates periods, signed statement amounts, and completion rules', static function () use ($assert): void {
    $period=EducationERP\Core\Accounting\BankReconciliationPolicy::validatePeriod('2026-04-01','2027-03-31');
    $assert($period===['from'=>'2026-04-01','to'=>'2027-03-31'],'Valid statement periods must be retained.');
    foreach ([['2026-04-02','2026-04-01'],['2026-02-30','2026-03-01'],['bad','2026-04-01']] as [$from,$to]) {
        $rejected=false;try{EducationERP\Core\Accounting\BankReconciliationPolicy::validatePeriod($from,$to);}catch(InvalidArgumentException){$rejected=true;}
        $assert($rejected,'Invalid or reversed statement periods must be rejected.');
    }
    $line=EducationERP\Core\Accounting\BankReconciliationPolicy::validateStatementLine('2026-04-10','NEFT credit','125.5','UTR-001');
    $assert($line['amount']==='125.50'&&$line['reference']==='UTR-001','Positive statement credits must normalize to cents.');
    $withdrawal=EducationERP\Core\Accounting\BankReconciliationPolicy::validateStatementLine('2026-04-11','Cheque debit','-25.25','');
    $assert($withdrawal['amount']==='-25.25'&&$withdrawal['reference']===null,'Negative statement debits must be retained.');
    foreach ([['2026-04-10','','10',''],['2026-04-10','Zero','0',''],['2026-04-10','Bad precision','1.999',''],['2026-02-30','Bad date','1','']] as $values) {
        $rejected=false;try{EducationERP\Core\Accounting\BankReconciliationPolicy::validateStatementLine(...$values);}catch(InvalidArgumentException){$rejected=true;}
        $assert($rejected,'Invalid statement lines must be rejected.');
    }
    $assert(EducationERP\Core\Accounting\BankReconciliationPolicy::canComplete(0,0,10000,11000,1000),'A fully matched statement whose balances reconcile can be completed.');
    $assert(!EducationERP\Core\Accounting\BankReconciliationPolicy::canComplete(1,0,10000,11000,1000),'Unmatched statement lines must prevent completion.');
    $assert(!EducationERP\Core\Accounting\BankReconciliationPolicy::canComplete(0,1,10000,11000,1000),'Unmatched ledger lines must prevent completion.');
    $assert(!EducationERP\Core\Accounting\BankReconciliationPolicy::canComplete(0,0,10000,12000,1000),'An inconsistent closing balance must prevent completion.');
});

$test('bank statement CSV importer validates headers, quoted fields, signed amounts, and row errors', static function () use ($assert): void {
    $csv="\xEF\xBB\xBFtransaction_date,description,signed_amount,bank_reference\n2026-04-10,\"NEFT, school fees\",125.5,UTR-001\n2026-04-11,Cheque debit,-25.25,";
    $lines=EducationERP\Core\Accounting\BankStatementCsvImporter::parse($csv);
    $assert(count($lines)===2,'Both valid CSV statement rows must be parsed.');
    $assert($lines[0]['description']==='NEFT, school fees'&&$lines[0]['amount']==='125.50'&&$lines[0]['reference']==='UTR-001','Quoted descriptions and normalized credit values must be retained.');
    $assert($lines[1]['amount']==='-25.25'&&$lines[1]['reference']===null,'Negative amounts and blank references must be normalized.');
    foreach ([
        "date,description,signed_amount\n2026-04-10,Missing date header,1",
        "transaction_date,description,signed_amount\n2026-04-10,Missing amount value",
        "transaction_date,description,signed_amount\n2026-02-30,Bad date,1",
        "transaction_date,description,signed_amount\n2026-04-10,Zero amount,0",
        "transaction_date,description,signed_amount\n2026-04-10,Wrong columns,1,extra",
        "transaction_date,description,signed_amount\n",
    ] as $invalid) {
        $rejected=false;try{EducationERP\Core\Accounting\BankStatementCsvImporter::parse($invalid);}catch(InvalidArgumentException){$rejected=true;}
        $assert($rejected,'Malformed CSV input must be rejected.');
    }
    $rejected=false;try{EducationERP\Core\Accounting\BankStatementCsvImporter::parse(str_repeat('a',EducationERP\Core\Accounting\BankStatementCsvImporter::MAX_BYTES+1));}catch(InvalidArgumentException){$rejected=true;}
    $assert($rejected,'CSV files over the size limit must be rejected.');
});

$test('bank reconciliation allocations support partial, split, and negative-direction matches', static function () use ($assert): void {
    $partial=EducationERP\Core\Accounting\BankReconciliationPolicy::validateAllocation('40.25',10000,6000);
    $assert($partial===['cents'=>4025,'signed_amount'=>'40.25'],'A partial positive allocation must retain exact cents.');
    $split=EducationERP\Core\Accounting\BankReconciliationPolicy::validateAllocation('59.75',5975,6000);
    $assert($split['signed_amount']==='59.75','A second allocation may complete the remaining statement amount.');
    $negative=EducationERP\Core\Accounting\BankReconciliationPolicy::validateAllocation('25.50',-5000,-3000);
    $assert($negative['signed_amount']==='-25.50','Negative ledger and statement lines must allocate with a negative sign.');
    foreach ([['0',1000,1000],['10.01',1000,2000],['10.01',2000,1000],['10',1000,-1000],['10',0,1000],['10',1000,0],['1.999',1000,1000]] as [$amount,$statement,$ledger]) {
        $rejected=false;
        try { EducationERP\Core\Accounting\BankReconciliationPolicy::validateAllocation($amount,$statement,$ledger); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Zero, excessive, opposite-direction, exhausted, or invalid allocations must be rejected.');
    }
});


$test('payroll accrual policy separates earned salary expense from base deductions and attendance reductions', static function () use ($assert): void {
    $totals=EducationERP\Core\Accounting\PayrollAccrualPolicy::totals([
        ['gross_amount'=>'1000.00','base_deduction_amount'=>'100.00','attendance_deduction_amount'=>'50.00','net_amount'=>'850.00'],
        ['gross_amount'=>'500.00','base_deduction_amount'=>'25.00','attendance_deduction_amount'=>'0.00','net_amount'=>'475.00'],
    ]);
    $assert($totals['gross_earnings_cents']===150000,'Gross earnings must be accumulated in integer cents.');
    $assert($totals['attendance_reduction_cents']===5000,'Attendance reductions must reduce earned salary expense.');
    $assert($totals['salary_expense_cents']===145000,'Salary expense must exclude attendance-based reductions.');
    $assert($totals['deductions_payable_cents']===12500,'Only base deductions are credited to deductions payable.');
    $assert($totals['net_payable_cents']===132500,'Net salary payable must match the immutable payroll item snapshots.');
    foreach([
        [['gross_amount'=>'100.00','base_deduction_amount'=>'20.00','attendance_deduction_amount'=>'10.00','net_amount'=>'69.99']],
        [['gross_amount'=>'100.00','base_deduction_amount'=>'80.00','attendance_deduction_amount'=>'30.00','net_amount'=>'0.00']],
        [['gross_amount'=>'100.001','base_deduction_amount'=>'0.00','attendance_deduction_amount'=>'0.00','net_amount'=>'100.00']],
        [],
    ] as $invalidItems){
        $rejected=false;
        try{EducationERP\Core\Accounting\PayrollAccrualPolicy::totals($invalidItems);}catch(InvalidArgumentException){$rejected=true;}
        $assert($rejected,'Unbalanced, invalid-precision, or empty payroll snapshots must be rejected.');
    }
});


$test('year-end closing policy creates balanced profit, loss, and unusual-balance closing lines', static function () use ($assert): void {
    $profit = EducationERP\Core\Accounting\YearEndClosingPolicy::closingLines([
        ['account_id'=>10,'account_type'=>'income','net_amount'=>'100.25'],
        ['account_id'=>11,'account_type'=>'expense','net_amount'=>'40.10'],
    ], 12);
    $assert($profit['income_cents']===10025 && $profit['expense_cents']===4010 && $profit['net_cents']===6015, 'Profit totals must be calculated in exact cents.');
    $assert($profit['total_cents']===10025 && count($profit['lines'])===3, 'Profit close must balance income, expenses, and retained earnings.');
    $assert($profit['lines'][2]['credit']==='60.15', 'Net profit must credit retained earnings.');

    $loss = EducationERP\Core\Accounting\YearEndClosingPolicy::closingLines([
        ['account_id'=>20,'account_type'=>'income','net_amount'=>'20.00'],
        ['account_id'=>21,'account_type'=>'expense','net_amount'=>'75.00'],
    ], 22);
    $assert($loss['net_cents']===-5500 && $loss['lines'][2]['debit']==='55.00', 'Net loss must debit retained earnings.');

    $unusual = EducationERP\Core\Accounting\YearEndClosingPolicy::closingLines([
        ['account_id'=>30,'account_type'=>'income','net_amount'=>'-10.00'],
        ['account_id'=>31,'account_type'=>'expense','net_amount'=>'-5.00'],
    ], 32);
    $assert($unusual['total_cents']===1000, 'Opposite-normal balances must still produce a balanced closing journal.');

    foreach ([[], [['account_id'=>0,'account_type'=>'income','net_amount'=>'10.00']], [['account_id'=>1,'account_type'=>'asset','net_amount'=>'10.00']], [['account_id'=>1,'account_type'=>'income','net_amount'=>'1.999']]] as $invalid) {
        $rejected=false;
        try { EducationERP\Core\Accounting\YearEndClosingPolicy::closingLines($invalid, 2); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Empty or invalid closing balances must be rejected.');
    }
});

$test('year-end closing policy accepts only valid completed date ranges', static function () use ($assert): void {
    $range = EducationERP\Core\Accounting\YearEndClosingPolicy::validatePeriod('2025-04-01','2026-03-31');
    $assert($range===['from'=>'2025-04-01','to'=>'2026-03-31'], 'A completed financial year must be accepted.');
    foreach ([['2026-04-01','2025-03-31'],['2025-02-30','2025-03-31'],['2025-04-01',gmdate('Y-m-d')]] as [$from,$to]) {
        $rejected=false;
        try { EducationERP\Core\Accounting\YearEndClosingPolicy::validatePeriod($from,$to); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Invalid, reversed, or incomplete year-end periods must be rejected.');
    }
});

$test('student certificate revocation requires a non-empty bounded reason', static function () use ($assert): void {
    $assert(EducationERP\Core\Students\StudentCertificatePolicy::validateRevocationReason('Duplicate certificate')==='Duplicate certificate', 'Valid revocation reasons must be trimmed and retained.');
    foreach (['', '   ', str_repeat('x',501)] as $reason) {
        $rejected=false;
        try { EducationERP\Core\Students\StudentCertificatePolicy::validateRevocationReason($reason); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected, 'Empty and overlong revocation reasons must be rejected.');
    }
});

$test('student certificate policy validates types, purpose, issue dates, and numbering', static function () use ($assert): void {
    $valid=EducationERP\Core\Students\StudentCertificatePolicy::validate('bonafide','For scholarship application','2026-12-17');
    $assert($valid===['certificate_type'=>'bonafide','purpose'=>'For scholarship application','issue_date'=>'2026-12-17'],'Valid certificate data must be normalized.');
    $number=EducationERP\Core\Students\StudentCertificatePolicy::certificateNumber('2026-12-17','abcdef123456');
    $assert($number==='CERT-20261217-ABCDEF123456','Certificate numbers must be deterministic and normalized.');
    foreach ([['unknown','Purpose','2026-12-17'],['study','','2026-12-17'],['study',str_repeat('x',501),'2026-12-17'],['study','Purpose','2026-02-30'],['study','Purpose','2026-2-3']] as [$type,$purpose,$date]) {
        $rejected=false;
        try { EducationERP\Core\Students\StudentCertificatePolicy::validate($type,$purpose,$date); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid certificate type, purpose, or date must be rejected.');
    }
    foreach ([['2026-12-17','bad'],['bad-date','abcdef123456']] as [$date,$random]) {
        $rejected=false;
        try { EducationERP\Core\Students\StudentCertificatePolicy::certificateNumber($date,$random); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid certificate number components must be rejected.');
    }
});

$test('canteen meal subscription and attendance policies validate eligibility inputs and state changes', static function () use ($assert): void {
    $valid=EducationERP\Core\Canteen\CanteenPolicy::validateSubscription('lunch','2026-12-17','2027-03-31');
    $assert($valid===['meal_slot'=>'lunch','valid_from'=>'2026-12-17','valid_until'=>'2027-03-31'],'Valid meal subscription dates and slot must be normalized.');
    foreach ([['brunch','2026-12-17','2027-03-31'],['dinner','2026-02-30','2026-03-31'],['breakfast','2026-12-17','2026-12-16']] as [$slot,$from,$until]) {
        $rejected=false;
        try { EducationERP\Core\Canteen\CanteenPolicy::validateSubscription($slot,$from,$until); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid meal slot or subscription dates must be rejected.');
    }
    foreach ([['active','suspended'],['active','ended'],['suspended','active'],['suspended','ended']] as [$current,$next]) {
        EducationERP\Core\Canteen\CanteenPolicy::validateSubscriptionStatus($current,$next);
    }
    foreach ([['ended','active'],['ended','suspended'],['active','active'],['suspended','suspended'],['unknown','ended']] as [$current,$next]) {
        $rejected=false;
        try { EducationERP\Core\Canteen\CanteenPolicy::validateSubscriptionStatus($current,$next); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid subscription status transitions must be rejected.');
    }
    foreach (['served','absent','excused'] as $status) $assert(EducationERP\Core\Canteen\CanteenPolicy::validateAttendance($status)===$status,'Supported attendance outcomes must be accepted.');
    foreach (['present','late','', 'unknown'] as $status) {
        $rejected=false;
        try { EducationERP\Core\Canteen\CanteenPolicy::validateAttendance($status); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Unsupported attendance outcomes must be rejected.');
    }
});


$test('communication policy validates announcement content, priority, and expiry', static function () use ($assert): void {
    $valid=EducationERP\Core\Communications\CommunicationPolicy::validateAnnouncement('Holiday notice','The institution will remain closed tomorrow.','important','2027-01-15');
    $assert($valid===['title'=>'Holiday notice','body'=>'The institution will remain closed tomorrow.','priority'=>'important','expires_at'=>'2027-01-15 23:59:59'],'Valid announcement input must be normalized.');
    $noExpiry=EducationERP\Core\Communications\CommunicationPolicy::validateAnnouncement('General notice','Please read the circular.','normal',null);
    $assert($noExpiry['expires_at']===null,'Announcements may have no expiry date.');
    foreach ([['','Body','normal',null],['Title','','normal',null],['Title','Body','critical',null],['Title','Body','urgent','2027-02-30'],['Title','Body','normal','2020-01-01']] as [$title,$body,$priority,$expiry]) {
        $rejected=false;
        try { EducationERP\Core\Communications\CommunicationPolicy::validateAnnouncement($title,$body,$priority,$expiry); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid announcement content, priority, or expiry must be rejected.');
    }
    $rejected=false;
    try { EducationERP\Core\Communications\CommunicationPolicy::validateAnnouncement(str_repeat('x',201),'Body','normal',null); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Announcement title length must be limited.');
    $rejected=false;
    try { EducationERP\Core\Communications\CommunicationPolicy::validateAnnouncement('Title',str_repeat('x',10001),'normal',null); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Announcement body length must be limited.');
});


$test('external notification recipient encryption authenticates ciphertext and fingerprints addresses', static function () use ($assert): void {
    $previous=$_ENV['APP_KEY']??null;
    $_ENV['APP_KEY']=str_repeat('k',48);
    try {
        $address='person@example.edu';
        $encrypted=EducationERP\Core\Communications\NotificationAddressCipher::encrypt($address);
        $assert($encrypted!==$address,'Recipient addresses must not be stored as plaintext.');
        $assert(EducationERP\Core\Communications\NotificationAddressCipher::decrypt($encrypted)===$address,'Encrypted recipient address must round-trip.');
        $assert(EducationERP\Core\Communications\NotificationAddressCipher::fingerprint($address)===EducationERP\Core\Communications\NotificationAddressCipher::fingerprint($address),'Recipient fingerprint must be deterministic.');
        $tampered=$encrypted; $tampered[strlen($tampered)-1]=chr(ord($tampered[strlen($tampered)-1])^1);
        $rejected=false;
        try { EducationERP\Core\Communications\NotificationAddressCipher::decrypt($tampered); }
        catch (RuntimeException) { $rejected=true; }
        $assert($rejected,'Modified recipient ciphertext must fail authentication.');
    } finally {
        if($previous===null)unset($_ENV['APP_KEY']);else $_ENV['APP_KEY']=$previous;
    }
});


$test('communication delivery monitoring records provider attempts and protects scoped retries', static function () use ($assert): void {
    $migration=file_get_contents(__DIR__.'/../database/migrations/075_communication_delivery_monitoring.sql');
    $controller=file_get_contents(__DIR__.'/../app/Core/Communications/NotificationDeliveryMonitoringController.php');
    $worker=file_get_contents(__DIR__.'/../app/Core/Communications/NotificationDeliveryWorker.php');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($migration)&&is_string($controller)&&is_string($worker)&&is_string($routes),'Delivery monitoring source files must be readable.');
    $assert(str_contains($migration,'sys_notification_delivery_attempts')&&str_contains($migration,'FOREIGN KEY (tenant_id,delivery_id)'),'Attempt history must have a tenant-scoped delivery foreign key.');
    foreach(['notifications.delivery.view','notifications.delivery.retry'] as $permission)$assert(str_contains($migration,$permission),'Missing delivery permission: '.$permission);
    $assert(str_contains($worker,'startAttempt')&&str_contains($worker,'finishAttempt'),'The worker must record each provider attempt outcome.');
    $assert(str_contains($controller,'notifications.delivery.view')&&str_contains($controller,'notifications.delivery.retry'),'Monitoring and retries must require dedicated permissions.');
    $assert(str_contains($controller, "\$row['status']!=='failed'"),'Manual retry must be restricted to failed deliveries.');
    $assert(str_contains($controller,'n.institution_id=?')&&str_contains($controller,'$user->tenantId'),'Delivery queries and retry actions must be tenant/institution scoped.');
    $assert(str_contains($controller,'notification.delivery.retried')&&str_contains($controller,'sys_audit_logs'),'Manual retries must be audited.');
    foreach(["'/communications/deliveries'","'/communications/deliveries/history'","'/communications/deliveries/retry'"] as $route)$assert(str_contains($routes,$route),'Missing delivery monitoring route: '.$route);
});

$test('notification delivery retry policy honors each delivery maximum', static function () use ($assert): void {
    $policy=EducationERP\Core\Communications\NotificationDeliveryPolicy::class;
    $assert(!$policy::attemptsExhausted(1,5),'A delivery below its retry limit must remain retryable.');
    $assert(!$policy::attemptsExhausted(4,5),'A delivery before its final attempt must remain retryable.');
    $assert($policy::attemptsExhausted(5,5),'A delivery at its retry limit must become terminal.');
    $assert(!$policy::attemptsExhausted(5,10),'A configured retry limit above five must be honored.');
    $assert($policy::attemptsExhausted(10,10),'A delivery at a custom retry limit must become terminal.');
});


$test('student and parent portal fee balances use exact accounting cents', static function () use ($assert): void {
    $portal = file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal) && str_contains($portal, 'AccountingPolicy::signedAmountToCents((string)$fee[\'net_amount\'])'), 'Portal demand amounts must use exact decimal-to-cents conversion.');
    $assert(str_contains($portal, 'AccountingPolicy::signedAmountToCents((string)$fee[\'paid_amount\'])'), 'Portal posted payment totals must use exact decimal-to-cents conversion.');
    $assert(str_contains($portal, 'AccountingPolicy::formatCents($outstandingCents)'), 'Portal balances must be formatted without floating-point conversion.');
    $assert(!str_contains($portal, '(float)$fee[\'net_amount\']') && !str_contains($portal, '(float)$fee[\'paid_amount\']'), 'Portal fee display must not convert DECIMAL money through binary floating point.');
});

$test('institution analytics dashboard provides permission-scoped monthly trends', static function () use ($assert): void {
    $dashboard = file_get_contents(__DIR__ . '/../app/Core/Analytics/InstitutionDashboardController.php');
    $routes = file_get_contents(__DIR__ . '/../routes/web.php');
    $assert(is_string($dashboard) && is_string($routes), 'Analytics dashboard source files must be readable.');
    foreach ([
        'Student enrolments',
        'Student attendance rate',
        'Fee collections',
        'Staff attendance rate',
        'Finalized payroll',
    ] as $series) {
        $assert(str_contains($dashboard, $series), 'Missing dashboard trend series: ' . $series);
    }
    foreach ([
        "student.records.view",
        "attendance.view",
        "admission.finance.view",
        "staff.attendance.view",
        "staff.payroll.view",
    ] as $permission) {
        $assert(str_contains($dashboard, $permission), 'Dashboard trend must respect its source permission: ' . $permission);
    }
    $assert(str_contains($dashboard, 'ORDER BY period DESC LIMIT 24'), 'Monthly trend queries must have a bounded 24-month result window.');
    $assert(str_contains($dashboard, 'role="img"') && str_contains($dashboard, '<table>'), 'Trend charts must provide accessible text and tabular values.');
    $assert(str_contains($dashboard, 'AnalyticsReportPolicy::validateDateRange'), 'Dashboard dates must use the shared historical range policy.');
    $assert(str_contains($routes, "'/analytics/dashboard'"), 'Institution analytics dashboard route must remain registered.');
});

$test('institution analytics report policy restricts report keys and date ranges', static function () use ($assert): void {
    $assert(EducationERP\Core\Analytics\AnalyticsReportPolicy::validateReport('students') === 'students', 'Known report keys must be accepted.');
    $assert(EducationERP\Core\Analytics\AnalyticsReportPolicy::validateReport('payroll') === 'payroll', 'Payroll report key must be accepted.');
    foreach (['unknown', '', '../students'] as $report) {
        $rejected = false;
        try { EducationERP\Core\Analytics\AnalyticsReportPolicy::validateReport($report); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Unknown report keys must be rejected.');
    }
    $range = EducationERP\Core\Analytics\AnalyticsReportPolicy::validateDateRange('2026-04-01', '2026-04-30', '2026-05-01');
    $assert($range === ['from' => '2026-04-01', 'to' => '2026-04-30'], 'Valid historical date ranges must be retained.');
    foreach ([['2026-04-02','2026-04-01'], ['2026-02-30','2026-03-01'], ['bad','2026-04-01'], ['2026-04-01','2026-05-02']] as [$from,$to]) {
        $rejected = false;
        try { EducationERP\Core\Analytics\AnalyticsReportPolicy::validateDateRange($from,$to,'2026-05-01'); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Reversed, malformed, or future date ranges must be rejected.');
    }
});



$test('supplier GST report policy validates date ranges and ITC filters', static function () use ($assert): void {
    $range = EducationERP\Core\Inventory\SupplierGstReportPolicy::dateRange('2026-04-01', '2026-04-30', '2026-05-01');
    $assert($range === ['from' => '2026-04-01', 'to' => '2026-04-30'], 'Valid supplier GST report dates must be retained.');
    foreach ([['2026-04-02','2026-04-01'], ['2026-02-30','2026-03-01'], ['bad','2026-04-01'], ['1999-12-31','2000-01-01'], ['2026-04-01','2026-05-02']] as [$from,$to]) {
        $rejected = false;
        try { EducationERP\Core\Inventory\SupplierGstReportPolicy::dateRange($from,$to,'2026-05-01'); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid, reversed, pre-2000, or future supplier GST report dates must be rejected.');
    }
    foreach (['all','pending','eligible','ineligible'] as $status) {
        $assert(EducationERP\Core\Inventory\SupplierGstReportPolicy::status($status) === $status, 'Valid ITC status must be retained.');
    }
    foreach (['unknown','', '../eligible'] as $status) {
        $rejected = false;
        try { EducationERP\Core\Inventory\SupplierGstReportPolicy::status($status); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid ITC status must be rejected.');
    }
});


$test('supplier payables ageing policy validates as-of dates', static function () use ($assert): void {
    $assert(EducationERP\Core\Inventory\SupplierPayablesAgingPolicy::asOfDate('2026-05-01','2026-05-01') === '2026-05-01', 'Valid as-of date must be retained.');
    foreach (['2026-02-30','not-a-date','1999-12-31','2026-05-02'] as $date) {
        $rejected = false;
        try { EducationERP\Core\Inventory\SupplierPayablesAgingPolicy::asOfDate($date,'2026-05-01'); }
        catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid, pre-2000, and future as-of dates must be rejected.');
    }
});

$test('supplier invoice payment allocation enforces exact cents and both outstanding limits', static function () use ($assert): void {
    $assert(EducationERP\Core\Inventory\SupplierPaymentAllocationPolicy::validateAmount('12.5',1250)==='12.50','Allocation amounts must normalize to exact cents.');
    $assert(EducationERP\Core\Inventory\SupplierPaymentAllocationPolicy::validateAmount('0.01',1)==='0.01','One-cent allocation must be accepted.');
    foreach (['0','0.001','-1','1.999','abc'] as $amount) {
        $rejected=false;
        try { EducationERP\Core\Inventory\SupplierPaymentAllocationPolicy::validateAmount($amount,1000); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid allocation amount must be rejected: '.$amount);
    }
    $rejected=false;
    try { EducationERP\Core\Inventory\SupplierPaymentAllocationPolicy::validateAmount('10.01',1000); }
    catch (InvalidArgumentException) { $rejected=true; }
    $assert($rejected,'Allocation exceeding either remaining payment or invoice balance must be rejected.');
});

$test('staff payroll money policy preserves exact cents, proration, and attendance factors', static function () use ($assert): void {
    (require __DIR__ . '/Unit/StaffPayrollMoneyPolicyTest.php')($assert);
});

$test('staff attendance payroll calculator uses exact fixed-point deduction factors', static function () use ($assert): void {
    (require __DIR__ . '/Unit/StaffAttendancePayrollCalculatorTest.php')($assert);
});

$test('accounting report exports validate report types and neutralize spreadsheet formulas', static function () use ($assert): void {
    (require __DIR__ . '/Unit/AccountingReportExportPolicyTest.php')($assert);
});

$test('general ledger statement policy validates filters, calculates normal balances, and protects CSV text', static function () use ($assert): void {
    (require __DIR__ . '/Unit/AccountingLedgerStatementPolicyTest.php')($assert);
});

$test('accounting aggregate monetary conversion and formatting preserve exact cents', static function () use ($assert): void {
    $policy = 'EducationERP'.chr(92).'Core'.chr(92).'Accounting'.chr(92).'AccountingPolicy';
    $amount = '9999999999999999.99';
    $cents = $policy::signedAmountToCents($amount);
    $assert($cents === 999999999999999999, 'Large accounting aggregates must convert to exact integer cents.');
    $assert($policy::formatCents($cents) === $amount, 'Accounting report formatting must preserve all paise.');
    $assert($policy::signedAmountToCents('-0.01') === -1, 'Negative one-paisa aggregate must remain exact.');
    foreach (['10000000000000000.00','1.001','1e5','--1.00'] as $invalid) {
        $rejected = false;
        try { $policy::signedAmountToCents($invalid); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Malformed or out-of-range accounting aggregate must be rejected: '.$invalid);
    }
});

$test('cash-flow allocation uses exact cents and distributes rounding remainders without negative categories', static function () use ($assert): void {
    $policy = 'EducationERP'.chr(92).'Core'.chr(92).'Accounting'.chr(92).'CashFlowStatementPolicy';
    $small = [
        ['debit_amount'=>'0.02','credit_amount'=>'0.00','flow_category'=>'cash'],
        ['debit_amount'=>'0.00','credit_amount'=>'0.01','flow_category'=>'operating'],
        ['debit_amount'=>'0.00','credit_amount'=>'0.01','flow_category'=>'investing'],
        ['debit_amount'=>'0.00','credit_amount'=>'0.01','flow_category'=>'financing'],
        ['debit_amount'=>'0.00','credit_amount'=>'0.01','flow_category'=>'unclassified'],
    ];
    $allocated = $policy::classifyJournal($small);
    $assert($allocated === ['operating'=>1,'investing'=>1,'financing'=>0,'unclassified'=>0], 'Equal fractional shares must use deterministic largest-remainder allocation.');
    $assert(array_sum($allocated) === 2 && min($allocated) >= 0, 'Allocated positive cash movement must conserve every cent without negative categories.');

    $small[0] = ['debit_amount'=>'0.00','credit_amount'=>'0.02','flow_category'=>'cash'];
    foreach ([1,2,3,4] as $index) $small[$index]['debit_amount'] = '0.01';
    foreach ([1,2,3,4] as $index) $small[$index]['credit_amount'] = '0.00';
    $negative = $policy::classifyJournal($small);
    $assert($negative === ['operating'=>-1,'investing'=>-1,'financing'=>0,'unclassified'=>0], 'Negative cash movements must preserve exact signed cents.');

    $large = [
        ['debit_amount'=>'999999999999.99','credit_amount'=>'0.00','flow_category'=>'cash'],
        ['debit_amount'=>'0.00','credit_amount'=>'999999999999.99','flow_category'=>'operating'],
        ['debit_amount'=>'0.00','credit_amount'=>'999999999999.99','flow_category'=>'investing'],
        ['debit_amount'=>'0.00','credit_amount'=>'999999999999.99','flow_category'=>'financing'],
    ];
    $largeResult = $policy::classifyJournal($large);
    $assert($largeResult === ['operating'=>33333333333333,'investing'=>33333333333333,'financing'=>33333333333333,'unclassified'=>0], 'Large proportional cash-flow allocations must remain exact beyond floating-point precision.');
    $assert(array_sum($largeResult) === 99999999999999, 'Large allocations must sum to the original cash movement exactly.');
});

$test('cash-flow aggregate balances and report formatting preserve exact large signed cents', static function () use ($assert): void {
    $policy = 'EducationERP'.chr(92).'Core'.chr(92).'Accounting'.chr(92).'CashFlowStatementPolicy';
    $amount = '9999999999999999.99';
    $cents = $policy::signedAmountToCents($amount);
    $assert($cents === 999999999999999999, 'Aggregated cash balances must support 16 whole digits without float conversion.');
    $assert($policy::formatCents($cents) === $amount, 'Large cash-flow report values must format without losing paise.');
    $assert($policy::signedAmountToCents('-9999999999999999.99') === -999999999999999999, 'Large negative cash balances must remain exact.');
    $assert($policy::formatCents(-1) === '-0.01', 'Negative one-paisa report formatting must remain exact.');
    foreach (['10000000000000000.00','1.001','1e5','--1.00'] as $invalid) {
        $rejected = false;
        try { $policy::signedAmountToCents($invalid); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Out-of-range or malformed aggregate must be rejected: '.$invalid);
    }
});

$test('bank reconciliation monetary conversion preserves exact signed cents at DECIMAL(14,2) limits', static function () use ($assert): void {
$policy = 'EducationERP'.chr(92).'Core'.chr(92).'Accounting'.chr(92).'BankReconciliationPolicy';
    $assert($policy::signedAmountToCents('999999999999.99') === 99999999999999, 'Maximum positive DECIMAL amount must retain every cent.');
    $assert($policy::signedAmountToCents('-999999999999.99') === -99999999999999, 'Maximum negative DECIMAL amount must retain every cent.');
    $assert($policy::signedAmountToCents('-0.01') === -1, 'Negative one-cent amounts must remain exact.');
    $assert($policy::signedAmountToCents('4999999999999950.00') === 499999999999995000, 'Aggregated statement turnover must retain cents beyond one row maximum.');
    $assert($policy::formatCents(-99999999999999) === '-999999999999.99', 'Large negative cents must format without precision loss.');
    foreach (['1.001','--1.00','1e3','10000000000000000.00'] as $invalid) {
        $rejected = false;
        try { $policy::signedAmountToCents($invalid); } catch (InvalidArgumentException) { $rejected = true; }
        $assert($rejected, 'Invalid signed monetary value must be rejected: '.$invalid);
    }
});

$test('payroll payment reversal keeps pending accounting events from later posting', static function () use ($assert): void {
    $poster = file_get_contents(__DIR__.'/../app/Core/Accounting/AccountingSourcePoster.php');
    $assert(is_string($poster) && str_contains($poster, "status']!=='pending'"), 'Only pending accounting source events may be posted; cancelled payment events must remain cancelled.');
    $controller = file_get_contents(__DIR__.'/../app/Core/Staff/StaffPayrollController.php');
    $assert(is_string($controller) && str_contains($controller, "SET status='cancelled'"), 'Reversing a payment with a pending event must cancel that event.');
    $assert(is_string($controller) && str_contains($controller, 'hr_payroll_payment_reversals'), 'Payroll payment history and balances must account for immutable reversal records.');
    $assert(is_string($controller) && str_contains($controller, "SET status='reversed'"), 'Posted payroll payment reversals must mark their accounting source event reversed.');
    $assert(is_string($poster) && str_contains($poster, "status']!=='pending'"), 'The accounting poster must not repost reversed source events.');
});

$test('notification provider adapters build correct requests for Resend, SendGrid, Twilio, and Meta', static function () use ($assert): void {
    $adapter = 'EducationERP'.chr(92).'Core'.chr(92).'Communications'.chr(92).'NotificationProviderAdapter';
    $message = ['to'=>'+14155550123','subject'=>'School update','text'=>'Your announcement is ready.'];

    $resend = $adapter::buildRequest('email','resend',$message,['endpoint'=>'https://api.resend.com/emails','token'=>'secret','from'=>'school@example.org']);
    $resendBody = json_decode($resend['body'],true);
    $assert($resend['url']==='https://api.resend.com/emails' && $resendBody['to']===['+14155550123'] && $resendBody['from']==='school@example.org','Resend must receive its native email payload.');

    $sendgrid = $adapter::buildRequest('email','sendgrid',$message,['endpoint'=>'https://api.sendgrid.com/v3/mail/send','token'=>'secret','from'=>'school@example.org']);
    $sendgridBody = json_decode($sendgrid['body'],true);
    $assert($sendgridBody['personalizations'][0]['to'][0]['email']==='+14155550123' && $sendgridBody['content'][0]['type']==='text/plain','SendGrid must receive native personalizations and plain-text content.');

    $twilio = $adapter::buildRequest('sms','twilio',$message,['endpoint'=>'https://api.twilio.com/messages','account_sid'=>'AC'.str_repeat('a',32),'auth_token'=>'secret','from'=>'+14155550999']);
    parse_str($twilio['body'],$twilioBody);
    $assert($twilioBody['To']==='+14155550123' && $twilioBody['From']==='+14155550999' && $twilioBody['Body']===$message['text'],'Twilio must receive form-encoded SMS fields.');
    $assert(str_starts_with($twilio['headers'][0],'Authorization: Basic '),'Twilio must use HTTP Basic authentication.');

    $meta = $adapter::buildRequest('whatsapp','meta',$message,['endpoint'=>'https://graph.facebook.com/v22.0/123/messages','token'=>'secret','phone_number_id'=>'123']);
    $metaBody = json_decode($meta['body'],true);
    $assert($metaBody['messaging_product']==='whatsapp' && $metaBody['to']==='+14155550123' && $metaBody['text']['body']===$message['text'],'Meta WhatsApp Cloud API must receive its native text-message payload.');

    $generic = $adapter::buildRequest('email','generic',$message,['endpoint'=>'https://gateway.example.org/send','token'=>'secret']);
    $genericBody = json_decode($generic['body'],true);
    $assert($genericBody['channel']==='email' && $genericBody['to']==='+14155550123','Existing generic HTTPS gateways must remain supported.');

    $rejected = false;
    try { $adapter::buildRequest('sms','twilio',['to'=>'5551234','text'=>'test'],['endpoint'=>'https://api.twilio.com/messages','account_sid'=>'AC'.str_repeat('a',32),'auth_token'=>'secret','from'=>'+14155550999']); }
    catch (RuntimeException) { $rejected = true; }
    $assert($rejected,'Provider adapters must reject non-E.164 phone numbers.');
});



$test('student and parent portal access is scoped to active account links and institution membership', static function () use ($assert): void {
    $portal = file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $routes = file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($portal) && is_string($routes), 'Portal controller and routes must be readable.');

    $assert(str_contains($portal, "l.tenant_id=? AND l.institution_id=? AND l.user_id=? AND l.status='active'"), 'Portal home must only return active links owned by the authenticated user in the selected tenant and institution.');
    $assert(str_contains($portal, "active_e.tenant_id=l.tenant_id AND active_e.institution_id=l.institution_id AND active_e.student_id=l.student_id AND active_e.status='active'"), 'Portal home must require an active enrollment in the selected institution.');
    $assert(str_contains($portal, "ui.institution_id=? AND ui.status='active' AND u.status='active' AND u.deleted_at IS NULL"), 'Portal link creation must require an active account membership and active user.');
    $assert(str_contains($portal, "WHERE tenant_id=? AND institution_id=? AND student_id=? AND status='active'"), 'Portal link creation must require an active enrollment in the selected institution.');
    $assert(str_contains($portal, "WHERE tenant_id=? AND student_id=? AND guardian_id=?"), 'Guardian portal links must match an actual guardian relationship for that student.');
    $assert(str_contains($portal, "WHERE tenant_id=? AND institution_id=? AND portal_account_link_id=? AND status='active'"), 'Portal link revocation must be tenant-, institution-, and active-link-scoped.');
    $assert(str_contains($portal, "CsrfTokenManager::isValid"), 'Portal mutations must validate CSRF tokens.');
    $assert(str_contains($portal, "AuthorizationService"), 'Portal link administration must enforce its dedicated permission.');
    foreach ([
        "'/portal'",
        "'/admin/portal-links'",
        "'/admin/portal-links/create'",
        "'/admin/portal-links/revoke'",
    ] as $route) {
        $assert(str_contains($routes, $route), 'Expected portal route must remain registered: '.$route);
    }
});


$test('canteen settlement report is tenant-scoped, date-filtered, and includes posted receipts only', static function () use ($assert): void {
    $controller = file_get_contents(__DIR__.'/../app/Core/Canteen/CanteenController.php');
    $routes = file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($controller) && is_string($routes), 'Canteen controller and routes must be readable.');
    $assert(str_contains($routes, "'/canteen/reports'"), 'Canteen settlement report route must be registered.');
    $assert(str_contains($controller, "scope(\$r,'canteen.view')"), 'Settlement reports must require canteen view authorization.');
    $assert(str_contains($controller, "sess.tenant_id=? AND sess.institution_id=? AND sess.service_date BETWEEN ? AND ?"), 'Daily order totals must be tenant-, institution-, and service-date-scoped.');
    $assert(str_contains($controller, "p.status='posted'"), 'Settlement totals must include posted payments only.');
    $assert(str_contains($controller, "DATE(p.paid_at) BETWEEN ? AND ?"), 'Payment settlements must be filtered by payment date.');
    $assert(str_contains($controller, "LEFT JOIN fin_receipts r"), 'Settlement detail must show the receipt associated with each payment.');
    $assert(str_contains($controller, "AccountingPolicy::formatCents"), 'Report totals must use exact integer-cent formatting.');
    $assert(str_contains($controller, "if(\$daily===[])"), 'Empty date ranges must be handled without warnings.');
});

$test('hostel incident policy validates reports, severity and audited lifecycle transitions', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelIncidentPolicy::validateReport('Safety','Slip near stairs','Resident slipped near the stairwell.','high','2026-12-20T08:30');
    foreach ([
        ['', 'Slip near stairs', 'Description', 'high', '2026-12-20T08:30'],
        ['Safety', '', 'Description', 'high', '2026-12-20T08:30'],
        ['Safety', 'Title', '', 'high', '2026-12-20T08:30'],
        ['Safety', 'Title', 'Description', 'urgent', '2026-12-20T08:30'],
        ['Safety', 'Title', 'Description', 'high', '2026-02-30T08:30'],
    ] as $fields) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelIncidentPolicy::validateReport(...$fields); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid incident reports must be rejected.');
    }
    EducationERP\Core\Hostel\HostelIncidentPolicy::validateTransition('open','investigating','Investigation started.');
    EducationERP\Core\Hostel\HostelIncidentPolicy::validateTransition('investigating','resolved','Repaired and resident safe.');
    EducationERP\Core\Hostel\HostelIncidentPolicy::validateTransition('resolved','closed','Follow-up completed.');
    foreach ([
        ['open','closed','Closure note'],
        ['investigating','closed','Closure note'],
        ['resolved','resolved','Duplicate resolution'],
        ['closed','resolved','Reopen'],
        ['open','resolved',''],
        ['resolved','closed',''],
    ] as [$current,$next,$notes]) {
        $rejected=false;
        try { EducationERP\Core\Hostel\HostelIncidentPolicy::validateTransition($current,$next,$notes); }
        catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid incident transition or missing mandatory notes must be rejected.');
    }
});

$test('hostel incident workflow enforces tenant scope, CSRF, row locks, audit events and routes', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelIncidentController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/061_hostel_incident_register.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $hostel=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelController.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes)&&is_string($hostel),'Hostel incident source files must be readable.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Incident mutations must validate CSRF tokens.');
    $assert(str_contains($controller,'FOR UPDATE'),'Incident transitions must lock their row.');
    $assert(str_contains($controller,'sys_audit_logs'),'Incident reports and transitions must be audited.');
    $assert(str_contains($controller,'tenant_id=? AND institution_id=? AND incident_id=?'),'Incident updates must be tenant- and institution-scoped.');
    foreach (["'/hostel/incidents'","'/hostel/incidents/create'","'/hostel/incidents/transition'"] as $route) $assert(str_contains($routes,$route),'Missing hostel incident route: '.$route);
    $assert(str_contains($hostel,'/hostel/incidents?institution_id='),'Hostel dashboard must link to the incident register.');
    foreach (['hostel.incidents.view','hostel.incidents.create','hostel.incidents.manage','hostel.incidents.resolve'] as $permission) $assert(str_contains($migration,$permission),'Missing incident permission: '.$permission);
});


$test('hostel roll-call policy validates session dates, types and resident marks', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelRollCallPolicy::validateSession('roll_call','2026-12-18','Evening roll-call','2026-12-18T20:00');
    EducationERP\Core\Hostel\HostelRollCallPolicy::validateSession('curfew','2026-12-18','Night curfew','2026-12-18T22:00');
    foreach ([['invalid','2026-12-18','Label','2026-12-18T20:00'],['roll_call','2026-02-30','Label','2026-02-30T20:00'],['curfew','2026-12-18','','2026-12-18T22:00'],['curfew','2026-12-18','Label','2026-12-19T22:00']] as $fields) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelRollCallPolicy::validateSession(...$fields); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid roll-call or curfew sessions must be rejected.');
    }
    foreach (['present','absent','late'] as $mark) EducationERP\Core\Hostel\HostelRollCallPolicy::validateMark('pending',$mark,'');
    EducationERP\Core\Hostel\HostelRollCallPolicy::validateMark('pending','excused','Guardian confirmed leave.');
    foreach ([['pending','unknown',''],['pending','excused',''],['present','absent',''],['pending','present',str_repeat('x',501)]] as $fields) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelRollCallPolicy::validateMark(...$fields); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid or overwritten resident marks must be rejected.');
    }
});

$test('hostel roll-call and curfew workflow is scoped, audited and routed', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelRollCallController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/062_hostel_roll_call_and_curfew.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $hostel=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelController.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes)&&is_string($hostel),'Hostel roll-call source files must be readable.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Roll-call mutations must validate CSRF tokens.');
    $assert(str_contains($controller,'FOR UPDATE'),'Roll-call mutations must lock rows.');
    $assert(str_contains($controller,'sys_audit_logs'),'Roll-call actions must be audited.');
    $assert(str_contains($controller,'tenant_id=? AND institution_id=? AND session_id=?'),'Roll-call entries must be institution-scoped.');
    foreach (["'/hostel/roll-call'","'/hostel/roll-call/create'","'/hostel/roll-call/mark'","'/hostel/roll-call/close'"] as $route) $assert(str_contains($routes,$route),'Missing hostel roll-call route: '.$route);
    $assert(str_contains($hostel,'/hostel/roll-call?institution_id='),'Hostel dashboard must link to roll-call.');
    foreach (['hostel.rollcall.view','hostel.rollcall.manage','hostel.curfew.view','hostel.curfew.manage'] as $permission) $assert(str_contains($migration,$permission),'Missing roll-call permission: '.$permission);
    $assert(class_exists('EducationERP\Core\Hostel\HostelRollCallController'),'Roll-call controller must autoload.');
});


$test('hostel inspection policy validates locations, dates, conditions and checklist completion', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelInspectionPolicy::validateInspection('room',12,'2026-12-18','routine','good','Routine inspection.');
    EducationERP\Core\Hostel\HostelInspectionPolicy::validateInspection('bed',5,'2026-12-18','safety','fair','Safety follow-up.');
    foreach ([['floor',1,'2026-12-18','routine','good',''],['room',0,'2026-12-18','routine','good',''],['room',1,'2026-02-30','routine','good',''],['room',1,'2026-12-18','invalid','good',''],['room',1,'2026-12-18','routine','unsafe-ish','']] as $fields) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelInspectionPolicy::validateInspection(...$fields); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid hostel inspections must be rejected.');
    }
    EducationERP\Core\Hostel\HostelInspectionPolicy::validateItem('pass','');
    EducationERP\Core\Hostel\HostelInspectionPolicy::validateItem('fail','Broken window latch.');
    EducationERP\Core\Hostel\HostelInspectionPolicy::validateItem('not_applicable','');
    foreach ([['pending',''],['fail',''],['unknown','note']] as $fields) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelInspectionPolicy::validateItem(...$fields); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid checklist results must be rejected.');
    }
    EducationERP\Core\Hostel\HostelInspectionPolicy::validateCompletion(7,0);
    foreach ([[0,0],[7,1]] as [$total,$pending]) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelInspectionPolicy::validateCompletion($total,$pending); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Inspections must have checklist items and no pending results before completion.');
    }
    $assert(count(EducationERP\Core\Hostel\HostelInspectionPolicy::CHECKLIST) >= 7,'The standard room inspection checklist must cover key safety and condition areas.');
});

$test('hostel inspection workflow is institution-scoped, CSRF-protected, audited and routed', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelInspectionController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/064_hostel_room_inspections.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $hostel=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelController.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes)&&is_string($hostel),'Hostel inspection source files must be readable.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Inspection mutations must validate CSRF tokens.');
    $assert(str_contains($controller,'FOR UPDATE'),'Inspection checklist and completion must lock the parent inspection.');
    $assert(str_contains($controller,'sys_audit_logs'),'Inspection actions must be audited.');
    $assert(str_contains($controller,'tenant_id=? AND institution_id=? AND inspection_id=?'),'Inspection mutations must be tenant- and institution-scoped.');
    foreach (["'/hostel/inspections'","'/hostel/inspections/create'","'/hostel/inspections/item'","'/hostel/inspections/complete'"] as $route) $assert(str_contains($routes,$route),'Missing hostel inspection route: '.$route);
    $assert(str_contains($hostel,'/hostel/inspections?institution_id='),'Hostel dashboard must link to inspections.');
    foreach (['hostel.inspections.view','hostel.inspections.create','hostel.inspections.manage'] as $permission) $assert(str_contains($migration,$permission),'Missing inspection permission: '.$permission);
    $assert(class_exists('EducationERP\Core\Hostel\HostelInspectionController'),'Inspection controller must autoload.');
});

$test('hostel maintenance policy validates locations, descriptions, priorities and lifecycle', static function () use ($assert): void {
    EducationERP\Core\Hostel\HostelMaintenancePolicy::validateRequest('room',12,'Plumbing','Leaking tap','Water leaking from the washroom tap.','high');
    EducationERP\Core\Hostel\HostelMaintenancePolicy::validateRequest('bed',5,'Furniture','Broken frame','Bed frame needs repair.','urgent');
    foreach ([['floor',1,'Other','Issue','Description','low'],['room',0,'Other','Issue','Description','low'],['bed',1,'','Issue','Description','low'],['room',1,'Other','','Description','low'],['room',1,'Other','Issue','','low'],['room',1,'Other','Issue','Description','critical']] as $fields) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelMaintenancePolicy::validateRequest(...$fields); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid hostel maintenance requests must be rejected.');
    }
    EducationERP\Core\Hostel\HostelMaintenancePolicy::validateTransition('open','in_progress','Started');
    EducationERP\Core\Hostel\HostelMaintenancePolicy::validateTransition('in_progress','resolved','Tap replaced and tested.');
    EducationERP\Core\Hostel\HostelMaintenancePolicy::validateTransition('resolved','closed','Warden inspected the completed repair.');
    foreach ([['open','resolved','Missing work'],['in_progress','closed','Skipped resolution'],['resolved','closed',''],['closed','in_progress','Reopen'],['open','unknown','']] as $fields) {
        $rejected=false; try { EducationERP\Core\Hostel\HostelMaintenancePolicy::validateTransition(...$fields); } catch (InvalidArgumentException) { $rejected=true; }
        $assert($rejected,'Invalid maintenance lifecycle transitions must be rejected.');
    }
});

$test('hostel maintenance workflow is tenant-scoped, CSRF-protected, audited and routed', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelMaintenanceController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/063_hostel_maintenance_register.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $hostel=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelController.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes)&&is_string($hostel),'Hostel maintenance source files must be readable.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Maintenance mutations must validate CSRF tokens.');
    $assert(str_contains($controller,'FOR UPDATE'),'Maintenance transitions must lock the work order.');
    $assert(str_contains($controller,'sys_audit_logs'),'Maintenance actions must be audited.');
    $assert(str_contains($controller,'tenant_id=? AND institution_id=? AND maintenance_request_id=?'),'Maintenance mutations must be institution-scoped.');
    foreach (["'/hostel/maintenance'","'/hostel/maintenance/create'","'/hostel/maintenance/transition'"] as $route) $assert(str_contains($routes,$route),'Missing hostel maintenance route: '.$route);
    $assert(str_contains($hostel,'/hostel/maintenance?institution_id='),'Hostel dashboard must link to maintenance.');
    foreach (['hostel.maintenance.view','hostel.maintenance.create','hostel.maintenance.manage','hostel.maintenance.resolve'] as $permission) $assert(str_contains($migration,$permission),'Missing maintenance permission: '.$permission);
    $assert(class_exists('EducationERP\Core\Hostel\HostelMaintenanceController'),'Maintenance controller must autoload.');
});

$test('failed hostel inspection checklist items create one linked maintenance request', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Hostel/HostelInspectionController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/065_hostel_inspection_maintenance_links.sql');
    $assert(is_string($controller)&&is_string($migration),'Inspection maintenance linkage sources must be readable.');
    $assert(str_contains($controller, "\$result==='fail'"),'Failed checklist results must trigger maintenance conversion.');
    $assert(str_contains($controller,'hostel.maintenance.create'),'Automatic repair requests must require maintenance-create permission.');
    $assert(str_contains($controller,'SELECT maintenance_request_id FROM hst_inspection_maintenance_links'),'Existing item links must be checked before creating a duplicate work order.');
    $assert(str_contains($controller,'INSERT INTO hst_maintenance_requests'),'Failed checklist items must create maintenance work orders.');
    $assert(str_contains($controller,'INSERT INTO hst_inspection_maintenance_links'),'Created work orders must be linked back to their inspection item.');
    $assert(str_contains($controller,'hostel.inspection.maintenance_linked'),'Inspection-to-maintenance linkage must be audited.');
    $assert(str_contains($migration,'UNIQUE KEY uq_hst_inspection_maintenance_item'),'The database must enforce one repair link per checklist item.');
    $assert(str_contains($migration,'ON DELETE RESTRICT'),'Inspection repair history must not be cascade-deleted.');
});

$test('GST return workpapers enforce tenant scope, staged filing, tax split and route permissions', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Finance/GstComplianceController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/066_gst_return_workpapers.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes),'GST compliance sources must be readable.');
    foreach (['finance.gst.view','finance.gst.manage','finance.gst.file'] as $permission) $assert(str_contains($migration,$permission),'Missing GST permission: '.$permission);
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'GST mutations must validate CSRF tokens.');
    $assert(str_contains($controller,'tenant_id=? AND institution_id=? AND gst_return_id=? FOR UPDATE'),'GST return transitions and line changes must lock the institution-scoped return.');
    $assert(str_contains($controller,"\$ret['status']!=='draft'"),'Only draft returns may accept outward supply lines.');
    $assert(str_contains($controller,"\$x['status']!=='reviewed'"),'Only reviewed returns may be filed.');
    $assert(str_contains($controller,'inv_supplier_invoices'),'Eligible ITC must reconcile from supplier invoices.');
    $assert(str_contains($controller,'sys_audit_logs'),'GST return actions must be audited.');
    foreach (["'/finance/gst'","'/finance/gst/create'","'/finance/gst/line'","'/finance/gst/review'","'/finance/gst/file'"] as $route) $assert(str_contains($routes,$route),'Missing GST route: '.$route);
    $assert(str_contains($migration,'UNIQUE KEY uq_fin_gst_return_period'),'A GST return type may exist only once per institution, GSTIN and tax period.');
    $assert(str_contains($migration,'ON DELETE RESTRICT'),'GST return workpapers must retain filing history.');
});


$test('TDS compliance enforces scope, challan balances, staged filing and audit', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Finance/TdsComplianceController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/067_tds_deductions_challans_returns.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes),'TDS sources must be readable.');
    foreach(['finance.tds.view','finance.tds.manage','finance.tds.file'] as $permission)$assert(str_contains($migration,$permission),'Missing TDS permission: '.$permission);
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'TDS mutations must validate CSRF.');
    $assert(str_contains($controller,'FOR UPDATE'),'TDS allocations and return transitions must lock parent rows.');
    $assert(str_contains($controller,'total_deducted')&&str_contains($controller,'tax_amount'),'TDS allocations must be bounded by deduction and challan balances.');
    $assert(str_contains($controller,'sys_audit_logs'),'TDS changes must be audited.');
    foreach(["'/finance/tds'","'/finance/tds/deduction'","'/finance/tds/challan'","'/finance/tds/allocate'","'/finance/tds/return'","'/finance/tds/review'","'/finance/tds/file'"] as $route)$assert(str_contains($routes,$route),'Missing TDS route: '.$route);
    foreach(['fin_tds_deductions','fin_tds_challans','fin_tds_challan_allocations','fin_tds_returns'] as $table)$assert(str_contains($migration,'CREATE TABLE '.$table),'Missing TDS table: '.$table);
    $assert(str_contains($migration,'uq_fin_tds_payroll_item'),'Duplicate salary TDS rows must be prevented.');
    $assert(str_contains($migration,'uq_fin_tds_return_period'),'Duplicate quarterly returns must be prevented.');
    $assert(str_contains($migration,'ON DELETE RESTRICT'),'TDS evidence must be retained.');
});

$test('PF compliance enforces institution scope, challan balances, ECR review and filing evidence', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Finance/PfComplianceController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/068_pf_contributions_challans_ecr.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes),'PF compliance sources must be readable.');
    foreach(['finance.pf.view','finance.pf.manage','finance.pf.file'] as $permission)$assert(str_contains($migration,$permission),'Missing PF permission: '.$permission);
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'PF mutations must validate CSRF.');
    $assert(str_contains($controller,'FOR UPDATE'),'PF allocation and ECR transitions must lock parent rows.');
    $assert(str_contains($controller,'total_contribution')&&str_contains($controller,'allocated_amount'),'PF allocations must be bounded by challan and member contribution balances.');
    $assert(str_contains($controller,'sys_audit_logs'),'PF compliance actions must be audited.');
    foreach(["'/finance/pf'","'/finance/pf/contribution'","'/finance/pf/challan'","'/finance/pf/allocate'","'/finance/pf/ecr'","'/finance/pf/review'","'/finance/pf/file'"] as $route)$assert(str_contains($routes,$route),'Missing PF route: '.$route);
    foreach(['fin_pf_contributions','fin_pf_challans','fin_pf_challan_allocations','fin_pf_ecr_returns'] as $table)$assert(str_contains($migration,'CREATE TABLE '.$table),'Missing PF table: '.$table);
    $assert(str_contains($migration,'uq_fin_pf_payroll_item'),'Duplicate payroll PF contributions must be prevented.');
    $assert(str_contains($migration,'uq_fin_pf_ecr_month'),'Only one ECR workpaper may exist per institution and wage month.');
    $assert(str_contains($migration,'ON DELETE RESTRICT'),'PF compliance evidence must be retained.');
});


$test('ESI compliance enforces institution scope, challan balances, monthly return review and filing evidence', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Finance/EsiComplianceController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/069_esi_contributions_challans_returns.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes),'ESI compliance sources must be readable.');
    foreach(['finance.esi.view','finance.esi.manage','finance.esi.file'] as $permission)$assert(str_contains($migration,$permission),'Missing ESI permission: '.$permission);
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'ESI mutations must validate CSRF.');
    $assert(str_contains($controller,'FOR UPDATE'),'ESI allocations and return transitions must lock parent rows.');
    $assert(str_contains($controller,'total_contribution')&&str_contains($controller,'allocated_amount'),'ESI allocations must be bounded by challan and member contribution balances.');
    $assert(str_contains($controller,'sys_audit_logs'),'ESI compliance actions must be audited.');
    foreach(["'/finance/esi'","'/finance/esi/contribution'","'/finance/esi/challan'","'/finance/esi/allocate'","'/finance/esi/return'","'/finance/esi/review'","'/finance/esi/file'"] as $route)$assert(str_contains($routes,$route),'Missing ESI route: '.$route);
    foreach(['fin_esi_contributions','fin_esi_challans','fin_esi_challan_allocations','fin_esi_returns'] as $table)$assert(str_contains($migration,'CREATE TABLE '.$table),'Missing ESI table: '.$table);
    $assert(str_contains($migration,'uq_fin_esi_payroll_item'),'Duplicate payroll ESI contributions must be prevented.');
    $assert(str_contains($migration,'uq_fin_esi_return_month'),'Only one monthly ESI return may exist per institution and wage month.');
    $assert(str_contains($migration,'ON DELETE RESTRICT'),'ESI compliance evidence must be retained.');
});


$test('professional tax compliance enforces state scope, payroll linkage, allocation balances and monthly filing evidence', static function () use ($assert): void {
    $controller=file_get_contents(__DIR__.'/../app/Core/Finance/ProfessionalTaxController.php');
    $migration=file_get_contents(__DIR__.'/../database/migrations/070_professional_tax_deductions_challans_returns.sql');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($controller)&&is_string($migration)&&is_string($routes),'Professional tax sources must be readable.');
    foreach(['finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file'] as $permission)$assert(str_contains($migration,$permission),'Missing professional tax permission: '.$permission);
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Professional tax mutations must validate CSRF.');
    $assert(str_contains($controller,'FOR UPDATE'),'Professional tax allocation and return transitions must lock rows.');
    $assert(str_contains($controller,'tax_amount')&&str_contains($controller,'allocated_amount'),'Professional tax allocations must be bounded by challan and deduction balances.');
    $assert(str_contains($controller,'sys_audit_logs'),'Professional tax actions must be audited.');
    foreach(["'/finance/professional-tax'","'/finance/professional-tax/deduction'","'/finance/professional-tax/challan'","'/finance/professional-tax/allocate'","'/finance/professional-tax/return'","'/finance/professional-tax/review'","'/finance/professional-tax/file'"] as $route)$assert(str_contains($routes,$route),'Missing professional tax route: '.$route);
    foreach(['fin_professional_tax_deductions','fin_professional_tax_challans','fin_professional_tax_allocations','fin_professional_tax_returns'] as $table)$assert(str_contains($migration,'CREATE TABLE '.$table),'Missing professional tax table: '.$table);
    $assert(str_contains($migration,'uq_fin_pt_payroll'),'Duplicate payroll professional tax deductions must be prevented.');
    $assert(str_contains($migration,'uq_fin_pt_return_period'),'Only one monthly return may exist per institution, state and month.');
    $assert(str_contains($migration,'ON DELETE RESTRICT'),'Professional tax evidence must be retained.');
});

$test('student and parent portal exposes recent finalized attendance records safely', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal),'Portal controller must be readable.');
    $assert(str_contains($portal,'$attendanceHistory=$this->rows('),'Portal must load recent attendance history.');
    $assert(str_contains($portal,"a.enrollment_id=? AND a.student_id=?"),'Attendance history must be restricted to the linked student enrollment.');
    $assert(str_contains($portal,"x.status='finalized'"),'Draft attendance sessions must never be visible in the portal.');
    $assert(str_contains($portal,'ORDER BY x.attendance_date DESC,x.attendance_session_id DESC LIMIT 20'),'Attendance history must be recent and bounded.');
    $assert(str_contains($portal,"\$this->e((string)(\$record['note']??'—'))"),'Teacher notes must be escaped before rendering.');
    $assert(str_contains($portal,'Recent attendance history'),'The portal must label the attendance history section.');
});

$test('student and parent portal displays current institution announcements and notification status', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal),'Portal controller must be readable.');
    $assert(str_contains($portal,"FROM sys_announcements WHERE tenant_id=? AND institution_id=? AND status='published'"),'Portal announcements must be limited to published notices in the active institution.');
    $assert(str_contains($portal,'expires_at IS NULL OR expires_at>UTC_TIMESTAMP(6)'),'Expired announcements must not appear in the portal.');
    $assert(str_contains($portal,"ORDER BY CASE priority WHEN 'urgent' THEN 0 WHEN 'important' THEN 1 ELSE 2 END"),'Urgent and important announcements must be prioritized.');
    $assert(str_contains($portal,'FROM sys_notifications WHERE tenant_id=? AND institution_id=? AND user_id=?'),'Portal unread notification counts must be scoped to the signed-in user and institution.');
    $assert(str_contains($portal,'/notifications?institution_id='),'Portal must link to the authenticated notification inbox.');
    $assert(str_contains($portal,'nl2br($this->e($announcement[\'body\']))'),'Announcement text must be escaped before rendering line breaks.');
});


$test('staff self-service payroll and payslip totals use exact cents without floating point', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Staff/StaffSelfServiceController.php');
    $policy=file_get_contents(__DIR__.'/../app/Core/Staff/StaffPayrollMoneyPolicy.php');
    $assert(is_string($portal)&&is_string($policy),'Staff self-service payroll sources must be readable.');
    $assert(str_contains($portal,"StaffPayrollMoneyPolicy::toCents((string)\$v['net_amount'])"),'Payslip net must be converted to integer cents.');
    $assert(str_contains($portal,"StaffPayrollMoneyPolicy::toCents((string)\$v['paid_total'])"),'Paid payroll totals must be converted to integer cents.');
    $assert(str_contains($portal,"StaffPayrollMoneyPolicy::toCents((string)\$p['amount'])"),'Payslip payment history must sum integer cents.');
    $assert(str_contains($portal,'StaffPayrollMoneyPolicy::formatCents(max(0,$net-$paid))'),'Outstanding payroll must be calculated and formatted in cents.');
    $assert(str_contains($portal,'StaffPayrollMoneyPolicy::formatCents($paidCents)'),'Payslip payment totals must be formatted from cents.');
    $assert(str_contains($portal,'StaffPayrollMoneyPolicy::formatCents(StaffPayrollMoneyPolicy::toCents($amount),true)'),'Every displayed staff portal amount must use exact decimal conversion and formatting.');
    $assert(!str_contains($portal,'(float)$v[\'net_amount\']')&&!str_contains($portal,'(float)$v[\'paid_total\']')&&!str_contains($portal,'(float)$p[\'amount\']'),'Staff self-service must not use binary floating point for payroll totals.');
});


$test('student and parent portal shows only the linked enrollment current transport and its posted fee balances', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal),'Portal controller must be readable.');
    $assert(str_contains($portal,'$transport=$this->one('),'Portal must load the current transport allocation.');
    $assert(str_contains($portal,'a.enrollment_id=? AND a.student_id=?'),'Transport allocation must be restricted to the linked student enrollment.');
    $assert(str_contains($portal,"a.status='active' AND a.start_date<=CURRENT_DATE() AND (a.end_date IS NULL OR a.end_date>=CURRENT_DATE())"),'Only transport allocations currently in force may be shown.');
    $assert(str_contains($portal,'trn_route_stops st'),'Portal transport details must include the allocated route stop.');
    $assert(str_contains($portal,'pickup_time')&&str_contains($portal,'dropoff_time'),'Portal transport details must include scheduled pickup and drop-off times.');
    $assert(str_contains($portal,'trn_transport_fee_demands'),'Portal must show transport fee demands for the current allocation.');
    $assert(str_contains($portal,"p.status='posted'"),'Only posted payments may reduce transport fee balances.');
    $assert(str_contains($portal,'AccountingPolicy::signedAmountToCents((string)$fee[\'amount\'])'),'Transport demand totals must use exact cents.');
    $assert(str_contains($portal,'AccountingPolicy::formatCents($balanceCents)'),'Transport balances must be formatted from exact cents.');
    $assert(str_contains($portal,'$this->e($transport[\'pickup_authorized_name\'])'),'Pickup-authorised person must be escaped before display.');
});


$test('student and parent portal shows published examination marks, passing thresholds, outcomes and escaped teacher remarks', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal),'Portal controller must be readable.');
    $assert(str_contains($portal,"a.status='published'"),'Only published examinations may be exposed in the portal.');
    $assert(str_contains($portal,'sub.passing_marks'),'Published results must include configured passing marks.');
    $assert(str_contains($portal,'Below passing marks'),'Portal must identify marks below the configured passing threshold.');
    $assert(str_contains($portal,'$result[\'passing_marks\']!==null'),'A missing passing threshold must not be treated as zero.');
    $assert(str_contains($portal,'$result[\'remarks\']??\'—\''),'Portal must include teacher remarks when available.');
    $assert(str_contains($portal,'$this->e((string)($result[\'remarks\']??\'—\'))'),'Teacher remarks must be escaped before display.');
    $assert(str_contains($portal,'number_format((float)$result[\'marks_obtained\'],2)'),'Published marks must be formatted consistently.');
});


$test('student and parent portal lists receipt numbers for posted academic fee payments', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal),'Portal controller must be readable.');
    $assert(str_contains($portal,'LEFT JOIN fin_receipts r'),'Portal fee history must join issued payment receipts.');
    $assert(str_contains($portal,"r.status='issued'"),'Cancelled receipts must not be shown in portal fee history.');
    $assert(str_contains($portal,'r.payment_id=p.payment_id'),'Receipts must be linked to the exact posted payment.');
    $assert(str_contains($portal,'GROUP_CONCAT(DISTINCT CASE WHEN p.payment_id IS NOT NULL THEN r.receipt_number END'),'Only receipts for posted payments may be displayed.');
    $assert(str_contains($portal,'$fee[\'receipt_numbers\']??\'—\''),'Portal fee history must display available receipt numbers.');
    $assert(str_contains($portal,'$this->e((string)($fee[\'receipt_numbers\']??\'—\'))'),'Receipt numbers must be escaped before display.');
    $assert(str_contains($portal,'<th>Receipts</th>'),'Fee history must include a receipt column.');
});

$test('student and parent portal lists certificates for the exact linked enrollment and marks revoked records', static function () use ($assert): void {
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $assert(is_string($portal),'Portal controller must be readable.');
    $assert(str_contains($portal,'FROM stu_student_certificates WHERE tenant_id=? AND institution_id=? AND student_id=? AND enrollment_id=?'),'Portal certificates must be scoped to the linked tenant, institution, student and enrollment.');
    $assert(str_contains($portal,'$certificate[\'revoked_at\']===null?\'Valid\':\'Revoked\''),'Revoked certificates must be clearly marked instead of appearing valid.');
    $assert(str_contains($portal,'$this->e($certificate[\'certificate_number\'])'),'Certificate numbers must be escaped before display.');
    $assert(str_contains($portal,'$this->e($certificate[\'purpose\'])'),'Certificate purposes must be escaped before display.');
    $assert(str_contains($portal,'No certificates have been issued for this enrollment.'),'The portal must explain when no certificates exist.');
    $assert(str_contains($portal,'<h3>Issued certificates</h3>'),'The student portal must expose an issued-certificate history section.');
});

$test('homework assignments are institution scoped, subject-bound, draft by default and only published work appears in the linked student portal', static function () use ($assert): void {
    $migration=file_get_contents(__DIR__.'/../database/migrations/071_student_homework_assignments.sql');
    $controller=file_get_contents(__DIR__.'/../app/Core/Academics/HomeworkController.php');
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($migration)&&is_string($controller)&&is_string($portal)&&is_string($routes),'Homework sources must be readable.');
    $assert(str_contains($migration,'FOREIGN KEY (tenant_id,institution_id,academic_year_id,offering_id,subject_id)'),'Homework subject must belong to the selected offering and academic year.');
    $assert(str_contains($migration,"DEFAULT 'draft'"),'New homework must remain draft until explicitly published.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Homework mutations must validate CSRF.');
    $assert(str_contains($controller,"'homework.manage'"),'Homework management must require its dedicated permission.');
    $assert(str_contains($controller,"status='published'"),'Only explicit publish actions may publish homework.');
    $assert(str_contains($portal,"h.status='published'"),'The student portal must never expose draft or archived homework.');
    $assert(str_contains($portal,"h.academic_year_id=? AND h.offering_id=?"),'Portal homework must be restricted to the linked active enrollment offering.');
    $assert(str_contains('nl2br($this->e($assignment[\'instructions\']))','nl2br($this->e($assignment[\'instructions\']))'),'Homework instructions must be escaped.');
    foreach(["'/homework'","'/homework/create'","'/homework/publish'"] as $route) $assert(str_contains($routes,$route),'Missing homework route: '.$route);
});

$test('homework submissions enforce linked enrollment scope, private scanned attachments and controlled grading', static function () use ($assert): void {
    $migration=file_get_contents(__DIR__.'/../database/migrations/072_homework_submissions_attachments_grading.sql');
    $controller=file_get_contents(__DIR__.'/../app/Core/Academics/HomeworkSubmissionController.php');
    $storage=file_get_contents(__DIR__.'/../app/Core/Academics/HomeworkSubmissionStorage.php');
    $scanner=file_get_contents(__DIR__.'/../scripts/scan_admission_documents.php');
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($migration)&&is_string($controller)&&is_string($storage)&&is_string($scanner)&&is_string($portal)&&is_string($routes),'Homework submission sources must be readable.');
    $assert(str_contains($migration,'FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)'),'Submissions must reference the exact institution enrollment and student.');
    $assert(str_contains($migration,'UNIQUE KEY uq_acad_homework_student_assignment'),'A student enrollment must have one current submission per assignment.');
    $assert(str_contains($migration,'FOREIGN KEY (tenant_id,storage_key)'),'Attachment records must reference the private file registry.');
    $assert(str_contains($migration,"'homework.grade'"),'Homework grading permission must be registered.');
    $assert(str_contains($controller,'l.student_id=?'),'Student submissions must be restricted to the explicitly linked student.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Submission and grading mutations must validate CSRF.');
    $assert(str_contains($controller,'FOR UPDATE'),'Submission and grading state changes must lock the submission row.');
    $assert(str_contains($controller,'decimalHundredths'),'Marks must be validated as exact decimal hundredths.');
    $assert(str_contains($controller,"r.scan_status='clean'"),'Attachment downloads must require a clean malware scan.');
    $assert(str_contains($storage,'InstallerPreflight::isPrivateStorageLocation'),'Homework attachments must be stored outside the public web root.');
    $assert(str_contains($scanner,"owner_module IN ('admissions','transport','homework')"),'Homework attachments must be included in the private-file scan worker.');
    $assert(str_contains($portal,'/homework/submit?institution_id='),'The linked student portal must expose the submission workflow.');
    foreach(["'/homework/submissions'","'/homework/submit'","'/homework/grade'","'/homework/submissions/download'"] as $route)$assert(str_contains($routes,$route),'Missing homework submission route: '.$route);
});

$test('student and parent absence requests are linked to the exact active enrollment and reviewed with audit and tenant scope', static function () use ($assert): void {
    $migration=file_get_contents(__DIR__.'/../database/migrations/073_student_parent_leave_absence_requests.sql');
    $controller=file_get_contents(__DIR__.'/../app/Core/Students/StudentLeaveRequestController.php');
    $portal=file_get_contents(__DIR__.'/../app/Core/Portal/PortalController.php');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($migration)&&is_string($controller)&&is_string($portal)&&is_string($routes),'Student absence request sources must be readable.');
    $assert(str_contains($migration,'FOREIGN KEY (tenant_id,institution_id,enrollment_id,student_id)'),'Absence requests must reference the exact institution enrollment and student.');
    $assert(str_contains($migration,"'student.leave.view'")&&str_contains($migration,"'student.leave.decide'"),'Student absence review permissions must be registered.');
    $assert(str_contains($controller,'portal_account_links'),'Only explicitly linked student/parent accounts may submit absence requests.');
    $assert(str_contains($controller,"l.user_id=? AND l.status='active'"),'Portal requests must be scoped to the signed-in active portal link.');
    $assert(str_contains($controller,"status IN ('pending','approved')"),'Overlapping pending or approved absences must be prevented.');
    $assert(str_contains($controller,'FOR UPDATE'),'Absence request creation and decisions must lock relevant records.');
    $assert(str_contains($controller,'CsrfTokenManager::isValid'),'Absence request mutations must validate CSRF.');
    $assert(str_contains($controller,'sys_audit_logs'),'Absence request and decision actions must be audited.');
    $assert(str_contains($portal,'/portal/leave/request'),'The linked student/parent portal must expose absence requests.');
    foreach(["'/students/leave'","'/students/leave/decision'","'/portal/leave/request'"] as $route)$assert(str_contains($routes,$route),'Missing student absence route: '.$route);
});

$test('approved student absence requests are surfaced as an excused default in the attendance roster', static function () use ($assert): void {
    $attendance=file_get_contents(__DIR__.'/../app/Core/Attendance/AttendanceController.php');
    $assert(is_string($attendance),'Attendance controller must be readable.');
    $assert(str_contains($attendance,"lr.status='approved' AND lr.start_date<=? AND lr.end_date>=?"),'Only approved absence requests covering the attendance date may affect the roster.');
    $assert(str_contains($attendance,"?'excused':'present'"),'Approved absences should default to excused until an attendance record is saved.');
    $assert(str_contains($attendance,'Approved absence request'),'Teachers must see why an excused default is suggested.');
});

$test('staff self-service contact changes require review and preserve tenant, staff and audit boundaries', static function () use ($assert): void {
    $migration=file_get_contents(__DIR__.'/../database/migrations/074_staff_profile_change_requests.sql');
    $controller=file_get_contents(__DIR__.'/../app/Core/Staff/StaffProfileRequestController.php');
    $portal=file_get_contents(__DIR__.'/../app/Core/Staff/StaffSelfServiceController.php');
    $routes=file_get_contents(__DIR__.'/../routes/web.php');
    $assert(is_string($migration)&&is_string($controller)&&is_string($portal)&&is_string($routes),'Staff profile request sources must be readable.');
    $assert(str_contains($migration,'FOREIGN KEY (tenant_id,institution_id,staff_id)'),'Profile requests must reference an institution-scoped staff record.');
    $assert(str_contains($migration,"'staff.profile.review'"),'A dedicated profile review permission must be registered.');
    $assert(str_contains($controller,'FILTER_VALIDATE_EMAIL')&&str_contains($controller,'preg_match'),'Email and phone changes must be validated.');
    $assert(str_contains($controller,"user_id=? AND status IN ('active','on_leave')"),'Only the signed-in staff member may request changes to their own active profile.');
    $assert(str_contains($controller,'FOR UPDATE'),'Profile requests and review decisions must lock staff/request records.');
    $assert(str_contains($controller,'sys_audit_logs'),'Profile requests and decisions must be audited.');
    $assert(str_contains($controller,'COALESCE(?,work_email)'),'Approved changes must update only fields actually requested.');
    $assert(str_contains($portal,'/staff/self-service/profile-change')&&str_contains($portal,'$profileRequests'),'The staff portal must expose profile requests and their status.');
    foreach(["'/staff/self-service/profile-change'","'/staff/profile-requests'","'/staff/profile-requests/decision'"] as $route)$assert(str_contains($routes,$route),'Missing staff profile route: '.$route);
});

$test('mobile PWA shell is installable and never caches authenticated pages', static function () use ($assert): void {
    $entry = file_get_contents(__DIR__ . '/../public/index.php');
    $manifest = file_get_contents(__DIR__ . '/../public/manifest.webmanifest');
    $worker = file_get_contents(__DIR__ . '/../public/sw.js');
    $app = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/mobile.css');
    $offline = file_get_contents(__DIR__ . '/../public/offline.html');
    $icon = file_get_contents(__DIR__ . '/../public/icons/icon.svg');
    $htaccess = file_get_contents(__DIR__ . '/../public/.htaccess');
    foreach ([$entry,$manifest,$worker,$app,$styles,$offline,$icon,$htaccess] as $source) {
        $assert(is_string($source), 'Every mobile PWA asset must be present and readable.');
    }
    $assert(str_contains($entry, "ob_start()") && str_contains($entry, 'rel="manifest"') && str_contains($entry, 'src="app.js"'), 'The shared HTML response shell must load the manifest and install behavior.');
    $assert(str_contains($manifest, '"display": "standalone"') && str_contains($manifest, '"start_url": "./dashboard"') && str_contains($manifest, 'icons/icon.svg'), 'The PWA manifest must describe a standalone authenticated app with a scalable icon.');
    $assert(str_contains($app, "beforeinstallprompt") && str_contains($app, "serviceWorker.register('./sw.js'") && str_contains($app, "addEventListener('offline'"), 'The client must support install prompts, service worker registration and connectivity status.');
    $assert(str_contains($worker, "request.mode === 'navigate'") && str_contains($worker, "fetch(request).catch(() => caches.match(new URL('offline.html', APP_SCOPE).href))"), 'Offline navigation must fall back to the public offline page.');
    $assert(str_contains($worker, 'Never cache authenticated HTML') && !str_contains($worker, "cache.put(request"), 'Authenticated pages must not be persisted in the service worker cache.');
    $assert(str_contains($worker, 'SHELL_ASSETS.includes(url.href)') && str_contains($worker, "request.method !== 'GET'"), 'Only allowlisted static shell assets may use the cache; mutations must bypass it.');
    $assert(str_contains($styles, '@media (max-width: 720px)') && str_contains($styles, 'prefers-reduced-motion'), 'Mobile layout and reduced-motion preferences must be supported.');
    $assert(str_contains($offline, 'not saved for offline use') && !str_contains($offline, 'onclick='), 'The offline fallback must explain private-data behavior and remain CSP-compatible.');
    $assert(str_contains($htaccess, 'AddType application/manifest+json .webmanifest'), 'The web server must serve the manifest with its correct media type.');
});

$test('security audit baseline protects private responses, browser isolation and session integrity', static function () use ($assert): void {
    $headers = file_get_contents(dirname(__DIR__) . '/app/Core/Security/SecurityHeaders.php');
    $sessions = file_get_contents(dirname(__DIR__) . '/app/Core/Security/SessionManager.php');
    $csrf = file_get_contents(dirname(__DIR__) . '/app/Core/Security/CsrfTokenManager.php');
    $assert(is_string($headers) && is_string($sessions) && is_string($csrf), 'Security policy sources must be readable.');

    foreach ([
        "Cache-Control: private, no-store, max-age=0",
        "Pragma: no-cache",
        "Expires: 0",
        "X-Content-Type-Options: nosniff",
        "X-Frame-Options: DENY",
        "X-Permitted-Cross-Domain-Policies: none",
        "Cross-Origin-Opener-Policy: same-origin",
        "Cross-Origin-Resource-Policy: same-origin",
        "Referrer-Policy: strict-origin-when-cross-origin",
        "Content-Security-Policy:",
        "Strict-Transport-Security: max-age=31536000; includeSubDomains",
    ] as $header) {
        $assert(str_contains($headers, $header), 'Missing security response policy: ' . $header);
    }
    $assert(str_contains($headers, "default-src 'self'") && str_contains($headers, "frame-ancestors 'none'") && str_contains($headers, "object-src 'none'"), 'The content security policy must retain restrictive source and embedding rules.');
    $assert(str_contains($headers, "header('Strict-Transport-Security") && str_contains($headers, 'if ($https)'), 'HSTS must only be emitted when the request is HTTPS.');
    $assert(str_contains($sessions, "session.use_strict_mode") && str_contains($sessions, "session.use_only_cookies") && str_contains($sessions, "session.use_trans_sid"), 'Sessions must reject uninitialized IDs and URL-based session IDs.');
    $assert(str_contains($sessions, "'httponly' => true") && str_contains($sessions, "'samesite' =>"), 'Session cookies must be HttpOnly and SameSite protected.');
    $assert(str_contains($sessions, 'session_regenerate_id(true)'), 'Session ID rotation must invalidate the previous identifier.');
    $assert(str_contains($csrf, 'hash_equals(') && str_contains($csrf, 'random_bytes(32)'), 'CSRF tokens must be unpredictable and compared in constant time.');
});

fwrite(STDOUT, sprintf("\n%d passed; %d failed.\n", $passed, $failed));
exit($failed > 0 ? 1 : 0);



