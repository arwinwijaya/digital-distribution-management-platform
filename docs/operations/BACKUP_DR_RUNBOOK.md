# Backup and disaster-recovery runbook (PROPOSED - not yet operated in production)

Status: **runbook and drill script proposed, drill executed only against the disposable `ddp-pgtest` container with a small fictional dataset.** Nothing here has been run against production data, a production volume or a production schedule. RPO/RTO values below are **proposals that need an owner decision (BD-09)**; they are not commitments and make no compliance claim.

## What must be recoverable

| Asset | Where it lives (see `docker-compose.yml`) | Loss impact |
|---|---|---|
| PostgreSQL 16 database (orders, ledger, payments, audit log, users, RBAC matrix, settings) | volume `postgres_data` | Business-critical. Financial and inventory history. |
| Uploaded files (invoice-template logos, generated assets) | volume `api_storage` (`storage/app/public`) | Low. Re-uploadable, but invoices render without the logo. |
| Redis (cache, queue, rate-limit counters) | volume `redis_data` (AOF) | Disposable. Rebuilt on start; pending queue jobs would be lost (check before a restore). |
| `.env` (application key, JWT secret, DB credentials) | host, **never in the repo** | Without `APP_KEY` / `JWT_SECRET` existing sessions and any encrypted attribute cannot be read. Keep a separately protected copy. |

## Backup procedure (proposed)

1. `pg_dump -Fc` of the application database from inside the `db` container (custom format, consistent snapshot, no table locks that block writes).
2. Encrypt before it leaves the host: AES-256 (the drill uses `openssl enc -aes-256-cbc -pbkdf2` with a per-run passphrase; production should use a managed key or `age`/`gpg` with a key held outside the VPS).
3. Record a SHA-256 of the encrypted file next to it; verify it before every restore.
4. Copy off-host (object storage or a second machine). A backup that lives only on the database host is not a backup.
5. `api_storage` is archived with the same schedule (tar of the volume); it is small.
6. Retention (proposal): 7 daily, 4 weekly, 6 monthly. Retention for personal data in backups interacts with BD-03 (walk-in PII retention) and must follow whatever policy the owner approves.

Proposed targets (BD-09, **unapproved**): RPO 24 h (nightly), tightening to 1 h only if WAL archiving (PITR) is adopted; RTO 4 h for a single-VPS rebuild. These are the numbers the drill timings should be compared against once measured on production-size data.

## Restore procedure (never over a live database)

1. Provision a **new** database (or a new host). Do not restore into the live database and do not drop it.
2. Verify the checksum, decrypt, `pg_restore --no-owner --no-privileges` into the new database.
3. Run the verification checklist below. Only after every check passes, repoint the application (`DB_DATABASE`) and, for a host loss, restore `api_storage` and `.env`.
4. Keep the damaged database until the incident is closed.

## Verification checklist (automated in `scripts/pg-backup-restore-drill.sh`)

- Row count of every table equals the source.
- No unvalidated constraint (`pg_constraint.convalidated`).
- Every sequence is at or beyond the highest value of its column (otherwise the next insert collides).
- The audit-log immutability trigger (`audit_logs_guard_trigger`) exists after restore.
- Stock ledger reconciles with `products.stock_quantity`.
- No orphaned order items.
- The Laravel application can read the restored data.

## Drill evidence

`scripts/pg-backup-restore-drill.sh` runs the whole cycle against the disposable container only, creates two uniquely named databases, and drops them and its temporary files on exit. It refuses to run if the container has volume mounts, never touches `ddp_test`, and never prints credentials. Result recorded in `docs/testing/TEST_EXECUTION_REPORT.md` (Checkpoint E): **PASSED**, dataset small and fictional. **Not evidence of production restore time.**

### Representative business-data drill (2026-12-05)

`scripts/pg-business-restore-drill.sh` repeats the cycle with synthetic business data created through the real application (10,075 rows in 59 tables: B2B cash and credit orders in every state, POS sales and refunds, payments and reversals, invoices, ledgered stock, cancellations with compensation, deliveries, audit). All 503 reconciliation figures (and 127 invariants) were identical before backup and after restore, the audit immutability trigger was intact, and 41 read/write smoke checks passed on the restored database. Measured on tmpfs with a 15.8 MB database: dump 1.2 s, restore 2.0 s, decrypt+restore+reconcile 3.6 s. These are measurements, **not an approved RTO**; **no RPO is claimed**; production-volume behavior, WAL/PITR, off-host copy, uploaded files and Redis are not covered. Report: `docs/operations/REPRESENTATIVE_RESTORE_DRILL_REPORT.md`.

## Gaps (open)

- No scheduled production backup exists in the repository (`docs/DEPLOY_VPS.md` only says "back up `postgres_data` periodically"). A cron/systemd timer plus off-host copy plus failure alerting is **not implemented**; it needs infrastructure the repository does not own.
- Backup-failure alerting is not implemented. A backup job that fails silently is the most common failure mode.
- Point-in-time recovery (WAL archiving) is not configured.
- The drill must be repeated on production-sized data to measure real RTO, and then periodically (proposal: quarterly). The representative-data drill above removes the 'no orders' limitation of the first drill but not the size limitation.
