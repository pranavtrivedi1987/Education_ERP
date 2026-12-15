# Education ERP — Database Architecture and Migration Specification

**Product:** Independent white-label School & College ERP  
**Target:** PHP 8.3+, MariaDB 10.11+, PDO, Bootstrap 5  
**Architecture:** Modular monolith; standalone and multi-tenant SaaS  
**Languages:** English, Gujarati, Hindi  
**Status:** Development draft. No migration in this document has been executed against a MariaDB server.

## 1. Architecture principles

- The product is independent of Navyug ERP. It does not reuse Navyug databases, login/session code, user tables, permissions, layouts, or institution-specific code.
- Tenant means customer/trust; institution means school/college; campus means physical branch.
- Every tenant-owned table carries `tenant_id`. Institution-owned relationships carry both `tenant_id` and `institution_id`.
- Composite foreign keys enforce tenant and institution ownership across relationships. Server-side authorization must additionally scope every request and repository query.
- Student identity is tenant-wide and separate from admission applications. Enrollment is institution- and academic-year-specific.
- School and college academic structures are configurable data, not hardcoded lists.
- Admission workflow stages and business milestone statuses are separate.
- Foreign keys default to RESTRICT; educational, financial, and audit history must not be cascaded away.
- License or subscription expiry must never delete customer data.
- Private documents, backups, application source, and environment files must remain outside the public web root. Only `public/` is web-accessible.
- SQL migrations are versioned, ordered, and run by an explicit migration process—not during a normal web request.

## 2. Deployment and ownership model

A standalone installation is represented as one tenant, one institution, and at least one campus. A SaaS tenant can own multiple institutions and campuses. Dedicated-database deployments can use the same logical schema.

The authenticated tenant context must come from the server-side session/token and authorized tenant selection, never from an untrusted form field. Institution and campus scopes must be checked on every web and API operation. A user with selected-campus access must be restricted to those campus IDs.

## 3. Migration inventory

| Migration | Tables | Purpose |
|---|---:|---|
| `000_create_migration_registry.sql` | 1 | Database-wide migration registry bootstrap |\n| `001_create_platform_organization_auth.sql` | 11 | Tenants, institutions, campuses, users, roles, permissions, memberships, campus access, role assignments |
| `002_platform_tenant_settings_and_auth_security.sql` | 13 | Domains, plans, modules, subscriptions, licenses, tenant entitlements, institution profiles/settings/branding, sessions, login attempts, password resets |
| `003_academic_foundation.sql` | 13 | Academic years/terms, levels, departments, programs, classes, mediums, streams, subjects, sections, offerings |
| `004_student_identity_and_enrollment.sql` | 11 | Central student identity, profiles, addresses, guardians, documents, enrollment and status history, custom fields |
| `005_admission_management.sql` | 22 | Inquiry-to-enrollment workflow, contacts, prospective students, assignments, follow-ups, applications, documents, checks, assessments, approvals, waiting list |
| `006_fees_and_financial_transactions.sql` | 12 | Fee categories/structures/demands, payments, allocations, receipts, refunds, concessions |
| `007_system_infrastructure.sql` | 13 | Settings, numbering, languages/translations, file registry, notifications, audit, API tokens, webhooks, migrations, backups, cron |
| **Total** | **95** | Initial database foundation plus first-release admission and fee schema |

The SQL migration files are the executable source of truth for exact columns, types, nullability, indexes, unique keys, generated columns, checks, and foreign keys.

## 4. Core organization and authorization (001)

The 11 tables are:
- `platform_tenants`
- `org_institutions`
- `org_campuses`
- `auth_users`
- `auth_roles`
- `auth_permissions`
- `auth_role_permissions`
- `auth_user_institutions`
- `auth_user_campuses`
- `auth_tenant_user_roles`
- `auth_user_roles`

Tenant-wide and institution-scoped role assignments use separate tables. Roles are scoped by tenant and role scope. Memberships carry campus access mode (`all` or `selected`). The service layer must enforce that selected access has at least one campus mapping and all-campus access has none. Default roles and grants are provisioned by the installer after the first administrator is created.

## 5. SaaS, branding, and authentication security (002)

The 13 tables are:
- `platform_domains`, `platform_plans`, `platform_modules`, `platform_plan_modules`
- `platform_subscriptions`, `platform_licenses`, `platform_tenant_modules`
- `org_institution_profiles`, `org_institution_settings`, `org_institution_branding`
- `auth_user_sessions`, `auth_login_attempts`, `auth_password_resets`

The module catalogue is seeded with core and optional ERP modules. Plans, subscriptions, licenses, and tenant module rows do not by themselves guarantee authorization: effective entitlements must be evaluated server-side. License keys, session tokens, and password-reset tokens are stored as hashes. Sensitive settings must be encrypted by application services; a database flag does not encrypt data.

## 6. Configurable academic foundation (003)

The 13 tables are:
- `acad_academic_years`, `acad_academic_terms`, `acad_education_levels`
- `acad_departments`, `acad_programs`, `acad_classes`
- `acad_mediums`, `acad_streams`, `acad_subjects`, `acad_sections`
- `acad_program_subjects`, `acad_academic_offerings`, `acad_academic_offering_subjects`

The model supports configurable school classes (including Nursery, LKG, UKG, and Standards 1–12), college programs, departments, subjects, semesters/terms, mediums, streams, batches, and divisions. Those values are provisioned as institution data. An academic offering represents exactly one class or one program and is linked to an academic year, with optional term, section, medium, and stream.

## 7. Central student identity and enrollment (004)

The 11 tables are:
- `stu_students`, `stu_student_profiles`, `stu_student_addresses`
- `stu_guardians`, `stu_student_guardians`, `stu_student_documents`
- `stu_student_enrollments`, `stu_student_enrollment_history`, `stu_student_status_history`
- `stu_student_custom_fields`, `stu_student_custom_field_values`

