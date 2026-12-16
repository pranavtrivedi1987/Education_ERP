# Education ERP

Independent, commercially sellable, white-label School & College ERP.

The product is designed for schools, colleges, educational trusts, and multi-campus organizations. It is independent of Navyug ERP and does not reuse its database, login/session code, user tables, permission framework, layouts, or institution-specific code.

## Technology and deployment

- PHP 8.3+
- MariaDB 10.11+
- PDO with native prepared statements
- HTML5, CSS3, JavaScript, Bootstrap 5 (local assets; no mandatory CDN dependency)
- REST-style APIs
- Modular monolith
- Standalone installations and multi-tenant SaaS
- Initial languages: English, Gujarati, Hindi
- Configurable product name, institution identity, logo, favicon, colors, language, currency, timezone, and numbering

## Ownership model

- **Tenant:** customer account / educational trust
- **Institution:** school or college
- **Campus:** physical branch

Tenant-owned records are scoped by `tenant_id`. Institution-owned records use tenant and institution composite relationships. Authorization must be enforced server-side, not merely by hiding UI elements.

## Development status

### Database foundation

The development branch `phase-0a/database-foundation` contains migrations 000–007, covering 95 tables, followed by permission and workflow migrations 008–011:

- Tenant, institution, campus, authentication, roles, permissions, and assignments
- SaaS plans, licenses, subscriptions, module entitlements, institution settings, and branding
- School/college academic years, programs, classes, departments, subjects, mediums, streams, sections, and offerings
- Central student identity, guardians, documents, enrollment, and history
- Admission inquiry-to-enrollment workflow
- Fee structures, demands, payments, receipts, refunds, and concessions
- Multilingual catalogue, numbering, files, notifications, audit logs, API tokens, webhooks, backups, and cron records

The complete migration set (migrations 000–011; 95 tables plus permission catalogues and a central student identity link) is checked in GitHub Actions against a fresh MariaDB 10.11 database, including schema/seed checks, installer integration, and tenant-isolation constraints. Phase 3G currently passes the automated clean-database MariaDB 10.11 migration, PHP syntax, native PHP tests, schema/seed checks, and disposable installer integration workflow. This is CI verification only; it does not modify any customer or production database. A separate customer-environment installation and restore test is still required before release.

### PHP foundation

The branch `phase-1/php-foundation` adds:

- Native PHP class autoloader and environment configuration loader (no Composer required)
- Configuration registry and bootstrap
- PDO connection factory with native prepared statements
- HTTP request/response/router foundation
- Native PHP structured file logging
- Hardened PHP sessions stored under private `storage/`
- CSRF token manager and security response headers
- Immutable tenant/campus authorization context
- SQL migration statement parser and checksum-aware CLI migration runner
- Native PHP checks and GitHub Actions CI workflow (no PHPUnit or Composer required)

