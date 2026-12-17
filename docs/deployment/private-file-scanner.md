# Private file malware-scanning deployment

Admission and transport attachments are deliberately unavailable for download until their
`sys_file_registry.scan_status` becomes `clean`. The repository provides
`scripts/scan_admission_documents.php`, a CLI worker that invokes ClamAV
`clamdscan` for pending records. Installing ClamAV alone does not schedule this worker.
A production deployment must configure and monitor a recurring scheduler.

## 1. Install and start ClamAV

On Debian/Ubuntu, install the ClamAV daemon and scanner using the distribution packages,
refresh signatures, and enable/start the daemon:

```sh
sudo apt-get update
sudo apt-get install clamav clamav-daemon
sudo systemctl enable --now clamav-daemon
sudo systemctl status clamav-daemon
```

Confirm the scanner binary and daemon socket are available. The worker defaults to
`/usr/bin/clamdscan`; override this with `CLAMDSCAN_BIN` in the application's private
`.env` if the binary is installed elsewhere. The worker uses `--fdpass`, so the
PHP/CLI process must be able to access the ClamAV daemon's configured local socket.

## 2. Configure a recurring CLI job

Run the worker as the same operating-system account used by the PHP application, with the
application's working directory and private `.env` available. Do not expose this script
through a web route.

Example crontab entry (replace paths and user-specific locations):

```cron
* * * * * cd /var/www/education-erp && /usr/bin/flock -n /var/lock/education-erp-file-scan.lock /usr/bin/php scripts/scan_admission_documents.php >> /var/log/education-erp-file-scan.log 2>&1
```

The worker processes at most 100 pending files per invocation. Running it every minute
allows larger queues to drain in batches. `flock -n` prevents overlapping scheduled
instances. Ensure the application user can write the lock and log locations, or adjust
those locations to paths owned by that user.

## 3. Monitor the worker

- Alert on non-zero worker exit status and `ERROR file_id=...` output.
- Monitor the count and age of `pending` rows in `sys_file_registry`; a growing or
  ageing queue usually means the scheduler, ClamAV daemon, or database connection is down.
- Investigate `error` rows and scanner logs; do not manually mark files `clean` to bypass
  scanning.
- Keep ClamAV signatures and the daemon package updated.
- Test the full upload → pending → scan → clean/rejected → authorized download flow after
  deployment and after scanner configuration changes.

## 4. Operational safety

The worker is CLI-only and returns a non-zero exit code if one or more files could not be
scanned. ClamAV results are mapped to `clean` (no detection), `rejected` (detection), or
`error` (scanner or file failure). Downloads must remain blocked unless the registry
contains `clean`.

This document describes required production operations; the repository cannot create a
cron entry or install/start ClamAV on the hosting server automatically.
