# Database migrations

## Requirements

- MariaDB 10.11 or newer.
- InnoDB support.
- A fresh disposable development database for initial testing.
- A database account allowed to create tables, indexes, constraints, and insert seed rows.

## Current migration sequence

| File | Purpose | Status |
|---|---|---|
| `001_create_platform_organization_auth.sql` | Tenant, institution, campus, users, roles, permissions, memberships, and role assignments | Draft; not yet executed against MariaDB |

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