Phase 3A authentication and Phase 3B user/role administration and core academic catalogues are merged. Phase 3C adds institution-scoped academic terms/semesters, year-specific class sections/divisions, class/program offerings, batches, and offering-to-subject assignments. Phase 3D adds the initial admission inquiry intake and pipeline: family contact and prospective-student capture, configurable default inquiry sources/stages/business statuses, status history, communication notes, and follow-up scheduling. Phase 3E adds formal applications from prospective students, application status progression, auditable approval decisions, manual eligibility checks, and assessment scheduling/results. Phase 3F adds private admission document uploads, verification history, role/module-scoped access, quarantined downloads, and a ClamAV scanning CLI worker. New uploads remain unavailable for download or verification until the scanner marks them clean. Phase 3G adds admission fee categories and structures, fee demands for approved applications, manual payment posting with unique references and printable receipt issuance, and enrollment confirmation after full payment. Planned academic offerings can be activated from the academic structure screen before fee setup. Online payment gateways, refunds, concession approval UI, and PDF receipt generation remain later milestones. Phase 3N adds institution-scoped student attendance; Phase 3O adds examination scheduling and student results; Phase 3P adds weekly offering timetables with period/room conflict checks. Phase 3Q adds explicitly linked student/parent portal access to finalized attendance, active weekly timetables, and published examination results. Phase 3R adds enrolled-student fee demand issuance and payment collection using the existing fee structures, with outstanding balances, unique payment references, receipts, and audit records. Phase 3S adds the institution-scoped staff directory and basic employment lifecycle, with HR permissions, department assignment, and employment status tracking. Phase 3T adds daily staff attendance registers with present/absent/late/half-day/excused statuses, check-in/out times, audit-safe tenant/institution scoping, and session finalization. Phase 3U adds institution-configured leave categories, staff leave requests, approval/rejection, cancellation, overlap checks, and audit records. Phase 3V adds an institution-scoped public, institutional, and optional holiday calendar; active public/institutional holidays are excluded from displayed leave duration. Phase 3W adds manually assigned annual paid-leave entitlements, balance reporting, and approval-time balance enforcement. Phase 3X adds effective-dated monthly salary assignments, monthly payroll snapshots, payroll finalization, and printable payslips. Phase 3Y adds an append-only manual payment register for finalized payroll, with unique references, partial-payment tracking, and overpayment prevention; it records externally completed payments and does not initiate bank/UPI transfers. Phase 3Z adds a staff self-service portal for explicitly linked employee accounts, with personal profile, finalized attendance, annual paid-leave balance, leave requests, finalized payslips, and payroll payment history. Phase 3AA adds institution-configurable attendance-based payroll deductions using finalized daily attendance only, with policy factors and attendance counts snapshotted into each new payroll item. Phase 3AB adds an institution-scoped library catalogue, individually tracked physical copies, and transactional student issue/return circulation with role permissions and an audit trail. Phase 4A adds institution-scoped transport settings, vehicle and driver records, routes, ordered stops, permissions, and audit logging. Phase 4B adds institution-scoped student transport allocations linked to active enrolments, routes and stops, optional vehicle/driver assignment, effective dates, lifecycle history, and audit logging. Transport fees remain a later milestone. Tax/statutory calculations, bank integrations, and automated payslip delivery remain future milestones. This is still an initial administration foundation, not a production-ready full ERP. The PHP foundation is a starting layer, not a completed production application. Phase 2A adds installer preflight and a read-only MariaDB connection test. Phase 2B adds the first-run installer workflow: database migrations on a new/empty database, initial tenant/institution/main-campus creation, administrator account and role provisioning, initial academic year, institution profile and white-label colors, private `.env` generation, and an installation lock. The installer refuses non-empty or partially migrated databases and does not automatically overwrite existing data. Authentication screens, full academic setup (classes/programs/mediums/streams), and admission/fee configuration remain later milestones. The installer must still pass its disposable MariaDB end-to-end CI test and a separate customer-environment review before production use.

## Repository branches

