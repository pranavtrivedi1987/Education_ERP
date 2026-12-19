# Production validation and restore-drill sign-off

This checklist is an operator-controlled release gate. CI proves that the repository can
migrate a fresh MariaDB instance and that an encrypted database/private-file backup can be
decrypted and restored into a separate disposable database. It does **not** prove that a
particular institution's hosting, credentials, storage, DNS, mail, payment, scanner, or
backup destination is correctly configured.

Do not run this checklist against live customer data until the institution has approved a
maintenance window, named an operator, and authorized the exact deployment plan. Never use
the production database or production private-file directory as a restore-test target.

## 1. Pre-deployment evidence

- [ ] Record the exact release commit and reviewed pull requests.
- [ ] Confirm the hosting runtime meets PHP 8.3+ and MariaDB 10.11+ requirements.
- [ ] Confirm the web-server document root is only the application's `public/` directory.
- [ ] Confirm `.env`, sessions, logs, caches, backups, and `storage/private/` are outside
      the public web root and have restrictive ownership/permissions.
- [ ] Confirm HTTPS, secure session cookies, security headers, mail transport, scheduled
      jobs, outbound integrations, and malware-scanner configuration.
- [ ] Confirm tenant-specific data processing, retention, and access policies with the
      institution's authorized administrator.
- [ ] Review pending migrations and obtain explicit written production migration approval.

## 2. Paired backup evidence

- [ ] Put the application into the approved maintenance/read-only state to stop writes.
- [ ] Create one timestamped backup set containing the full MariaDB dump, `.env`, and the
      complete `storage/private/` directory, following
      [database backup and restore runbook](database-backups-and-restore.md).
- [ ] Verify the checksum manifest and authenticated decryption on a controlled restore host.
- [ ] Transfer the complete set to the approved off-site destination and verify it there.
- [ ] Confirm the decryption identity is stored separately from both the application host
      and backup destination.
- [ ] Record backup timestamp, destination, operator, and checksum-manifest digest.
- [ ] Reopen writes only after both database and private-file backup artifacts are confirmed.

## 3. Isolated restore drill

- [ ] Restore the database into a newly created isolated database on a staging/restore host.
- [ ] Restore `.env` and private files into a separate application directory; repoint its
      database configuration to the isolated database before starting the application.
- [ ] Confirm migration inventory, tenant/institution records, users, roles, and permissions.
- [ ] Reconcile private-file registry rows with restored files; investigate missing/orphaned
      files and confirm path containment.
- [ ] Confirm pending/error/quarantined uploads remain unavailable and are re-scanned as
      required; never mark them clean merely to pass validation.
- [ ] Sign in using a designated staging account and exercise representative read-only
      admissions, student, staff, finance, attendance, and reporting workflows.
- [ ] Record elapsed restore time, validation results, exceptions, and evidence location.

## 4. Go-live decision and rollback

- [ ] Institution owner accepts the validation evidence and unresolved risks in writing.
- [ ] Record agreed recovery point objective (RPO) and recovery time objective (RTO).
- [ ] Confirm rollback steps, responsible operator, communication channel, and decision
      authority before deployment.
- [ ] Apply production migrations or deploy only under the separately approved change plan.
- [ ] Run post-deployment smoke checks without exposing real student/staff data in logs.
- [ ] Monitor application errors, database health, private storage, scheduled jobs, and
      backup transfer/alerts through the agreed observation period.

## 5. Sign-off record

Complete this record for each institution/environment; do not invent or assume sign-off.

| Field | Recorded value |
| --- | --- |
| Institution / environment | |
| Release commit | |
| Backup set timestamp and off-site location | |
| Backup checksum verification | |
| Isolated restore date and duration | |
| Database and private-file reconciliation | |
| RPO / RTO | |
| Open exceptions / accepted risks | |
| Operator and validation evidence location | |
| Institution approver and approval date | |
| Production change authorization reference | |

A blank sign-off record means production validation is outstanding. CI success or a completed
staging restore must never be represented as production approval.
