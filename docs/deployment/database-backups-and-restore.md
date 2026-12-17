# Production database and private-file backups

A recoverable Education ERP deployment needs a coordinated backup of **both** the MariaDB
database and the application's private files. The database contains the file registry and
storage keys; the corresponding documents live under `storage/private`. A database-only
backup is not a complete recovery point.

This runbook is an operator procedure. It does not install a scheduler, create credentials,
or configure off-site storage on the hosting server.

## 1. Backup scope and prerequisites

Back up all of the following from the same recovery point:

- The complete application database, including schema, data, triggers, routines, and events.
- The application `.env` file, especially `APP_KEY` and database configuration.
- The complete `storage/private/` directory, including admission and transport attachments.

Do not back up session files, transient logs, or caches as a substitute for the data above.
Keep application code and deployment configuration in version control separately.

Before the paired database and file backups, briefly put the application into maintenance
mode or otherwise stop writes and uploads. This prevents a replacement/deletion or upload
from occurring between the database snapshot and private-file archive. Keep the pause short,
and verify both backup commands complete before reopening writes.

Use a dedicated backup database account with only the privileges needed for dumps (including
reading tables and views and reading triggers/routines/events as applicable). Store its
credentials in a MySQL option file outside the repository and web root, owned by the backup
operator and mode `0600`, for example `/etc/education-erp/backup.cnf`:

```ini
[client]
host=127.0.0.1
port=3306
user=education_erp_backup
password=REPLACE_WITH_SECRET
```

Never put database passwords in command-line arguments, shell history, source control, or
backup filenames.

Install and configure `age` (or an organization-approved authenticated encryption tool).
Keep the recipient public key available to the backup job. Keep the corresponding private
decryption key separate from the application host and backup destination.

## 2. Create encrypted backups

Run from the application root as an account that can read `.env` and `storage/private/`.
Set the database name and the age recipient public key for the deployment:

```sh
set -Eeuo pipefail
umask 077

DB_NAME="education_erp"
BACKUP_DIR="/var/backups/education-erp"
AGE_RECIPIENT="age1REPLACE_WITH_DEPLOYMENT_RECIPIENT"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
FINAL_SET="$BACKUP_DIR/$STAMP"

mkdir -p "$BACKUP_DIR"
chmod 0700 "$BACKUP_DIR"
if [[ -e "$FINAL_SET" ]]; then
  echo "Backup set already exists: $FINAL_SET" >&2
  exit 1
fi

# Stage both artifacts on the same filesystem as the final directory.
# The final directory is published only after both encrypted files and
# their checksum manifest have been created successfully.
stage_dir="$(mktemp -d "$BACKUP_DIR/.${STAMP}.XXXXXX.partial")"
trap 'rm -rf "$stage_dir"' EXIT

mysqldump \
  --defaults-extra-file=/etc/education-erp/backup.cnf \
  --single-transaction --quick --routines --triggers --events --hex-blob \
  --default-character-set=utf8mb4 \
  "$DB_NAME" | age -r "$AGE_RECIPIENT" -o "$stage_dir/database.sql.age"

tar -czf - .env storage/private \
  | age -r "$AGE_RECIPIENT" -o "$stage_dir/private-files.tar.gz.age"

(
  cd "$stage_dir"
  sha256sum database.sql.age private-files.tar.gz.age > SHA256SUMS
)

# Directory rename is atomic when source and destination are on one filesystem.
mv -T "$stage_dir" "$FINAL_SET"
trap - EXIT
printf 'Published complete backup set: %s\n' "$FINAL_SET"
```

Replace the example database name, backup directory, age recipient, and option-file path
with the deployment's actual values. Confirm the database uses InnoDB tables: the
`--single-transaction` option provides a consistent database snapshot for transactional
tables, but does not make non-transactional tables consistent during writes.

