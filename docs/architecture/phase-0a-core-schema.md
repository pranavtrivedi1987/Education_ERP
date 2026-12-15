# Phase 0A — Core Database Specification

**Status:** Implementation draft on branch `phase-0a/database-foundation`.  
**Migrations:** `database/migrations/001_create_platform_organization_auth.sql`, `database/migrations/002_platform_tenant_settings_and_auth_security.sql`  
**Database target:** MariaDB 10.11+  
**Product:** Independent, modular-monolith, white-label School & College ERP.

This is the first database foundation milestone. It is not the complete ERP schema and is not approved for production deployment.

## 1. Product and deployment decisions

The schema follows the project handover:

- PHP 8.3+, MariaDB 10.11+, PDO prepared statements.
- HTML5, CSS3, JavaScript, Bootstrap 5, REST-style APIs.
- Modular monolith; standalone and SaaS deployments.
- English, Gujarati, and Hindi as initial interface languages.
- Configurable product name, institution identity, logo, favicon, theme, timezone, currency, and language.
- No dependency on Navyug ERP.
- The first functional release is Admission Management; the database foundation must support the later full ERP.

A standalone installation is represented by one tenant, one institution, and at least one campus. A SaaS customer can own multiple institutions and campuses. A future dedicated-database deployment can use the same logical schema.

## 2. Table inventory in migration 001

| Table | Responsibility | Ownership |
|---|---|---|
| `platform_tenants` | Customer / trust account | Platform |
| `org_institutions` | School, college, or other institution | Tenant |
| `org_campuses` | Physical institution campus | Tenant + institution |
| `auth_users` | User identity and password hash | Tenant |
| `auth_roles` | Customer-defined role definitions | Tenant |
| `auth_permissions` | Stable global permission catalogue | Global |
| `auth_role_permissions` | Permission grants to tenant roles | Tenant + role |
| `auth_user_institutions` | User membership in an institution | Tenant + institution |
| `auth_user_campuses` | Selected-campus grants for a membership | Tenant + institution |
| `auth_tenant_user_roles` | Tenant-wide role assignments | Tenant + user |
| `auth_user_roles` | Institution-scoped role assignments | Tenant + institution + user |

The separate tenant-wide and institution-scoped role-assignment tables avoid ambiguous nullable scope fields. Role scope is also part of the foreign key to `auth_roles`, and each assignment table has a CHECK constraint for its allowed scope.

## 3. Column-level schema reference

The migration is the executable source of truth for exact SQL types, defaults, nullability, indexes, and constraint names. The following summarizes the columns by table.

### `platform_tenants`

- `tenant_id`: BIGINT UNSIGNED primary key, auto-increment.
- `tenant_code`: required unique customer code.
- `tenant_name`, `tenant_slug`: required name and unique URL-safe slug.
- `contact_person`, `email`, `phone`: optional contact details.
- `status`: active, suspended, or inactive.
- `created_at`, `updated_at`, `deleted_at`: UTC lifecycle timestamps and soft-delete marker.

### `org_institutions`

- `institution_id`: primary key; `tenant_id`: required tenant owner.
- `institution_code`: unique within tenant.
- `institution_name`: required display name.
- `institution_type`: school, college, or other.
- `legal_name`, `email`, `phone`, `website`: optional legal/contact information.
- `timezone`, `currency_code`, `default_language`: institution defaults.
- `status`, timestamps, and `deleted_at`.
- Composite unique key `(tenant_id, institution_id)` supports tenant-safe child foreign keys.

### `org_campuses`

- `campus_id`: primary key; `tenant_id` and `institution_id`: required owner.
- `campus_code`: unique within institution; `campus_name`: required.
- Address: `address_line_1`, `address_line_2`, `area`, `city`, `district`, `state_region`, `postal_code`, `country_code`.
- `phone`, `email`, `is_main_campus`, `status`, timestamps, and `deleted_at`.
- A generated nullable key plus unique index enforces at most one non-deleted main campus per institution.

### `auth_users`

- `user_id`: primary key; `tenant_id`: required tenant owner.
- `username`: required and unique within tenant.
- `email`: optional and unique within tenant when present.
- `phone`, `first_name`, `middle_name`, `last_name`, `display_name`.
- `password_hash`: required 255-character hash field; plaintext passwords must never be stored.
- `status`: pending, active, inactive, or locked.
- `last_login_at`, `password_changed_at`, `failed_login_count`, `locked_until`.
- Timestamps and `deleted_at`.

### `auth_roles`

- `role_id`: primary key; `tenant_id`: required owner.
- `role_key`: unique within tenant; `role_name`: required display name.
- `role_scope`: tenant or institution.
- `description`, `is_system_role`, `status`, timestamps, and `deleted_at`.
- Composite keys support tenant-safe role assignments and scope validation.

### `auth_permissions`

- `permission_id`: global primary key.
- `permission_key`: globally unique stable key.
- `module_key`, `description`, `is_active`, `created_at`.
- Example keys include `admission.inquiry.view`, `admission.application.approve`, `student.profile.view`, and `fees.payment.collect`.

