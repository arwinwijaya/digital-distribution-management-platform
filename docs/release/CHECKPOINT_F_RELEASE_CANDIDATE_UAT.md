# Checkpoint F - Release Candidate and Business UAT package

Status: **PREPARED, NOT EXECUTED.** This package defines what Business UAT must prove. No UAT scenario below has been run by a business user, and no production deployment, push or official release has been performed or authorized. Statuses are kept separate (see section 9).

## 1. Release Candidate identification

| Item | Value |
|---|---|
| Candidate source revision | executable content of `af59c52`; HEAD at certification `fa051ed`, tree clean (see `docs/testing/TEST_EXECUTION_REPORT.md`, Phase 5, for the per-phase HEADs; not every phase ran on the same hash) |
| Executable-equivalent revisions | commits after it are documentation/knowledge-memory only (verified by `git diff --name-only`) |
| Branch | local `main`; **nothing pushed to any remote** |
| Tag | none created (an official release requires explicit authorization) |
| Stack | Laravel 11.56.1 API (PHP 8.3), Next.js 16.5.0, PostgreSQL 16, Redis 7, nginx |

**Danger to know before any push:** `.github/workflows/deploy-vps.yml` triggers on a push to `main` and deploys to the VPS **without** waiting for `ci.yml`. Pushing `main` is therefore a production deployment. Do not push until BD-12 (gate deployment on CI) is decided or the push is itself the authorized deployment.

## 2. Release notes (since the Checkpoint B/C baseline `9bc02a9`)

Functional
- POS: walk-in buyer metadata (D3), non-cash verification, full refund with original-period restatement, delivery fee handling (D1-D8 preserved).
- B2B: platform_owner has granular, matrix-based authority (BD-07); a valid cancellation restores stock from the ledger, idempotently and under concurrency (BD-08).
- Owner can read every surface the matrix grants (dashboard, orders, delivery, outlets, analytics, operations, data intelligence).
- Rate-limit categories are opt-in; `Retry-After` is exposed to the browser; an `/auth/me` outage no longer shows "no access".

Security and operations
- Passive-SVG-only logo upload (stored XSS / file-read fix); security headers and an upload-sandbox CSP in nginx; dependency patches (dompdf, symfony, commonmark, Next.js and transitive npm packages).
- Audit log is immutable at the database level (PostgreSQL and SQLite triggers).
- `GET /api/health/ready` (database-aware readiness); backup/restore drill script; CI quality-gate workflow (not yet run on GitHub).

## 3. Known limitations (release notes must state these)

1. `laravel/framework` 11.56.1 has 27 open advisories fixed only in 12.x/13.x (BD-10). Mitigated by the proxy trust boundary, per-request RBAC and login throttling; not removed.
2. No CSP or HSTS for the web application (BD-11). JWT is stored in browser storage.
3. Default rate limit 60 req/min/user is unchanged and may throttle normal multi-request pages (BD-05).
4. Production performance is unmeasured; only a local single-client baseline exists (BD-06).
5. No scheduled production backup, off-host copy, failure alert or PITR; RPO/RTO unapproved (BD-09). Drill passed on a small fictional dataset only.
6. B2B goods already dispatched or delivered cannot be cancelled with stock return (409). No return workflow exists.
7. POS discount not implemented (BD-01); non-cash reconciliation policy pending (BD-02); walk-in PII retention policy pending (BD-03).
8. Owner is not authorized for payment recording, proof/location, WhatsApp, visits for others and AI admin scope until decided.
9. ESLint is not configured (eslint 8 vs eslint-config-next 16 peer conflict); `lint` runs `tsc` only.
10. `ci.yml` never executed on a GitHub runner; nginx headers not verified against a running proxy.
11. Scanner and receipt-printer behavior is unverified (hardware not available): **BLOCKED**.
12. One intermittent SQLite concurrency-harness failure was recorded in the regression and not reproduced (the full rerun passed); PostgreSQL concurrency is the authority. Whether SQLite is a supported runtime is undecided (`docs/testing/TEST_EXECUTION_REPORT.md`, Phase 5).
13. Business-process findings from the independent review (`docs/audit/business-process/independent-review/`): 0 P0 and 6 P1 (C-01 a failed B2B delivery freezes the order; C-02 no B2B pickup; A-08 inactive outlets can still order; A-13 unlimited default credit; R-SALES-01 and R-SALES-03 the Sales menu is not operable end to end), plus P2/P3 items. None is fixed by this release candidate and none contradicts an approved decision. Run the affected scenarios as KNOWN GAP.

## 4. UAT scope: six groups, fifteen menu items

The business UAT scenario matrix is maintained in **one place**: [`docs/audit/business-process/independent-review/09_BUSINESS_UAT_SCENARIO_MATRIX.md`](../audit/business-process/independent-review/09_BUSINESS_UAT_SCENARIO_MATRIX.md). It covers the six groups and fifteen menu items (U-01..U-63), marks scenarios that expose a known gap (KNOWN GAP), and lists hardware scenarios HW-01..HW-04, all **BLOCKED** (no equipment; never simulated, never reported as passed). Result values: PASS / FAIL / BLOCKED / NOT RUN. Every result is currently NOT RUN.

