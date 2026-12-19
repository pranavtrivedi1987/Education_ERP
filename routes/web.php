<?php

declare(strict_types=1);

use EducationERP\Core\Auth\AuthenticationController;
use EducationERP\Core\Analytics\InstitutionDashboardController;
use EducationERP\Core\Analytics\InstitutionAnalyticsReportController;
use EducationERP\Core\Admin\AdministrationController;
use EducationERP\Core\Admin\AcademicStructureController;
use EducationERP\Core\Admissions\InquiryController;
use EducationERP\Core\Admissions\ApplicationController;
use EducationERP\Core\Admissions\AdmissionDocumentController;
use EducationERP\Core\Admissions\AdmissionFinanceController;
use EducationERP\Core\Admissions\AdmissionRefundController;
use EducationERP\Core\Admissions\AdmissionConcessionController;
use EducationERP\Core\Admissions\AdmissionInstallmentController;
use EducationERP\Core\Admissions\AdmissionFinanceReportController;
use EducationERP\Core\Students\StudentController;
use EducationERP\Core\Students\StudentLeaveRequestController;
use EducationERP\Core\Attendance\AttendanceController;
use EducationERP\Core\Examinations\ExaminationController;
use EducationERP\Core\Timetable\TimetableController;
use EducationERP\Core\Academics\HomeworkController;
use EducationERP\Core\Academics\HomeworkSubmissionController;
use EducationERP\Core\Portal\PortalController;
use EducationERP\Core\Communications\CommunicationController;
use EducationERP\Core\Communications\NotificationDeliveryMonitoringController;
use EducationERP\Core\Finance\StudentFinanceController;
use EducationERP\Core\Finance\GstComplianceController;
use EducationERP\Core\Finance\TdsComplianceController;
use EducationERP\Core\Finance\PfComplianceController;
use EducationERP\Core\Finance\EsiComplianceController;
use EducationERP\Core\Finance\ProfessionalTaxController;
use EducationERP\Core\Library\LibraryController;
use EducationERP\Core\Inventory\InventoryController;
use EducationERP\Core\Inventory\SupplierGstReportController;
use EducationERP\Core\Inventory\SupplierPayablesAgingController;
use EducationERP\Core\Hostel\HostelController;
use EducationERP\Core\Hostel\HostelVisitorController;
use EducationERP\Core\Hostel\HostelOutpassController;
use EducationERP\Core\Hostel\HostelIncidentController;
use EducationERP\Core\Hostel\HostelRollCallController;
use EducationERP\Core\Hostel\HostelMaintenanceController;
use EducationERP\Core\Hostel\HostelInspectionController;
use EducationERP\Core\Canteen\CanteenController;
use EducationERP\Core\Canteen\CanteenRefundController;
use EducationERP\Core\Accounting\AccountingController;
use EducationERP\Core\Accounting\CashFlowStatementController;
use EducationERP\Core\Accounting\AccountingLedgerStatementController;
use EducationERP\Core\Accounting\BankReconciliationController;
use EducationERP\Core\Transport\TransportController;
use EducationERP\Core\Transport\StudentTransportAllocationController;
use EducationERP\Core\Transport\TransportFinanceController;
use EducationERP\Core\Transport\VehicleComplianceController;
use EducationERP\Core\Transport\TransportReportController;
use EducationERP\Core\Staff\StaffController;
use EducationERP\Core\Staff\StaffSelfServiceController;
use EducationERP\Core\Staff\StaffProfileRequestController;
use EducationERP\Core\Staff\StaffHolidayController;
use EducationERP\Core\Staff\StaffPayrollController;
use EducationERP\Core\Staff\StaffAttendanceController;
use EducationERP\Core\Staff\StaffLeaveController;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\Http\Router;
use EducationERP\Infrastructure\Database\Connection;
use EducationERP\Installer\InstallerController;
use EducationERP\Installer\FirstAdminSetupController;

