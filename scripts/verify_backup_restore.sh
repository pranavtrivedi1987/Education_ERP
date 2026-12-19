#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

: "${DB_HOST:?DB_HOST is required}"
: "${DB_PORT:?DB_PORT is required}"
: "${DB_DATABASE:?DB_DATABASE is required}"
: "${CI_DB_ROOT_PASSWORD:?CI_DB_ROOT_PASSWORD is required}"

RESTORE_DATABASE="education_erp_restore_ci"
WORK_DIR="$(mktemp -d)"
cleanup() {
  MYSQL_PWD="$CI_DB_ROOT_PASSWORD" mariadb --protocol=tcp -h "$DB_HOST" -P "$DB_PORT" -u root \
    -e "DROP DATABASE IF EXISTS \`$RESTORE_DATABASE\`" >/dev/null 2>&1 || true
  rm -rf "$WORK_DIR"
}
trap cleanup EXIT

# Use a temporary CI-only encryption identity. Production keys remain external.
age-keygen -o "$WORK_DIR/restore-test-identity.txt" 2>"$WORK_DIR/age-keygen.log"
AGE_RECIPIENT="$(age-keygen -y "$WORK_DIR/restore-test-identity.txt")"

# Create a consistent encrypted database backup from the fully migrated CI database.
MYSQL_PWD="$CI_DB_ROOT_PASSWORD" mariadb-dump \
  --protocol=tcp -h "$DB_HOST" -P "$DB_PORT" -u root \
  --single-transaction --quick --routines --triggers --events --hex-blob \
  --default-character-set=utf8mb4 "$DB_DATABASE" \
  | age -r "$AGE_RECIPIENT" -o "$WORK_DIR/database.sql.age"

# Exercise the paired private-file archive and authenticated encryption path.
mkdir -p "$WORK_DIR/source/storage/private"
printf '%s\n' 'APP_ENV=restore-test' > "$WORK_DIR/source/.env"
printf '%s\n' 'private-attachment-restore-fixture' > "$WORK_DIR/source/storage/private/fixture.txt"
tar -czf - -C "$WORK_DIR/source" .env storage/private \
  | age -r "$AGE_RECIPIENT" -o "$WORK_DIR/private-files.tar.gz.age"

(
  cd "$WORK_DIR"
  sha256sum database.sql.age private-files.tar.gz.age > SHA256SUMS
  sha256sum -c SHA256SUMS
)

# Authenticate/decrypt both artifacts before restoring anything.
age -d -i "$WORK_DIR/restore-test-identity.txt" "$WORK_DIR/database.sql.age" > "$WORK_DIR/database.sql"
age -d -i "$WORK_DIR/restore-test-identity.txt" "$WORK_DIR/private-files.tar.gz.age" \
  | tar -xzf - -C "$WORK_DIR/source"

test "$(cat "$WORK_DIR/source/storage/private/fixture.txt")" = 'private-attachment-restore-fixture'

# Restore into a separate disposable database, never the source database.
MYSQL_PWD="$CI_DB_ROOT_PASSWORD" mariadb --protocol=tcp -h "$DB_HOST" -P "$DB_PORT" -u root \
  -e "CREATE DATABASE \`$RESTORE_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
MYSQL_PWD="$CI_DB_ROOT_PASSWORD" mariadb --protocol=tcp -h "$DB_HOST" -P "$DB_PORT" -u root \
  "$RESTORE_DATABASE" < "$WORK_DIR/database.sql"

# Re-run the complete schema, seed, and tenant-isolation verifier against the restored DB.
APP_ENV=test APP_DEBUG=false DB_CONNECTION=mysql DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" \
DB_DATABASE="$RESTORE_DATABASE" DB_USERNAME=root DB_PASSWORD="$CI_DB_ROOT_PASSWORD" \
DB_CHARSET=utf8mb4 php scripts/verify_database.php

printf '%s\n' 'Encrypted database and private-file backup restore drill passed on an isolated MariaDB database.'
