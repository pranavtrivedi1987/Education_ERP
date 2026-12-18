<?php

declare(strict_types=1);

use EducationERP\Infrastructure\Database\Connection;

require dirname(__DIR__) . '/bootstrap/app.php';

$pdo = Connection::connect();

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            '%s Expected %s, received %s.',
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

$tableCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
)->fetchColumn();
assertSameValue(210, $tableCount, 'Unexpected number of migrated tables.');

$migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM sys_migrations')->fetchColumn();
assertSameValue(76, $migrationCount, 'The migration registry and all seventy-five numbered migrations must be recorded.');

$tdsTables = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_tds_deductions','fin_tds_challans','fin_tds_challan_allocations','fin_tds_returns')")->fetchColumn();
assertSameValue(4, (int)$tdsTables, 'TDS deduction, challan, allocation and return tables are incomplete.');
$tdsPermissions = $pdo->query("SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.tds.view','finance.tds.manage','finance.tds.file')")->fetchColumn();
assertSameValue(3, (int)$tdsPermissions, 'TDS compliance permissions are incomplete.');
$tdsFk = $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_tds_challan_allocations' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, (int)$tdsFk, 'TDS challan allocation foreign keys are incomplete.');

$pfTables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_pf_contributions','fin_pf_challans','fin_pf_challan_allocations','fin_pf_ecr_returns')")->fetchColumn();
assertSameValue(4, $pfTables, 'PF contribution, challan, allocation and ECR tables are incomplete.');
$pfPermissions = (int)$pdo->query("SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.pf.view','finance.pf.manage','finance.pf.file')")->fetchColumn();
assertSameValue(3, $pfPermissions, 'PF compliance permissions are incomplete.');
$pfFk = (int)$pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_pf_challan_allocations' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, $pfFk, 'PF challan allocation foreign keys are incomplete.');
$esiTables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_esi_contributions','fin_esi_challans','fin_esi_challan_allocations','fin_esi_returns')")->fetchColumn();
assertSameValue(4, $esiTables, 'ESI contribution, challan, allocation and return tables are incomplete.');
$esiPermissions = (int)$pdo->query("SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.esi.view','finance.esi.manage','finance.esi.file')")->fetchColumn();
assertSameValue(3, $esiPermissions, 'ESI compliance permissions are incomplete.');
$esiFk = (int)$pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_esi_challan_allocations' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, $esiFk, 'ESI challan allocation foreign keys are incomplete.');



$ptTables = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_professional_tax_deductions','fin_professional_tax_challans','fin_professional_tax_allocations','fin_professional_tax_returns')")->fetchColumn();
assertSameValue(4, $ptTables, 'Professional tax deduction, challan, allocation and return tables are incomplete.');
$ptPermissions = (int)$pdo->query("SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('finance.professional_tax.view','finance.professional_tax.manage','finance.professional_tax.file')")->fetchColumn();
assertSameValue(3, $ptPermissions, 'Professional tax compliance permissions are incomplete.');
$ptFk = (int)$pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='fin_professional_tax_allocations' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, $ptFk, 'Professional tax allocation foreign keys are incomplete.');

$allocationTable = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='inv_supplier_payment_allocations'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['inv_supplier_payment_allocations'], $allocationTable, 'Supplier invoice payment allocation table is missing.');
$allocationForeignKeys = $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='inv_supplier_payment_allocations' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, (int)$allocationForeignKeys, 'Supplier invoice payment allocations must enforce payment, invoice, and tenant-user foreign keys.');



$deliveryTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sys_notification_channel_preferences','sys_notification_deliveries') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['sys_notification_channel_preferences','sys_notification_deliveries'], $deliveryTables, 'External notification preference and delivery tables are incomplete.');
$deliveryColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sys_notification_deliveries' AND column_name IN ('recipient_ciphertext','recipient_hash','attempt_count','next_attempt_at','provider_message_id') ORDER BY column_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['attempt_count','next_attempt_at','provider_message_id','recipient_ciphertext','recipient_hash'], $deliveryColumns, 'External notification outbox fields are incomplete.');
$preferenceDefault = $pdo->query("SHOW COLUMNS FROM sys_notification_channel_preferences LIKE 'is_enabled'")->fetch(PDO::FETCH_ASSOC);
assertSameValue('0', (string)($preferenceDefault['Default'] ?? ''), 'External notification channels must default to disabled.');

$canteenOperationsTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('can_meal_subscriptions','can_meal_attendance') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['can_meal_attendance','can_meal_subscriptions'], $canteenOperationsTables, 'Canteen subscriptions and attendance tables are incomplete.');
$mealSlotColumn = $pdo->query("SHOW COLUMNS FROM can_meal_sessions LIKE 'meal_slot'")->fetch(PDO::FETCH_ASSOC);
assertSameValue("enum('breakfast','lunch','dinner')", strtolower((string)($mealSlotColumn['Type'] ?? '')), 'Canteen meal slot column is incomplete.');
$attendanceForeignKeys = $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='can_meal_attendance' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, (int)$attendanceForeignKeys, 'Canteen attendance tenant/institution foreign-key relationships are incomplete.');
$canteenOperationsPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('canteen.attendance.manage','canteen.attendance.view','canteen.subscriptions.manage') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['canteen.attendance.manage','canteen.attendance.view','canteen.subscriptions.manage'], $canteenOperationsPermissions, 'Canteen subscriptions and attendance permissions are incomplete.');

$homeworkTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acad_homework_assignments'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['acad_homework_assignments'], $homeworkTables, 'Homework assignment table is missing.');
$homeworkPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='homework.manage'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['homework.manage'], $homeworkPermissions, 'Homework management permission is missing.');
$homeworkSubmissionTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acad_homework_submissions','acad_homework_submission_files') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['acad_homework_submissions','acad_homework_submission_files'], $homeworkSubmissionTables, 'Homework submissions and attachment tables are incomplete.');
$homeworkGradePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='homework.grade'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['homework.grade'], $homeworkGradePermissions, 'Homework grading permission is missing.');
$homeworkSubmissionForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='acad_homework_submissions' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(5, $homeworkSubmissionForeignKeys, 'Homework submissions must enforce assignment, enrollment, submitter, reviewer and institution foreign keys.');
$homeworkFileForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='acad_homework_submission_files' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(4, $homeworkFileForeignKeys, 'Homework attachments must enforce submission, private registry, uploader and institution foreign keys.');

$studentLeaveTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stu_student_leave_requests'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['stu_student_leave_requests'], $studentLeaveTables, 'Student leave request table is missing.');
$studentLeavePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('student.leave.decide','student.leave.view') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['student.leave.decide','student.leave.view'], $studentLeavePermissions, 'Student leave permissions are incomplete.');
$studentLeaveForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='stu_student_leave_requests' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(4, $studentLeaveForeignKeys, 'Student leave requests must enforce enrollment, requester, reviewer and institution foreign keys.');

$staffProfileTable = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_staff_profile_change_requests'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['hr_staff_profile_change_requests'], $staffProfileTable, 'Staff profile change request table is missing.');
$staffProfilePermission = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='staff.profile.review'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.profile.review'], $staffProfilePermission, 'Staff profile review permission is missing.');
$staffProfileForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hr_staff_profile_change_requests' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(4, $staffProfileForeignKeys, 'Staff profile requests must enforce staff, requester, reviewer and institution foreign keys.');

$certificateTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='stu_student_certificates'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['stu_student_certificates'], $certificateTables, 'Student certificate register table is missing.');
$certificatePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('student.certificates.issue','student.certificates.view') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['student.certificates.issue','student.certificates.view'], $certificatePermissions, 'Student certificate permissions are incomplete.');

$announcementTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sys_announcements'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['sys_announcements'], $announcementTables, 'Institution announcement table is missing.');
$announcementColumn = $pdo->query("SHOW COLUMNS FROM sys_notifications LIKE 'announcement_id'")->fetch(PDO::FETCH_ASSOC);
assertSameValue('bigint(20) unsigned', strtolower((string)($announcementColumn['Type'] ?? '')), 'Notification announcement linkage is missing.');
$deliveryAttemptTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sys_notification_delivery_attempts'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['sys_notification_delivery_attempts'], $deliveryAttemptTables, 'Notification delivery attempt history table is missing.');
$deliveryAttemptForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='sys_notification_delivery_attempts' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(1, $deliveryAttemptForeignKeys, 'Delivery attempt history must be linked to its tenant-scoped delivery.');
$deliveryMonitoringPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('notifications.delivery.retry','notifications.delivery.view') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['notifications.delivery.retry','notifications.delivery.view'], $deliveryMonitoringPermissions, 'Delivery monitoring permissions are incomplete.');
$communicationPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('announcements.manage','announcements.view') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['announcements.manage','announcements.view'], $communicationPermissions, 'Announcement permissions are incomplete.');
$libraryTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('lib_books','lib_book_copies','lib_loans') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['lib_books', 'lib_book_copies', 'lib_loans'], $libraryTables, 'The library catalogue and circulation tables are incomplete.');
$libraryPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'library.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['library.catalog.manage','library.catalog.view','library.circulation.issue','library.circulation.return'], $libraryPermissions, 'The library permission catalogue is incomplete.');

$transportTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_institution_settings','trn_vehicles','trn_drivers','trn_routes','trn_route_stops') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['trn_drivers','trn_institution_settings','trn_routes','trn_route_stops','trn_vehicles'], $transportTables, 'The transport foundation tables are incomplete.');
$transportPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'transport.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['transport.allocations.manage','transport.allocations.view','transport.compliance.download','transport.compliance.manage','transport.compliance.view','transport.drivers.manage','transport.drivers.view','transport.fees.collect','transport.fees.manage','transport.fees.view','transport.maintenance.manage','transport.maintenance.view','transport.reports.export','transport.reports.view','transport.routes.manage','transport.routes.view','transport.settings.manage','transport.settings.view','transport.vehicles.manage','transport.vehicles.view'], $transportPermissions, 'The transport permission catalogue is incomplete.');
$transportUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND ((table_name='trn_vehicles' AND index_name='uq_trn_vehicle_registration' AND non_unique=0) OR (table_name='trn_drivers' AND index_name='uq_trn_driver_license' AND non_unique=0) OR (table_name='trn_routes' AND index_name='uq_trn_route_code' AND non_unique=0) OR (table_name='trn_route_stops' AND index_name='uq_trn_route_stop_sequence' AND non_unique=0))")->fetchColumn();
assertSameValue(4, $transportUnique, 'Transport registration, licence, route, and stop sequence uniqueness constraints are incomplete.');
$studentTransportTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_student_allocations','trn_student_allocation_history') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['trn_student_allocations','trn_student_allocation_history'], $studentTransportTables, 'Student transport allocation tables are incomplete.');
$studentTransportPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'transport.allocations.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['transport.allocations.manage','transport.allocations.view'], $studentTransportPermissions, 'Student transport allocation permissions are incomplete.');
$vehicleOperationsTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_vehicle_maintenance','trn_compliance_documents') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['trn_compliance_documents','trn_vehicle_maintenance'], $vehicleOperationsTables, 'Vehicle maintenance and compliance tables are incomplete.');
$vehicleOperationsPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('transport.maintenance.view','transport.maintenance.manage','transport.compliance.view','transport.compliance.manage','transport.compliance.download') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['transport.compliance.download','transport.compliance.manage','transport.compliance.view','transport.maintenance.manage','transport.maintenance.view'], $vehicleOperationsPermissions, 'Vehicle maintenance and compliance permissions are incomplete.');
$transportReportPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('transport.reports.view','transport.reports.export') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
$hostelTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'hst_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
sort($hostelTables, SORT_STRING);
assertSameValue(['hst_allocations','hst_beds','hst_buildings','hst_fee_demands','hst_fee_payment_allocations','hst_fee_plans','hst_incidents','hst_inspection_items','hst_inspection_maintenance_links','hst_inspections','hst_maintenance_requests','hst_outpasses','hst_roll_call_entries','hst_roll_call_sessions','hst_rooms','hst_visitors'], $hostelTables, 'Hostel management, visitor and resident outpass tables are incomplete.');
$hostelPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'hostel.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['hostel.allocations.manage','hostel.allocations.view','hostel.curfew.manage','hostel.curfew.view','hostel.facilities.manage','hostel.fees.collect','hostel.fees.manage','hostel.fees.view','hostel.incidents.create','hostel.incidents.manage','hostel.incidents.resolve','hostel.incidents.view','hostel.inspections.create','hostel.inspections.manage','hostel.inspections.view','hostel.maintenance.create','hostel.maintenance.manage','hostel.maintenance.resolve','hostel.maintenance.view','hostel.outpasses.approve','hostel.outpasses.create','hostel.outpasses.gate','hostel.outpasses.view','hostel.rollcall.manage','hostel.rollcall.view','hostel.view','hostel.visitors.approve','hostel.visitors.checkin','hostel.visitors.create','hostel.visitors.view'], $hostelPermissions, 'Hostel permission catalogue, including resident outpasses, is incomplete.');
$hostelInspectionForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_inspections' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(5, $hostelInspectionForeignKeys, 'Hostel inspections must enforce institution, room/bed and inspector/completer foreign keys.');
$hostelInspectionItemForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_inspection_items' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(2, $hostelInspectionItemForeignKeys, 'Inspection checklist items must enforce parent and actor foreign keys.');
$hostelInspectionMaintenanceForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_inspection_maintenance_links' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(3, $hostelInspectionMaintenanceForeignKeys, 'Inspection repair links must enforce checklist item, maintenance request and actor references.');
$hostelMaintenanceForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_maintenance_requests' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(6, $hostelMaintenanceForeignKeys, 'Hostel maintenance requests must enforce institution, room/bed and actor foreign keys.');
$hostelRollCallSessionForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_roll_call_sessions' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
$hostelRollCallEntryForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_roll_call_entries' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(3, $hostelRollCallSessionForeignKeys, 'Roll-call sessions must enforce institution and actor references.');
assertSameValue(3, $hostelRollCallEntryForeignKeys, 'Roll-call entries must enforce session, resident and actor references.');
$hostelOutpassForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_outpasses' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
$hostelIncidentForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_incidents' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(5, $hostelIncidentForeignKeys, 'Hostel incidents must enforce resident and tenant-user actor foreign keys.');
assertSameValue(5, $hostelOutpassForeignKeys, 'Resident outpasses must enforce allocation and tenant-user actor foreign keys.');
$hostelUniqueIndexes = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hst_allocations' AND non_unique=0 AND index_name IN ('uq_hst_active_bed','uq_hst_active_student')")->fetchColumn();
assertSameValue(2, $hostelUniqueIndexes, 'A student or bed must not have multiple active hostel allocations.');
$hostelForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='hst_allocations' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(4, $hostelForeignKeys, 'Hostel allocation foreign keys must enforce institution and student references.');
$inventoryTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'inv_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
sort($inventoryTables, SORT_STRING);
assertSameValue(['inv_categories','inv_items','inv_locations','inv_purchase_order_lines','inv_purchase_orders','inv_stock_transaction_lines','inv_stock_transactions','inv_supplier_invoices','inv_supplier_payment_allocations','inv_supplier_payments','inv_suppliers'], $inventoryTables, 'Inventory management tables are incomplete.');
$inventoryPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'inventory.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['inventory.catalog.manage','inventory.catalog.view','inventory.purchases.approve','inventory.purchases.manage','inventory.purchases.view','inventory.stock.adjust','inventory.stock.issue','inventory.stock.return','inventory.stock.view'], $inventoryPermissions, 'Inventory permissions are incomplete.');
$gstTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('fin_gst_returns','fin_gst_outward_supply_lines') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['fin_gst_outward_supply_lines','fin_gst_returns'], $gstTables, 'GST return workpaper tables are incomplete.');
$gstPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'finance.gst.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['finance.gst.file','finance.gst.manage','finance.gst.view'], $gstPermissions, 'GST compliance permissions are incomplete.');
$gstReturnForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='fin_gst_returns' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(4, $gstReturnForeignKeys, 'GST returns must enforce institution and preparer/reviewer/filer references.');
$gstLineForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='fin_gst_outward_supply_lines' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(2, $gstLineForeignKeys, 'GST outward lines must enforce parent return and actor references.');
$inventoryStockForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_stock_transaction_lines' AND CONSTRAINT_NAME IN ('fk_inv_stock_line_transaction','fk_inv_stock_line_item','fk_inv_stock_line_location') AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(3, $inventoryStockForeignKeys, 'Stock movement lines must enforce institution-scoped transaction, item and location references.');
$inventoryPurchaseForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_purchase_order_lines' AND CONSTRAINT_NAME IN ('fk_inv_po_line_order','fk_inv_po_line_item') AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(2, $inventoryPurchaseForeignKeys, 'Purchase order lines must enforce institution-scoped order and item references.');
$supplierInvoiceItcChecks = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_invoices' AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME IN ('ck_inv_supplier_invoice_itc_amount','ck_inv_supplier_invoice_itc_status')")->fetchColumn();
assertSameValue(2, $supplierInvoiceItcChecks, 'Supplier invoice input GST credit constraints are incomplete.');
$supplierInvoiceGstChecks = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_invoices' AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME IN ('ck_inv_supplier_invoice_gst_amounts','ck_inv_supplier_invoice_gst_total','ck_inv_supplier_invoice_gst_split','ck_inv_supplier_invoice_gstin_format','ck_inv_supplier_invoice_state_code')")->fetchColumn();
assertSameValue(5, $supplierInvoiceGstChecks, 'Supplier invoice GST constraints are incomplete.');
$supplierInvoiceForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_invoices' AND CONSTRAINT_NAME IN ('fk_inv_supplier_invoice_supplier','fk_inv_supplier_invoice_order','fk_inv_supplier_invoice_actor') AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();assertSameValue(3, $supplierInvoiceForeignKeys, 'Supplier invoices must enforce institution-scoped supplier, order, and verifier references.');
$supplierPaymentForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='inv_supplier_payments' AND CONSTRAINT_NAME IN ('fk_inv_supplier_payment_order','fk_inv_supplier_payment_method','fk_inv_supplier_payment_actor') AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
assertSameValue(3, $supplierPaymentForeignKeys, 'Supplier disbursements must enforce institution-scoped order, payment method, and actor references.');
$openingStockUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='inv_stock_transaction_lines' AND index_name='uq_inv_opening_stock_once' AND non_unique=0")->fetchColumn();
assertSameValue(1, $openingStockUnique, 'An item/location must have at most one opening stock balance.');
assertSameValue(['transport.reports.export','transport.reports.view'], $transportReportPermissions, 'Transport report permissions are incomplete.');
$maintenanceVehicleForeignKey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_vehicle_maintenance' AND CONSTRAINT_NAME='fk_trn_vehicle_maintenance_vehicle' AND COLUMN_NAME IN ('tenant_id','institution_id','vehicle_id')")->fetchColumn();
assertSameValue(3, $maintenanceVehicleForeignKey, 'Maintenance records must reference vehicles within the same institution.');
$complianceVehicleForeignKey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_compliance_documents' AND CONSTRAINT_NAME='fk_trn_compliance_vehicle' AND COLUMN_NAME IN ('tenant_id','institution_id','vehicle_id')")->fetchColumn();
assertSameValue(3, $complianceVehicleForeignKey, 'Vehicle compliance records must enforce institution scope.');
$complianceDriverForeignKey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_compliance_documents' AND CONSTRAINT_NAME='fk_trn_compliance_driver' AND COLUMN_NAME IN ('tenant_id','institution_id','driver_id')")->fetchColumn();
assertSameValue(3, $complianceDriverForeignKey, 'Driver compliance records must enforce institution scope.');
$transportFeeTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('trn_transport_fee_plans','trn_transport_fee_demands','trn_transport_fee_payment_allocations') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['trn_transport_fee_demands','trn_transport_fee_payment_allocations','trn_transport_fee_plans'], $transportFeeTables, 'Transport fee tables are incomplete.');
$transportFeePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'transport.fees.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['transport.fees.collect','transport.fees.manage','transport.fees.view'], $transportFeePermissions, 'Transport fee permissions are incomplete.');
$transportFeePaymentForeignKeys = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_transport_fee_payment_allocations' AND CONSTRAINT_NAME='fk_trn_transport_payment_allocation_payment' AND COLUMN_NAME IN ('tenant_id','institution_id','payment_id')")->fetchColumn();
assertSameValue(3, $transportFeePaymentForeignKeys, 'Transport collections must reference institution-scoped shared payments.');
$transportFeeDemandForeignKeys = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_transport_fee_payment_allocations' AND CONSTRAINT_NAME='fk_trn_transport_payment_allocation_demand' AND COLUMN_NAME IN ('tenant_id','institution_id','fee_demand_id')")->fetchColumn();
assertSameValue(3, $transportFeeDemandForeignKeys, 'Transport collections must reference institution-scoped transport demands.');

$activeAllocationUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='trn_student_allocations' AND index_name='uq_trn_student_allocation_active_enrollment' AND non_unique=0")->fetchColumn();
assertSameValue(1, $activeAllocationUnique, 'An enrolment must have at most one active transport allocation.');
$allocationEnrollmentForeignKey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_student_allocations' AND CONSTRAINT_NAME='fk_trn_student_allocation_enrollment' AND COLUMN_NAME IN ('tenant_id','institution_id','enrollment_id','student_id')")->fetchColumn();
assertSameValue(4, $allocationEnrollmentForeignKey, 'Student transport allocations must reference the selected institution enrolment and student.');
$allocationStopForeignKey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='trn_student_allocations' AND CONSTRAINT_NAME='fk_trn_student_allocation_stop' AND COLUMN_NAME IN ('tenant_id','institution_id','route_id','route_stop_id')")->fetchColumn();
assertSameValue(4, $allocationStopForeignKey, 'A student allocation stop must belong to its selected route and institution.');


$languageCodes = $pdo->query('SELECT language_code FROM sys_languages ORDER BY language_code')->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['en', 'gu', 'hi'], $languageCodes, 'The initial language catalogue is incomplete.');

$applicationPermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'admission.application.%' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['admission.application.approve', 'admission.application.assess', 'admission.application.create', 'admission.application.edit', 'admission.application.view'],
    $applicationPermissions,
    'The admission application permission catalogue is incomplete.'
);
$financePermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'admission.finance.%' OR permission_key = 'admission.enrollment.create' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['admission.enrollment.create', 'admission.finance.collect', 'admission.finance.configure', 'admission.finance.demand', 'admission.finance.installments', 'admission.finance.view'],
    $financePermissions,
    'The admission finance and enrollment permission catalogue is incomplete.'
);
$installmentTable = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='fin_fee_installment_schedule'")->fetchColumn();
assertSameValue(1, $installmentTable, 'The recurring installment ledger is missing.');
$installmentUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='fin_fee_installment_schedule' AND index_name='uq_fin_installment_period' AND non_unique=0")->fetchColumn();
assertSameValue(1, $installmentUnique, 'Recurring installment periods must be unique per enrollment and fee item.');
$installmentItemForeignKey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='fin_fee_installment_schedule' AND CONSTRAINT_NAME='fk_fin_installment_item' AND COLUMN_NAME IN ('tenant_id','institution_id','fee_structure_item_id')")->fetchColumn();
assertSameValue(3, $installmentItemForeignKey, 'Installment fee item references must enforce tenant and institution scope.');
$studentLinkColumn = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'adm_inquiry_students' AND column_name = 'student_id'"
)->fetchColumn();
assertSameValue(1, $studentLinkColumn, 'Prospective students must support central student identity linking.');
$studentLinkForeignKey = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'adm_inquiry_students' AND CONSTRAINT_NAME = 'fk_adm_inquiry_students_student' AND COLUMN_NAME = 'student_id' AND REFERENCED_TABLE_NAME = 'stu_students'"
)->fetchColumn();
assertSameValue(1, $studentLinkForeignKey, 'Prospective student identity linkage must be tenant constrained.');

$studentPermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'student.records.%' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['student.records.edit', 'student.records.status', 'student.records.view'],
    $studentPermissions,
    'The student records permission catalogue is incomplete.'
);

$attendancePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'attendance.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['attendance.mark', 'attendance.view'], $attendancePermissions, 'The attendance permission catalogue is incomplete.');
$attendanceTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('att_attendance_sessions','att_student_attendance')")->fetchColumn();
assertSameValue(2, $attendanceTables, 'The attendance session and student attendance tables are incomplete.');
$attendanceUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='att_student_attendance' AND index_name='uq_attendance_student_session' AND non_unique=0")->fetchColumn();
assertSameValue(1, $attendanceUnique, 'A student may only have one attendance record per session.');
$staffLeavePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('staff.leave.cancel','staff.leave.create','staff.leave.decide','staff.leave.manage_types','staff.leave.view') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.leave.cancel', 'staff.leave.create', 'staff.leave.decide', 'staff.leave.manage_types', 'staff.leave.view'], $staffLeavePermissions, 'The staff leave permission catalogue is incomplete.');
$staffLeaveTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('hr_staff_leave_types','hr_staff_leave_requests')")->fetchColumn();
assertSameValue(2, $staffLeaveTables, 'The staff leave type and request tables are incomplete.');
$staffLeaveUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_staff_leave_types' AND index_name='uq_hr_leave_code' AND non_unique=0")->fetchColumn();
assertSameValue(1, $staffLeaveUnique, 'Leave category codes must be unique per institution.');
$leaveBalancePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'staff.leave.balance.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.leave.balance.manage', 'staff.leave.balance.view'], $leaveBalancePermissions, 'The staff leave balance permission catalogue is incomplete.');
$leaveEntitlementTable = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_staff_leave_entitlements'")->fetchColumn();
assertSameValue(1, $leaveEntitlementTable, 'The staff leave entitlement table is missing.');
$leaveEntitlementUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_staff_leave_entitlements' AND index_name='uq_hr_leave_entitlement_scope' AND non_unique=0")->fetchColumn();
assertSameValue(1, $leaveEntitlementUnique, 'Annual leave entitlements must be unique per staff member and category.');

$holidayPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'staff.holidays.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.holidays.manage', 'staff.holidays.view'], $holidayPermissions, 'The staff holiday permission catalogue is incomplete.');
$holidayTable = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_institution_holidays'")->fetchColumn();
assertSameValue(1, $holidayTable, 'The institution holiday calendar table is missing.');
$holidayUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_institution_holidays' AND index_name='uq_hr_holiday_date' AND non_unique=0")->fetchColumn();
assertSameValue(1, $holidayUnique, 'Holiday dates must be unique per institution.');
$staffAttendancePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'staff.attendance.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.attendance.finalize', 'staff.attendance.mark', 'staff.attendance.view'], $staffAttendancePermissions, 'The staff attendance permission catalogue is incomplete.');
$staffAttendanceTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('hr_staff_attendance_sessions','hr_staff_attendance_records')")->fetchColumn();
assertSameValue(2, $staffAttendanceTables, 'The staff attendance session and record tables are incomplete.');
$staffAttendanceUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_staff_attendance_records' AND index_name='uq_hr_staff_attendance_session' AND non_unique=0")->fetchColumn();
assertSameValue(1, $staffAttendanceUnique, 'A staff member may only have one attendance record per session.');
$payrollPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'staff.payroll.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.payroll.attendance_policy.manage', 'staff.payroll.finalize', 'staff.payroll.manage', 'staff.payroll.pay', 'staff.payroll.view'], $payrollPermissions, 'The staff payroll permission catalogue is incomplete.');
$payrollTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('hr_staff_salary_assignments','hr_payroll_runs','hr_payroll_items')")->fetchColumn();
assertSameValue(3, $payrollTables, 'The staff payroll tables are incomplete.');
$payrollPeriodUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_payroll_runs' AND index_name='uq_hr_payroll_period' AND non_unique=0")->fetchColumn();
assertSameValue(1, $payrollPeriodUnique, 'A payroll period must be unique per institution.');
$payrollStaffUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_payroll_items' AND index_name='uq_hr_payroll_staff_item' AND non_unique=0")->fetchColumn();
assertSameValue(1, $payrollStaffUnique, 'A staff member may only appear once in a payroll run.');

$payrollPaymentPermission = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='staff.payroll.pay'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.payroll.pay'], $payrollPaymentPermission, 'The staff payroll payment permission is missing.');
$payrollPaymentTable = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_payroll_payments'")->fetchColumn();
assertSameValue(1, $payrollPaymentTable, 'The staff payroll payment ledger is missing.');
$payrollPaymentUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='hr_payroll_payments' AND index_name='uq_hr_payroll_payment_reference' AND non_unique=0")->fetchColumn();
assertSameValue(1, $payrollPaymentUnique, 'Payroll payment references must be unique per institution.');

$payrollPaymentReversalTable = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_payroll_payment_reversals'")->fetchAll(PDO::FETCH_COLUMN);assertSameValue(['hr_payroll_payment_reversals'], $payrollPaymentReversalTable, 'The audited payroll payment reversal table is missing.');
$payrollPaymentReversalForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='hr_payroll_payment_reversals' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(3, $payrollPaymentReversalForeignKeys, 'Payroll payment reversals must enforce payment, journal, and actor foreign keys.');
$sourceEventStatus = $pdo->query("SHOW COLUMNS FROM acc_source_events LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
assertSameValue("enum('pending','posted','cancelled','reversed')", strtolower((string)($sourceEventStatus['Type'] ?? '')), 'Accounting source events must distinguish cancelled and reversed events.');


$attendancePayrollPolicy = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='hr_institution_payroll_attendance_policies'")->fetchColumn();
assertSameValue(1, $attendancePayrollPolicy, 'The institution attendance payroll policy table is missing.');
$attendancePayrollColumns = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='hr_payroll_items' AND column_name IN ('base_deduction_amount','attendance_absent_days','attendance_half_days','attendance_late_days','attendance_excused_days','attendance_absent_factor','attendance_half_day_factor','attendance_late_factor','attendance_excused_factor','attendance_deduction_amount')")->fetchColumn();
assertSameValue(10, $attendancePayrollColumns, 'Payroll attendance deduction snapshot columns are incomplete.');
$attendancePayrollPermission = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='staff.payroll.attendance_policy.manage'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['staff.payroll.attendance_policy.manage'], $attendancePayrollPermission, 'Attendance payroll policy permission is missing.');


$examPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'exams.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['exams.manage', 'exams.marks', 'exams.view'], $examPermissions, 'The examination permission catalogue is incomplete.');
$examTables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('exam_assessments','exam_assessment_subjects','exam_student_results')")->fetchColumn();
assertSameValue(3, $examTables, 'The examination and result tables are incomplete.');
$examResultUnique = (int) $pdo->query("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='exam_student_results' AND index_name='uq_exam_student_result' AND non_unique=0")->fetchColumn();
assertSameValue(1, $examResultUnique, 'A student may only have one result per examination subject.');
$documentPermissionCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM auth_permissions WHERE permission_key IN ('admission.document.view','admission.document.upload','admission.document.verify','admission.document.download')"
)->fetchColumn();
assertSameValue(4, $documentPermissionCount, 'The admission document permission catalogue is incomplete.');


$refundPermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'admission.refund.%' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['admission.refund.approve', 'admission.refund.process', 'admission.refund.request', 'admission.refund.view'],
    $refundPermissions,
    'The admission refund permission catalogue is incomplete.'
);
$refundApprovalColumn = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fin_refunds' AND column_name IN ('approved_by_user_id','decision_notes','updated_at')"
)->fetchColumn();
assertSameValue(3, $refundApprovalColumn, 'Refund approval metadata columns are incomplete.');
$refundHistoryTable = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fin_refund_history'"
)->fetchColumn();
assertSameValue(1, $refundHistoryTable, 'The append-only refund history table is missing.');
$concessionPermissions = $pdo->query(
    "SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'admission.concession.%' ORDER BY permission_key"
)->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(
    ['admission.concession.approve', 'admission.concession.request', 'admission.concession.view'],
    $concessionPermissions,
    'The admission concession permission catalogue is incomplete.'
);
$concessionTables = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('fin_concession_requests','fin_concession_history')"
)->fetchColumn();
assertSameValue(2, $concessionTables, 'The concession request and history tables are incomplete.');


$timetablePermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'timetable.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['timetable.manage', 'timetable.view'], $timetablePermissions, 'The timetable permission catalogue is incomplete.');
$timetableTable = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acad_timetable_entries'")->fetchColumn();
assertSameValue(1, $timetableTable, 'The timetable entry table is missing.');

$portalPermissionCount = (int) $pdo->query("SELECT COUNT(*) FROM auth_permissions WHERE permission_key='portal.links.manage'")->fetchColumn();
assertSameValue(1, $portalPermissionCount, 'The portal link management permission is missing.');
$portalTableCount = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='portal_account_links'")->fetchColumn();
assertSameValue(1, $portalTableCount, 'The portal account link table is missing.');
$portalGuardianForeignKey = (int) $pdo->query("SELECT COUNT(DISTINCT CONSTRAINT_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='portal_account_links' AND CONSTRAINT_NAME='fk_portal_link_guardian' AND REFERENCED_TABLE_NAME='stu_student_guardians'")->fetchColumn();
assertSameValue(1, $portalGuardianForeignKey, 'Portal guardian links must reference an existing student-guardian relationship.');

$pdo->beginTransaction();

try {
    $tenantInsert = $pdo->prepare(
        'INSERT INTO platform_tenants (tenant_code, tenant_name, tenant_slug) VALUES (:code, :name, :slug)'
    );

    $tenantInsert->execute(['code' => 'ci-tenant-a', 'name' => 'CI Tenant A', 'slug' => 'ci-tenant-a']);
    $tenantA = (int) $pdo->lastInsertId();
    $tenantInsert->execute(['code' => 'ci-tenant-b', 'name' => 'CI Tenant B', 'slug' => 'ci-tenant-b']);
    $tenantB = (int) $pdo->lastInsertId();

    $institutionInsert = $pdo->prepare(
        "INSERT INTO org_institutions (tenant_id, institution_code, institution_name, institution_type)
         VALUES (:tenant_id, 'CI-SCHOOL', 'CI School', 'school')"
    );
    $institutionInsert->execute(['tenant_id' => $tenantA]);
    $institutionId = (int) $pdo->lastInsertId();

    $campusInsert = $pdo->prepare(
        'INSERT INTO org_campuses (tenant_id, institution_id, campus_code, campus_name, is_main_campus)
         VALUES (:tenant_id, :institution_id, :campus_code, :campus_name, :is_main)'
    );

    $crossTenantRejected = false;
    try {
        $campusInsert->execute([
            'tenant_id' => $tenantB,
            'institution_id' => $institutionId,
            'campus_code' => 'CROSS-TENANT',
            'campus_name' => 'Invalid Cross Tenant Campus',
            'is_main' => 0,
        ]);
    } catch (PDOException $exception) {
        $crossTenantRejected = ($exception->getCode() === '23000');
    }

    if (!$crossTenantRejected) {
        throw new RuntimeException('Cross-tenant campus-to-institution assignment was not rejected.');
    }

    $campusInsert->execute([
        'tenant_id' => $tenantA,
        'institution_id' => $institutionId,
        'campus_code' => 'MAIN-1',
        'campus_name' => 'Main Campus',
        'is_main' => 1,
    ]);

    $duplicateMainRejected = false;
    try {        $campusInsert->execute([
            'tenant_id' => $tenantA,
            'institution_id' => $institutionId,
            'campus_code' => 'MAIN-2',
            'campus_name' => 'Second Main Campus',
            'is_main' => 1,
        ]);
    } catch (PDOException $exception) {
        $duplicateMainRejected = ($exception->getCode() === '23000');
    }

    if (!$duplicateMainRejected) {
        throw new RuntimeException('The one-main-campus-per-institution constraint was not enforced.');
    }

    $pdo->rollBack();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    throw $exception;
}