The staging directory is deliberately inside `BACKUP_DIR`, so its final rename stays on
the same filesystem. Do not copy the two encrypted files independently: treat the published
timestamped directory as one indivisible backup set. An interrupted dump, archive, encryption,
or checksum command leaves only a hidden `.partial` directory, which the trap removes on
normal shell exit; alert operators to investigate and remove stale partial directories after
a host crash.

After creation, copy the complete timestamped directory to a separate host or object-storage
account. Verify its checksums after transfer. Use restricted access, encryption at rest, and
versioning/object-lock where appropriate. A backup stored only on the application server is
not disaster recovery.

## 3. Verify every backup set

Verify the manifest before attempting a restore. Then authenticate/decrypt both encrypted
files and confirm the private-file archive can be listed:

```sh
BACKUP_SET="/var/backups/education-erp/REPLACE_WITH_TIMESTAMP"

(
  cd "$BACKUP_SET"
  sha256sum -c SHA256SUMS
)

age -d "$BACKUP_SET/database.sql.age" > /dev/null
age -d "$BACKUP_SET/private-files.tar.gz.age" | tar -tzf - > /dev/null
```

Run these checks on the off-site copy as well as the source copy. Keep the age identity
(private decryption key) off the application host; perform decryption checks on a controlled
backup-verification or restore host that has authorized access to that identity. A checksum
manifest detects accidental corruption or transfer truncation, while age authentication
detects ciphertext tampering.

A successful decryption check does not prove that the SQL can be restored or that the
database and file set match. Perform a full restore drill on an isolated staging host
regularly, and after major database or storage changes.

## 4. Restore into an isolated environment

Do not test restoration by overwriting the live production database or live private files.
Use an isolated host or a new database and application directory. Confirm the target
database is empty and its name is correct before proceeding.

Create a fresh restore database using an appropriately privileged restore account:

```sh
mysql --defaults-extra-file=/etc/education-erp/restore.cnf \
  -e "CREATE DATABASE education_erp_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

Set `BACKUP_SET` to the timestamped backup directory copied to the restore host, then restore the SQL and private files:

```sh
BACKUP_SET="/path/to/backup/REPLACE_WITH_TIMESTAMP"
age -d "$BACKUP_SET/database.sql.age" \
  | mysql --defaults-extra-file=/etc/education-erp/restore.cnf education_erp_restore

mkdir -p /srv/education-erp-restore
age -d "$BACKUP_SET/private-files.tar.gz.age" \
  | tar -xzf - -C /srv/education-erp-restore

chmod 0600 /srv/education-erp-restore/.env
chmod 0750 /srv/education-erp-restore/storage/private
```

Adjust paths and account permissions for the target host. Restore the private decryption
key through the organization's secret-management process; never copy it into the repository
or the web root. Ensure the restored `.env` points to the isolated restore database, not
production, before starting the restored application.

## 5. Recovery validation

Before declaring a restore successful:

1. Confirm all expected migrations are present and the application connects to the restored
   database.
2. Verify tenant, institution, user, role, and permission data is present.
3. Compare the database file-registry records with files under `storage/private/`; investigate
   missing files and orphaned files.
4. Confirm admission and transport attachments resolve only inside the private storage root.
5. Confirm scanner status is preserved. Files marked `pending` or `error` must not become
   downloadable; re-scan them after the restore if required.
6. Sign in with a designated test account and verify representative read-only workflows.
7. Record restore duration, validation results, and any missing data.

Do not mark quarantined files as clean to make a restore test pass.

## 6. Retention, monitoring, and ownership

Set retention to meet institutional, contractual, and applicable legal requirements. A
starting operational policy might retain 30 daily, 12 weekly, and 12 monthly encrypted
recovery points; confirm the actual policy with the institution before deployment.

Alert on failed dump/archive commands, missing expected backup sets, off-site transfer
failures, low backup capacity, and failed restore drills. Restrict restore privileges to
authorized operators and audit access to backups and decryption keys.

Define and document the deployment's recovery point objective (RPO) and recovery time
objective (RTO). A scheduled backup is not considered reliable until a restore has been
successfully tested.
