# Database migrations

## Requirements

- MariaDB 10.11 or newer.
- InnoDB support.
- A fresh disposable development database for initial testing.
- A database account allowed to create tables, indexes, constraints, and insert seed rows.

## Current migration sequence

| File | Purpose | Status |
|---|---|---|
| `001_create_platform_organization_auth.sql` | Tenant, institution, campus, users, roles, permissions, memberships, and role assignments | Draft; not yet executed against MariaDB |\n| `002_platform_tenant_settings_and_auth_security.sql` | SaaS plans, modules, subscriptions, licenses, tenant domains, institution profiles/settings/branding, sessions, login attempts, and password resets | Draft; depends on migration 001; not yet executed against MariaDB |\n| `003_academic_foundation.sql` | Academic years/terms, education levels, departments, programs, classes, mediums, streams, subjects, sections, and academic offerings | Draft; depends on migrations 001 and 002; not yet executed against MariaDB |\n| `004_student_identity_and_enrollment.sql` | Central student identities, profiles, addresses, guardians, documents, enrollment, enrollment/status history, and custom fields | Draft; depends on migrations 001–003; not yet executed against MariaDB |\n| `005_admission_management.sql` | Configurable inquiry-to-enrollment workflow, contacts, prospective students, assignments, follow-ups, applications, documents, checks, assessments, approvals, waiting list, and enrollment links | Draft; depends on migrations 001–004; not yet executed against MariaDB |\n| `006_fees_and_financial_transactions.sql` | Fee categories/structures/demands, payment methods, payments, allocations, receipts, refunds, concessions, and approvals | Draft; depends on migrations 001–005; not yet executed against MariaDB |\n| `007_system_infrastructure.sql` | Tenant settings, number sequences, languages/translations, file registry, notifications, audit logs, API tokens, webhook events, migration registry, backup and cron logs | Draft; depends on migrations 001–006; not yet executed against MariaDB |

## Importing migration 001 in a development database

1. Create a new empty database using `utf8mb4` and `utf8mb4_unicode_ci`.
2. Select that database in phpMyAdmin.
3. Open the **Import** tab.
4. Select `001_create_platform_organization_auth.sql`.
5. Start the import and inspect any error output.
6. Open the **Structure** tab and confirm all 11 tables exist.
7. Use phpMyAdmin **Structure** or `DESCRIBE table_name` to inspect columns.

Do not import this draft into a production database.

## Important notes

- The migration uses foreign keys with RESTRICT deletion behavior to protect records.
- Permission seed rows are idempotent by `permission_key`.
- The migration is not wrapped in a transaction because MariaDB DDL statements cause implicit commits.
- If a partial import fails, inspect the tables already created before retrying. Do not blindly rerun CREATE TABLE statements against a partially migrated database.
- Record the exact MariaDB version and actual import/test results before marking this migration verified.
- Do not run migrations automatically during a public web request.
- Production migration execution requires a separate explicit deployment instruction and a verified backup.

## Importing migration 002

1. Confirm migration 001 completed successfully in the same disposable development database.
2. Select that database in phpMyAdmin.
3. Import `002_platform_tenant_settings_and_auth_security.sql`.
4. Confirm the new tables exist using **Structure** or `SHOW TABLES LIKE 'platform_%'`, `SHOW TABLES LIKE 'org_%'`, and `SHOW TABLES LIKE 'auth_%'`.
5. Inspect representative tables with `DESCRIBE platform_subscriptions`, `DESCRIBE org_institution_branding`, and `DESCRIBE auth_user_sessions`.
6. Verify module seed rows with `SELECT module_key, module_name FROM platform_modules ORDER BY module_key;`.

Migration 002 is also a draft until executed and verified on MariaDB 10.11+. It does not provision a real customer subscription or activate modules for a tenant. Application services must calculate effective entitlements from the tenant's plan, subscription, license, and explicit tenant-module overrides.

## Importing migration 003

1. Confirm migrations 001 and 002 completed successfully in the same disposable development database.
2. Import `003_academic_foundation.sql`.
3. Confirm the 13 `acad_` tables exist using phpMyAdmin **Structure** or `SHOW TABLES LIKE 'acad_%'`.
4. Inspect key tables with `DESCRIBE acad_academic_years`, `DESCRIBE acad_programs`, `DESCRIBE acad_classes`, and `DESCRIBE acad_academic_offerings`.
5. Verify tenant/institution ownership by attempting cross-institution foreign-key assignments in a disposable test database.
6. Verify the offering CHECK constraint rejects rows with both or neither `program_id` and `class_id`.