return static function (Router $router): void {
    $firstAdminSetup = new FirstAdminSetupController();
    $router->get('/', static function (Request $request) use ($firstAdminSetup): Response {
        if (!is_file(base_path('.env'))) {
            return Response::redirect('/install');
        }

        return Response::redirect($firstAdminSetup->isRequired() ? '/first-admin-setup' : '/login');
    });

    $router->get('/health', static function (Request $request): Response {
        return Response::json(['status' => 'ok']);
    });

    $controller = static fn (): AuthenticationController => new AuthenticationController(Connection::connect());
    $router->get('/login', static fn (Request $request): Response => $controller()->showLogin());
    $router->post('/login', static fn (Request $request): Response => $controller()->login($request));
    $router->get('/dashboard', static fn (Request $request): Response => $controller()->dashboard());
    $router->get('/analytics/dashboard', static fn (Request $request): Response => (new InstitutionDashboardController(Connection::connect()))->index($request));
    $router->get('/analytics/reports', static fn (Request $request): Response => (new InstitutionAnalyticsReportController(Connection::connect()))->index($request));
    $router->post('/logout', static fn (Request $request): Response => $controller()->logout($request));

    $admin = static fn (): AdministrationController => new AdministrationController(Connection::connect());
    $router->get('/admin/users', static fn (Request $request): Response => $admin()->users($request));
    $router->post('/admin/users/create', static fn (Request $request): Response => $admin()->createUser($request));
    $router->get('/admin/roles', static fn (Request $request): Response => $admin()->roles($request));
    $router->post('/admin/roles/create', static fn (Request $request): Response => $admin()->createRole($request));
    $router->get('/academics', static fn (Request $request): Response => $admin()->academics($request));
    $router->post('/academics/create', static fn (Request $request): Response => $admin()->createAcademic($request));

    $academicStructure = static fn (): AcademicStructureController => new AcademicStructureController(Connection::connect());
    $router->get('/academics/structure', static fn (Request $request): Response => $academicStructure()->index($request));
    $router->post('/academics/structure/create', static fn (Request $request): Response => $academicStructure()->create($request));

    $inquiries = static fn (): InquiryController => new InquiryController(Connection::connect());
    $router->get('/admissions/inquiries', static fn (Request $request): Response => $inquiries()->index($request));
    $router->post('/admissions/inquiries/create', static fn (Request $request): Response => $inquiries()->create($request));
    $router->get('/admissions/inquiries/view', static fn (Request $request): Response => $inquiries()->view($request));
    $router->post('/admissions/inquiries/status', static fn (Request $request): Response => $inquiries()->updateStatus($request));
    $router->post('/admissions/inquiries/note', static fn (Request $request): Response => $inquiries()->addNote($request));
    $router->post('/admissions/inquiries/followup', static fn (Request $request): Response => $inquiries()->addFollowup($request));

    $applications = static fn (): ApplicationController => new ApplicationController(Connection::connect());
    $router->get('/admissions/applications', static fn (Request $request): Response => $applications()->index($request));
    $router->post('/admissions/applications/create', static fn (Request $request): Response => $applications()->create($request));
    $router->get('/admissions/applications/view', static fn (Request $request): Response => $applications()->view($request));
    $router->post('/admissions/applications/status', static fn (Request $request): Response => $applications()->updateStatus($request));
    $router->post('/admissions/applications/eligibility', static fn (Request $request): Response => $applications()->eligibility($request));
    $router->post('/admissions/applications/assessment', static fn (Request $request): Response => $applications()->assessment($request));
    $router->post('/admissions/applications/decision', static fn (Request $request): Response => $applications()->decision($request));

    $concessions = static fn (): AdmissionConcessionController => new AdmissionConcessionController(Connection::connect());
    $router->get('/admissions/concessions', static fn (Request $request): Response => $concessions()->index($request));
    $router->post('/admissions/concessions/request', static fn (Request $request): Response => $concessions()->request($request));
    $router->post('/admissions/concessions/decision', static fn (Request $request): Response => $concessions()->decision($request));

    $refunds = static fn (): AdmissionRefundController => new AdmissionRefundController(Connection::connect());
    $router->get('/admissions/refunds', static fn (Request $request): Response => $refunds()->index($request));
    $router->post('/admissions/refunds/request', static fn (Request $request): Response => $refunds()->request($request));
    $router->post('/admissions/refunds/decision', static fn (Request $request): Response => $refunds()->decision($request));
    $router->post('/admissions/refunds/process', static fn (Request $request): Response => $refunds()->process($request));

    $finance = static fn (): AdmissionFinanceController => new AdmissionFinanceController(Connection::connect());
    $router->get('/admissions/finance', static fn (Request $request): Response => $finance()->index($request));
    $router->get('/admissions/finance/application', static fn (Request $request): Response => $finance()->application($request));
    $router->post('/admissions/finance/category/create', static fn (Request $request): Response => $finance()->createCategory($request));
    $router->post('/admissions/finance/structure/create', static fn (Request $request): Response => $finance()->createStructure($request));
    $router->post('/admissions/finance/structure/item', static fn (Request $request): Response => $finance()->createStructureItem($request));
    $router->post('/admissions/finance/structure/activate', static fn (Request $request): Response => $finance()->activateStructure($request));
    $router->post('/admissions/finance/demand/create', static fn (Request $request): Response => $finance()->createDemand($request));
    $router->post('/admissions/finance/payment', static fn (Request $request): Response => $finance()->recordPayment($request));
    $router->get('/admissions/finance/receipt', static fn (Request $request): Response => $finance()->receipt($request));
    $router->get('/admissions/finance/receipt/pdf', static fn (Request $request): Response => $finance()->downloadReceiptPdf($request));
    $router->post('/admissions/enrollment/confirm', static fn (Request $request): Response => $finance()->confirmEnrollment($request));

    $reports = static fn (): AdmissionFinanceReportController => new AdmissionFinanceReportController(Connection::connect());
    $router->get('/admissions/finance/reports', static fn (Request $request): Response => $reports()->index($request));

    $installments = static fn (): AdmissionInstallmentController => new AdmissionInstallmentController(Connection::connect());
    $router->get('/admissions/finance/installments', static fn (Request $request): Response => $installments()->index($request));
    $router->post('/admissions/finance/installments/generate', static fn (Request $request): Response => $installments()->generate($request));

    $documents = static fn (): AdmissionDocumentController => new AdmissionDocumentController(Connection::connect());
    $router->get('/admissions/documents', static fn (Request $request): Response => $documents()->index($request));
    $router->post('/admissions/documents/upload', static fn (Request $request): Response => $documents()->upload($request));
    $router->post('/admissions/documents/verify', static fn (Request $request): Response => $documents()->verify($request));
    $router->get('/admissions/documents/download', static fn (Request $request): Response => $documents()->download($request));

    $students = static fn (): StudentController => new StudentController(Connection::connect());
    $router->get('/students', static fn (Request $request): Response => $students()->index($request));
    $router->get('/students/view', static fn (Request $request): Response => $students()->view($request));
    $router->post('/students/profile', static fn (Request $request): Response => $students()->updateProfile($request));
    $router->post('/students/status', static fn (Request $request): Response => $students()->updateStatus($request));
    $router->post('/students/certificates/issue', static fn (Request $request): Response => $students()->issueCertificate($request));
    $router->get('/students/certificates/view', static fn (Request $request): Response => $students()->viewCertificate($request));
    $router->post('/students/certificates/revoke', static fn (Request $request): Response => $students()->revokeCertificate($request));

    $attendance = static fn (): AttendanceController => new AttendanceController(Connection::connect());
    $router->get('/attendance', static fn (Request $request): Response => $attendance()->index($request));
    $router->post('/attendance/mark', static fn (Request $request): Response => $attendance()->mark($request));

    $studentLeave = static fn (): StudentLeaveRequestController => new StudentLeaveRequestController(Connection::connect());
    $router->get('/students/leave', static fn (Request $request): Response => $studentLeave()->index($request));
    $router->post('/students/leave/decision', static fn (Request $request): Response => $studentLeave()->decide($request));
    $router->post('/portal/leave/request', static fn (Request $request): Response => $studentLeave()->request($request));

    $timetable = static fn (): TimetableController => new TimetableController(Connection::connect());
    $router->get('/timetable', static fn (Request $request): Response => $timetable()->index($request));
    $router->post('/timetable/create', static fn (Request $request): Response => $timetable()->create($request));
    $router->post('/timetable/cancel', static fn (Request $request): Response => $timetable()->cancel($request));

    $communications = static fn (): CommunicationController => new CommunicationController(Connection::connect());
    $router->get('/announcements', static fn (Request $request): Response => $communications()->announcements($request));
    $router->post('/announcements/create', static fn (Request $request): Response => $communications()->createDraft($request));
    $router->post('/announcements/publish', static fn (Request $request): Response => $communications()->publish($request));
    $router->post('/announcements/archive', static fn (Request $request): Response => $communications()->archive($request));
    $router->get('/notifications', static fn (Request $request): Response => $communications()->inbox($request));
    $router->post('/notifications/read', static fn (Request $request): Response => $communications()->markRead($request));
    $router->post('/notifications/preferences', static fn (Request $request): Response => $communications()->updatePreferences($request));
    $deliveryMonitoring = static fn (): NotificationDeliveryMonitoringController => new NotificationDeliveryMonitoringController(Connection::connect());
    $router->get('/communications/deliveries', static fn (Request $request): Response => $deliveryMonitoring()->index($request));
    $router->get('/communications/deliveries/history', static fn (Request $request): Response => $deliveryMonitoring()->history($request));
    $router->post('/communications/deliveries/retry', static fn (Request $request): Response => $deliveryMonitoring()->retry($request));

    $homework = static fn (): HomeworkController => new HomeworkController(Connection::connect());
    $router->get('/homework', static fn (Request $request): Response => $homework()->index($request));
    $router->post('/homework/create', static fn (Request $request): Response => $homework()->create($request));
    $router->post('/homework/publish', static fn (Request $request): Response => $homework()->publish($request));
    $homeworkSubmissions = static fn (): HomeworkSubmissionController => new HomeworkSubmissionController(Connection::connect());
    $router->get('/homework/submissions', static fn (Request $request): Response => $homeworkSubmissions()->manage($request));
    $router->get('/homework/submit', static fn (Request $request): Response => $homeworkSubmissions()->studentForm($request));
    $router->post('/homework/submit', static fn (Request $request): Response => $homeworkSubmissions()->submit($request));
    $router->post('/homework/grade', static fn (Request $request): Response => $homeworkSubmissions()->grade($request));
    $router->get('/homework/submissions/download', static fn (Request $request): Response => $homeworkSubmissions()->download($request));

    $portal = static fn (): PortalController => new PortalController(Connection::connect());
    $router->get('/portal', static fn (Request $request): Response => $portal()->home($request));
    $router->get('/admin/portal-links', static fn (Request $request): Response => $portal()->links($request));
    $router->post('/admin/portal-links/create', static fn (Request $request): Response => $portal()->createLink($request));
    $router->post('/admin/portal-links/revoke', static fn (Request $request): Response => $portal()->revokeLink($request));

    $exams = static fn (): ExaminationController => new ExaminationController(Connection::connect());
    $router->get('/exams', static fn (Request $request): Response => $exams()->index($request));
    $router->post('/exams/create', static fn (Request $request): Response => $exams()->create($request));
    $router->post('/exams/schedule', static fn (Request $request): Response => $exams()->schedule($request));
    $router->post('/exams/marks', static fn (Request $request): Response => $exams()->saveMarks($request));
    $router->post('/exams/publish', static fn (Request $request): Response => $exams()->publish($request));

    $studentFinance = static fn (): StudentFinanceController => new StudentFinanceController(Connection::connect());
    $router->get('/students/fees', static fn (Request $request): Response => $studentFinance()->index($request));
    $router->get('/students/fees/enrollment', static fn (Request $request): Response => $studentFinance()->enrollment($request));
    $router->post('/students/fees/demand', static fn (Request $request): Response => $studentFinance()->createDemand($request));
    $router->post('/students/fees/payment', static fn (Request $request): Response => $studentFinance()->recordPayment($request));

    $gstCompliance = static fn (): GstComplianceController => new GstComplianceController(Connection::connect());
    $tdsCompliance = static fn (): TdsComplianceController => new TdsComplianceController(Connection::connect());
    $pfCompliance = static fn (): PfComplianceController => new PfComplianceController(Connection::connect());
    $esiCompliance = static fn (): EsiComplianceController => new EsiComplianceController(Connection::connect());
    $professionalTax = static fn (): ProfessionalTaxController => new ProfessionalTaxController(Connection::connect());
    $router->get('/finance/gst', static fn (Request $request): Response => $gstCompliance()->index($request));
    $router->post('/finance/gst/create', static fn (Request $request): Response => $gstCompliance()->create($request));
    $router->post('/finance/gst/line', static fn (Request $request): Response => $gstCompliance()->addLine($request));
    $router->post('/finance/gst/review', static fn (Request $request): Response => $gstCompliance()->review($request));
    $router->post('/finance/gst/file', static fn (Request $request): Response => $gstCompliance()->file($request));
    $router->get('/finance/tds', static fn (Request $request): Response => $tdsCompliance()->index($request));
    $router->post('/finance/tds/deduction', static fn (Request $request): Response => $tdsCompliance()->deduction($request));
    $router->post('/finance/tds/challan', static fn (Request $request): Response => $tdsCompliance()->challan($request));
    $router->post('/finance/tds/allocate', static fn (Request $request): Response => $tdsCompliance()->allocate($request));
    $router->post('/finance/tds/return', static fn (Request $request): Response => $tdsCompliance()->createReturn($request));
    $router->post('/finance/tds/review', static fn (Request $request): Response => $tdsCompliance()->review($request));
    $router->post('/finance/tds/file', static fn (Request $request): Response => $tdsCompliance()->fileReturn($request));
    $router->get('/finance/pf', static fn (Request $request): Response => $pfCompliance()->index($request));
    $router->post('/finance/pf/contribution', static fn (Request $request): Response => $pfCompliance()->contribution($request));
    $router->post('/finance/pf/challan', static fn (Request $request): Response => $pfCompliance()->challan($request));
    $router->post('/finance/pf/allocate', static fn (Request $request): Response => $pfCompliance()->allocate($request));
    $router->post('/finance/pf/ecr', static fn (Request $request): Response => $pfCompliance()->createEcr($request));
    $router->post('/finance/pf/review', static fn (Request $request): Response => $pfCompliance()->review($request));
    $router->post('/finance/pf/file', static fn (Request $request): Response => $pfCompliance()->fileEcr($request));

    $router->get('/finance/esi', static fn (Request $request): Response => $esiCompliance()->index($request));
    $router->post('/finance/esi/contribution', static fn (Request $request): Response => $esiCompliance()->contribution($request));
    $router->post('/finance/esi/challan', static fn (Request $request): Response => $esiCompliance()->challan($request));
    $router->post('/finance/esi/allocate', static fn (Request $request): Response => $esiCompliance()->allocate($request));
    $router->post('/finance/esi/return', static fn (Request $request): Response => $esiCompliance()->createReturn($request));
    $router->post('/finance/esi/review', static fn (Request $request): Response => $esiCompliance()->review($request));
    $router->post('/finance/esi/file', static fn (Request $request): Response => $esiCompliance()->fileReturn($request));
    $router->get('/finance/professional-tax', static fn (Request $request): Response => $professionalTax()->index($request));
    $router->post('/finance/professional-tax/deduction', static fn (Request $request): Response => $professionalTax()->deduction($request));
    $router->post('/finance/professional-tax/challan', static fn (Request $request): Response => $professionalTax()->challan($request));
    $router->post('/finance/professional-tax/allocate', static fn (Request $request): Response => $professionalTax()->allocate($request));
    $router->post('/finance/professional-tax/return', static fn (Request $request): Response => $professionalTax()->createReturn($request));
    $router->post('/finance/professional-tax/review', static fn (Request $request): Response => $professionalTax()->review($request));
    $router->post('/finance/professional-tax/file', static fn (Request $request): Response => $professionalTax()->fileReturn($request));

    $staff = static fn (): StaffController => new StaffController(Connection::connect());
    $router->get('/staff', static fn (Request $request): Response => $staff()->index($request));
    $router->post('/staff/create', static fn (Request $request): Response => $staff()->create($request));
    $router->post('/staff/status', static fn (Request $request): Response => $staff()->updateStatus($request));

    $staffSelfService = static fn (): StaffSelfServiceController => new StaffSelfServiceController(Connection::connect());
    $router->get('/staff/self-service', static fn (Request $request): Response => $staffSelfService()->home($request));
    $router->post('/staff/self-service/leave', static fn (Request $request): Response => $staffSelfService()->requestLeave($request));
    $staffProfileRequests = static fn (): StaffProfileRequestController => new StaffProfileRequestController(Connection::connect());
    $router->post('/staff/self-service/profile-change', static fn (Request $request): Response => $staffProfileRequests()->submit($request));
    $router->get('/staff/profile-requests', static fn (Request $request): Response => $staffProfileRequests()->index($request));
    $router->post('/staff/profile-requests/decision', static fn (Request $request): Response => $staffProfileRequests()->decide($request));
    $router->get('/staff/self-service/payslip', static fn (Request $request): Response => $staffSelfService()->payslip($request));

    $staffAttendance = static fn (): StaffAttendanceController => new StaffAttendanceController(Connection::connect());
    $router->get('/staff/attendance', static fn (Request $request): Response => $staffAttendance()->index($request));
    $router->post('/staff/attendance/mark', static fn (Request $request): Response => $staffAttendance()->mark($request));
    $router->post('/staff/attendance/finalize', static fn (Request $request): Response => $staffAttendance()->finalize($request));

    $staffPayroll = static fn (): StaffPayrollController => new StaffPayrollController(Connection::connect());
    $router->get('/staff/payroll', static fn (Request $request): Response => $staffPayroll()->index($request));
    $router->post('/staff/payroll/assignment', static fn (Request $request): Response => $staffPayroll()->saveAssignment($request));
    $router->post('/staff/payroll/attendance-policy', static fn (Request $request): Response => $staffPayroll()->saveAttendancePolicy($request));
    $router->post('/staff/payroll/create', static fn (Request $request): Response => $staffPayroll()->createRun($request));
    $router->get('/staff/payroll/run', static fn (Request $request): Response => $staffPayroll()->run($request));
    $router->get('/staff/payroll/payments', static fn (Request $request): Response => $staffPayroll()->payments($request));
    $router->post('/staff/payroll/payment', static fn (Request $request): Response => $staffPayroll()->recordPayment($request));
    $router->post('/staff/payroll/payment/reverse', static fn (Request $request): Response => $staffPayroll()->reversePayment($request));
    $router->post('/staff/payroll/finalize', static fn (Request $request): Response => $staffPayroll()->finalize($request));
    $router->get('/staff/payroll/payslip', static fn (Request $request): Response => $staffPayroll()->payslip($request));

    $staffLeave = static fn (): StaffLeaveController => new StaffLeaveController(Connection::connect());
    $staffHolidays = static fn (): StaffHolidayController => new StaffHolidayController(Connection::connect());
    $router->get('/staff/holidays', static fn (Request $request): Response => $staffHolidays()->index($request));
    $router->post('/staff/holidays/create', static fn (Request $request): Response => $staffHolidays()->create($request));
    $router->post('/staff/holidays/status', static fn (Request $request): Response => $staffHolidays()->updateStatus($request));
    $router->get('/staff/leave', static fn (Request $request): Response => $staffLeave()->index($request));
    $router->post('/staff/leave/type', static fn (Request $request): Response => $staffLeave()->createType($request));
    $router->post('/staff/leave/request', static fn (Request $request): Response => $staffLeave()->createRequest($request));
    $router->post('/staff/leave/entitlement', static fn (Request $request): Response => $staffLeave()->saveEntitlement($request));
    $router->post('/staff/leave/decision', static fn (Request $request): Response => $staffLeave()->decide($request));
    $router->post('/staff/leave/cancel', static fn (Request $request): Response => $staffLeave()->cancel($request));

    $library = static fn (): LibraryController => new LibraryController(Connection::connect());
    $router->get('/library', static fn (Request $request): Response => $library()->index($request));
    $router->post('/library/book', static fn (Request $request): Response => $library()->createBook($request));
    $router->post('/library/issue', static fn (Request $request): Response => $library()->issue($request));
    $router->post('/library/return', static fn (Request $request): Response => $library()->returnCopy($request));

    $inventory = static fn (): InventoryController => new InventoryController(Connection::connect());
    $router->get('/inventory', static fn (Request $request): Response => $inventory()->index($request));
    $router->get('/inventory/reports/supplier-gst', static fn (Request $request): Response => (new SupplierGstReportController(Connection::connect()))->index($request));
    $router->get('/inventory/reports/supplier-payables-aging', static fn (Request $request): Response => (new SupplierPayablesAgingController(Connection::connect()))->index($request));
    $router->post('/inventory/supplier', static fn (Request $request): Response => $inventory()->createSupplier($request));
    $router->post('/inventory/category', static fn (Request $request): Response => $inventory()->createCategory($request));
    $router->post('/inventory/item', static fn (Request $request): Response => $inventory()->createItem($request));
    $router->post('/inventory/location', static fn (Request $request): Response => $inventory()->createLocation($request));
    $router->post('/inventory/purchase-order', static fn (Request $request): Response => $inventory()->createPurchaseOrder($request));
    $router->post('/inventory/purchase-order/approve', static fn (Request $request): Response => $inventory()->approvePurchaseOrder($request));
    $router->post('/inventory/purchase-order/payment', static fn (Request $request): Response => $inventory()->recordSupplierPayment($request));
    $router->post('/inventory/supplier-payment/allocate', static fn (Request $request): Response => $inventory()->allocateSupplierPayment($request));
    $router->post('/inventory/purchase-order/invoice', static fn (Request $request): Response => $inventory()->recordSupplierInvoice($request));
    $router->post('/inventory/supplier-invoice/itc', static fn (Request $request): Response => $inventory()->classifySupplierInvoiceItc($request));
    $router->post('/inventory/receive', static fn (Request $request): Response => $inventory()->receive($request));
    $router->post('/inventory/movement', static fn (Request $request): Response => $inventory()->movement($request));
    $router->post('/inventory/return', static fn (Request $request): Response => $inventory()->returnStock($request));


    $hostel = static fn (): HostelController => new HostelController(Connection::connect());
    $router->get('/hostel', static fn (Request $request): Response => $hostel()->index($request));
    $router->post('/hostel/building', static fn (Request $request): Response => $hostel()->createBuilding($request));
    $router->post('/hostel/room', static fn (Request $request): Response => $hostel()->createRoom($request));
    $router->post('/hostel/bed', static fn (Request $request): Response => $hostel()->createBed($request));
    $router->post('/hostel/allocations/create', static fn (Request $request): Response => $hostel()->allocate($request));
    $router->post('/hostel/allocations/status', static fn (Request $request): Response => $hostel()->updateStay($request));
    $router->post('/hostel/allocations/transfer', static fn (Request $request): Response => $hostel()->transfer($request));
    $router->post('/hostel/fees/plans/create', static fn (Request $request): Response => $hostel()->createFeePlan($request));
    $router->post('/hostel/fees/demands/create', static fn (Request $request): Response => $hostel()->createDemand($request));
    $router->post('/hostel/fees/payments', static fn (Request $request): Response => $hostel()->recordPayment($request));

    $outpassController = static fn (): HostelOutpassController => new HostelOutpassController(Connection::connect());
    $router->get('/hostel/outpasses', static fn (Request $request): Response => $outpassController()->index($request));
    $router->post('/hostel/outpasses/create', static fn (Request $request): Response => $outpassController()->create($request));
    $router->post('/hostel/outpasses/decision', static fn (Request $request): Response => $outpassController()->decide($request));
    $router->post('/hostel/outpasses/gate', static fn (Request $request): Response => $outpassController()->gate($request));

    $incidentController = static fn (): HostelIncidentController => new HostelIncidentController(Connection::connect());
    $router->get('/hostel/incidents', static fn (Request $request): Response => $incidentController()->index($request));
    $router->post('/hostel/incidents/create', static fn (Request $request): Response => $incidentController()->create($request));
    $router->post('/hostel/incidents/transition', static fn (Request $request): Response => $incidentController()->transition($request));

    $rollCallController = static fn (): HostelRollCallController => new HostelRollCallController(Connection::connect());
    $router->get('/hostel/roll-call', static fn (Request $request): Response => $rollCallController()->index($request));
    $router->post('/hostel/roll-call/create', static fn (Request $request): Response => $rollCallController()->create($request));
    $router->post('/hostel/roll-call/mark', static fn (Request $request): Response => $rollCallController()->mark($request));
    $router->post('/hostel/roll-call/close', static fn (Request $request): Response => $rollCallController()->close($request));

    $maintenanceController = static fn (): HostelMaintenanceController => new HostelMaintenanceController(Connection::connect());
    $router->get('/hostel/maintenance', static fn (Request $request): Response => $maintenanceController()->index($request));
    $router->post('/hostel/maintenance/create', static fn (Request $request): Response => $maintenanceController()->create($request));
    $router->post('/hostel/maintenance/transition', static fn (Request $request): Response => $maintenanceController()->transition($request));

    $inspectionController = static fn (): HostelInspectionController => new HostelInspectionController(Connection::connect());
    $router->get('/hostel/inspections', static fn (Request $request): Response => $inspectionController()->index($request));
    $router->post('/hostel/inspections/create', static fn (Request $request): Response => $inspectionController()->create($request));
    $router->post('/hostel/inspections/item', static fn (Request $request): Response => $inspectionController()->item($request));
    $router->post('/hostel/inspections/complete', static fn (Request $request): Response => $inspectionController()->complete($request));

    $visitorController = static fn (): HostelVisitorController => new HostelVisitorController(Connection::connect());
    $router->get('/hostel/visitors', static fn (Request $request): Response => $visitorController()->index($request));
    $router->post('/hostel/visitors/create', static fn (Request $request): Response => $visitorController()->create($request));
    $router->post('/hostel/visitors/decision', static fn (Request $request): Response => $visitorController()->decide($request));
    $router->post('/hostel/visitors/gate', static fn (Request $request): Response => $visitorController()->gate($request));

    $transport = static fn (): TransportController => new TransportController(Connection::connect());
    $studentTransportAllocations = static fn (): StudentTransportAllocationController => new StudentTransportAllocationController(Connection::connect());
    $transportFinance = static fn (): TransportFinanceController => new TransportFinanceController(Connection::connect());
    $vehicleCompliance = static fn (): VehicleComplianceController => new VehicleComplianceController(Connection::connect());
    $transportReports = static fn (): TransportReportController => new TransportReportController(Connection::connect());
    $router->get('/transport', static fn (Request $request): Response => $transport()->index($request));
    $router->post('/transport/settings', static fn (Request $request): Response => $transport()->saveSettings($request));
    $router->post('/transport/vehicle', static fn (Request $request): Response => $transport()->createVehicle($request));
    $router->post('/transport/driver', static fn (Request $request): Response => $transport()->createDriver($request));
    $router->post('/transport/route', static fn (Request $request): Response => $transport()->createRoute($request));
    $router->post('/transport/stop', static fn (Request $request): Response => $transport()->createStop($request));
    $router->post('/transport/status', static fn (Request $request): Response => $transport()->updateStatus($request));
    $router->get('/transport/allocations', static fn (Request $request): Response => $studentTransportAllocations()->index($request));
    $router->post('/transport/allocations/create', static fn (Request $request): Response => $studentTransportAllocations()->create($request));
    $router->post('/transport/allocations/status', static fn (Request $request): Response => $studentTransportAllocations()->updateStatus($request));
    $router->get('/transport/fees', static fn (Request $request): Response => $transportFinance()->index($request));
    $router->post('/transport/fees/plans/create', static fn (Request $request): Response => $transportFinance()->createPlan($request));
    $router->post('/transport/fees/demands/create', static fn (Request $request): Response => $transportFinance()->createDemand($request));
    $router->post('/transport/fees/payments', static fn (Request $request): Response => $transportFinance()->recordPayment($request));
    $router->get('/transport/reports', static fn (Request $request): Response => $transportReports()->index($request));
    $router->get('/transport/reports/export', static fn (Request $request): Response => $transportReports()->export($request));
    $router->get('/transport/maintenance', static fn (Request $request): Response => $vehicleCompliance()->index($request));
    $router->post('/transport/maintenance/create', static fn (Request $request): Response => $vehicleCompliance()->createMaintenance($request));
    $router->post('/transport/maintenance/status', static fn (Request $request): Response => $vehicleCompliance()->updateMaintenanceStatus($request));
    $router->post('/transport/compliance/create', static fn (Request $request): Response => $vehicleCompliance()->createComplianceDocument($request));
    $router->post('/transport/compliance/revoke', static fn (Request $request): Response => $vehicleCompliance()->revokeComplianceDocument($request));
    $router->get('/transport/compliance/download', static fn (Request $request): Response => $vehicleCompliance()->downloadComplianceDocument($request));

    $canteen = static fn (): CanteenController => new CanteenController(Connection::connect());
    $router->get('/canteen', static fn (Request $request): Response => $canteen()->index($request));
    $router->get('/canteen/reports', static fn (Request $request): Response => $canteen()->reports($request));
    $canteenRefunds = static fn (): CanteenRefundController => new CanteenRefundController(Connection::connect());
    $router->get('/canteen/refunds', static fn (Request $request): Response => $canteenRefunds()->index($request));
    $router->post('/canteen/refunds/request', static fn (Request $request): Response => $canteenRefunds()->request($request));
    $router->post('/canteen/refunds/decision', static fn (Request $request): Response => $canteenRefunds()->decision($request));
    $router->post('/canteen/refunds/process', static fn (Request $request): Response => $canteenRefunds()->process($request));
    $router->post('/canteen/category', static fn (Request $request): Response => $canteen()->createCategory($request));
    $router->post('/canteen/item', static fn (Request $request): Response => $canteen()->createItem($request));
    $router->post('/canteen/session', static fn (Request $request): Response => $canteen()->createSession($request));
    $router->post('/canteen/session/status', static fn (Request $request): Response => $canteen()->sessionStatus($request));
    $router->post('/canteen/order', static fn (Request $request): Response => $canteen()->createOrder($request));
    $router->post('/canteen/order/payment', static fn (Request $request): Response => $canteen()->recordOrderPayment($request));
    $router->post('/canteen/order/fulfil', static fn (Request $request): Response => $canteen()->fulfilOrder($request));
    $router->post('/canteen/subscription', static fn (Request $request): Response => $canteen()->createSubscription($request));
    $router->post('/canteen/subscription/status', static fn (Request $request): Response => $canteen()->subscriptionStatus($request));
    $router->post('/canteen/attendance/mark', static fn (Request $request): Response => $canteen()->markMealAttendance($request));

    $accounting = static fn (): AccountingController => new AccountingController(Connection::connect());
    $router->get('/accounting', static fn (Request $request): Response => $accounting()->index($request));
    $ledgerStatement = static fn (): AccountingLedgerStatementController => new AccountingLedgerStatementController(Connection::connect());
    $router->get('/accounting/ledger', static fn (Request $request): Response => $ledgerStatement()->index($request));
    $router->get('/accounting/ledger/export', static fn (Request $request): Response => $ledgerStatement()->export($request));
    $router->get('/accounting/reports/export', static fn (Request $request): Response => $accounting()->exportFinancialReport($request));
    $cashFlow = static fn (): CashFlowStatementController => new CashFlowStatementController(Connection::connect());
    $router->get('/accounting/cash-flow', static fn (Request $request): Response => $cashFlow()->index($request));
    $router->post('/accounting/cash-flow/classification', static fn (Request $request): Response => $cashFlow()->saveClassification($request));
    $router->post('/accounting/accounts', static fn (Request $request): Response => $accounting()->createAccount($request));
    $router->post('/accounting/mappings', static fn (Request $request): Response => $accounting()->saveMapping($request));
    $router->post('/accounting/payroll-accrual-mapping', static fn (Request $request): Response => $accounting()->savePayrollAccrualMapping($request));
    $router->post('/accounting/year-end-close', static fn (Request $request): Response => $accounting()->closeYearEnd($request));
    $router->post('/accounting/journals', static fn (Request $request): Response => $accounting()->createJournal($request));
    $router->post('/accounting/journals/post', static fn (Request $request): Response => $accounting()->postJournal($request));
    $router->post('/accounting/journals/reverse', static fn (Request $request): Response => $accounting()->reverseJournal($request));

    $bankReconciliation = static fn (): BankReconciliationController => new BankReconciliationController(Connection::connect());
    $router->get('/accounting/bank-reconciliation', static fn (Request $request): Response => $bankReconciliation()->index($request));
    $router->post('/accounting/bank-reconciliation/create', static fn (Request $request): Response => $bankReconciliation()->create($request));
    $router->post('/accounting/bank-reconciliation/line', static fn (Request $request): Response => $bankReconciliation()->addLine($request));
    $router->post('/accounting/bank-reconciliation/import-csv', static fn (Request $request): Response => $bankReconciliation()->importCsv($request));
    $router->post('/accounting/bank-reconciliation/match', static fn (Request $request): Response => $bankReconciliation()->match($request));
    $router->post('/accounting/bank-reconciliation/unmatch', static fn (Request $request): Response => $bankReconciliation()->unmatch($request));
    $router->post('/accounting/bank-reconciliation/complete', static fn (Request $request): Response => $bankReconciliation()->complete($request));

    $firstAdminSetup = new FirstAdminSetupController();
    $router->get('/first-admin-setup', static fn (Request $request): Response => $firstAdminSetup->show());
    $router->post('/first-admin-setup', static fn (Request $request): Response => $firstAdminSetup->create($request));

    $installer = new InstallerController();
    $router->get('/install', static fn (Request $request): Response => $installer->show());
    $router->post('/install/database-check', static fn (Request $request): Response => $installer->testDatabase($request));
    $router->post('/install/complete', static fn (Request $request): Response => $installer->complete($request));
};
