# Education ERP

A modular, white-label ERP platform for schools, colleges, educational trusts, and multi-campus education groups.

Education ERP is being developed as an independent product with institution-aware workflows, tenant isolation, configurable branding, and a PHP/MariaDB application architecture.

> **Project status:** Active development. The repository contains a growing set of working ERP modules, but it is not yet represented as a production-ready, generally available commercial release. Review deployment and security requirements before using it with live institutional data.

## Product capabilities

The merged application currently includes the following areas:

| Area | Delivered capabilities |
| --- | --- |
| Platform and administration | Tenant/institution context, authentication, user and role administration, permissions, institution settings, academic catalogues, institution announcements, private in-app notification inbox with read tracking, and opt-in email/SMS/WhatsApp delivery queue |
| Admissions | Inquiry pipeline, applications, assessment workflow, private document handling and verification, admission fees, collections, receipts, refunds/concessions workflows, and enrollment |
| Academics | Academic terms, programs/classes and offerings, sections/divisions, batches, subject assignments, timetables, and examinations/results |
| Student services | Student attendance, student/parent portal access to permitted published/finalized information, institution-scoped bonafide/study/character/transfer certificate issuance and printable certificate register |
| Finance | Student fee demands and collections, shared payment records and receipts, admission finance workflows, institution-scoped chart of accounts, double-entry journals, reversals, trial balance, income statement and balance sheet reports, supplier GST and input-credit management summaries by reporting period and place of supply, bank reconciliation with manual or CSV statement entry and partial / split ledger matching, payroll accrual posting, and year-end closing workflow |
| Human resources | Staff directory and employment records, staff attendance, leave categories and requests, holiday calendar, leave entitlements, salary assignments, payroll snapshots, payslips, payroll payment register, attendance-based payroll deductions, and staff self-service |
| Library | Catalogue, individually tracked copies, and student issue/return circulation |
| Transport | Fleet, drivers, routes/stops, student allocations, transport fee plans and collections, maintenance, compliance records, operational reports, and CSV exports |
| Canteen and mess | Menu categories and items, scheduled breakfast/lunch/dinner sessions, student meal subscriptions, auditable meal attendance, order capture, partial/full payment settlement, accounting integration, and audited order fulfilment workflow |
| Inventory | Suppliers, categories, stock items and locations, purchase requests/approval, receiving, opening stock, stock adjustments, issues/returns, movement history, low-stock alerts, supplier invoice registration matched to received purchase-order value, supplier GSTIN and place-of-supply capture, exact GST tax split validation (CGST/SGST/UTGST or IGST), input GST credit eligibility classification and asset reclassification, and partial/full supplier settlement |
| Hostel | Buildings, rooms and beds, student reservations and stays, check-in/check-out/transfers, occupancy, hostel visitor registration and warden approval, gate check-in/check-out logs, hostel fee plans, demands, collections, and receipts |

Capabilities are permission-gated and scoped to the relevant tenant and institution. The exact available workflows should be confirmed against the current application and its tests; roadmap items are not implied to be implemented.

## Technology

- **Backend:** PHP 8.3+
- **Database:** MariaDB 10.11+
- **Database access:** PDO with native prepared statements
- **Frontend:** HTML5, CSS3, JavaScript, Bootstrap 5 local assets
- **Architecture:** Modular monolith with server-rendered application routes and REST-style endpoints where required
- **Testing:** Native PHP test runner and automated GitHub Actions checks
- **Dependencies:** Composer is not required by the current application foundation

The product is intended to support standalone institutional deployments and, subject to deployment configuration and operational validation, multi-tenant SaaS hosting.

## Tenant and institution model

The platform distinguishes three levels:

- **Tenant** — the customer organization or educational trust.
- **Institution** — a school, college, or other educational institution belonging to a tenant.
- **Campus** — a physical branch or campus within an institution.

Tenant-owned data is scoped by tenant identity. Institution-owned data is scoped by tenant and institution, with database relationships used to prevent cross-institution references. Authorization must be enforced on the server for every protected operation; hiding a navigation item is not an authorization control.