### `auth_role_permissions`

- Composite primary key: `tenant_id`, `role_id`, `permission_id`.
- `created_at`.
- Foreign keys ensure the role belongs to the same tenant and the permission exists in the global catalogue.

### `auth_user_institutions`

- `user_institution_id`: primary key.
- `tenant_id`, `user_id`, `institution_id`: required membership identity.
- `campus_access_mode`: `all` or `selected`.
- `is_primary`, generated `primary_user_id`, `status`, `assigned_at`, timestamps.
- Unique membership prevents duplicate user/institution assignments.
- A generated nullable key and unique index enforce at most one primary institution per user within a tenant.

### `auth_user_campuses`

- Composite primary key: `tenant_id`, `user_institution_id`, `campus_id`.
- `institution_id`, `assigned_at`.
- Composite foreign keys prove that both the membership and campus belong to the same tenant and institution.

### `auth_tenant_user_roles`

- Composite primary key: `tenant_id`, `user_id`, `role_id`.
- `role_scope` is constrained to `tenant`.
- `assigned_at`, optional `assigned_by_user_id`.
- Role foreign key includes `role_scope`, preventing an institution role from being assigned through this table.

### `auth_user_roles`

- Composite primary key: `tenant_id`, `user_id`, `institution_id`, `role_id`.
- `role_scope` is constrained to `institution`.
- `assigned_at`, optional `assigned_by_user_id`.
- Foreign keys require an institution membership and an institution-scoped role in the same tenant.

## 4. Tenant isolation and authorization rules

1. Every tenant-owned table includes `tenant_id`.
2. Every institution-owned relationship carries both `tenant_id` and `institution_id` where needed.
3. A child row must not be able to reference an institution, campus, user, or role from another tenant.
4. Tenant IDs must come from the authenticated server-side tenant context, never from an untrusted form field alone.
5. Repository queries must include tenant scope; institution-owned queries must also include institution scope.
6. Authorization must be enforced server-side on every web and API request.
7. Tenant-wide roles and institution roles are distinct. A tenant-wide administrator can administer tenant resources only through explicit tenant-level permissions and policy checks.
8. A user's institution role requires an active institution membership.
9. If `campus_access_mode='all'`, no campus restriction is applied. If it is `selected`, only mapped campus IDs are allowed.
10. The service layer must validate campus access mode and mapping rows in one transaction. A database CHECK constraint cannot enforce this cross-table rule by itself.
11. An institution-scoped role assignment does not itself grant access to every campus; campus scope is determined by the membership.
12. Permission evaluation must fail closed if tenant, membership, role, or account status is inactive.

## 5. Deletion and retention policy

- Foreign keys use RESTRICT rather than cascading deletion to protect educational, financial, and audit history.
- Tenants, institutions, campuses, users, and roles use soft-delete markers where defined.
- Unique identifiers remain reserved after soft deletion unless a future reviewed migration explicitly changes that policy.
- Deactivating or soft-deleting a main campus must clear or change its main-campus flag before another campus is promoted.
- Deactivating a primary institution membership must clear `is_primary` before another membership is promoted.
- Customer data must never be deleted merely because a license or subscription expires.

## 6. Initial permission seed

Migration 001 seeds a small, reusable permission catalogue for platform, organization, authentication, admission, student, fees, and reports. It intentionally does not create tenant roles or grant permissions automatically. The installer / tenant-provisioning service will create default roles and assign grants after the tenant owner and first administrator are established.

## 7. Required service-layer invariants

These cannot all be expressed as ordinary foreign keys and must be enforced in application services and covered by integration tests:

- `campus_access_mode='selected'` requires one or more rows in `auth_user_campuses`.
- `campus_access_mode='all'` must not have selected-campus rows.
- Membership and role assignments must be active at authorization time.
- A tenant-scoped role cannot be assigned to an institution membership and vice versa.
- The first active tenant administrator must be provisioned safely during installation.
- The tenant context cannot be changed by request parameters without an authorized tenant switch.
- Main campus and primary institution transitions must happen in transactions.
- A tenant's suspended/inactive state must block normal tenant access without deleting data.

## 8. Verification plan

Run only against a disposable MariaDB 10.11+ database first.

### Import checks

- Import migration 001 through phpMyAdmin or the MariaDB client.
- Confirm the 11 tables exist.
- Use phpMyAdmin **Structure** or `DESCRIBE table_name` to inspect columns.
- Confirm the permission seed count and unique permission keys.

### Relationship checks

- Create two test tenants.
- Create institutions and campuses under both tenants.
- Attempt to assign a campus from tenant B to a membership in tenant A; the composite foreign key must reject it.
- Attempt to assign a role from tenant B to a user in tenant A; the foreign key must reject it.
- Attempt to assign an institution-scoped role in `auth_tenant_user_roles`; the CHECK / foreign key must reject it.
- Attempt to assign a tenant-scoped role in `auth_user_roles`; the CHECK / foreign key must reject it.
- Attempt to create two main campuses for one institution; the unique key must reject the second.
- Attempt to create two primary institution memberships for one user in one tenant; the unique key must reject the second.