Academic values such as Nursery, LKG, UKG, Standards 1–12, English/Gujarati/Hindi mediums, Science/Commerce/Arts streams, programs, semesters, batches, and divisions are configuration data, not hardcoded schema values.

## Importing migration 004

1. Confirm migrations 001, 002, and 003 completed successfully in the same disposable development database.
2. Import `004_student_identity_and_enrollment.sql`.
3. Confirm 11 `stu_` tables exist using phpMyAdmin **Structure** or `SHOW TABLES LIKE 'stu_%'`.
4. Inspect `stu_students`, `stu_student_guardians`, `stu_student_enrollments`, and `stu_student_custom_field_values` with `DESCRIBE`.
5. Test that student/guardian links cannot cross tenant boundaries.
6. Test that an active student cannot receive a second active enrollment in the same institution and academic year.
7. Test that custom field values cannot reference a field definition from another institution.

Student identity remains tenant-wide, while enrollments and custom fields are institution-scoped. Admission application history will be stored separately in the admission module.

## Importing migration 005

1. Confirm migrations 001 through 004 completed successfully in the same disposable development database.
2. Import `005_admission_management.sql`.
3. Confirm the admission tables exist using phpMyAdmin **Structure** or `SHOW TABLES LIKE 'adm_%'`.
4. Inspect `adm_inquiries`, `adm_inquiry_students`, `adm_applications`, `adm_approvals`, and `adm_enrollment_links` with `DESCRIBE`.
5. Provision institution-specific inquiry sources, workflow stages, business statuses, and document types through the installer or an authorized institution administrator. The schema intentionally does not hardcode tenant-specific rows.
6. Test cross-institution references, current counsellor uniqueness, application uniqueness by academic year, and application-to-student/enrollment identity matching.
7. Verify that stage transitions and business-status transitions are recorded separately in `adm_inquiry_status_history`.

The first institution setup should seed configurable default business statuses matching the requested lifecycle (New, Contact Pending, Contacted, Interested, Follow-up Required, Visit Scheduled, Visit Completed, Application Pending, Application Submitted, Under Review, Approved, Fee Pending, Confirmed, Enrolled, Not Interested, Lost, and On Hold). Workflow stages remain separately configurable.

## Importing migration 006

1. Confirm migrations 001 through 005 completed successfully in the same disposable development database.
2. Import `006_fees_and_financial_transactions.sql`.
3. Confirm all 12 `fin_` tables exist using phpMyAdmin **Structure** or `SHOW TABLES LIKE 'fin_%'`.
4. Inspect `fin_fee_demands`, `fin_payments`, `fin_payment_allocations`, `fin_receipts`, and `fin_refunds` with `DESCRIBE`.
5. Seed institution-specific fee categories and payment methods through the installer or authorized finance administrator.
6. Test that fee demands target exactly one application or enrollment.
7. Test that payments and demands cannot be allocated across institutions.
8. In application integration tests, verify payment allocation totals, duplicate gateway transaction handling, receipt issuance, refund limits, and concession approval are atomic transactions.

The database stores financial transaction records but does not connect to a payment gateway yet. Gateway integrations, idempotency handling, reconciliation, and accounting ledger posting are separate application/service milestones.

## Importing migration 007

1. Confirm migrations 001 through 006 completed successfully in the same disposable development database.
2. Import `007_system_infrastructure.sql`.
3. Confirm the 13 `sys_` tables exist using phpMyAdmin **Structure** or `SHOW TABLES LIKE 'sys_%'`.
4. Inspect `sys_number_sequences`, `sys_translations`, `sys_file_registry`, `sys_audit_logs`, and `sys_api_tokens` with `DESCRIBE`.
5. Confirm language seeds for English (`en`), Gujarati (`gu`), and Hindi (`hi`).
6. Test tenant-scoped API tokens, notification templates, and file metadata.
7. Verify the storage backend keeps documents, backups, and generated files outside the public web root.

Number allocation must use row-level locking/atomic updates. Audit logs must be append-only. Token values must be shown only once and stored as hashes. File upload validation, malware scanning, private storage access, and encryption are application/service responsibilities.