printf(
    "MariaDB verification passed: %d tables, %d migrations, en/gu/hi seeds, finance, student and staff attendance, staff holiday calendar, staff leave entitlements, staff payroll, and examination permissions, attendance and examination schemas, student/parent absence requests, central student identity linkage, cross-tenant FK rejection, and main-campus uniqueness.\n",
    $tableCount,
    $migrationCount
);


$canteenTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'can_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
sort($canteenTables, SORT_STRING);
assertSameValue(['can_categories','can_items','can_meal_attendance','can_meal_sessions','can_meal_subscriptions','can_order_lines','can_order_payment_allocations','can_orders'], $canteenTables, 'Canteen and mess tables are incomplete.');
$canteenPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'canteen.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['canteen.attendance.manage','canteen.attendance.view','canteen.catalog.manage','canteen.orders.create','canteen.orders.manage','canteen.refund.approve','canteen.refund.process','canteen.refund.request','canteen.refund.view','canteen.sessions.manage','canteen.subscriptions.manage','canteen.view'], $canteenPermissions, 'Canteen permissions are incomplete.');


$accountingTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_accounts','acc_journal_lines','acc_journals')")->fetchAll(PDO::FETCH_COLUMN);
sort($accountingTables, SORT_STRING);
assertSameValue(['acc_accounts','acc_journal_lines','acc_journals'], $accountingTables, 'Accounting ledger tables are incomplete.');
$cashFlowTable = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acc_cash_flow_classifications'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['acc_cash_flow_classifications'], $cashFlowTable, 'Cash-flow classification table is incomplete.');
$cashFlowForeignKeys = (int) $pdo->query("SELECT COUNT(DISTINCT constraint_name) FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='acc_cash_flow_classifications' AND referenced_table_name IS NOT NULL")->fetchColumn();
assertSameValue(2, $cashFlowForeignKeys, 'Cash-flow classifications must enforce account and actor foreign keys.');
$sourceMappingTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_source_mappings','acc_source_events') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['acc_source_events','acc_source_mappings'], $sourceMappingTables, 'Accounting source integration tables are incomplete.');
$accountingPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key LIKE 'accounting.%' ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['accounting.accounts.manage','accounting.bank_reconciliation.manage','accounting.bank_reconciliation.view','accounting.cash_flow.manage','accounting.journals.create','accounting.journals.post','accounting.journals.reverse','accounting.mappings.manage','accounting.payroll_accrual.manage','accounting.view','accounting.year_end.close'], $accountingPermissions, 'Accounting permissions are incomplete.');

$yearEndTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='acc_year_end_closings'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['acc_year_end_closings'], $yearEndTables, 'Year-end closing table is incomplete.');
$yearEndPermission = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='accounting.year_end.close'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['accounting.year_end.close'], $yearEndPermission, 'Year-end closing permission is incomplete.');

$payrollAccrualTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_payroll_accrual_mappings','acc_payroll_accruals')")->fetchAll(PDO::FETCH_COLUMN);
sort($payrollAccrualTables, SORT_STRING);
assertSameValue(['acc_payroll_accrual_mappings','acc_payroll_accruals'], $payrollAccrualTables, 'Payroll accrual accounting tables are incomplete.');
$payrollAccrualPermission = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key='accounting.payroll_accrual.manage'")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['accounting.payroll_accrual.manage'], $payrollAccrualPermission, 'Payroll accrual account mapping permission is incomplete.');
$bankReconciliationTables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('acc_bank_reconciliations','acc_bank_statement_lines','acc_bank_matches','acc_bank_match_allocations') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['acc_bank_matches','acc_bank_match_allocations','acc_bank_reconciliations','acc_bank_statement_lines'], $bankReconciliationTables, 'Bank reconciliation tables are incomplete.');
$bankAllocationStatus = $pdo->query("SHOW COLUMNS FROM acc_bank_statement_lines LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
assertSameValue("enum('unmatched','partially_matched','matched')", strtolower((string)($bankAllocationStatus['Type'] ?? '')), 'Bank statement partial allocation status is missing.');
$bankReconciliationPermissions = $pdo->query("SELECT permission_key FROM auth_permissions WHERE permission_key IN ('accounting.bank_reconciliation.view','accounting.bank_reconciliation.manage') ORDER BY permission_key")->fetchAll(PDO::FETCH_COLUMN);
assertSameValue(['accounting.bank_reconciliation.manage','accounting.bank_reconciliation.view'], $bankReconciliationPermissions, 'Bank reconciliation permissions are incomplete.');
