# Education ERP — Complete Setup, Hosting and User Manual

**Project:** [pranavtrivedi1987/Education_ERP](https://github.com/pranavtrivedi1987/Education_ERP)  
**Guide date:** 17 December 2026  
**Audience:** Institution administrators, IT teams, accountants, HR teams, teachers and operational staff  
**Technology baseline:** PHP 8.3+ and MariaDB 10.11+ (confirm exact requirements against the checked-out release and CI workflow)

> **Important scope note:** Education ERP is actively developed. This manual explains the documented functional areas and safe operating patterns. A module being described here does not guarantee every screen, report, integration or institution-specific rule is complete in the current deployment. Before using live data, verify the actual menus and complete the acceptance checklist at the end. The repository's README, `.env.example`, source code, migrations and CI tests are authoritative if a later release differs from this guide.

## Contents

1. [What the ERP is](#1-what-the-erp-is)
2. [Requirements and preparation](#2-requirements-and-preparation)
3. [Install and run locally on Windows](#3-install-and-run-locally-on-windows)
4. [First-time institution setup](#4-first-time-institution-setup)
5. [Deploy safely on Hostinger](#5-deploy-safely-on-hostinger)
6. [Update a live installation and roll back](#6-update-a-live-installation-and-roll-back)
7. [Operating rules for all users](#7-operating-rules-for-all-users)
8. [Module-by-module user guide](#8-module-by-module-user-guide)
9. [Notifications and external communication providers](#9-notifications-and-external-communication-providers)
10. [Daily, monthly and annual routines](#10-daily-monthly-and-annual-routines)
11. [Security and production readiness](#11-security-and-production-readiness)
12. [Troubleshooting](#12-troubleshooting)
13. [Go-live acceptance checklist](#13-go-live-acceptance-checklist)

---

## 1. What the ERP is

Education ERP is a modular PHP application for educational institutions. Its database is MariaDB/MySQL-compatible. The project includes application code, migrations, seed data, tests, scripts and a public web entry point. The current repository setup does not require Composer unless a future release adds that requirement.

### 1.1 Organization hierarchy

The application uses organization boundaries. Depending on the institution's setup, data is associated with:

- **Tenant:** the customer organization or educational trust.
- **Institution:** a school or college within that tenant.
- **Campus:** a physical branch/location.
- **Academic year/term:** the period in which enrollment, attendance, fees and exams are managed.

Always verify the selected organization and academic year before saving a record. Never attempt to view another institution's records by changing an ID in a URL.

### 1.2 Functional areas

| Area | Main purpose |
|---|---|
| Platform administration | Tenant/institution/campus setup, users, roles, permissions, configuration and announcements |
| Admissions | Inquiries, applications, assessments, documents, admission charges and enrollment |
| Academics | Academic years, programs/classes, sections, batches, subjects, assignments, timetable, exams and results |
| Student services | Student records, attendance, student/parent portal and certificates |
| Finance | Fee demands, collections, receipts, refunds/concessions, accounting, GST summaries, bank reconciliation and closing |
| Human resources | Staff records, attendance, leave, holidays, salary assignments, payroll, payslips and self-service |
| Library | Catalogue, physical copies, issue and return |
| Transport | Vehicles, drivers, routes, stops, student allocations, charges, maintenance and reports |
| Canteen/mess | Menus, meal sessions, subscriptions, attendance, orders, settlements and fulfilment |
| Inventory | Suppliers, purchase requests, receiving, stock movements, issues, returns, invoices and settlements |
| Hostel | Buildings, rooms, beds, reservations, stays, visitors/gate logs and hostel finance |
| Communications | In-app inbox/read tracking and queued email/SMS/WhatsApp delivery through configured providers |
| Reporting | Operational and financial dashboards/reports available to the user's role and release |

---

## 2. Requirements and preparation

### 2.1 Windows computer

Prepare:

- Windows 10/11.
- PHP 8.3 or newer.
- MariaDB 10.11 or newer (or a database version explicitly verified by the project).
- PHP PDO and the MariaDB/MySQL PDO driver, plus all extensions required by the repository's CI workflow.
- Git for Windows.
- Visual Studio Code or another text editor.
- Chrome, Edge or another modern browser.

A local stack such as Laragon or XAMPP may be used only if its bundled PHP and database versions meet the project's requirements. Do not assume an older bundled version is compatible.

### 2.2 Hostinger

Before deployment, confirm that the specific hosting plan supports:

- PHP 8.3+ and the required PHP extensions.
- MariaDB/MySQL database access and the required version.
- HTTPS/SSL.
- A configurable document root, preferably pointing to the project's `public/` directory.
- SFTP or SSH (strongly preferred).
- Sufficient disk space and upload limits.
- Scheduled tasks/cron if the release uses them for background work.

Hostinger's available controls vary by plan. Verify them in hPanel rather than assuming a feature is available.

### 2.3 Obtain the source

Repository: https://github.com/pranavtrivedi1987/Education_ERP

For an authorized GitHub user, clone the repository:

```bash
git clone https://github.com/pranavtrivedi1987/Education_ERP.git
cd Education_ERP
```

If the repository is private, authenticate using an authorized GitHub account. Never put a personal access token into a public URL, source file or screenshot.

---

## 3. Install and run locally on Windows

### 3.1 Install the local stack

1. Install a local development stack that supplies a supported PHP runtime and MariaDB/MySQL.
2. Start the web server and database services.
3. Open PowerShell or Command Prompt.
4. Check PHP:

```powershell
php -v
php -m
```

5. Confirm PHP is 8.3 or newer.
6. Confirm PDO and the MySQL/MariaDB PDO driver are enabled. Check the CI workflow for the complete extension list.
7. Check the database server version using its SQL console:

```sql
SELECT VERSION();
```

Do not proceed with an unsupported runtime.

### 3.2 Put the project in a working directory

For example, use `C:\dev\Education_ERP`. Clone or extract the entire repository there. Do not put the working copy in a publicly served folder or a folder shared with untrusted users.

### 3.3 Create a dedicated development database

Use the local database administration tool, or execute the following after confirming the database/user do not already exist:

```sql
CREATE DATABASE education_erp_dev
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'education_erp'@'localhost'
  IDENTIFIED BY 'REPLACE_WITH_A_LONG_LOCAL_PASSWORD';

GRANT ALL PRIVILEGES ON education_erp_dev.* TO 'education_erp'@'localhost';
FLUSH PRIVILEGES;
```

Use a dedicated database account, not the database root account. The password above is a placeholder; replace it.

### 3.4 Configure the environment

1. Copy `.env.example` to `.env` in the project root.
2. Open `.env` in a text editor.
3. Set local values similar to these examples, while retaining all other required keys from the actual `.env.example`:

```dotenv
APP_NAME="Education ERP"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost
APP_TIMEZONE=Asia/Kolkata
APP_LOCALE=en
APP_FALLBACK_LOCALE=en

# Replace with a unique, long random secret.
APP_KEY=GENERATE_A_UNIQUE_RANDOM_SECRET

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=education_erp_dev
DB_USERNAME=education_erp
DB_PASSWORD=YOUR_LOCAL_DB_PASSWORD
DB_CHARSET=utf8mb4

SESSION_DRIVER=file
SESSION_SECURE_COOKIE=false
INSTALLER_ENABLED=true
```

4. Generate a unique random application key. Do not use the placeholder.
5. Never commit `.env` or share its contents. Keep it outside the public web root.

### 3.5 Point the web server to `public/`

The web server's document root must be the project's `public/` directory, not the repository root. For an Apache virtual host, the document root would be similar to:

```apache
DocumentRoot "C:/dev/Education_ERP/public"
<Directory "C:/dev/Education_ERP/public">
    AllowOverride All
    Require all granted
</Directory>
```

Adapt paths and rewrite configuration to your local server. Keep `app/`, `config/`, `database/`, `storage/`, `tests/`, `scripts/`, `.env` and backups outside the publicly served directory.

### 3.6 Install the database

For a brand-new, empty development database:

1. Open the local site.
2. Use `/install` only if the installer is enabled and its preflight checks pass.
3. Follow the installer's database and initial organization steps.
4. Create the first administrator account through the installer.
5. Save the credentials securely.

The installer is for initial installation, not an upgrade tool. Never point it at an existing production database.

If you are deliberately running migrations from the command line, the repository documents:

```bash
php bin/migrate.php migrate
```

Run this against the intended development database only. Do not use it on production without a reviewed backup, release plan and migration verification.

### 3.7 Run checks and open the site

From the repository root:

```bash
php scripts/lint.php
php tests/run.php
```

Resolve failures before proceeding. Confirm that the web server and command-line PHP are both using supported versions and that their enabled extensions are consistent.

Open the local hostname configured in the web server, for example `http://localhost` or `http://education-erp.test`. Sign in with the administrator account created during installation. Do not assume a default username/password.

### 3.8 Local testing and reset safety

Use a disposable development database for experiments. Export anything needed before resetting. Never run a reset, installer or test suite against the production database.

---

## 4. First-time institution setup

Perform setup in this order:

1. Create or verify the tenant/customer organization.
2. Create the institution and campus/branch records.
3. Enter institution name, address, contact details, timezone and locale.
4. Create the academic year and terms with correct dates.
5. Create programs/classes, sections/divisions, batches and subjects.
6. Assign teachers to the correct subjects/classes.
7. Create user accounts for administrators and staff.
8. Create roles based on job responsibilities and grant the minimum required permissions.
9. Configure fee heads, fee plans, due dates, payment methods and receipt numbering.
10. Configure finance accounts and have the chart of accounts reviewed.
11. Configure staff categories, holidays, leave entitlements and salary structures.
12. Set up optional library, transport, hostel, canteen and inventory master data.
13. Create clearly marked dummy records and test end-to-end workflows.
14. Remove test data using approved application procedures before production use.

### 4.1 Suggested roles

| Role | Typical responsibilities |
|---|---|
| Super administrator | Platform setup, organization configuration and security administration |
| Principal/institution head | Academic oversight and authorized institution reports |
| Admissions staff | Inquiries, applications, documents and enrollment |
| Teacher | Assigned classes/subjects, timetable, attendance and permitted assessment entry |
| Accountant/cashier | Fee demands, collections, receipts and approved finance tasks |
| HR/payroll officer | Staff records, attendance, leave and payroll |
| Librarian | Catalogue, issue and return |
| Transport manager | Fleet, routes, student allocations and maintenance |
| Hostel warden | Room/bed occupancy, stays, visitors and gate records |
| Canteen operator | Menus, meal sessions, subscriptions, orders and fulfilment |
| Inventory officer | Suppliers, purchase requests, receiving, stock and issues |
| Parent/student | Only permitted data for the linked student |

Adapt roles to institution policy. Test with non-admin accounts. Hiding a menu is not sufficient; the server must also reject unauthorized actions.

---

## 5. Deploy safely on Hostinger

**Important:** If WordPress currently runs on the domain, do not overwrite it as the first step. Deploy the ERP to a staging subdomain, test it, then switch the live domain. Keep the WordPress files and database available for rollback.

### 5.1 Phase A — back up WordPress

1. Record the current domain DNS records, hosting plan, PHP version, document root, SSL status and WordPress database details.
2. In Hostinger hPanel, create a full website/files backup.
3. Export the WordPress database separately.
4. Download both backups to your computer.
5. Save a private copy of `wp-config.php` and note the original document root.
6. Confirm the backup files exist and the SQL export is non-empty.
7. Ideally restore the backup to a temporary location to prove it works.
8. Do not delete or overwrite the live WordPress directory or database.

### 5.2 Phase B — create staging

1. Create a staging subdomain, for example `erp-test.yourdomain.example`, or use a temporary Hostinger domain.
2. Enable HTTPS/SSL for the staging hostname.
3. Create a new, empty database and dedicated database user in hPanel.
4. Save the database host, name, username and password securely.
5. Upload the ERP source to a private application directory, preferably outside `public_html`.
6. Configure the staging site's document root to point to the project's `public/` directory.

If the plan does not allow changing the document root, keep the complete application in a private sibling directory and place only the contents of the project's `public/` directory in the web root. Adjust the public entry point's bootstrap paths only if required by the repository's deployment layout. Preserve the original relative structure and test it carefully. Do not expose the repository root.

Never place `.env`, `.git`, tests, backups, logs or private documents in a publicly browsable directory.

### 5.3 Phase C — PHP, database and environment configuration

1. Select PHP 8.3+ for the staging domain.
2. Enable the extensions required by the project. Check the repository CI workflow for the authoritative list.
3. Confirm the database version is supported.
4. Copy `.env.example` to `.env` in the private application directory.
5. Set staging values similar to the following, while retaining every other required setting:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://erp-test.yourdomain.example
APP_TIMEZONE=Asia/Kolkata
APP_KEY=YOUR_UNIQUE_RANDOM_SECRET

DB_CONNECTION=mysql
DB_HOST=HOSTING_DATABASE_HOST
DB_PORT=3306
DB_DATABASE=HOSTING_DATABASE_NAME
DB_USERNAME=HOSTING_DATABASE_USER
DB_PASSWORD=HOSTING_DATABASE_PASSWORD
DB_CHARSET=utf8mb4

SESSION_DRIVER=file
SESSION_SECURE_COOKIE=true
INSTALLER_ENABLED=true
```

6. Generate a unique production-grade application key. Do not reuse the local key or a sample value.
7. Use a database account restricted to the ERP database, not a hosting/database administrator account.
8. Keep sessions, logs, backups and private uploads outside the public document root.
9. Set restrictive file and directory permissions so only the application process can write where necessary.

### 5.4 Phase D — install and test staging

1. Confirm the staging database is empty and dedicated to staging.
2. Open the staging URL and run `/install` only if enabled and preflight checks pass.
3. If SSH is available and the release procedure calls for it, run the documented migration command from the application directory against staging:

   ```bash
   php bin/migrate.php migrate
   ```

4. Run the repository's syntax, test, migration/schema/seed/tenant-isolation and installer verification checks where available.
5. Complete the module acceptance checklist in Section 13 with test records.
6. Test login, logout, role permissions, tenant isolation, private file access, session expiry, HTTPS, uploads and reports.
7. Test external notification delivery only after provider credentials and consent are configured.
8. Disable/lock the installer after successful setup. Verify that `/install` cannot be used to reinstall the application.

### 5.5 Phase E — live cutover

1. Choose a maintenance window and notify users.
2. Stop new transactions during the final cutover.
3. Take a fresh full WordPress files and database backup immediately before the change.
4. Prepare a separate ERP production database. Do not reuse staging.
5. Deploy the exact tested release into a new private release directory.
6. Configure production `.env`: `APP_ENV=production`, `APP_DEBUG=false`, HTTPS `APP_URL`, unique `APP_KEY`, production database credentials and secure cookies.
7. Confirm only `public/` is web-accessible.
8. Run approved production migrations only after a backup and explicit go/no-go review. Do not run the installer against an existing database.
9. Switch the domain's document root/site mapping to the tested ERP public directory.
10. Keep the previous WordPress root and database untouched.
11. Verify SSL, HTTPS redirection, login, logout, session cookies, uploads and representative workflows.
12. Retain WordPress backups and files until the ERP has passed the agreed stabilization period.

### 5.6 Roll back to WordPress

1. Put the ERP into maintenance mode or stop users from creating new transactions.
2. Record the rollback time and export any ERP data created after cutover if it must be retained.
3. Restore the domain's document root/site mapping to the original WordPress directory.
4. Restore the original WordPress database only if it was changed or damaged; do not overwrite it unnecessarily.
5. Verify the WordPress homepage, admin login, media, forms and SSL.
6. Keep ERP files and its database intact for diagnosis.

A code rollback does not automatically reverse ERP transactions. DNS-based changes may take time to propagate. A hosting-level document-root switch is preferable when available.

---

## 6. Update a live installation and roll back

For every application update:

1. Confirm the changes are merged into the main branch and the CI checks pass.
2. Read release notes and identify database migrations and configuration changes.
3. Back up the production database and private uploaded files.
4. Deploy the release to staging first.
5. Compare the new `.env.example` with the production `.env`; add only newly required keys.
6. Never overwrite production secrets with example values.
7. Run syntax/tests and migrations against staging.
8. Test the changed workflow and sample unaffected critical workflows.
9. Schedule maintenance and take a final pre-deployment backup.
10. Deploy the tested release and run only documented migrations.
11. Verify logs, authentication, database access, file storage and critical transactions.
12. Keep the previous release and backups until the new version is stable.

Never run automated test suites against the production database.

---

## 7. Operating rules for all users

- Confirm tenant, institution, campus, academic year and date range before saving.
- Configure master data before entering transactions.
- Search for an existing student/staff/supplier record before creating a duplicate.
- Use draft, review, approve, post and finalize stages where the workflow provides them.
- A posted payment is different from an expected payment or draft entry.
- Correct posted financial records using authorized reversal/refund/adjustment workflows; do not silently delete audit-relevant records.
- Reconcile cash and bank totals regularly.
- Keep student, parent, staff, payroll and identity documents restricted.
- Verify parent/student and staff account links carefully.
- Export reports only for authorized purposes and store them securely.
- Use individual user accounts; never share administrator credentials.

---

## 8. Module-by-module user guide

The workflows below describe safe operational sequences. Actual button names can vary by release. Start with one test record before bulk operations.

### 8.1 Platform administration and institution setup

**Purpose:** organization structure, access control, configuration and announcements.

1. Sign in using the authorized platform administrator account.
2. Create or verify tenant, institution and campus records.
3. Enter organization identity, contact details, timezone and locale.
4. Create individual user accounts.
5. Create roles matching real job responsibilities.
6. Assign only the permissions required by each role.
7. Assign users to the correct organization/campus context.
8. Configure academic catalogues and shared master data.
9. Create a test announcement and verify its intended audience.
10. Sign in with each test role and confirm unauthorized screens and actions are blocked.

Review active users and permissions at least once per term. Keep the highest-privilege accounts limited to trusted administrators.

### 8.2 Admissions

**Purpose:** prospective student inquiry through application, assessment, documents, charges and enrollment.

1. Confirm the intake/academic year and program/class.
2. Search for an existing applicant before creating a new inquiry.
3. Record applicant and guardian details.
4. Record follow-up activity and progress the inquiry through the available pipeline.
5. Convert the inquiry to an application when appropriate.
6. Select the correct institution, academic year and program/class.
7. Upload required documents using private document storage.
8. Review documents and mark verification only after checking them.
9. Schedule or record an assessment/interview and its outcome.
10. Create the applicable admission demand; verify amount and due date.
11. Record payment through the authorized workflow and issue the receipt.
12. Process approved concession/refund using the relevant workflow.
13. Complete enrollment after the required checks and approvals.
14. Verify the student is in the correct academic year, class and section.

Restrict identity documents. Never mark documents verified without review or enroll into the wrong academic year.

### 8.3 Academics — years, programs, classes and subjects

1. Create the academic year/term and set start/end dates.
2. Create programs/classes for the period.
3. Create sections/divisions and batches as required.
4. Create subjects and assign them to the correct class/program.
5. Assign teachers to subjects, sections and batches.
6. Review the academic structure with the coordinator before enrolling students.

Avoid changing academic year dates or moving students after attendance, timetable or exam transactions exist unless an approved correction process is followed.

### 8.4 Timetable and subject assignments

1. Confirm the term, class/section, subjects and teacher assignments.
2. Prepare the weekly timetable with day, period, subject, teacher and room where supported.
3. Check for teacher/class timetable conflicts.
4. Publish or share the timetable using the available workflow.
5. Verify visibility using a teacher/student/parent test account where permitted.

### 8.5 Examinations and results

1. Confirm academic year, class/section and subjects.
2. Create the examination/assessment and schedule.
3. Set maximum marks, passing rules and grading configuration where available.
4. Enter marks only for assigned classes/subjects.
5. Review missing marks, out-of-range marks and absent entries.
6. Submit for review/approval where the workflow provides it.
7. Finalize/publish results only after authorization.
8. Verify published results through permitted portal accounts.

Treat result finalization as controlled. Use an approved correction process for results already published.

### 8.6 Student records and attendance

1. Confirm student enrollment and class/section.
2. Open attendance for the correct date and class/section.
3. Mark each student's status according to institution policy.
4. Review omissions and totals before submitting.
5. Correct errors through the authorized correction process.
6. Run attendance summaries and investigate unusual absences.

Check date and class carefully before bulk attendance submission.

### 8.7 Student and parent portal

1. Create/activate the portal account through the authorized workflow.
2. Link the parent to the correct student/enrollment.
3. Test using a parent/student account, not an administrator account.
4. Confirm only permitted and published/finalized information is visible.
5. For fees, verify demanded, paid and outstanding amounts, due dates and demand status.
6. Confirm only posted payments count as paid.
7. Attempt no unauthorized access; verify the account cannot view another student's record.

Deactivate access when the relationship or enrollment no longer permits it. Do not share parent accounts across unrelated families.

### 8.8 Certificates and student documents

1. Search for the student and verify spelling, enrollment, class, year and institution.
2. Select the correct certificate type.
3. Enter only verified facts.
4. Check wording, date, signatory and certificate numbering.
5. Preview and have an authorized staff member review.
6. Issue/print and verify the certificate register entry.
7. Use the institution's approval/audit process for corrections or reissues.

Do not issue a transfer certificate until status and required clearances are checked.

### 8.9 Finance — fees, demands and collections

1. Configure fee heads, plans, due dates and class/program rules.
2. Confirm the student's enrollment and fee-plan eligibility.
3. Generate a demand for the correct student, term and fee head.
4. Review amount, concession and due date.
5. Record payment against the correct demand using the approved method.
6. Verify receipt number, amount, date and allocation.
7. For partial payment, verify the remaining balance.
8. Process refunds/concessions only with approval and through the dedicated workflow.
9. Run collection, outstanding and due reports.
10. Reconcile totals with cash/bank records.

A demand is an amount billed; a payment is money received. Do not mark a demand paid because money is merely expected.

### 8.10 Finance — accounting and statements

1. Have the finance owner review the chart of accounts and opening balances.
2. Confirm each account's type and purpose.
3. Enter journals with date, reference and narration.
4. Ensure total debits equal total credits.
5. Review before posting.
6. Use reversal workflows to correct posted journals.
7. Run the trial balance and investigate unexpected balances.
8. Review income statement and balance sheet for the correct period.
9. Complete year-end close only after reconciliation and finance approval.

Have an accountant validate account mappings, opening balances, tax treatment and statutory reporting before relying on statements.

### 8.11 GST and supplier tax records

1. Maintain supplier legal name, GSTIN and place-of-supply details.
2. Register supplier invoices against the appropriate purchase/receipt where supported.
3. Check taxable value and CGST/SGST/UTGST or IGST split.
4. Classify input GST credit eligibility correctly.
5. Review period and place-of-supply summaries with the accountant.

These summaries are not a substitute for statutory filing or tax advice. Validate decisions against current Indian rules.

### 8.12 Bank reconciliation

1. Select the correct bank/cash ledger and statement period.
2. Enter statement lines manually or import the supported CSV format.
3. Match statement lines to ledger transactions.
4. Investigate unmatched, duplicate and amount/date discrepancies.
5. Review the reconciliation difference and obtain approval.
6. Retain the source statement and reconciliation evidence securely.

### 8.13 HR — staff directory and employment

1. Create staff records with approved staff identifiers.
2. Enter employment, designation, department and joining/status details.
3. Restrict identity, contact and compensation data.
4. Assign the staff role and self-service permissions.
5. Search for duplicates before creating a new employee.

### 8.14 HR — attendance, leave and holidays

1. Configure leave categories and entitlement rules.
2. Enter the institution holiday calendar.
3. Record staff attendance for the correct date/department.
4. Staff submit leave requests through the permitted workflow.
5. Approvers check dates, balances and supporting reasons.
6. Approve/reject and verify entitlement balances.
7. Review attendance and leave summaries before payroll.

### 8.15 Payroll and payslips

1. Configure salary assignments and effective dates.
2. Confirm attendance, approved leave and applicable deductions.
3. Generate payroll for the correct period.
4. Review gross pay, deductions and net pay for each employee.
5. Approve/finalize payroll under the institution's authorization policy.
6. Record payroll payments and verify the payment register.
7. Generate payslips and deliver them only to the employee or authorized HR staff.
8. Review payroll accounting and reversal workflows with the finance owner.

**Known scope caution:** Do not assume PF, ESI, TDS statutory remittance or historical payroll backfill is implemented. Validate statutory calculations/remittances separately with a qualified payroll professional before production use.

### 8.16 Staff self-service

1. Activate the account and link it to the correct staff record.
2. Test login as that staff member.
3. Verify access is limited to their own permitted information.
4. Test leave submission and approver visibility.
5. Confirm the account cannot browse other employees' personal or payroll data.

### 8.17 Library

1. Create catalogue records with title, author and category/classification details.
2. Add each physical copy as a separately tracked copy.
3. Confirm copy availability before issuing.
4. Issue to the correct student and verify due date.
5. Process return against the correct issue/copy.
6. Review overdue, issued and available-copy reports.

Track each physical copy separately, even where several copies share one catalogue title.

### 8.18 Transport

1. Register vehicles and fleet details.
2. Create driver records and maintain compliance information.
3. Create routes and ordered stops.
4. Allocate students to the correct route/stop.
5. Configure transport charges and collect through approved finance workflows.
6. Record maintenance and compliance renewals.
7. Review route, allocation, fleet and collection reports.

Keep vehicle documents and student transport details private. Verify pickup/drop locations before publishing allocations.

### 8.19 Canteen and mess

1. Create menu categories and menu items.
2. Configure meal sessions and schedules.
3. Create student meal subscriptions with effective dates.
4. Record meal attendance against the correct session and student.
5. Capture orders and verify items, quantities, prices and account.
6. Record settlement and verify outstanding balances.
7. Process order fulfilment through the auditable workflow.
8. Review meal attendance, orders, settlements and accounting reports.

Check session date and subscription validity to avoid duplicate meal attendance.

### 8.20 Inventory and purchasing

1. Create suppliers, item categories, stock items and locations.
2. Enter verified opening stock with a date and supporting record.
3. Raise purchase requests with item, quantity, reason and expected cost.
4. Submit for approval.
5. Record goods received against the approved request/order, including actual quantity and discrepancies.
6. Register supplier invoices against received purchases where supported.
7. Validate supplier GSTIN, place of supply, taxable value and tax split.
8. Classify input GST eligibility and asset reclassification appropriately.
9. Record stock adjustments, issues and returns with reasons.
10. Review stock movement and low-stock alerts.
11. Record supplier settlements and reconcile with finance.

Never change stock quantity without a traceable movement or adjustment.

### 8.21 Hostel and residential operations

1. Create hostel buildings and rooms.
2. Define beds/capacity and occupancy rules.
3. Create student reservations and verify dates/availability.
4. Complete check-in and record the stay.
5. Use the transfer workflow for room/bed changes.
6. Complete check-out and confirm the bed is released.
7. Register visitors and route through warden approval.
8. Record gate check-in/check-out according to campus policy.
9. Configure hostel fee plans, demands and collections.
10. Review occupancy, stay, visitor, gate and fee reports.

Never exceed bed capacity. Treat visitor and gate logs as sensitive safety records.

### 8.22 Announcements and notifications

1. Create an announcement with title, message, intended audience and publication window where supported.
2. Preview the audience before publishing.
3. Publish and verify the in-app inbox/read tracking.
4. Before enabling email/SMS/WhatsApp, obtain appropriate consent and configure a provider.
5. Test delivery to an authorized test recipient.
6. Monitor failed/retried deliveries and investigate provider responses.

See Section 9 for provider configuration. Provider credentials must remain in environment configuration, not source code.

### 8.23 Dashboards and reports

1. Select the correct tenant, institution, campus, academic year and date range.
2. Review the dashboard summary.
3. Open source transactions behind unexpected totals.
4. Compare summary totals with posted source records.
5. Export only when authorized.
6. Store exports securely and delete them according to retention policy.

If a report is not visible, it may not be implemented in that release or the user's role may lack permission. Do not assume a missing menu is a user error.

---

## 9. Notifications and external communication providers

The application supports an in-app notification inbox/read tracking and a queued delivery mechanism. The native provider adapters support:

| Channel | Provider | Setup required |
|---|---|---|
| Email | Resend | Provider account/API token, verified sender/domain and environment configuration |
| Email | SendGrid | Provider account/API token, verified sender/domain and environment configuration |
| SMS | Twilio | Account SID, auth token, approved sender/number and recipient formatting |
| WhatsApp | Meta WhatsApp Cloud API | Meta app/business setup, phone number ID, access token, approved templates where required and recipient consent |
| Generic gateway | Existing HTTPS gateway | Channel-specific HTTPS endpoint and token as configured by the application |

The precise environment variable names and defaults are documented in the checked-out repository's `.env.example`. Current provider configuration keys include:

- Email: `NOTIFY_EMAIL_PROVIDER`, `NOTIFY_FROM_EMAIL`, `NOTIFY_EMAIL_TOKEN`, `NOTIFY_EMAIL_ENDPOINT`
- SMS: `NOTIFY_SMS_PROVIDER`, `NOTIFY_SMS_ACCOUNT_SID`, `NOTIFY_SMS_AUTH_TOKEN`, `NOTIFY_SMS_FROM`, `NOTIFY_SMS_ENDPOINT`
- WhatsApp: `NOTIFY_WHATSAPP_PROVIDER`, `NOTIFY_WHATSAPP_TOKEN`, `NOTIFY_WHATSAPP_PHONE_NUMBER_ID`, `NOTIFY_WHATSAPP_API_VERSION`, `NOTIFY_WHATSAPP_ENDPOINT`

Use the exact variable spelling and supported values in the deployed release's `.env.example`. Do not paste secrets into GitHub, tickets or chat. External delivery requires real provider accounts, credentials, verified sender identities, consent and provider-side approvals. Code support does not create provider accounts or credentials.

Operational test:

1. Configure a single channel in staging.
2. Use a test recipient whose consent has been obtained.
3. Send one test message.
4. Check the application delivery status and provider-side logs.
5. Test retry/failure handling without sending repeated messages to real recipients.
6. Configure production only after staging passes.

---

## 10. Daily, monthly and annual routines

### Daily

- Review new admissions inquiries and applications.
- Record student and staff attendance.
- Post collections and issue receipts.
- Process library issues/returns and applicable transport, canteen, inventory and hostel events.
- Review urgent announcements and notification failures.

### Weekly

- Review admissions pipeline, attendance exceptions and outstanding fees.
- Review low-stock alerts and purchase requests.
- Review transport maintenance/compliance and hostel occupancy/visitor logs.
- Review leave requests and staff attendance exceptions.

### Monthly

- Reconcile bank statements and cash collections.
- Review payroll and payslip register.
- Review fee arrears, concessions/refunds and canteen/transport/hostel settlements.
- Review GST purchase summaries with the finance owner.
- Review user accounts and permissions.

### Term/academic year

- Set up new academic year and terms before promotions/enrollment.
- Review class/section/subject/teacher assignments and timetable.
- Schedule exams, review marks and approve results before publication.
- Review certificate numbering and records.
- Complete finance year-end close only after reconciliation and approval.
- Archive records under the institution's retention policy.

---

## 11. Security and production readiness

Before real student or financial data is entered, verify every item:

- [ ] HTTPS is enabled and enforced.
- [ ] `APP_ENV=production` and `APP_DEBUG=false`.
- [ ] A unique, strong `APP_KEY` is configured and stored securely.
- [ ] Production database uses a dedicated least-privilege user.
- [ ] Web document root exposes only `public/`.
- [ ] Source, `.env`, logs, sessions, backups and private files are outside the public web root.
- [ ] Session cookies are secure on HTTPS; session storage is private and writable only by the application.
- [ ] Installer is disabled/locked after first setup.
- [ ] Private uploaded documents cannot be fetched by guessing a URL.
- [ ] Tenant/institution/campus and role checks are tested with separate accounts.
- [ ] CSRF protection, password hashing, prepared statements, output escaping and audit controls remain enabled.
- [ ] Backups include database and private uploaded files.
- [ ] Backups are encrypted and stored separately from the hosting account.
- [ ] A restore test has been completed in a separate environment.
- [ ] Notification secrets are environment-only and delivery consent is in place.
- [ ] Production errors are logged privately, not displayed.
- [ ] PHP/MariaDB versions and extensions match the tested release.
- [ ] CI and staging acceptance tests pass before every release.
- [ ] Original WordPress files/database remain available until cutover is accepted.

A backup that has never been restored is not a proven recovery plan. Schedule and document restore tests.

---

## 12. Troubleshooting

| Symptom | Checks and action |
|---|---|
| Blank page or HTTP 500 | Inspect private PHP error logs; verify PHP version/extensions and file permissions. Keep production debug off. |
| Database connection failure | Verify host, port, database, username, password and grants; use the exact DB host supplied by hPanel. |
| Installer preflight fails | Check PHP/extensions, database reachability, writable private storage/session paths and empty target database. |
| Application pages return 404 | Confirm web root points to `public/` and required rewrite rules are enabled. |
| CSS/JS missing | Check `APP_URL`, HTTPS scheme, public asset paths and browser console. |
| Private documents cannot upload/open | Check private storage path, permissions, upload limits and authorization. Do not move private files into public folders as a workaround. |
| Login/session repeatedly expires | Check session driver, private session directory, HTTPS secure-cookie setting and server time. |
| Notification not delivered | Check provider, credentials, endpoint, sender verification, recipient format, consent, provider logs and retry status. |
| Financial totals differ | Check date range/institution, posted versus draft transactions, reversals, partial payments and reconciliation state. |

When reporting a defect, provide the release/commit, module, user role, institution/campus context, steps to reproduce, expected result, actual result and sanitized error log. Never include passwords, tokens, student identity documents or other personal data.

---

## 13. Go-live acceptance checklist

Complete with test data and separate role accounts. Record tester, date and result.

- [ ] Administrator can sign in, configure institution and create a restricted user.
- [ ] Non-admin cannot access unauthorized modules or another institution's data.
- [ ] Admissions inquiry can progress to application, document review and enrollment.
- [ ] Student appears in the correct academic year, class and section.
- [ ] Teacher can access only assigned classes and record attendance where permitted.
- [ ] Exam marks can be entered, reviewed and published/finalized with permissions.
- [ ] Parent/student sees only the linked student's permitted information.
- [ ] Fee demand, partial/full payment, receipt, balance and refund/concession are verified.
- [ ] Accounting journals balance; reversal, trial balance and statements are reviewed by finance.
- [ ] Staff leave/attendance and payroll review work as expected; payslip visibility is restricted.
- [ ] Library issue/return updates the correct physical copy.
- [ ] Transport allocation, fees and maintenance reports are verified.
- [ ] Canteen subscription, meal attendance, order, settlement and fulfilment are verified.
- [ ] Inventory purchase request, approval, receiving, stock movement, invoice and settlement are verified.
- [ ] Hostel reservation, check-in, transfer, check-out, visitor and gate logs are verified.
- [ ] Certificate preview, issuance and register are checked.
- [ ] In-app notifications work; external provider delivery is tested after credentials and consent are configured.
- [ ] Database and private-file backups are created and a restore is tested.
- [ ] Installer is disabled, HTTPS is enforced and production debug output is off.
- [ ] WordPress rollback path is documented and backups are accessible.

## Repository commands and references

Repository: https://github.com/pranavtrivedi1987/Education_ERP

Syntax check:

```bash
php scripts/lint.php
```

Native test suite:

```bash
php tests/run.php
```

Explicit migration command (development/staging, or production only under an approved release plan):

```bash
php bin/migrate.php migrate
```

Also review the checked-out release's:

- `README.md`
- `.env.example`
- CI workflow definitions
- Installer and database verification scripts
- Migration files and release/PR notes

**Final note:** This manual is an implementation and operating aid. It is not a substitute for institution policy, professional accounting/payroll/tax review, hosting-provider support or a formal security audit.
