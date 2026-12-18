<?php

declare(strict_types=1);

use EducationERP\Installer\InstallerService;

require dirname(__DIR__) . '/bootstrap/app.php';

$databaseName = 'education_erp_installer_ci';
$existingDatabaseName = 'education_erp_installer_existing_ci';
$databaseUser = (string) (getenv('CI_DB_USERNAME') ?: 'education_erp_ci');
$databasePassword = (string) (getenv('CI_DB_PASSWORD') ?: '');
$rootPassword = (string) (getenv('CI_DB_ROOT_PASSWORD') ?: '');
$envPath = dirname(__DIR__) . '/.env';
$lockPath = dirname(__DIR__) . '/storage/installed.lock';
$root = null;
$createdEnv = false;
$createdLock = false;

try {
    if (is_file($envPath) || is_file($lockPath)) {
        throw new RuntimeException('Installer integration test requires a clean checkout without .env or installed.lock.');
    }

    $root = new PDO(
        'mysql:host=127.0.0.1;port=3306;charset=utf8mb4',
        'root',
        $rootPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $root->exec("CREATE DATABASE IF NOT EXISTS `{$databaseName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("GRANT ALL PRIVILEGES ON `{$databaseName}`.* TO '{$databaseUser}'@'%'");

    $input = [
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_database' => $databaseName,
        'db_username' => $databaseUser,
        'db_password' => $databasePassword,
        'deployment_mode' => 'standalone',
        'tenant_name' => 'CI Example Trust',
        'tenant_code' => 'CITRUST01',
        'contact_person' => 'CI Contact',
        'contact_email' => 'contact@example.org',
        'contact_phone' => '9999999999',
        'institution_name' => 'CI Example School',
        'institution_code' => 'CISCH01',
        'institution_type' => 'school',
        'campus_name' => 'Main Campus',
        'campus_code' => 'MAIN',
        'address_line_1' => '1 CI Road',
        'city' => 'Morbi',
        'district' => 'Morbi',
        'state_region' => 'Gujarat',
        'postal_code' => '363641',
        'admin_first_name' => 'CI',
        'admin_last_name' => 'Administrator',
        'admin_username' => 'ci.admin',
        'admin_email' => 'admin@example.org',
        'admin_password' => 'ci-installer-password-123',
        'admin_password_confirm' => 'ci-installer-password-123',
        'academic_year_code' => '2026-27',
        'academic_year_name' => '2026–2027',
        'academic_start_date' => '2026-04-01',
        'academic_end_date' => '2027-03-31',
        'language' => 'gu',
        'timezone' => 'Asia/Kolkata',
        'app_url' => 'https://ci.example.org',
        'product_name' => 'CI Education ERP',
        'primary_color' => '#1D4ED8',
        'secondary_color' => '#0F172A',
        'accent_color' => '#16A34A',
    ];

    $result = (new InstallerService())->install($input);
    if (($result['ok'] ?? false) !== true) {
        throw new RuntimeException('Installer service failed: ' . (string) ($result['message'] ?? 'Unknown failure.'));
    }
    $createdEnv = is_file($envPath);
    $createdLock = is_file($lockPath);

    if (!$createdEnv || !$createdLock) {
        throw new RuntimeException('Installer did not create both private completion files.');
    }
    if ((fileperms($envPath) & 0777) !== 0600 || (fileperms($lockPath) & 0777) !== 0600) {
        throw new RuntimeException('Installer files do not have private 0600 permissions.');
    }

    $pdo = new PDO(
        sprintf('mysql:host=127.0.0.1;port=3306;dbname=%s;charset=utf8mb4', $databaseName),
        $databaseUser,
        $databasePassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $assertCount = static function (PDO $pdo, string $sql, int $expected, string $label): void {
        $actual = (int) $pdo->query($sql)->fetchColumn();
        if ($actual !== $expected) {
            throw new RuntimeException(sprintf('%s expected %d but found %d.', $label, $expected, $actual));
        }    };

    $assertCount($pdo, 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()', 210, 'Migrated table count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM sys_migrations', 76, 'Migration registry count (registry plus 75 numbered migrations)');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_payroll_payment_reversals'", 1, 'Audited payroll payment reversal table');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hr_payroll_payment_reversals' AND referenced_table_name IS NOT NULL", 3, 'Payroll payment reversal foreign keys');
    $sourceEventStatus = $pdo->query("SHOW COLUMNS FROM acc_source_events LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
    if (strtolower((string)($sourceEventStatus['Type'] ?? '')) !== "enum('pending','posted','cancelled','reversed')") {
        throw new RuntimeException('Accounting source event status must distinguish cancelled and reversed payroll events.');
    }

    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('lib_books','lib_book_copies','lib_loans')", 3, 'Library catalogue and circulation tables');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('accounting.bank_reconciliation.view','accounting.bank_reconciliation.manage') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Bank reconciliation administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'library.%'", 4, 'Library permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_tds_deductions','fin_tds_challans','fin_tds_challan_allocations','fin_tds_returns')", 4, 'TDS compliance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'finance.tds.%'", 3, 'TDS compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_tds_challan_allocations' AND referenced_table_name IS NOT NULL", 3, 'TDS challan allocation foreign keys');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_pf_contributions','fin_pf_challans','fin_pf_challan_allocations','fin_pf_ecr_returns')", 4, 'PF compliance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'finance.pf.%'", 3, 'PF compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_pf_challan_allocations' AND referenced_table_name IS NOT NULL", 3, 'PF challan allocation foreign keys');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'hst_%'", 16, 'Hostel tables including inspection repair links, inspections, incident, outpass, roll-call, curfew and maintenance registers');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_outpasses' AND referenced_table_name IS NOT NULL", 5, 'Resident outpass allocation and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_incidents' AND referenced_table_name IS NOT NULL", 5, 'Hostel incident resident and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_maintenance_requests' AND referenced_table_name IS NOT NULL", 6, 'Hostel maintenance institution, room/bed and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_inspections' AND referenced_table_name IS NOT NULL", 5, 'Hostel inspection institution, location and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_inspection_items' AND referenced_table_name IS NOT NULL", 2, 'Hostel inspection checklist parent and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_inspection_maintenance_links' AND referenced_table_name IS NOT NULL", 3, 'Inspection repair link checklist, work order and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_roll_call_sessions' AND referenced_table_name IS NOT NULL", 3, 'Hostel roll-call session foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hst_roll_call_entries' AND referenced_table_name IS NOT NULL", 3, 'Hostel roll-call entry foreign keys');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'hostel.%'", 30, 'Hostel permissions including inspections, maintenance, roll-call and curfew');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'hostel.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 30, 'Hostel administrator grants including inspections, maintenance, roll-call and curfew');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_institution_settings','trn_vehicles','trn_drivers','trn_routes','trn_route_stops')", 5, 'Transport foundation tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'transport.%'", 20, 'Transport permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('transport.reports.view','transport.reports.export')", 2, 'Transport report permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'inv_%'", 11, 'Inventory management tables');
    $assertCount($pdo, "SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_invoices' AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME IN ('ck_inv_supplier_invoice_itc_amount','ck_inv_supplier_invoice_itc_status')", 2, 'Supplier invoice input GST credit checks');
    $assertCount($pdo, "SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_invoices' AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME IN ('ck_inv_supplier_invoice_gst_amounts','ck_inv_supplier_invoice_gst_total','ck_inv_supplier_invoice_gst_split','ck_inv_supplier_invoice_gstin_format','ck_inv_supplier_invoice_state_code')", 5, 'Supplier invoice GST checks');
    $assertCount($pdo, "SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_invoices' AND CONSTRAINT_NAME IN ('fk_inv_supplier_invoice_supplier','fk_inv_supplier_invoice_order','fk_inv_supplier_invoice_actor') AND REFERENCED_TABLE_NAME IS NOT NULL", 3, 'Supplier invoice foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_payments' AND CONSTRAINT_NAME IN ('fk_inv_supplier_payment_order','fk_inv_supplier_payment_method','fk_inv_supplier_payment_actor') AND REFERENCED_TABLE_NAME IS NOT NULL", 3, 'Supplier disbursement foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_payment_allocations' AND REFERENCED_TABLE_NAME IS NOT NULL", 3, 'Supplier payment allocation foreign keys');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'inventory.%'", 9, 'Inventory permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_gst_returns','fin_gst_outward_supply_lines')", 2, 'GST return workpaper tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'finance.gst.%'", 3, 'GST compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'finance.gst.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'GST administrator grants');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_gst_returns' AND referenced_table_name IS NOT NULL", 4, 'GST return institution and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_gst_outward_supply_lines' AND referenced_table_name IS NOT NULL", 2, 'GST outward line parent and actor foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'inventory.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 9, 'Inventory administrator grants');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('transport.reports.view','transport.reports.export') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Transport report administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_vehicle_maintenance','trn_compliance_documents')", 2, 'Vehicle maintenance and compliance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('transport.maintenance.view','transport.maintenance.manage','transport.compliance.view','transport.compliance.manage','transport.compliance.download')", 5, 'Vehicle maintenance and compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('transport.maintenance.view','transport.maintenance.manage','transport.compliance.view','transport.compliance.manage','transport.compliance.download') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 5, 'Vehicle maintenance and compliance administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('transport.allocations.view','transport.allocations.manage')", 2, 'Student transport allocation permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('transport.fees.view','transport.fees.manage','transport.fees.collect')", 3, 'Transport fee permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('transport.fees.view','transport.fees.manage','transport.fees.collect') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Transport fee administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_transport_fee_plans','trn_transport_fee_demands','trn_transport_fee_payment_allocations')", 3, 'Transport fee tables');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('transport.allocations.view','transport.allocations.manage') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Student transport allocation administrator grants');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'transport.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 20, 'Transport administrator grants');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'library.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 4, 'Library administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('att_attendance_sessions','att_student_attendance')", 2, 'Attendance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('attendance.view','attendance.mark')", 2, 'Attendance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('attendance.view','attendance.mark') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Attendance administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('hr_staff_leave_types','hr_staff_leave_requests')", 2, 'Staff leave tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_institution_holidays'", 1, 'Institution holiday calendar table');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_staff_leave_entitlements'", 1, 'Staff leave entitlement table');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('staff.leave.balance.view','staff.leave.balance.manage')", 2, 'Staff leave balance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('staff.leave.balance.view','staff.leave.balance.manage') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Staff leave balance administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('hr_staff_salary_assignments','hr_payroll_runs','hr_payroll_items')", 3, 'Staff payroll tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_payroll_payments'", 1, 'Staff payroll payment ledger');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='staff.payroll.pay'", 1, 'Staff payroll payment permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='staff.payroll.pay' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Staff payroll payment administrator grant');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('staff.payroll.view','staff.payroll.manage','staff.payroll.finalize')", 3, 'Staff payroll permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('staff.payroll.view','staff.payroll.manage','staff.payroll.finalize') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Staff payroll administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('staff.holidays.view','staff.holidays.manage')", 2, 'Staff holiday permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('staff.holidays.view','staff.holidays.manage') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Staff holiday administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('staff.leave.view','staff.leave.create','staff.leave.manage_types','staff.leave.decide','staff.leave.cancel')", 5, 'Staff leave permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('staff.leave.view','staff.leave.create','staff.leave.manage_types','staff.leave.decide','staff.leave.cancel') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 5, 'Staff leave administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('hr_staff_attendance_sessions','hr_staff_attendance_records')", 2, 'Staff attendance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('staff.attendance.view','staff.attendance.mark','staff.attendance.finalize')", 3, 'Staff attendance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('staff.attendance.view','staff.attendance.mark','staff.attendance.finalize') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Staff attendance administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('exam_assessments','exam_assessment_subjects','exam_student_results')", 3, 'Examination and result tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acad_timetable_entries'", 1, 'Timetable entries table');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('timetable.view','timetable.manage')", 2, 'Timetable permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='portal_account_links'", 1, 'Portal account links table');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='portal.links.manage'", 1, 'Portal link management permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='portal.links.manage' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Portal link administrator grant');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('timetable.view','timetable.manage') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Timetable administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('exams.view','exams.manage','exams.marks')", 3, 'Examination permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('exams.view','exams.manage','exams.marks') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Examination administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('admission.application.create','admission.application.edit','admission.application.assess')", 3, 'Admission application permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('admission.document.view','admission.document.upload','admission.document.verify','admission.document.download')", 4, 'Admission document permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('admission.finance.view','admission.finance.configure','admission.finance.demand','admission.finance.collect','admission.enrollment.create','admission.finance.installments')", 6, 'Admission finance and enrollment permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM fin_fee_installment_schedule", 0, 'Fresh installer installment ledger');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='admission.finance.installments' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Installment generation administrator grant');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('admission.concession.view','admission.concession.request','admission.concession.approve')", 3, 'Admission concession permissions');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('fin_concession_requests','fin_concession_history')", 2, 'Admission concession tables');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('admission.finance.view','admission.finance.configure','admission.finance.demand','admission.finance.collect','admission.enrollment.create') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 5, 'Admission finance administrator grants');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('admission.concession.view','admission.concession.request','admission.concession.approve') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Admission concession administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'adm_inquiry_students' AND column_name = 'student_id'", 1, 'Prospective student identity link');
    $assertCount($pdo, 'SELECT COUNT(*) FROM platform_tenants', 1, 'Tenant count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM org_institutions', 1, 'Institution count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM org_campuses WHERE is_main_campus = 1', 1, 'Main campus count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM auth_users WHERE status = \'active\'', 1, 'Administrator count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM auth_roles', 2, 'Initial administrator role count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM acad_academic_years WHERE is_current = 1', 1, 'Current academic year count');
    $assertCount($pdo, 'SELECT COUNT(*) FROM org_institution_branding', 1, 'Institution branding count');
    $assertCount($pdo, "SELECT COUNT(*) FROM org_institutions WHERE currency_code = 'INR'", 1, 'Institution currency count');
    $assertCount($pdo, "SELECT COUNT(*) FROM org_campuses WHERE country_code = 'IN'", 1, 'Campus country count');
    $assertCount($pdo, "SELECT COUNT(*) FROM org_institution_profiles WHERE country_code = 'IN'", 1, 'Institution profile country count');
    $assertCount($pdo, "SELECT COUNT(*) FROM sys_settings WHERE setting_key IN ('deployment.mode','app.locale','app.timezone')", 3, 'Initial system settings count');

    $admin = $pdo->query("SELECT password_hash FROM auth_users WHERE username = 'ci.admin'")->fetchColumn();
    if (!is_string($admin) || !password_verify('ci-installer-password-123', $admin)) {        throw new RuntimeException('Administrator password was not securely hashed.');
    }

    $retry = (new InstallerService())->install($input);
    if (($retry['ok'] ?? true) !== false) {
        throw new RuntimeException('A second installation attempt was not blocked by the installation lock.');
    }

    @unlink($envPath);
    @unlink($lockPath);
    $createdEnv = false;
    $createdLock = false;

    $root->exec("CREATE DATABASE IF NOT EXISTS `{$existingDatabaseName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("GRANT ALL PRIVILEGES ON `{$existingDatabaseName}`.* TO '{$databaseUser}'@'%'");
    $existingPdo = new PDO(
        sprintf('mysql:host=127.0.0.1;port=3306;dbname=%s;charset=utf8mb4', $existingDatabaseName),
        $databaseUser,
        $databasePassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $existingPdo->exec('CREATE TABLE sentinel_data (id INT NOT NULL PRIMARY KEY, value_text VARCHAR(50) NOT NULL)');
    $existingPdo->exec("INSERT INTO sentinel_data (id, value_text) VALUES (1, 'keep-this-row')");

    $existingInput = $input;
    $existingInput['db_database'] = $existingDatabaseName;
    $existingResult = (new InstallerService())->install($existingInput);
    if (($existingResult['ok'] ?? true) !== false) {
        throw new RuntimeException('Installer did not refuse a non-empty database.');
    }
    $sentinelCount = (int) $existingPdo->query('SELECT COUNT(*) FROM sentinel_data')->fetchColumn();
    if ($sentinelCount !== 1 || is_file($envPath) || is_file($lockPath)) {
        throw new RuntimeException('The non-empty database rejection modified existing data or created installation files.');
    }

    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'can_%'", 8, 'Canteen and mess tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'canteen.%'", 12, 'Canteen permissions (including four refund permissions)');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'canteen.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 12, 'Canteen administrator grants (including four refund permissions)');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_accounts','acc_journal_lines','acc_journals')", 3, 'Accounting ledger tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_source_mappings','acc_source_events')", 2, 'Accounting source integration tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_payroll_accrual_mappings','acc_payroll_accruals')", 2, 'Payroll accrual accounting tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='accounting.payroll_accrual.manage'", 1, 'Payroll accrual account mapping permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='accounting.payroll_accrual.manage' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Payroll accrual administrator grant');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_bank_reconciliations','acc_bank_statement_lines','acc_bank_matches','acc_bank_match_allocations')", 4, 'Bank reconciliation tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acc_year_end_closings'", 1, 'Year-end closing table');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acc_cash_flow_classifications'", 1, 'Cash-flow classification table');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='accounting.cash_flow.manage'", 1, 'Cash-flow classification permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='accounting.cash_flow.manage' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Cash-flow classification administrator grant');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='accounting.year_end.close'", 1, 'Year-end closing permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='accounting.year_end.close' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Year-end closing administrator grant');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('can_meal_subscriptions','can_meal_attendance')", 2, 'Canteen meal subscriptions and attendance');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('canteen.subscriptions.manage','canteen.attendance.manage','canteen.attendance.view')", 3, 'Canteen subscription and attendance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('canteen.subscriptions.manage','canteen.attendance.manage','canteen.attendance.view') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Canteen subscription and attendance administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sys_announcements'", 1, 'Institution announcement register');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sys_notification_delivery_attempts'", 1, 'Notification delivery attempt history table');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('notifications.delivery.view','notifications.delivery.retry')", 2, 'Delivery monitoring and retry permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_role_permissions rp INNER JOIN auth_permissions p ON p.permission_id=rp.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('notifications.delivery.view','notifications.delivery.retry') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Delivery monitoring and retry permissions granted to administrator roles');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sys_notification_channel_preferences','sys_notification_deliveries')", 2, 'External notification delivery tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sys_notification_deliveries' AND column_name IN ('recipient_ciphertext','recipient_hash','attempt_count','next_attempt_at')", 4, 'External notification outbox fields');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('announcements.manage','announcements.view')", 2, 'Announcement permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('announcements.manage','announcements.view') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Announcement administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sys_notifications' AND column_name='announcement_id'", 1, 'Notification announcement linkage');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acad_homework_assignments'", 1, 'Student homework assignment register');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='homework.manage'", 1, 'Homework management permission');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acad_homework_submissions','acad_homework_submission_files')", 2, 'Homework submissions and attachment tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='homework.grade'", 1, 'Homework grading permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='acad_homework_submissions' AND referenced_table_name IS NOT NULL", 5, 'Homework submission foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='acad_homework_submission_files' AND referenced_table_name IS NOT NULL", 4, 'Homework attachment foreign keys');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='homework.grade' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Homework grading administrator grant');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='homework.manage' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 1, 'Homework administrator grant');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stu_student_leave_requests'", 1, 'Student and parent absence request table');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_staff_profile_change_requests'", 1, 'Staff profile change request table');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key='staff.profile.review'", 1, 'Staff profile review permission');
    $assertCount($pdo, "SELECT COUNT(DISTINCT r.role_id) FROM auth_role_permissions rp INNER JOIN auth_permissions p ON p.permission_id=rp.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key='staff.profile.review' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Staff profile review grants to tenant and institution administrators');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('student.leave.view','student.leave.decide')", 2, 'Student leave permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('student.leave.view','student.leave.decide') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Student leave administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stu_student_certificates'", 1, 'Student certificate register');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('student.certificates.issue','student.certificates.view')", 2, 'Student certificate permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('student.certificates.issue','student.certificates.view') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 2, 'Student certificate administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key LIKE 'accounting.%'", 11, 'Accounting permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key LIKE 'accounting.%' AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 11, 'Accounting administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_esi_contributions','fin_esi_challans','fin_esi_challan_allocations','fin_esi_returns')", 4, 'ESI compliance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.esi.view','finance.esi.manage','finance.esi.file')", 3, 'ESI compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('finance.esi.view','finance.esi.manage','finance.esi.file') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'ESI administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_professional_tax_deductions','fin_professional_tax_challans','fin_professional_tax_allocations','fin_professional_tax_returns')", 4, 'Professional tax compliance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file')", 3, 'Professional tax compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Professional tax administrator grants');
    $assertCount($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_professional_tax_deductions','fin_professional_tax_challans','fin_professional_tax_allocations','fin_professional_tax_returns')", 4, 'Professional tax compliance tables');
    $assertCount($pdo, "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file')", 3, 'Professional tax compliance permissions');
    $assertCount($pdo, "SELECT COUNT(DISTINCT p.permission_key) FROM auth_permissions p INNER JOIN auth_role_permissions rp ON rp.permission_id=p.permission_id INNER JOIN auth_roles r ON r.tenant_id=rp.tenant_id AND r.role_id=rp.role_id WHERE p.permission_key IN ('finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file') AND r.role_key IN ('tenant_admin','institution_admin') AND r.is_system_role=1 AND r.status='active' AND r.deleted_at IS NULL", 3, 'Professional tax administrator grants');
    fwrite(STDOUT, "Installer integration verification passed: fresh install, 210 tables, migration registry plus 75 numbered migrations, homework submissions and grading, student homework assignments, library circulation, student transport allocations, transport management, hostel management, inventory, communication delivery monitoring, staff self-service profile requests, staff payroll, staff leave entitlements, staff holiday calendar, staff attendance, staff, student fee, installment, student-record, attendance, and examination permissions, provisioning, private files, lock, repeat-install block, and non-empty database protection.\n");
} finally {
    if ($createdEnv && is_file($envPath)) {
        unlink($envPath);
    }
    if ($createdLock && is_file($lockPath)) {
        unlink($lockPath);
    }
    if ($root instanceof PDO) {
        $root->exec("DROP DATABASE IF EXISTS `{$databaseName}`");
        $root->exec("DROP DATABASE IF EXISTS `{$existingDatabaseName}`");
    }
}