A student identity is unique within a tenant and may have historical enrollments at multiple institutions in that tenant. A generated unique key prevents two active enrollments for the same student, institution, and academic year. Guardian relationships are many-to-many. Document bytes are stored privately outside the web root; the database holds metadata and storage keys.

## 8. Admission Management (005)

The 22 tables are:
- `adm_inquiry_sources`, `adm_workflow_stages`, `adm_business_statuses`
- `adm_inquiries`, `adm_inquiry_contacts`, `adm_inquiry_students`
- `adm_inquiry_assignments`, `adm_inquiry_status_history`, `adm_inquiry_notes`
- `adm_followups`, `adm_counselling_sessions`, `adm_campus_visits`
- `adm_applications`, `adm_document_types`, `adm_application_documents`, `adm_document_verifications`
- `adm_eligibility_checks`, `adm_assessments`, `adm_approvals`, `adm_approval_history`
- `adm_waiting_list`, `adm_enrollment_links`

A family inquiry may contain multiple prospective students and multiple parent/guardian contacts. Counsellor assignments are historized. The configured business-status catalogue can represent New, Contact Pending, Contacted, Interested, Follow-up Required, Visit Scheduled, Visit Completed, Application Pending, Application Submitted, Under Review, Approved, Fee Pending, Confirmed, Enrolled, Not Interested, Lost, and On Hold. Process stages are configured separately.

Applications are unique per prospective student and academic year, allowing a later-year reapplication. Document requirements and verification, eligibility checks, assessments/interviews, multi-level approvals, waitlisting, fee demand, confirmation, and enrollment are represented. The enrollment link uses composite keys to ensure the student linked to the application is the same student on the resulting enrollment.

## 9. Fees and financial transactions (006)

The 12 tables are:
- `fin_fee_categories`, `fin_fee_structures`, `fin_fee_structure_items`
- `fin_fee_demands`, `fin_fee_demand_items`
- `fin_payment_methods`, `fin_payments`, `fin_payment_allocations`
- `fin_receipts`, `fin_refunds`, `fin_concessions`, `fin_concession_approvals`

A fee demand can be issued against an admission application before enrollment or an enrollment afterward. Payments can be allocated across demands. Receipt issuance, refunds, and concession approvals are separate records. Allocation totals, refund ceilings, gateway idempotency, reconciliation, and accounting ledger posting require transactional application services and tests. No payment gateway is connected by these migrations.

## 10. System infrastructure (007)

The 13 tables are:
- `sys_settings`, `sys_number_sequences`
- `sys_languages`, `sys_translations`
- `sys_file_registry`
- `sys_notification_templates`, `sys_notifications`
- `sys_audit_logs`, `sys_api_tokens`, `sys_webhook_events`
- `sys_backup_logs`, `sys_cron_logs`

English (`en`), Gujarati (`gu`), and Hindi (`hi`) are seeded. Translation keys are used instead of hardcoded UI strings. Number allocation must be atomic. Audit logs must be append-only. API tokens are stored as hashes. File registry entries point to private storage. Backups and generated documents remain outside the public web root.

## 11. Application invariants and release tests

The following must be enforced by application services in addition to database constraints:

1. Derive tenant and institution context from authenticated server-side authorization.
2. Apply tenant and institution scope to every repository query and API endpoint.
3. Enforce role scope, active membership, campus access, and module/license entitlements server-side.
4. Require selected-campus memberships to have selected campus mappings; reject inconsistent all-campus mappings.
5. Change main campus and primary institution membership within transactions.
6. Rotate session IDs after authentication and privilege changes; revoke sessions on logout/password reset.
7. Rate-limit login and password-reset requests using hashed identifiers and IP telemetry.
8. Allocate inquiry, application, student, fee, and receipt numbers atomically.
9. Validate uploaded file type, size, content, and malware scan status; store files privately.
10. Record application stage/status, approval, payment, refund, concession, and enrollment changes in audit history.
11. Use transactions and idempotency keys for payment capture, allocation, refunds, and webhook processing.
12. Never delete tenant data when a subscription or license expires.
13. Test backup restoration, not only backup creation.
14. Render Gujarati and Hindi PDFs/print output using appropriate Unicode fonts.

### Required database checks

- Run all migrations in numerical order on MariaDB 10.11+.
- Verify all 95 tables, indexes, foreign keys, checks, generated columns, and seed rows.
- Attempt cross-tenant and cross-institution foreign-key assignments; they must fail.
- Test one main campus and one primary institution membership constraints.
- Test selected/all campus access invariants in application integration tests.
- Test academic offerings with both or neither class/program target; both must be rejected.
- Test one active enrollment per student/institution/year and historical enrollment across institutions.
- Test multiple prospective students/contacts per inquiry, current counsellor uniqueness, and stage/status separation.
- Test application-to-student-to-enrollment identity consistency.
- Test fee demand target exclusivity, allocation totals, duplicate transactions, receipt uniqueness, refund ceilings, and concession approval.
- Test tenant-scoped API tokens, notification templates, private file registry, and immutable audit logging.

## 12. Execution status and deployment safety

All eight migrations (000–007) are repository drafts. Static text checks have been performed on selected migrations, but **none has been executed on MariaDB 10.11+**. MariaDB syntax/runtime compatibility, foreign-key creation, generated-column behavior, and the negative tests remain release gates.

Use only a fresh disposable development database for first import. In phpMyAdmin use the **Structure** tab or `DESCRIBE table_name`; do not rely on `SHOW CREATE TABLE`. Do not import these drafts into production. No live database or hosting environment has been changed by this work.
