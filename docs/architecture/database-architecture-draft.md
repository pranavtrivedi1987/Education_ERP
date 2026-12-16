# Database Architecture (Draft)

**Status:** Draft for review — not approved for production use.  
**Target database:** MariaDB 10.11+  
**Storage engine:** InnoDB  
**Character set:** utf8mb4  
**Application access:** PHP PDO with prepared statements; UTC timestamps.

## 1. Tenancy model

- A **tenant** is the customer organization (for example, a trust or education group).
- An **institution** is a school or college owned by a tenant.
- A **campus** is a physical campus belonging to an institution.
- Every tenant-owned record must carry `tenant_id`.
- Tenant boundaries must be enforced in application queries and, where practical, with composite foreign keys and unique constraints.
- A tenant's data must never be accessible to another tenant through an ordinary user session.

## 2. Identity and access-control model

The initial model uses tenant-scoped user accounts. The same person may have separate accounts in separate tenants in the first release.

Planned core entities:

| Table | Purpose |
|---|---|
| `platform_tenants` | Customer/tenant records |
| `org_institutions` | Schools and colleges within a tenant |
| `org_campuses` | Campuses within an institution |
| `auth_users` | Tenant-scoped user identities and password hashes |
| `auth_roles` | Tenant-defined roles |
| `auth_permissions` | Global permission catalogue |
| `auth_role_permissions` | Permissions granted to tenant roles |
| `auth_user_institutions` | Institution memberships for users |
| `auth_user_campuses` | Optional campus-level restrictions for a membership |
| `auth_user_roles` | Roles assigned to a user within an institution |

### Campus access

An institution membership will have a `campus_access_mode`:

- `all`: user can access every campus in that institution; no rows are stored in `auth_user_campuses`.
- `selected`: user can access only the campuses explicitly mapped in `auth_user_campuses`.

This supports multiple selected campuses without overloading a nullable campus column.

### Tenant-wide administration

The initial role-assignment design is institution-scoped. Before the migration is finalized, the implementation must explicitly support tenant-wide administrators (for example, via a tenant-level role assignment scope) without granting them accidental cross-tenant access.

### Roles and permissions

- Permission keys are global, stable identifiers such as `admission.inquiry.view` and `fees.payment.collect`.
- Roles are tenant-owned so each customer can customize role names and grants.
- System-provided role templates, if required, should be seeded per tenant or represented separately from tenant-custom roles.
- Permission checks must validate tenant, user status, institution membership, role assignment, and campus scope.

## 3. Integrity requirements

- Use InnoDB and explicit foreign-key names.
- Use composite foreign keys for tenant/institution relationships wherever feasible.
- Enforce tenant-scoped uniqueness for codes and usernames.
- Use database constraints for valid enumerated states where supported, plus application validation.
- Define a safe strategy for one primary campus per institution and one primary institution per user; do not rely on an unconstrained boolean alone.
- Use soft deletion only where retention and uniqueness behavior are explicitly defined.
- Store timestamps in UTC and convert at the presentation boundary.
- Store passwords only as modern password hashes; never plaintext.

## 4. Planned application modules

1. Institution and campus administration
2. Users, roles, and permissions
3. Admissions and inquiries
4. Student profiles and enrollment
5. Academic years, terms, classes, courses, and sections
6. Attendance
7. Examinations and results
8. Fees, invoices, concessions, and payments
9. Staff and HR
10. Library
11. Transport
12. Reports and audit trails

## 5. Migration and release policy

1. Finalize and review the schema.
2. Write versioned, forward-only MariaDB migrations.
3. Test migrations on a disposable local MariaDB database.
4. Test foreign-key integrity, tenant isolation, and representative workflows.
5. Document backup and rollback/recovery procedures.
6. Only then consider deployment. No production database will be changed without explicit authorization.

## 6. Decisions still required

- Confirm tenant-wide administrator scope and role assignment behavior.
- Confirm whether a tenant can own multiple institutions and whether institutions can share users.
- Confirm whether user accounts remain tenant-scoped for the MVP.
- Confirm soft-delete and data-retention rules for student, finance, and HR records.
- Confirm whether system roles are seeded per tenant or maintained as templates.
- Confirm currency, timezone, locale, and academic-year defaults at tenant versus institution level.
- Confirm license and commercial distribution terms before publishing a license file.

## 7. Non-goals for this draft

This document is not an executable migration, not a production deployment plan, and does not authorize any live database changes.