- Stable branch: `main`
- [Phase 0A database foundation](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-0a/database-foundation)
- [Phase 1 PHP foundation](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-1/php-foundation)
- [Phase 2A installer preflight](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-2a/installer-preflight)
- [Phase 2B installer wizard](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-2b/installer-wizard) 
- [Phase 3A authentication entry](https://github.com/pranavtrivedi1987/Education_ERP/pull/6)
- [Phase 3B administration and academic setup](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-3b/admin-academic-setup)
- [Phase 3C academic structure](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-3c/academic-structure)
- [Phase 3D admission inquiry intake](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-3d/admission-inquiry-intake)
- [Phase 3F private admission documents](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-3f/private-admission-documents)
- [Phase 3G admission fees, payments, and enrollment](https://github.com/pranavtrivedi1987/Education_ERP/tree/phase-3g/admission-fees-payments-enrollment)
- [Phase 0A draft pull request](https://github.com/pranavtrivedi1987/Education_ERP/pull/1)

## Local development

Requirements: PHP 8.3+, MariaDB 10.11+, and the PHP extensions listed in the CI workflow. **Composer is not required or used.**

1. Clone the repository and check out the development branch.
2. Copy `.env.example` to `.env`.
3. Create a fresh, disposable development database and a least-privilege database user.
4. Set the database connection values in `.env`.
5. Run `php scripts/lint.php` to check PHP syntax.
6. Run `php tests/run.php` to execute the native PHP tests.

The CLI migration runner is `php bin/migrate.php migrate`. It is intended for explicit CLI use only. Do not run it against production. The web installer at `/install` is a first-install workflow and must only be used against a new, empty MariaDB database after all preflight checks pass. It runs migrations and creates the initial organization and administrator records. Never test it against a live/customer database; CI uses a disposable database for end-to-end verification.

## Security and deployment rules

- Never commit `.env`, passwords, API keys, production credentials, or personal data.
- Only `public/` may be configured as the web document root.
- Keep source, configuration, sessions, logs, documents, generated files, and backups outside the public web root.
- Use private storage and validate file type, size, content, and malware scan status. Admission uploads remain quarantined until ClamAV (`clamdscan`) marks them clean; run `php scripts/scan_admission_documents.php` from the CLI on a scheduled worker.
- Keep tenant and institution authorization server-side on every request.
- Use password hashing, session rotation, CSRF protection, output escaping, rate limiting, and audit logging.
- License expiry must never delete customer data.
- Backups must be tested by restoration.
- Do not change live hosting or production databases without explicit deployment instruction.

## Product roadmap

1. Complete and MariaDB-test the database foundation.
2. Finish PHP core, configuration, routing, logging, security, and migration tooling.
3. Build the white-label installation wizard and tenant/institution/campus provisioning.
4. Build authentication, roles, permissions, and academic setup. Phase 3A authentication entry is merged; Phase 3B adds institution-scoped user creation, custom role creation with permission delegation limits, and initial academic-year/catalogue management.
5. Deliver the complete Admission Management workflow. Phase 3D starts with inquiry intake, family/student records, pipeline status history, notes, and follow-ups; private document uploads/verification, fee demand/payment, and enrollment linking remain future admission milestones.
6. Transport delivery: Phase 4A provides fleet/routes, Phase 4B provides student allocations, Phase 4C adds transport fee plans, period demands, collections, and shared ERP receipts, Phase 4D adds vehicle maintenance schedules/history and compliance records, and Phase 4E adds transport registers and CSV reports. External authority verification and automated renewals remain future work.
8. Hostel management: Phase 4G adds buildings, rooms, individually assignable beds, student reservations/check-in/check-out/transfers, occupancy tracking, hostel fee plans, period demands, shared payment receipts, and institution-scoped reports/registers.\n7. Inventory management: Phase 4F adds institution-scoped suppliers, categories, stock items, locations, multi-line purchase requests with approval, partial goods receiving, append-only stock movement history, adjustments, issues/returns, opening stock balances, and low-stock alerts. Stock quantities are derived from posted movement lines; accounting/payables, inter-location transfers, and opening-stock imports remain future work.\n8. Hostel management: Phase 4G adds buildings, rooms, individually assignable beds, student reservations/check-in/check-out/transfers, occupancy tracking, hostel fee plans, period demands, shared payment receipts, and institution-scoped registers.
9. Implement the remaining ERP modules: student/parent portal, enrolled-student fee billing and collection, staff directory and HR, fees/accounts, academics, timetable, attendance, examinations, staff/HR/payroll and payroll payment tracking, staff self-service, library (initial catalogue and student circulation delivered in Phase 3AB), transport, inventory, canteen, hostel, certificates, communication, reports/analytics, mobile apps, and integrations.

## Licensing

This project is proprietary. Commercial distribution, customer licensing, and redistribution terms still require a formal license agreement; do not assume the code is open source.
, categories, stock items, locations, multi-line purchase requests with approval, partial goods receiving, append-only stock movement history, adjustments, issues/returns, opening stock balances, and low-stock alerts. Stock quantities are derived from posted movement lines; accounting/payables, inter-location transfers, and opening-stock imports remain future work.
8. Implement the remaining ERP modules: student/parent portal, enrolled-student fee billing and collection, staff directory and HR, fees/accounts, academics, timetable, attendance, examinations, staff/HR/payroll and payroll payment tracking, staff self-service, library (initial catalogue and student circulation delivered in Phase 3AB), transport, inventory, canteen, hostel, certificates, communication, reports/analytics, mobile apps, and integrations.

## Licensing

This project is proprietary. Commercial distribution, customer licensing, and redistribution terms still require a formal license agreement; do not assume the code is open source.
