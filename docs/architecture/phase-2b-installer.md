# Phase 2B — First-run installer

## Scope

The web installer at /install turns the Phase 2A preflight into a first-run setup flow. It collects:

- MariaDB connection details and validates the server version.
- Deployment mode (standalone or multi-tenant SaaS).
- Tenant/trust, institution type and identity, and first/main campus.
- Initial administrator identity and password.
- Initial academic year, default language, timezone, and application URL.
- Country and currency codes.
- Product name and institution theme colors.

On a fresh database it applies migrations 000–007, then creates the first tenant, institution, main campus, institution profile, white-label branding record, current academic year, administrator account, tenant/institution administrator roles, permission grants, and initial settings.

## Safety controls

- The installer requires all Phase 2A server preflight checks to pass.
- It only accepts MariaDB 10.11 or newer.
- It refuses databases with existing tables or incomplete migrations. It permits a retry only when all eight known migrations have been applied, the expected 95-table schema is present, and no tenant has yet been created.
- It does not drop, truncate, overwrite, or modify existing customer tables.
- Database values are passed to PDO; SQL data writes use prepared statements.
- Administrator passwords are hashed with password_hash() and are limited to 72 bytes to avoid bcrypt truncation under the current PHP default.
- .env and storage/installed.lock are created with 0600 permissions. The generated environment uses production mode, disables debug output, generates a fresh application key, and enables secure cookies for HTTPS URLs.
- The installation lock blocks subsequent installer requests.
- The installer does not create a public file upload, does not save raw administrator passwords, and does not log database credentials.
- A failed migration may leave partially created DDL because MariaDB DDL is not transactional. The installer deliberately refuses an incomplete schema on retry; restore a fresh empty database before trying again.

## CI verification

scripts/verify_installer.php creates a separate disposable MariaDB database, invokes the real installer service, and checks:

- All eight migrations and the 95-table schema.
- Tenant, institution, main campus, administrator, administrator roles, academic year, branding, and system settings.
- Password hash verification and private file permissions.
- Repeated installation is blocked by the lock.
- A database containing a sentinel table and row is refused without changing that data or creating installation files.

The CI script drops only its two hard-coded disposable test databases after verification. It never connects to a customer or production database.

## Not yet included

This milestone is not a production-ready ERP release. The authentication screens and session login flow, detailed school/college academic structure (classes, divisions, programs, departments, mediums, streams, semesters), admission/fee configuration, logo/favicon upload, and customer-environment restore/deployment testing remain subsequent work. Do not expose this installation publicly until authentication and the remaining security review are complete.

## Manual test guidance

Use a disposable development server and a brand-new empty MariaDB 10.11 database. Never use a customer or production database. Configure the web server document root to public/, keep storage/ outside that directory, visit /install, complete all fields, test the database connection, then run installation. Confirm the installer returns 404 after completion and that the generated .env and storage/installed.lock are private. No manual or production deployment is part of this branch.