## Repository status

- Default branch: `main`
- Current state: active development; the repository has progressed beyond the earlier Phase 4K19 milestone.
- Latest merged pull request: [#86 — Production database and private-file backup runbook](https://github.com/pranavtrivedi1987/Education_ERP/pull/86).
- Recent production-hardening changes include [#85 — session secure-cookie boolean parsing](https://github.com/pranavtrivedi1987/Education_ERP/pull/85), [#84 — installer lock protection](https://github.com/pranavtrivedi1987/Education_ERP/pull/84), [#83 — private-file malware-scanner deployment guidance](https://github.com/pranavtrivedi1987/Education_ERP/pull/83), [#82 — private-storage path containment](https://github.com/pranavtrivedi1987/Education_ERP/pull/82), [#81 — soft-deleted tenant authentication protection](https://github.com/pranavtrivedi1987/Education_ERP/pull/81), and [#80 — active-campus authorization](https://github.com/pranavtrivedi1987/Education_ERP/pull/80).
- Recent finance hardening includes exact-cent accounting, bank reconciliation, cash-flow allocation, and payroll calculations in [#79 — exact-cent payroll calculations](https://github.com/pranavtrivedi1987/Education_ERP/pull/79).

Development proceeds in small, reviewable feature branches and pull requests. The main branch is the integration branch. Pull-request history is the source of truth for the latest delivered work; roadmap entries below are planned work, not proof of implementation.

## Getting started

### Requirements

- PHP 8.3 or newer
- MariaDB 10.11 or newer
- The PHP extensions required by the CI workflow
- A web server configured to serve only the `public/` directory

### Local development checks

1. Clone the repository.
2. Create a dedicated, disposable development database and a least-privilege database user.
3. Copy `.env.example` to `.env` and configure the local database connection.
4. Run the repository's syntax checks:

   ```bash
   php scripts/lint.php
   ```

5. Run the native test suite:

   ```bash
   php tests/run.php
   ```

The migration runner is available through `php bin/migrate.php migrate` for explicit CLI use. The web installer at `/install` is intended only for a new, empty database after its preflight checks pass. Never point development migrations or the installer at a live customer database.

For the authoritative environment setup and verification steps, consult the repository's [CI workflow](.github/workflows/ci.yml), migration documentation, and installer checks.

## Security and deployment principles

- Never commit `.env`, credentials, API keys, personal information, or production secrets.
- Configure the web server document root as `public/` only.
- Keep application source, configuration, sessions, logs, private documents, generated files, and backups outside the public web root.
- Enforce tenant, institution, and permission checks server-side on every protected request.
- Use prepared database statements, password hashing, secure session handling, CSRF protection, output escaping, validation, and audit logging.
- Keep uploaded documents private and unavailable until required validation and malware-scanning checks have completed.
- Use disposable databases for automated tests and development verification.
- Backups are useful only when restoration has been tested.
- Do not run migrations, installers, or deployment changes against production without an explicit, reviewed deployment plan.

## Roadmap

The product is being expanded incrementally. Areas for further delivery and refinement include:

- Additional hostel warden operations and residential services
- Canteen and mess operations
- Deeper finance, accounting, reconciliation, and statutory reporting
- Further student/parent and staff self-service capabilities
- Certificates, communication, dashboards, and advanced analytics
- Mobile experiences and external integrations
- Operational hardening, accessibility, performance, installation, backup/restore, and customer-environment validation

Roadmap entries are planned work, not commitments to a release date.

## Languages and white-label configuration

The product direction includes configurable institution identity and branding, including product/institution name, logo, favicon, colors, language, currency, timezone, and document numbering. English, Gujarati, and Hindi are intended initial language options. Availability and completeness should be verified in the current application before deployment.

## Licensing

This repository is proprietary. No open-source license is granted by the presence of source code in this repository. Commercial use, distribution, sublicensing, and customer licensing require the appropriate written authorization from the rights holder.
