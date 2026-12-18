# Database migrations

## Requirements and safety

- MariaDB 10.11+ with InnoDB.
- A fresh, disposable development database using `utf8mb4` / `utf8mb4_unicode_ci`.
- A database user allowed to create tables, indexes, constraints, and seed rows.
- Import migrations in numeric order. GitHub Actions verifies the complete sequence against a fresh MariaDB 10.11 database; this does not authorize production deployment.
- Do not run migrations from a normal public web request.
- Do not import these draft migrations into production. Production migration execution requires explicit deployment authorization and a verified backup.

MariaDB DDL statements cause implicit commits; the migrations are not wrapped in a transaction. If an import fails partway through, inspect the tables already created before retrying. Do not blindly rerun CREATE TABLE statements against a partially migrated database.

## Migration sequence

| File | Tables | Purpose | Status |
|---|---:|---|---|
| `000_create_migration_registry.sql` | 1 | Database-wide migration registry bootstrap | Draft; not MariaDB-tested |
| `001_create_platform_organization_auth.sql` | 11 | Tenant, institution, campus, users, roles, permissions, memberships, campus access, role assignments | Draft; not MariaDB-tested |
| `002_platform_tenant_settings_and_auth_security.sql` | 13 | SaaS domains/plans/modules/subscriptions/licenses, branding/settings, sessions, login attempts, password resets | Draft; not MariaDB-tested |
| `003_academic_foundation.sql` | 13 | Academic years/terms, levels, departments, programs, classes, mediums, streams, subjects, sections, offerings | Draft; not MariaDB-tested |
| `004_student_identity_and_enrollment.sql` | 11 | Student identity, profiles, addresses, guardians, documents, enrollments/history, custom fields | Draft; not MariaDB-tested |
| `005_admission_management.sql` | 22 | Inquiry-to-enrollment workflow, contacts, prospective students, assignments, applications, documents, checks, assessments, approvals, waiting list | Draft; not MariaDB-tested |
| `006_fees_and_financial_transactions.sql` | 12 | Fee structures/demands, payments, allocations, receipts, refunds, concessions | Draft; not MariaDB-tested |
| `007_system_infrastructure.sql` | 12 | Settings, numbering, languages/translations, file registry, notifications, audit, API tokens, webhooks, backup and cron logs | CI-verified; not production-deployed |
| `008_admin_academic_permissions.sql` | 0 | Institution academic setup permission catalogue and administrator grants | CI-verified; not production-deployed |
| `009_admission_application_permissions.sql` | 0 | Application creation, editing, assessment, and approval permissions for existing administrator roles | CI-verified; not production-deployed |
| `010_admission_document_permissions.sql` | 0 | Private admission document view, upload, verification, and download permissions | CI-verified; not production-deployed |
| `011_admission_finance_and_enrollment.sql` | 0 | Link prospective students to central student identity; add admission fee, payment, and enrollment permissions | CI-verified; not production-deployed |
| `012_admission_refund_workflow.sql` | 1 | Admission refund requests, approval, processing history | CI-verified; not production-deployed |
| `013_admission_concession_approval.sql` | 2 | Concession requests and auditable approval decisions | CI-verified; not production-deployed |
| `014_admission_recurring_installments.sql` | 1 | Recurring fee installment schedule | CI-verified; not production-deployed |
| `015_student_records_permissions.sql` | 0 | Student record view/edit/status permissions | CI-verified; not production-deployed |
| `016_student_attendance.sql` | 2 | Attendance sessions and student attendance records | CI-verified; not production-deployed |
| `017_examinations_and_results.sql` | 3 | Examination schedules, subject marks, and student results | CI-verified; not production-deployed |
| `018_timetable_management.sql` | 1 | Weekly offering/subject timetable slots and timetable permissions | CI-verified; not production-deployed |
| `019_student_parent_portal.sql` | 1 | Explicit student/guardian account links and portal permissions | CI-verified; not production-deployed |
| `020_student_fee_management.sql` | 0 | Student fee demand and collection permissions for enrolled learners | CI-verified; not production-deployed |
| `021_staff_directory.sql` | 1 | Institution-scoped staff directory, employment status, and HR permissions | CI-verified; not production-deployed |
| `022_staff_attendance.sql` | 2 | Institution-scoped daily staff attendance, check-in/out times, finalization, and HR permissions | CI-verified; not production-deployed |
| `023_staff_leave_management.sql` | 2 | Institution leave categories, staff leave requests, approval decisions, cancellation, and HR permissions | CI-verified; not production-deployed |
| `024_staff_holiday_calendar.sql` | 1 | Institution-scoped public, institutional, and optional holiday calendar with HR permissions | CI-verified; not production-deployed |
| `025_staff_leave_entitlements.sql` | 1 | Annual institution-scoped paid-leave entitlements for staff, with balance-management permissions | CI-verified; not production-deployed |
| `026_staff_payroll.sql` | 3 | Effective-dated staff salary assignments, monthly payroll runs, immutable payroll item snapshots, and payroll permissions | CI-verified; not production-deployed |
| `027_staff_payroll_payments.sql` | 1 | Append-only manual payment ledger for finalized staff payroll, unique institution payment references, and payment-recording permission | CI-verified; not production-deployed |
| `028_staff_attendance_payroll_deductions.sql` | 1 | Institution-configurable finalized-attendance deduction factors and immutable payroll item attendance snapshots | CI-verified; not production-deployed |
| `029_library_catalogue_circulation.sql` | 3 | Institution-scoped library catalogue, physical copies, student circulation, and permissions | CI-verified; not production-deployed |
| `030_transport_management_foundation.sql` | 5 | Institution transport settings, vehicles, drivers, routes, ordered stops, and permissions | CI-verified; not production-deployed |
| `031_student_transport_allocations.sql` | 2 | Active-enrolment student route/stop allocations, optional vehicle/driver assignment, allocation history, and permissions | CI-verified; not production-deployed |
| `032_transport_fees_and_collections.sql` | 3 | Institution transport fee plans, student allocation billing demands, shared-payment allocations, receipts, and permissions | CI-verified; not production-deployed |
| `033_vehicle_maintenance_and_compliance.sql` | 2 | Vehicle maintenance history/schedules, vehicle and driver compliance registers, expiry monitoring, and permissions | CI-verified; not production-deployed |
| `034_transport_registers_and_reports.sql` | 0 | Institution-scoped transport register/report view and CSV export permissions | CI-verified; not production-deployed |
| `035_inventory_management.sql` | 8 | Institution-scoped suppliers, categories, items, locations, purchase requests/orders, and immutable stock transaction registers with permissions | CI-verified; not production-deployed |
| `036_hostel_management.sql` | 7 | Institution-scoped hostel buildings, rooms, beds, student stays/transfers, fee plans, demands, and shared-payment allocations | CI-verified; not production-deployed |
| `037_hostel_visitor_management.sql` | 1 | Institution-scoped hostel visitor registration, warden approval, gate check-in/check-out, and visitor permissions | CI-verified; not production-deployed |
| `038_canteen_mess_management.sql` | 5 | Canteen and mess catalogue, service sessions, student orders, collection records, and permissions | CI-verified; not production-deployed |
| `039_accounting_ledger_foundation.sql` | 3 | Institution chart of accounts, double-entry journals, and journal lines | CI-verified; not production-deployed |
| `040_accounting_source_integration.sql` | 2 | Institution source-to-account mappings and idempotent operational accounting events | CI-verified; not production-deployed |
| `041_bank_reconciliation.sql` | 3 | Institution bank reconciliation periods, statement lines, and ledger match groups | CI-verified; not production-deployed |
| `042_bank_reconciliation_allocations.sql` | 1 | Partial and split bank reconciliation allocations with exact-cent matching | CI-verified; not production-deployed |
| `043_payroll_accrual_accounting.sql` | 2 | Institution payroll accrual account mappings, immutable accrual records, and deactivation of legacy payroll-payment mappings that would expense salary twice; historical runs and already-posted payment journals are not backfilled or rewritten | CI-verified; not production-deployed |
| `044_accounting_year_end_closing.sql` | 1 | Institution-scoped immutable year-end close records, retained-earnings transfer permission, and completed-period ledger safeguards | CI-verified; not production-deployed |
| `045_canteen_order_payment_settlement.sql` | 1 | Institution-scoped partial/full canteen order payment allocations and receivable settlement | CI-verified; not production-deployed |
| `046_inventory_supplier_payment_settlement.sql` | 1 | Institution-scoped partial/full supplier disbursements against received inventory liabilities | CI-verified; not production-deployed |
| `047_inventory_supplier_invoice_register.sql` | 1 | Institution-scoped supplier invoice register with duplicate-number protection and cumulative received-value matching | CI-verified; not production-deployed |
| `048_inventory_supplier_invoice_gst_details.sql` | 0 | Supplier GSTIN, place of supply, taxable value, CGST, SGST/UTGST, IGST, and exact invoice-total validation | CI-verified; not production-deployed |
| `049_inventory_supplier_invoice_input_gst_credit.sql` | 0 | Pending/eligible/ineligible input GST credit classification and exact eligible amount limits | CI-verified; not production-deployed |
| `050_student_certificate_register.sql` | 1 | Institution-scoped, append-only student certificate register and issue/view permissions | CI-verified; not production-deployed |
| `051_canteen_meal_subscriptions_attendance.sql` | 2 | Student meal subscriptions, breakfast/lunch/dinner session slots, auditable attendance, and subscription/attendance permissions | CI-verified; not production-deployed |
| `052_announcements_and_in_app_notifications.sql` | 1 | Institution announcements, recipient-linked in-app notifications, delivery/read tracking, and announcement permissions | CI-verified; not production-deployed |
| \`053_external_notification_delivery.sql\` | 2 | Encrypted external email/SMS/WhatsApp delivery outbox, channel preferences, retry tracking, and provider message references | CI-verified; not production-deployed |
| \`054_inventory_supplier_invoice_payment_allocations.sql\` | 1 | Partial and split supplier-payment allocations against invoice balances | CI-verified; not production-deployed |
| \`055_accounting_cash_flow_classifications.sql\` | 1 | Institution-scoped cash-flow classifications for ledger accounts and cash-flow statement reporting | CI-verified; not production-deployed |
| \`056_audited_payroll_payment_reversals.sql\` | 1 | Append-only payroll payment reversal records and dedicated reversal permissions | CI-verified; not production-deployed |
| \`057_payroll_reversal_source_event_state.sql\` | 0 | Distinguish cancelled and reversed accounting source events to prevent reposting reversed payroll payments | CI-verified; not production-deployed |
| \`058_student_certificate_revocation_permission.sql\` | 0 | Dedicated audited student certificate revocation permission and workflow | CI-verified; not production-deployed |
| \`059_canteen_refunds_and_reconciliation.sql\` | 0 | Audited canteen refund requests, approval, processing, accounting events, and net settlement reporting | CI-verified; not production-deployed |
| \`060_hostel_resident_outpasses.sql\` | 1 | Resident outpass requests, warden approval/rejection, and audited gate departure/return records | CI-verified; not production-deployed |
| `061_hostel_incident_register.sql` | 1 | Institution-scoped resident safety incidents, severity tracking, warden investigation, resolution and closure audit records | CI-verified; not production-deployed |
| `062_hostel_roll_call_and_curfew.sql` | 2 | Institution-scoped resident roll-call sessions, curfew checks, resident attendance outcomes and closure audit | CI-verified; not production-deployed |
| `063_hostel_maintenance_register.sql` | 1 | Institution-scoped room/bed repair requests, priority queue, work status, resolution and closure audit | CI-verified; not production-deployed |
| `064_hostel_room_inspections.sql` | 2 | Institution-scoped room/bed inspections, standard condition and safety checklists, immutable completion history and audit trail | CI-verified; not production-deployed |
| `065_hostel_inspection_maintenance_links.sql` | 1 | Idempotent linkage from failed inspection checklist items to tenant-scoped repair work orders, with actor audit references | CI-verified; not production-deployed |
| `066_gst_return_workpapers.sql` | 2 | Institution-scoped GSTR-1/GSTR-3B monthly workpapers, outward supply tax summaries, review and filing acknowledgement metadata, and permission grants | CI-verified; not production-deployed |
| `067_tds_deductions_challans_returns.sql` | 4 | Institution-scoped salary TDS deductions, challans, allocations and quarterly return workpapers | CI-verified; not production-deployed |
| `068_pf_contributions_challans_ecr.sql` | 4 | Institution-scoped PF member contributions, EPFO challan allocations and monthly ECR filing workpapers | CI-verified; not production-deployed |
| **Total** | **200** | Initial platform, academic, student, admission, finance, HR, library, transport, inventory, hostel, canteen, accounting, certificate, communications, refund, and operational workflows | **CI-verified; not production-deployed** | Initial foundation plus admissions, student records, attendance, examinations, timetable, student fees, staff directory, staff attendance, staff leave, holiday calendar, leave entitlements, payroll, payroll payment records, attendance-based payroll deductions, library circulation, transport management, inventory purchasing, supplier invoices and settlement, hostel facilities, student stays, hostel billing, announcements and in-app notifications, canteen order settlement, payroll accrual accounting, and year-end closing | **CI-verified; not production-deployed** |

## Import procedure

For each migration, select the same disposable database in phpMyAdmin, open **Import**, select the SQL file, and execute it. Import in this order:

1. `000_create_migration_registry.sql`
2. `001_create_platform_organization_auth.sql`
3. `002_platform_tenant_settings_and_auth_security.sql`
4. `003_academic_foundation.sql`
5. `004_student_identity_and_enrollment.sql`
6. `005_admission_management.sql`
7. `006_fees_and_financial_transactions.sql`
8. `007_system_infrastructure.sql`
9. `008_admin_academic_permissions.sql`
10. `009_admission_application_permissions.sql`
11. `010_admission_document_permissions.sql`
12. `011_admission_finance_and_enrollment.sql`

After each import, use the phpMyAdmin **Structure** tab or `SHOW TABLES LIKE 'prefix_%'` to inspect the created tables. Use `DESCRIBE table_name` to inspect columns. Do not rely on `SHOW CREATE TABLE`.

## Migration-specific checks

### 000 — Migration registry bootstrap

- Confirm `sys_migrations` exists before tenant schema is applied.
- Confirm the migration runner records file name, checksum, batch, and execution duration.

### 001 — Tenant, organization, and authorization

- Confirm 11 tables exist.
- Inspect `platform_tenants`, `org_institutions`, `org_campuses`, `auth_users`, `auth_roles`, and `auth_user_institutions`.
- Verify permission seed rows.
- Test cross-tenant role and campus assignment rejection.
- Test one main campus per institution and one primary institution membership per user.

### 002 — SaaS, branding, and authentication security

- Confirm 13 tables exist.
- Inspect `platform_subscriptions`, `platform_licenses`, `org_institution_branding`, and `auth_user_sessions`.
- Verify module catalogue seed rows.
- Test tenant-safe license/subscription references and institution-safe settings/branding references.
- Verify session and password-reset values are token hashes. Verify license expiry never deletes tenant data.

### 003 — Academic foundation

- Confirm 13 `acad_` tables exist.
- Inspect `acad_academic_years`, `acad_programs`, `acad_classes`, and `acad_academic_offerings`.
- Test cross-institution foreign-key rejection.
- Test that an offering has exactly one target: a class or a program.
- Configure Nursery, LKG, UKG, Standards 1–12, college programs, mediums, streams, subjects, semesters, batches, and divisions as institution data.

### 004 — Student identity and enrollment

- Confirm 11 `stu_` tables exist.
- Inspect `stu_students`, `stu_student_guardians`, `stu_student_enrollments`, and `stu_student_custom_field_values`.
- Test cross-tenant guardian links and cross-institution offering references.
- Test that a student cannot have two active enrollments in the same institution and academic year.
- Confirm historical enrollments across different institutions in one tenant remain possible.

### 005 — Admission management

- Confirm 22 `adm_` tables exist.
- Inspect `adm_inquiries`, `adm_inquiry_students`, `adm_applications`, `adm_approvals`, and `adm_enrollment_links`.
- Configure inquiry sources, workflow stages, business statuses, and document types per institution.
- Seed the requested business statuses: New, Contact Pending, Contacted, Interested, Follow-up Required, Visit Scheduled, Visit Completed, Application Pending, Application Submitted, Under Review, Approved, Fee Pending, Confirmed, Enrolled, Not Interested, Lost, and On Hold.
- Test multiple prospective students/contacts per inquiry, one current counsellor, independent stage/status history, reapplication in a later academic year, and application-to-student-to-enrollment identity consistency.

### 006 — Fees and financial transactions

- Confirm 12 `fin_` tables exist.
- Inspect `fin_fee_demands`, `fin_payments`, `fin_payment_allocations`, `fin_receipts`, and `fin_refunds`.
- Configure fee categories and payment methods per institution.
- Test that each demand targets exactly one application or enrollment.
- Application integration tests must verify payment allocation totals, duplicate external reference rejection, receipt issuance, and enrollment gating within transactions. Online gateway idempotency, refund ceilings, and concession approval remain follow-up work. Payment gateway connectivity is not included in this SQL migration.

### 011 — Admission finance and enrollment

- Confirm `adm_inquiry_students.student_id` links prospective records to the tenant's central `stu_students` identity with a tenant-scoped foreign key.
- Confirm the five admission finance/enrollment permissions are active and granted to existing system tenant/institution administrator roles.
- Configure institution fee categories, academic offering fee structures, and payment methods.
- Verify only active fee structures matching the application target and academic year can create a demand.
- Verify demand line items snapshot mandatory structure items and amounts; optional items are not automatically charged.
- Verify posted payment allocations cannot exceed the outstanding demand, partial payments keep the demand open, and full payment changes it to paid.
- Verify each posted manual payment issues exactly one receipt, requires a unique bank/UPI/card/cheque/cash-voucher reference, and rejects duplicate external references.
- Verify enrollment requires an approved application and posted payments covering the full admission demand; student identity, guardian link, enrollment, history, application status, and inquiry business milestone are committed together.
- Online payment gateways, refund processing UI, concession approvals, and PDF receipt generation are not included in this milestone.

### 007 — System infrastructure

- Confirm 12 `sys_` tables exist in addition to the migration registry created by 000.
- Inspect `sys_number_sequences`, `sys_translations`, `sys_file_registry`, `sys_audit_logs`, and `sys_api_tokens`.
- Verify language seeds for English (`en`), Gujarati (`gu`), and Hindi (`hi`).
- Test tenant-scoped API tokens, notification templates, and file metadata.
- Verify documents, backups, generated files, application source, and environment files are outside the public web root.

## Service-layer responsibilities

Database constraints do not replace application security and transaction logic. The application must enforce tenant/institution authorization, active membership and campus access, role and module entitlements, atomic numbering, session rotation, login rate limiting, CSRF/XSS protections, private file access, append-only audit logging, payment allocation/refund integrity, webhook idempotency, and backup restoration.

Sensitive settings and webhook payloads must be encrypted where appropriate. Token values are generated securely, displayed only when issued, and stored only as hashes. File type and size are validated at upload. Admission files stay quarantined until ClamAV marks them clean; the CLI scanner is `scripts/scan_admission_documents.php`.

### 009 — Admission application permissions

- Confirm the three application workflow permissions are active.
- Confirm existing system tenant/institution administrators receive the new application workflow permissions.
- Verify application workflow routes still require the admissions module entitlement and institution-scoped permissions.

### 010 — Admission document permissions

- Confirm the four document workflow permissions are active and granted to existing system tenant/institution administrators.
- Confirm private uploads are written outside `public/` and only PDF, JPEG, PNG, and WEBP are accepted (10 MB maximum).
- Configure ClamAV and schedule `php scripts/scan_admission_documents.php`; verify only clean files can be downloaded or manually verified.
- Test cross-tenant and cross-institution document access denial, CSRF rejection, resubmission replacement, and audit logging.

## Verification status

The current sequence is executed by CI against a fresh MariaDB 10.11 service, with migration registry, schema/seed, installer, and tenant-isolation checks. This is not a production deployment test. Before release, record the customer environment's exact MariaDB version, backup, import output, private-storage permissions, ClamAV operation, and negative access-test results.

 
### 012 — Admission refund workflow

- Confirm refund requests are allowed only for posted payments and cannot exceed the remaining refundable amount (including pending and approved requests).
- Confirm only authorized approvers can approve or reject requests, and only approved refunds can be marked processed.
- Verify the original payment remains posted; refund events are appended to `fin_refund_history` with actor, status transition, comments, and external refund reference.
- Test tenant/institution isolation, CSRF rejection, concurrent requests against one payment, duplicate processing, and over-refund rejection.
- A processed status records an externally completed refund; the application does not initiate bank, UPI, card, or payment-gateway transfers.


### 019 — Student and parent portal

- Link only existing active institution accounts to an actively enrolled student or an explicitly related guardian.
- Verify the portal account mapping is tenant/institution scoped and guardian links reference the exact student-guardian relationship.
- Confirm portal pages expose only linked students, finalized attendance, active timetable slots, and published examination results.
- Test link creation/revocation, CSRF rejection, inactive account/enrollment rejection, and cross-institution isolation.


### 020 — Student fee management

- Confirm student fee view, demand, and collection permissions are active and granted to institution administrators.
- Verify fee demands target active enrollments and only use active structures matching the enrollment's academic year and offering.
- Verify mandatory fee items are snapshotted into each demand and duplicate structure demands are rejected.
- Verify posted payments cannot exceed outstanding balances, external references are unique, allocations and receipts are created atomically, and demand status tracks partial/full payment.
- Test CSRF rejection, tenant/institution isolation, duplicate references, and concurrent collection attempts.


### 021 — Staff directory

- Verify each staff member belongs to exactly one tenant and institution and has a unique institution employee number.
- Verify optional department and linked user references remain within the same institution/tenant.
- Verify active departments only can be assigned through the staff workflow.
- Verify employment type, status, hire date, and exit date constraints; exit dates cannot precede hire dates.
- Confirm view/create/edit permissions are granted to existing system tenant/institution administrators and remain subject to the HR module entitlement.
- Test tenant/institution isolation, duplicate employee numbers, invalid department references, CSRF rejection, and status transitions.
- This milestone is a staff directory and basic employment lifecycle only; payroll, leave, staff attendance, and statutory calculations are not included.


### 022 — Staff attendance

- Confirm daily attendance sessions are unique per institution and date.
- Verify attendance records reference staff members in the same tenant and institution.
- Verify each staff member can have only one record per session.
- Verify statuses are limited to present, absent, late, half-day, and excused; check-out cannot precede check-in.
- Confirm view, mark, and finalize permissions are granted to system tenant/institution administrators under the HR entitlement.
- Test CSRF rejection, institution isolation, exact active-staff roster validation, duplicate submissions, and finalized-session immutability.
- Attendance does not automatically create or approve leave, payroll, overtime, or statutory calculations.


### 023 — Staff leave management

- Confirm leave categories are unique by code within each institution and are tenant/institution scoped.
- Verify leave requests reference staff members and leave categories in the same institution.
- Verify end dates cannot precede start dates and half-day requests are restricted to one date.
- Confirm pending requests that overlap existing pending or approved requests for the same staff member are rejected.
- Confirm request, approval/rejection, and cancellation actions are recorded in the audit log.
- Verify view, create, category management, decision, and cancellation permissions are granted to system tenant/institution administrators under the HR entitlement.
- Leave duration is a calendar-day display only; weekends/holidays, entitlement accrual, carry-forward, payroll deductions, and attendance synchronization are not calculated in this milestone.


### 024 — Staff holiday calendar

- Confirm holiday dates are unique within each tenant and institution.
- Verify holiday records are institution-scoped and created by an existing tenant user.
- Confirm view/manage permissions are granted to system tenant/institution administrators under the HR entitlement.
- Test create, deactivate, and reactivate actions, CSRF rejection, duplicate dates, and cross-institution isolation.
- Active public and institutional holidays are excluded from displayed staff leave duration; optional holidays remain informational. Weekends, leave entitlement balances, accrual, and payroll are not calculated.


### 025 — Staff leave entitlements

- Confirm each staff member has at most one entitlement per paid leave category and calendar year within an institution.
- Verify non-negative decimal entitlements and tenant/institution composite foreign keys.
- Confirm balance view/manage permissions and administrator grants.
- Test entitlement create/update, approved leave balance calculation, holiday exclusion, insufficient-balance rejection, unpaid leave behavior, and cross-institution isolation.
- Entitlements are manually assigned. No automatic accrual, carry-forward, encashment, payroll integration, or retroactive adjustment ledger is included.


### 027 — Staff payroll payment register

- Verify payments can only be recorded against payroll items from finalized runs.
- Verify each payment reference is unique within its tenant and institution.
- Verify payment amounts are positive and cumulative payments cannot exceed the item's net payable amount.
- Confirm the payment ledger is append-only in the application; no edit, delete, or reversal UI is provided.
- Confirm `staff.payroll.pay` is granted to system tenant/institution administrators and remains subject to the HR module entitlement.
- Test CSRF rejection, cross-institution isolation, duplicate references, concurrent payment attempts, partial payments, and overpayment rejection.
- Payment records document externally completed payments only. No bank, UPI, cheque, or cash transfer is initiated by this application.


### Phase 3Z — Staff self-service portal (application routes)

- Uses existing institution-scoped `hr_staff_members.user_id` links; no automatic account creation or email matching.
- Only active/on-leave staff profiles explicitly linked to the authenticated user can access their own portal.
- Profile, attendance, leave, payroll, and payment reads are constrained by tenant, institution, and linked staff ID.
- Only finalized attendance and finalized payroll runs are visible; payslip IDs cannot expose another employee's records.
- Leave requests require CSRF, active institution leave types, reject overlapping pending/approved requests, and are inserted transactionally after locking the linked staff row.
- Paid-leave balances subtract approved leave and active public/institutional holidays; weekends remain counted and optional holidays are not deducted.
- The portal does not create accounts, edit HR-controlled profile fields, approve leave, modify payroll, or initiate payments.


### 028 — Attendance-based payroll deductions

- Confirm the institution policy is unique by tenant/institution and all four deduction factors are constrained to 0–1.
- Verify only finalized daily staff attendance sessions contribute to a new payroll run; draft sessions and missing registers are ignored.
- Verify attendance dates are limited to each employee's eligible employment and salary-assignment days inside the payroll month.
- Verify absent, half-day, late, and excused counts and the exact policy factors are snapshotted on each payroll item.
- Verify attendance deductions are calculated against prorated monthly gross using integer minor currency units, added to existing salary deductions, and capped so net pay cannot become negative.
- Verify changing policy or attendance after a payroll run is created never changes existing payroll item snapshots.
- Test policy permission, CSRF rejection, tenant/institution isolation, factor validation, missing finalized attendance, partial employment periods, and finalized payroll immutability.
- This milestone does not infer attendance from check-in times, create absences for missing registers, change leave approvals, or implement tax/statutory/overtime calculations.


### 029 — Library catalogue and student circulation

- Confirm books, physical copies, and loans are institution-scoped with tenant/institution composite foreign keys.
- Verify ISBN and accession number uniqueness within an institution.
- Verify one physical copy cannot have more than one active loan, including concurrent issue attempts.
- Confirm only active student enrollments in the selected institution can borrow books.
- Confirm issue and return operations lock records, update loan and copy state transactionally, and write audit events.
- Confirm catalogue and circulation permissions are separate and administrator grants are provisioned.
- Due dates must be valid ISO dates, cannot precede issue date, and cannot exceed 365 days.
- This milestone covers student circulation only. Staff borrowing, reservations, fines, barcode scanning, acquisition, and inter-library transfers are not included.


### 030 — Transport management foundation

- Confirm transport settings, vehicles, drivers, routes, and route stops are institution-scoped with tenant/institution composite foreign keys.
- Verify vehicle registration numbers, driver licence numbers, route codes, and stop sequence numbers are unique within an institution.
- Verify optional driver-to-staff links cannot cross tenant or institution boundaries.
- Verify seating capacity and stop sequence checks, route stop ordering, and vehicle/driver/route status values.
- Confirm transport settings and each transport capability have separate permissions, with administrator grants provisioned.
- Confirm vehicle, driver, route, stop, status, and settings mutations are CSRF-protected and audit logged by the application.
- Student allocations, route assignments to students, transport fees, vehicle maintenance workflows, and transport reporting are deferred to later phases.


### 032 — Transport fees and collections

- Verify institution-scoped fee plans, supported billing cycles, positive amounts, and effective date ranges.
- Verify each demand references an active student transport allocation and an institution-scoped fee plan, snapshots its amount/currency, and is unique for the allocation, plan, and billing period.
- Verify monthly and annual demands cover complete calendar periods; term demands use explicit dates; one-time demands use one date.
- Verify payment allocations reference both the shared institution-scoped `fin_payments` record and the transport demand, and only posted payments reduce balances.
- Verify collections create one shared financial receipt per payment, prevent overpayment, support partial payment, and record audit events in the same transaction.
- Verify transport fee permissions are granted to existing tenant/institution administrator roles. No payment gateway integration or production data changes are included.
### 031 — Student transport allocations

- Confirm allocations reference an active student enrolment in the same tenant and institution.
- Confirm the selected route stop belongs to the selected route and institution; optional vehicle and driver links are also institution-scoped.
- Verify one active allocation per enrolment, valid effective dates, and supported trip/status values.
- Confirm create and status changes are CSRF-protected, transactional, audited, and recorded in append-only allocation history.
- Suspended and ended allocations remain in history; ended allocations cannot be reactivated. Transport billing is deferred to Phase 4C.


### 033 — Vehicle maintenance and compliance

- Confirm maintenance records reference vehicles in the same tenant and institution; validate service type, lifecycle state, odometer, cost, and scheduled/completion/next-service dates.
- Verify completed and cancelled work cannot be reopened through the maintenance status workflow.
- Confirm compliance records reference exactly one institution-scoped vehicle or driver and that issue/expiry dates are valid.
- Verify uploaded compliance files are private, MIME-inspected, size-limited, checksum-recorded, registered as pending scan, and downloadable only after the shared file registry marks them clean.
- Verify compliance expiry states distinguish expired, expiring within 30 days, valid, and no-expiry records; revoked documents cannot be downloaded.
- Confirm maintenance and compliance permissions are separate, administrator grants are provisioned, and mutations are CSRF-protected and audit logged.
- No external government portal verification, automatic renewals, workshop/vendor payments, or production data changes are included.

### 034 — Transport registers and reports

- Verify seven institution-scoped registers: fleet, drivers, routes/stops, student allocations, fee demands/collections/receipts, maintenance, and vehicle/driver compliance.
- Confirm optional date filters are validated and applied only to the selected register's relevant date field.
- Confirm CSV export uses the same report query, is separately permission-gated, and neutralizes spreadsheet formula-leading values.
- Confirm report queries bind both tenant and institution IDs; users cannot select another institution's data by changing report filters.
- Confirm administrator view/export grants are installed. This migration adds permissions only and does not create tables.
- Reports are read-only snapshots limited to 1,000 rows per request; advanced analytics, scheduled exports, and PDF reports are future work.


### 035 — Inventory management

- Verify the eight institution-scoped inventory tables and all nine inventory permissions.
- Confirm supplier/category/item/location codes are unique within the institution and all foreign keys preserve tenant and institution boundaries.
- Confirm purchase requests require at least one active item, support up to eight lines, and progress through explicit approval before receiving.
- Confirm partial receipts cannot exceed outstanding ordered quantities; receipt movements and received quantities commit in one transaction.
- Confirm stock is derived from posted append-only transaction lines (receipts and returns add; issues and outbound adjustments subtract).
- Confirm issue and outbound adjustment cannot make a location balance negative; return quantities cannot exceed the unreturned quantity of an original issue line.
- Confirm administrator view/manage/approve/adjust/issue/return grants and audit events are present.
- Opening stock can be recorded once per item/location before the first movement; inter-location transfers, supplier invoices/payables, valuation methods, and accounting integration remain future work.


### 036 — Hostel management

- Verify seven institution-scoped tables for buildings, rooms, beds, student allocations, fee plans, fee demands, and shared-payment allocations.
- Confirm composite foreign keys prevent cross-tenant/institution building, room, bed, enrollment, fee, and payment references.
- Confirm generated unique active-bed and active-student keys prevent double booking, including concurrent allocation attempts.
- Confirm building gender policies are enforced against the enrolled student's recorded gender; unknown/undisclosed gender is only accepted in an unrestricted building.
- Confirm reservation, check-in, check-out, cancellation, and bed transfer transitions are explicit and audited.
- Confirm transfers close the prior stay and create the destination stay in one transaction.
- Confirm fee demands are unique per allocation/plan/period and collections use shared posted finance payments and receipts; overpayments are rejected.
- Confirm seven hostel permissions are provisioned to active tenant and institution administrator roles.
- No room/bed bulk import, warden duty rosters, mess billing, or production data changes are included.


### 037 — Hostel visitor management

- Verify visitor requests are linked to an active resident stay within the same tenant and institution.
- Confirm visitor identity/contact details, relationship, purpose, and expected visit window are validated.
- Confirm only pending requests can be approved or rejected by users with the dedicated warden approval permission.
- Confirm gate check-in requires approval, check-out requires a prior check-in, and each decision/gate action is transactionally audited.
- Confirm visitor view, create, approve, and gate permissions are separately provisioned to administrator roles.
- No identity-document storage, visitor self-service links, notifications, or production data changes are included.


### 039 — Accounting ledger foundation

- Confirm the chart of accounts, journal headers, and journal lines are institution-scoped with tenant/institution composite foreign keys.
- Verify account codes are unique within an institution and account types are limited to asset, liability, equity, income, and expense.
- Verify each draft journal has at least two lines, each line has exactly one positive debit or credit, and total debits equal total credits to the cent.
- Confirm only active accounts in the selected institution can be used in a journal.
- Confirm only draft journals can be posted; posted journals cannot be edited or deleted.
- Confirm reversals create a new posted voucher with debit/credit sides swapped and retain the original journal as reversed.
- Verify the trial balance includes posted journals and posted reversal vouchers, and that total debits equal total credits.
- Confirm separate view, account management, journal creation, posting, and reversal permissions with administrator grants.
- Test CSRF rejection, institution isolation, duplicate account codes, unbalanced journals, invalid status transitions, and audit events.
- Bank reconciliation, payment allocation automation, financial statements, tax/statutory reporting, and production data changes are not included in this foundation.


### 039 — Accounting ledger foundation

- Three institution-scoped tables: chart of accounts, journal headers, and journal lines.
- Double-entry validation requires at least two lines, one positive debit or credit per line, and equal totals to the cent.
- Draft journals can be posted once; posted vouchers are immutable. Reversals create a separate posted voucher with debit and credit sides swapped.
- Trial balance and recent ledger activity use posted entries; reversal vouchers offset the original posted amounts.
- Five accounting permissions are separately provisioned to system tenant and institution administrator roles.
- Bank reconciliation, financial statements, statutory reporting, and live payment automation are not included in this foundation.

### 040 — Accounting source integration

- Adds institution-scoped mappings from student/admission fee collections, transport collections, payroll payments, and processed fee refunds to debit and credit ledger accounts.
- Adds an idempotent source-event queue. Operational transactions create a pending source event in the same database transaction; when a valid mapping exists, the event becomes a posted double-entry journal.
- Only transactions recorded after this migration are queued; historical payments and refunds are not automatically backfilled.
- Mapping validation enforces asset/income accounts for collections, expense/asset accounts for payroll payments, and income-or-expense/asset accounts for refunds.
- Mapping changes automatically post eligible pending INR events. Non-INR events remain pending because the current general ledger is single-currency.
- Source references are unique per institution and source type, preventing duplicate journal creation. Manual journals remain unaffected.
- Broader source coverage (hostel, canteen, inventory purchases), payroll statutory deduction categories, and year-end closing workflows remain subsequent work.

### Financial statements (application reporting)

The general ledger presents an institution-scoped income statement for a selected date range and a balance sheet as at the selected end date. Reports include posted journals and account for reversals on their effective journal dates, so a later reversal does not rewrite an earlier as-at report. Current/prior-period income and expenses are displayed as accumulated earnings until an explicit year-end closing workflow is introduced. The balance sheet displays a reconciliation difference for review. These reports require the institution's ledger to be complete and correctly mapped; they are not tax/statutory filings.

### 041 — Bank reconciliation

- Adds institution-scoped bank reconciliation periods tied to active asset ledger accounts, statement lines, and unique statement-to-ledger matches.
- Statement deposits are positive and withdrawals negative. Matching is institution-scoped to posted journal lines for the same asset account and statement period.
- Statement and ledger amounts can be allocated in partial amounts; one statement line may be split across multiple ledger lines, and one ledger line may be allocated across multiple statement lines. Allocations retain the signed amount and exact cents.
- A statement line is unmatched, partially matched, or fully matched based on its remaining amount. Completion requires every statement and ledger amount to be fully allocated, and opening balance plus statement activity to equal the closing balance.
- Allocation writes lock both source lines and run in a transaction to prevent concurrent over-allocation. Draft allocations can be removed as a group; completed reconciliations are immutable.
- Separate view/manage permissions are provisioned to system tenant and institution administrators. Statement rows may be entered manually or imported from a UTF-8 CSV (up to 2 MB / 5,000 rows) using `transaction_date`, `description`, `signed_amount`, and optional `bank_reference` columns. CSV imports validate the complete file and insert all rows atomically. Bank API feeds and automatic bank-feed ingestion remain deferred.

### 042 — Bank reconciliation allocations

- Extends bank matching with a separate allocation table and allows one-to-many and many-to-one allocations without rewriting prior completed reconciliations.
- Existing exact matches are backfilled as full-value allocations. Legacy match headers remain as the statement-line grouping record.
- Statement status distinguishes unmatched, partially matched, and fully matched amounts. The application enforces same-direction allocations and prevents either side from being over-allocated.
- Completing a reconciliation checks the remaining allocated amount on every statement line and every posted ledger line.


### 053 — External notification delivery

- Adds per-institution email, SMS, and WhatsApp preferences. All channels are disabled by default and require the account holder to opt in.
- Adds an encrypted recipient outbox with bounded attempts, lease-based worker claims, retry scheduling, provider response IDs, and delivery status.
- Recipient addresses are encrypted using AES-256-GCM with a key derived from the private application key; only a keyed fingerprint is stored separately.
- External providers are configured through private environment variables, never database-stored credentials. The worker requires HTTPS endpoints and bearer tokens and sends a documented JSON request.
- No external channel is active until a provider endpoint/token is configured and the recipient enables that channel. In-app delivery remains independent.
- Run `php scripts/notification_worker.php 25` from the application root under a scheduled process/cron after configuring a provider. Provider acceptance is recorded as sent; downstream handset delivery is not guaranteed.

### 045 — Canteen order payment settlement

- Adds institution-scoped allocations connecting posted financial payments and numbered receipts to canteen orders.
- Supports partial and full settlement. The canteen order page calculates the remaining balance from posted allocations, and each payment is locked against the order before the outstanding amount is checked.
- Uses existing institution payment methods, payment records, receipt numbering, tenant/institution foreign keys, audit events, and CSRF-protected order-management permission.
- Creates an accounting source event for each payment. Configure the **Canteen order payment settlement** mapping to debit a cash/bank asset and credit the canteen receivable asset. The sale mapping remains separate and credits canteen income.
- Payments are recorded in INR. Historical canteen orders are not automatically backfilled or marked paid.


### 054 — Supplier invoice payment allocations

- Adds institution-scoped, append-only allocation records linking posted supplier payments to verified supplier invoices.
- One payment can settle multiple invoices, and one invoice can be settled by multiple payments. Allocation amounts are bounded by both remaining payment value and remaining invoice value.
- Allocation requests lock both records and run in one transaction; they require the same purchase order and create an audit event.
- The payables ageing report now reduces invoice balances only by saved allocations. Historical supplier payments remain unallocated until assigned; no synthetic FIFO allocation is assumed.
- Existing supplier-payment ledger postings are unchanged. Allocating a payment does not create a second journal voucher.


### 055 — Accounting cash-flow statement classifications

- Adds one institution-scoped classification per ledger account: cash/bank, operating, investing, financing, or excluded.
- Classification changes require the dedicated `accounting.cash_flow.manage` permission, provisioned to tenant and institution administrators, and are audited.
- The cash-flow statement allocates each posted journal's net cash movement across counterpart account classifications using integer cents; unclassified counterpart movements remain visible rather than being silently assigned.
- Opening and closing cash/bank balances are derived from posted ledger lines, with reversal timing respected for historical report dates. The statement displays the difference between ledger cash movement and categorized cash flows.
- Institutions must explicitly classify their cash/bank and counterpart accounts before treating the report as complete. This is a management report, not a statutory cash-flow filing.


### 058 — Audited student certificate revocation

- Adds a dedicated `student.certificates.revoke` permission for tenant and institution administrators; viewing and issuing certificates do not implicitly grant revocation.
- Adds a CSRF-protected revocation action scoped to the authenticated tenant, selected institution, student, and certificate. The certificate row is locked and can be revoked only once.
- Requires a non-empty revocation reason (maximum 500 characters) and records UTC revocation time, revoking user, and reason in the existing append-only certificate register. Revoked certificates remain printable with a prominent VOID/REVOKED mark.
- Does not delete or rewrite issued certificate records.


### 064 — Hostel room inspections

- Adds institution-scoped room and bed inspections with routine, arrival, departure, follow-up and safety inspection types.
- Creates a standard checklist covering cleanliness, electrical fittings, plumbing, furniture, doors/windows, fire safety and ventilation.
- Requires every checklist item to be marked pass, fail or not applicable; failed items require defect notes.
- Completed inspections are locked against further checklist changes and retain inspector/completer identities and UTC completion time.
- Separates inspection view, create and manage permissions; tenant and institution administrators receive the grants.

### 063 — Hostel maintenance register

- Adds institution-scoped maintenance requests linked to exactly one room or bed, with a database check constraint and tenant/institution foreign keys.
- Supports low, medium, high and urgent priorities and controlled open → in-progress → resolved → closed transitions.
- Requires resolution and closure notes and records the responsible users and UTC timestamps; every mutation is audited.
- Separates view, create, manage and resolve permissions and grants them to tenant and institution administrators.

### 062 — Hostel roll-call and curfew

- Adds institution-scoped roll-call and curfew sessions with a resident-level snapshot of all checked-in hostel allocations at session creation.
- Supports present, absent, late, and excused outcomes; excused records require an explanation.
- Separates roll-call and curfew permissions, requires every resident to be marked before a session can close, and retains actor/time audit details.
- Resident entries and sessions use tenant/institution-scoped foreign keys. Existing stays are not modified.

### 061 — Hostel resident incident register

- Adds institution-scoped incident reports linked to a current hostel resident, with category, description, severity and occurrence time.
- Adds separate view, create, manage and resolve permissions; tenant and institution administrator roles receive the grants.
- Supports controlled open → investigating → resolved → closed transitions, requiring resolution and closure notes and recording responsible users and UTC timestamps.
- Keeps resolution notes separate from closure notes and writes an audit event for each report and status change.


### 060 — Hostel resident outpasses

- Adds resident outpass requests linked to an active hostel stay, including reason, destination, responsible guardian, and expected departure/return.
- Adds separate view, create, approve, and gate permissions; tenant and institution administrator roles receive the grants.
- Records warden approval/rejection and security departure/return actions with actor identities and UTC timestamps. Invalid state transitions are rejected.
- Does not alter hostel allocations or student enrollment records.


### 059 — Canteen refunds and settlement reconciliation

- Adds separate view, request, approve, and process permissions for canteen refunds; tenant and institution administrators receive the grants.
- Refund selection and every mutation are constrained to posted payments linked to a canteen order allocation. Refund reservations cannot exceed the allocated payment amount.
- Request and processing operations lock the payment row to serialize concurrent reservations and processing. Decisions and processing are retained in the shared append-only refund history; processing also writes a system audit event.
- Processing records an idempotent `canteen_refund` accounting source event. Configure its mapping to debit the appropriate income/expense account and credit the cash/bank asset account.
- Canteen order balances and settlement reports deduct processed refunds; the payment register shows gross, refunded, and net amounts. Requested or approved refunds do not reduce balances until marked processed.
- No historical refunds are fabricated or automatically backfilled.


### 067 — TDS deductions, challans and quarterly returns

- Adds institution-scoped salary TDS deduction records linked to finalized payroll items, with PAN, section, payment date, financial year, quarter, taxable amount, rate and tax/surcharge/cess breakdown.
- Adds challan evidence and controlled allocations from challans to individual deductions. Row locks and balance checks prevent allocating beyond the challan amount or the deduction amount; allocation and deduction records are institution-scoped.
- Adds quarterly 24Q, 26Q, 27Q and 27EQ return workpapers with draft → reviewed → filed transitions and acknowledgement evidence.
- Adds separate view, manage and filing permissions for finance administrators.
- This is a preparation and evidence register. It does not calculate statutory TDS liability or submit challans/returns to government systems; amounts and tax treatment require review by the institution's tax professional.


### 069 — ESI contributions, challans and monthly returns

- Adds institution-scoped employee insurance records linked to finalized payroll items, with wage month, insurance number, wage base and manually reviewed employee/employer contribution amounts.
- Adds ESIC challan evidence and controlled allocations. Row locks and balance checks prevent over-allocation against either the challan or individual contribution.
- Adds monthly return workpapers with draft → reviewed → filed evidence states and separate view, manage and filing permissions.
- This is an evidence and preparation register. It does not determine statutory coverage, calculate legal contribution rates, generate an ESIC upload file or submit to ESIC; confirm eligibility and amounts with the institution's ESI professional.

### 070 — Professional tax deductions, challans and monthly returns

- Adds state-wise professional tax deduction records linked to finalized payroll items, including state code, wage month, gross salary and manually reviewed tax amount.
- Adds state challan evidence and controlled allocations. Row locks and balance checks prevent allocations beyond either the challan or deduction balance; state and wage month must match.
- Adds monthly return workpapers with draft → reviewed → filed evidence transitions and separate view, manage and filing permissions.
- This is a preparation and evidence register, not a statutory slab calculator or state portal integration. State-specific eligibility, exemptions, slabs, due dates and amounts require professional review.

### 071 — Student homework and assignments

- Adds institution-, academic-year-, offering- and subject-scoped homework assignments with due dates and draft/published/archived states.
- Enforces that the selected subject is actually assigned to the selected academic offering using a composite foreign key.
- Adds a dedicated homework management permission for institution administrators.
- Published assignments appear in the linked student/parent portal only for the student's active enrollment and after the assigned date; drafts and archived work remain hidden.
- The management workflow supports draft creation and explicit publication. Student submission tracking and attachments are not included in this migration.


### 072 — Homework submissions, attachments and grading

- Adds one institution-, assignment-, enrollment- and student-scoped submission per assignment, with submitted, graded and returned states.
- Supports answer text and up to three private PDF/JPEG/PNG/WEBP attachments per submission. Files are stored outside the public web root, fingerprinted, registered for malware scanning and downloadable only after a clean scan.
- Adds separate homework grading permission for tenant and institution administrators; linked student/parent portal accounts may submit only for their own active linked enrollment.
- Teachers can grade with exact decimal marks, a positive maximum, and feedback, or return work for revision. Graded submissions are locked; returned submissions may be resubmitted.
- Records submission, grading and return actions in the system audit log. Composite foreign keys enforce tenant/institution and enrollment boundaries.

### 073 — Student and parent leave / absence requests

- Adds an institution-scoped absence request register tied to the exact student enrollment and student identity.
- Allows explicitly linked student and parent portal accounts to request illness, family, personal or other absences for up to 90 calendar days per request.
- Prevents overlapping pending or approved requests for the same enrollment; records approval or rejection decisions and optional notes.
- Adds separate view and decision permissions for institution administrators. Requests and decisions are recorded in the system audit log.
- Approved requests are shown in the portal and review register; finalized attendance is not automatically overwritten.

### 074 — Staff self-service profile change requests

- Adds institution-scoped employee requests to update their own work email and/or phone number.
- Requires a reason, validates supplied contact details, and permits only one pending request per employee.
- Institution administrators review and approve or reject requests with an optional decision note; staff records change only after approval.
- Adds a dedicated review permission, tenant/institution/staff/requester/reviewer foreign keys, audit events, and staff-portal request history.
