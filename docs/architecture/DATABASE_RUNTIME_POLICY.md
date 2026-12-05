# Database runtime policy

Status: **APPROVED architectural direction** (stated by the project owner in the Checkpoint E.1 instruction of 2026-12-04; recorded here and as ADR-007 in `SYSTEM_DESIGN.md`).

## Policy

1. **PostgreSQL is the officially supported database for staging and production.** UAT environments use PostgreSQL as well (`docker-compose.yml`, PostgreSQL 16).
2. **SQLite is permitted for local development and for applicable automated tests only** (`phpunit.xml.dist` runs the suite on in-memory SQLite; the Jest `order-flow` suite and the SQLite race harness use temporary file-backed SQLite). SQLite is **not** a supported production runtime.
3. **PostgreSQL is authoritative for database concurrency verification.** Row-lock ordering, `SELECT ... FOR UPDATE`, unique-violation races, deadlock handling and idempotency under concurrent requests are proven by `phpunit.pgsql.xml` (suites `Unit`, `Feature`, `Concurrency`), not by SQLite.
4. Migrations must work on both engines (tests need SQLite); production correctness is judged on PostgreSQL.

## Known risk retained: intermittent SQLite locking

During the Phase 5 regression the first SQLite run (HEAD `31a7a12`) failed once in `OrderConcurrencyTest::test_concurrent_admin_approvals_append_one_confirmed_history` with SQLite `database is locked` (an immediate BUSY error from two `php -S` servers sharing a file-backed database). It did not reproduce in 10 targeted reruns, a full SQLite rerun passed, and the PostgreSQL parity and concurrency phases (1075 and 32 tests, 0 skipped) passed. The original log is preserved and the first run is **not** reclassified as passed.

Release impact under this policy: **non-blocking for production** (SQLite is not a production runtime and PostgreSQL evidence covers the same behavior), **still a quality-gate risk** because `ci.yml` runs the SQLite suite. It stays in the known-risk register until it is either explained or the SQLite file-backed race tests are demoted to non-gating smoke checks by a deliberate decision. No assertion was weakened, no retry was added and no timeout was raised.

## Operational rules that follow

- CI gating jobs: `backend-sqlite`, `backend-postgres`, `frontend` (see `docs/operations/RELEASE_GOVERNANCE.md`). A red SQLite race test with `database is locked` must be investigated and recorded; a manual re-run does not erase the evidence.
- Never run the application, UAT or a restore drill against SQLite files.
- Concurrency claims in release documents cite the PostgreSQL suites.