### Application tests still required

Database constraints alone do not prove secure tenant isolation. Add automated tests for repository scoping, session tenant selection, permission evaluation, campus restrictions, CSRF, login rate limiting, and API authorization in later milestones.

## 9. Scope not yet included

The following are intentionally deferred to subsequent reviewed migrations:

- Tenant domains, plans, subscriptions, licenses, and module entitlements.
- Institution profile, settings, branding, and configurable number sequences.
- Academic years, programs, classes, departments, subjects, mediums, streams, sections, and offerings.
- Central student identity, guardians, documents, enrollments, and student history.
- Admission inquiries, prospective students, follow-ups, applications, document verification, assessments, approvals, waiting lists, and enrollment links.
- Fees, payment allocations, receipts, refunds, concessions, and financial ledger.
- Sessions, login attempts, password resets, API tokens, audit logs, notifications, file registry, translations, migration registry, and backups.

These are not omitted from the product vision; they are sequenced after the core tenant/organization/auth foundation.

## 10. Release gate

Migration 001 is an implementation draft. Before it is treated as a release candidate:

1. Execute it on MariaDB 10.11+.
2. Verify all constraints and generated-column unique indexes on that exact server version.
3. Run the cross-tenant negative tests above.
4. Review the schema and service invariants.
5. Record actual test output.

No production database or hosting environment is changed by this repository work.

## 15. Migration 002 verification checklist

- Confirm exactly one global module row per `module_key`.
- Confirm a license cannot reference a subscription belonging to another tenant.
- Confirm institution settings and branding cannot reference an institution belonging to another tenant.
- Confirm session and password-reset rows cannot reference a user belonging to another tenant.
- Confirm a domain name is globally unique.
- Confirm expired, suspended, or revoked licenses do not trigger deletion of tenant or institution data.
- Confirm password-reset and session token columns contain only hashes generated by application code.
- Confirm sensitive settings are encrypted before persistence; the database flag is descriptive and does not perform encryption.
- Confirm plan/module entitlements are checked server-side and cannot be bypassed by editing tenant module rows through client requests.

Migration 002 is a schema draft until these checks pass on a MariaDB 10.11+ server.\n\n## 16. Migration 003 verification checklist\n\n- Confirm all 13 academic tables are created.\n- Attempt to connect a class, program, subject, section, or offering to a different institution; composite foreign keys must reject it.\n- Attempt to create an offering with both `program_id` and `class_id` populated, or both null; the CHECK constraint must reject it.\n- Verify terms reference an academic year within the same tenant and institution.\n- Verify a section references a class and academic year from the same institution.\n- Verify the academic offering subject map references an offering and subject from the same institution.\n- Test program-subject mappings with multiple term sequence numbers.\n\nMigration 003 remains unverified until executed on MariaDB 10.11+ and the negative tests pass.

## 17. Migration 004 verification checklist

- Confirm all 11 `stu_` tables exist.
- Attempt to link a student to a guardian in another tenant; the foreign key must reject it.
- Attempt to create an enrollment for an offering from another institution; the foreign key must reject it.
- Attempt to create two active enrollments for one student in the same institution and academic year; the unique generated key must reject the second.
- Confirm a student can retain historical enrollments across different institutions in the same tenant.
- Confirm custom field values cannot reference definitions from another institution.
- Confirm student document storage keys resolve only to private storage controlled by application services.

Migration 004 remains a draft until executed and tested on MariaDB 10.11+.

## 18. Migration 005 verification checklist

- Confirm all admission tables exist and every tenant/institution-owned table contains the ownership keys.
- Verify a family inquiry can have multiple prospective students and multiple contacts.
- Verify process-stage and business-status identifiers are independently stored and both changes are auditable.
- Verify only one current counsellor assignment can exist per inquiry.
- Verify a class-targeted prospective student cannot also have a program target, and vice versa.
- Verify an application cannot reference a prospective student from another inquiry or institution.
- Verify application uniqueness is scoped by academic year, permitting a later-year reapplication.
- Verify document verification history and approval history retain multiple decisions.
- Verify an enrollment link cannot connect an application to a different student or to another student's enrollment.
- Verify fee collection is connected in a subsequent finance migration; no payment data is stored in admission notes.

Migration 005 remains a draft until executed on MariaDB 10.11+ and the negative tests pass.

## 19. Migration 006 verification checklist

- Confirm all 12 `fin_` tables exist.
- Verify fee structure items reference a category and structure from the same institution.
- Verify each fee demand targets exactly one application or enrollment.
- Verify demand items, payments, and allocations cannot cross tenant/institution boundaries.
- Verify a receipt cannot be issued twice for the same payment.
- Verify payment allocations cannot exceed posted payment amounts (application transaction test).
- Verify refunds cannot exceed refundable collected amounts (application transaction test).
- Verify concession decisions are authorized and approval levels are audited.
- Verify cancelled or failed payments cannot be treated as collected fees.

Migration 006 remains a draft until executed on MariaDB 10.11+ and finance transaction tests pass.