Software-only checks (receipt HTML/PDF content, barcode lookup API) are covered by automated tests; they do not replace HW-01..HW-04.

## 5. Business acceptance criteria
- Every UAT scenario PASS, or FAIL with a recorded, accepted risk by the business owner.
- No unresolved release-blocking finding (section 8).
- Finance owner confirms the reconciliation in UAT-23.
- Hardware scenarios either PASS on real equipment or are formally accepted as out of scope for this release.

## 6. UAT environment and data requirements
- A UAT stack separate from production, with its own database and secrets, built from the release candidate revision (`docker compose` with the production image and `php.ini` so OPcache is on).
- Fictional but realistic data: at least 200 outlets, 1,000 products, three months of B2B orders in every state, POS sales including walk-in, non-cash and refunded, payments in every status, deliveries including failed ones.
- One test user per role (admin, platform_owner, finance, sales, driver, supplier, outlet, cashier/verifier) with credentials issued out of band; no shared production accounts.
- `POS_WRITES_ENABLED` enabled in UAT only, via configuration; the production default is unchanged.
- A restore point (backup) taken before UAT starts, and a reset procedure that restores into a new database.

## 7. Deployment, rollback and smoke checklists (draft for the release manager; to be executed only with authorization)

Deployment
1. Confirm the Go/No-Go record, certified SHA and that `git status` is clean.
2. Take and verify a fresh encrypted backup (`docs/operations/BACKUP_DR_RUNBOOK.md`); note the restore point.
3. Confirm `.env` values (APP_KEY, JWT_SECRET, DB_PASSWORD, rate limits) exist and are not the sample ones.
4. Note that container start runs `php artisan migrate --force` (`docker/api/entrypoint.sh`); review pending migrations (`2026_12_05_000001`, `2026_12_05_000002` are additive).
5. Deploy through the authorized path only (`scripts/deploy.sh` or the workflow). Do not push `main` without authorization.
6. Verify containers healthy and `/api/health` and `/api/health/ready` return 200.

Rollback
1. Application: redeploy the previous image/revision. Migrations here are additive (nullable FK + index, triggers); the previous code tolerates them, so an application rollback does not require a schema rollback.
2. Data: restore the pre-deploy backup into a **new** database and repoint the application; never restore over the live database. Forward-only is the default strategy; a PostgreSQL `migrate:rollback` rehearsal is NOT EXECUTED.
3. Record the incident and the audit-log window affected.

Production smoke test (after deployment, read-mostly)
1. `/api/health`, `/api/health/ready`; response headers present on `/` and `/storage/` (`X-Content-Type-Options`, CSP on uploads).
2. Log in as each role family; sidebar shows the expected groups; `/auth/me` returns the matrix.
3. Read-only pages load for admin and owner: dashboard, orders, outlets, inventory, audit log.
4. One controlled test order and cancel on a designated test outlet (BD-08) and verify stock; one POS sale and refund only if POS writes are enabled and authorized.
5. Check logs for 5xx and for audit-write failures; check the correlation id is returned.

## 8. Go / No-Go assessment

Recommendation at the time of writing: **CONDITIONAL GO for Business UAT on an isolated UAT environment** (conditions: `independent-review/10_FINAL_BUSINESS_PROCESS_REVIEW.md` section 6). **NO-GO for production deployment** until the items below are resolved or consciously accepted.

Release-blocking for production (not for UAT). Business candidates BD-13..BD-24 are PROPOSED only (`independent-review/07_BUSINESS_DECISION_RECOMMENDATIONS.md`); the owner should settle at least BD-13 (guard), BD-14 (default credit), BD-15 (failed delivery) and, if Sales ships, BD-22 before a production decision:
- BD-09 backup policy approved and a scheduled, monitored, off-host backup operating, with a restore drill on production-sized data.
- BD-12 (or an explicit decision) on CI gating, because a push to `main` deploys.
- Production-representative performance measurement against the BD-06 budgets, and BD-05 rate-limit values.
- Business UAT completed with no open FAIL.
- Production proxy/TLS topology and security headers verified on the running proxy; OPcache and php-fpm settings verified in the running image.

Non-blocking with documented risk: BD-10 (Laravel major upgrade, advisories mitigated but present - owner must accept the residual risk in writing), BD-11 (CSP/HSTS/token storage), BD-03 (PII retention - becomes blocking if walk-in phone numbers are collected in production before a policy exists; recommend leaving the field optional and documenting it).

Deferred enhancements: BD-01 POS discount, BD-02 reconciliation automation, B2B return workflow, ESLint adoption, stock non-negative CHECK, owner authority for the operations not yet authorized.

## 9. Separate statuses

| Dimension | Status |
|---|---|
| Functional verification (automated) | See TEST_EXECUTION_REPORT Phase 5 |
| Security verification | Repository-level fixes verified by tests; no dynamic scan or penetration test; 27 framework advisories open |
| Performance verification | Local non-representative baseline only; production NOT VERIFIED |
| Operational readiness | Partial: readiness endpoint, drill and runbook exist; scheduled backup, alerting, monitoring not implemented |
| Business UAT | NOT EXECUTED (matrix prepared) |
| Hardware acceptance | BLOCKED |
| Production deployment approval | NOT GRANTED |
