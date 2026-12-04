# 11 — Pending Runtime Verification Register

Status: **In Progress**. This register lists verification steps this audit has identified as necessary but has **not executed**, together with the exact command, the evidence it would produce, and the environment safety precondition. Nothing in this file has been run. Execution requires explicit user approval and a confirmed-isolated environment; see the safety constraints restated at the bottom.

## Execution results (2026-12-03) — authorized scope: SQLite + Jest only

Full detail, commands and timings: `docs/testing/TEST_EXECUTION_REPORT.md`.

| RV | Result | Evidence |
|---|---|---|
| RV-01..RV-06, RV-07..RV-10 | **EXECUTED — PASS (E4, SQLite)** | Run B0: `PosCheckoutTest`, `PosNonCashCheckoutTest`, `PosRefundTest`, `PosB2bIsolationTest`, `PosBarcodeLookupTest`, `PosTechnicalOutletBoundaryTest`, `PosDeliveryTest`, `PosTechnicalOutletTest`, `PosTechnicalOutletMessagingTest`, `RbacPosCatalogTest` all `PASS`; 128 tests, 0 failed, 0 skipped. Re-run after D3 changes (B1): 143 passed. Also passed: `PosFoundationTest`, `FinancialReportingDatesTest`, `TrustedProxyTest`. |
| RV-11, RV-12 (PostgreSQL concurrency) | **EXECUTED — PASS (E4, isolated PostgreSQL)** — *superseded 2026-12-04; was BLOCKED in the first run* | Phase 2: `ddp-pgtest` confirmed disposable; `phpunit -c phpunit.pgsql.xml --testsuite Concurrency` = 24 tests, 130 assertions, 0 failures, **0 skipped**, incl. `PosRefundConcurrencyTest` (2) and `PosDeliveryConcurrencyTest` (2). To be re-run on the final tree (G3 PENDING). |
| RV-17 `PosCheckoutConcurrencyTest` (new) | **EXECUTED — PASS after a defect fix (E4, PG)** | First run 1 of 6 failed (same key + different payload race returned a 200 replay); fixed in `PosCheckoutService::checkout()`; then 6/6, 58 assertions. Pint-only reformat of this file not re-run yet. |
| RV-18 POS/reporting/RBAC classes on PostgreSQL | **EXECUTED — PASS (E4, PG)** | 136 tests, 979 assertions, 0 failures, 0 skipped. Ran before `PosWalkInBuyerTest` existed, so D3 on PG is evidenced by the migration check and the walk-in race test. |
| RV-13..RV-16 (`page`, `noncash`, `refund`, `delivery` POS Jest tests) | **EXECUTED — PASS (E4)** | Run J0 and J1: `src/app/pos/page.test.tsx`, `noncash.test.tsx`, `refund.test.tsx`, `delivery.test.tsx` all `PASS`. Runner is Jest (`npx jest --ci`). |
| QA-4 browser E2E | **EXECUTED — PARTIAL (E5), gate G4 PENDING** — *superseded 2026-12-04; was BLOCKED* | Isolated stack, 1 worker, Edge, OPcache verified. Last full run `c58b2529`: 41 passed / 2 failed (g = C1-RBAC-01 product inconsistency, awaiting owner decision; i = fixed, re-run alone 7/7 as `5b7fa65d`). Earlier runs `10fd81e0` (37/5/1 not run) and `478078dd` (38/4/1 not run) explain the latency and 429 findings; `742b92d8` and `118ae78b` were infrastructure failures before any test. A final **full** run is still required. |
| Harness interrupt path | **NOT EXECUTED** | SIGTERM and repeated-cleanup live tests were not run; only `node --test scripts/e2e-lifecycle.test.js` (11/11) covers them. |

Observed alongside (first run): 3 unrelated outlets-page tests and the 6-test `order-flow.test.js` HTTP suite failed with timeouts; later resolved/isolated (outlets fixed by warm-up, `order-flow` 6/6 alone, `products/page.test` flaky under load) - see `13_REMEDIATION_BACKLOG.md` QA-1.

The register below is the **original** list and is kept unchanged for history.

## Backend automated tests (would raise relevant items from E2/E3 to E4 if run and passing)

| # | Command | Target requirement(s) | Expected evidence if executed | Environment precondition |
|---|---|---|---|---|
| RV-01 | `cd apps/api && php artisan test --filter=PosCheckoutTest` | D1, D4, D5 (partial), S10 | Confirms cash checkout atomicity, stock decrement, technical-outlet assignment pass against the current codebase, not just by reading. | Isolated test DB (Laravel's `RefreshDatabase` trait manages its own transaction/rollback per test; still must not point at a shared/staging/production database connection). |
| RV-02 | `cd apps/api && php artisan test --filter=PosNonCashCheckoutTest` | D6 | Confirms non-cash pre-write verification, exact-amount matching, reference uniqueness, and permission gating actually pass. | Same as RV-01. |
| RV-03 | `cd apps/api && php artisan test --filter=PosRefundTest` | D7, D8 (partial) | Confirms full-refund-only, mandatory reason/reference, permission gate, immutability of original records, and idempotent replay actually pass. | Same as RV-01. |
| RV-04 | `cd apps/api && php artisan test --filter=PosB2bIsolationTest` | D5 (B2B/POS split), S10 | Confirms POS orders are rejected from every B2B mutation path and excluded from generic list/pagination/count endpoints. | Same as RV-01. |
| RV-05 | `cd apps/api && php artisan test --filter=PosBarcodeLookupTest` | S1, S13 | Confirms barcode/SKU/name lookup precedence, leading-zero preservation, purchasability filtering, and RBAC gating on the lookup endpoint. | Same as RV-01. |
| RV-06 | `cd apps/api && php artisan test --filter=PosTechnicalOutletBoundaryTest` | D4 | Confirms the technical POS outlet is unreadable/unupdatable via ordinary outlet-management endpoints and cannot receive sales visits or sales-channel orders. | Same as RV-01. |
| RV-07 | `cd apps/api && php artisan test --filter=PosDeliveryTest` | S-delivery (POS-2/POS-2A, not part of original D1–D8) | Not yet mapped in `06_POS_REQUIREMENT_RECONCILIATION.md`; file unread this session. Running it would also inform what to read next. | Same as RV-01. |
| RV-08 | `cd apps/api && php artisan test --filter=PosTechnicalOutletTest` | D4 | File unread this session; command listed for completeness pending that read. | Same as RV-01. |
| RV-09 | `cd apps/api && php artisan test --filter=PosTechnicalOutletMessagingTest` | D4 | File unread this session. | Same as RV-01. |
| RV-10 | `cd apps/api && php artisan test --filter=RbacPosCatalogTest` | D2 | File unread this session in this continuation; would confirm the exact `kasir`/`kasir_*` menu-key catalog and permission counts. | Same as RV-01. |

## PostgreSQL concurrency suite (requires a real PostgreSQL connection, not SQLite)

| # | Command | Target requirement(s) | Expected evidence if executed | Environment precondition |
|---|---|---|---|---|
| RV-11 | `cd apps/api && php artisan test --filter=PosRefundConcurrencyTest` | D7 (race safety on double-refund), idempotency design noted in `06_POS_REQUIREMENT_RECONCILIATION.md` | Confirms the lock-order + retry + idempotency-replay pattern in `PosRefundService::refund()` actually prevents a double refund under real concurrent transactions. | **Must run against an isolated PostgreSQL instance** (per `PostgresConcurrencyFeatureCase.php` / `PostgresRaceProbe.php` support classes found in the test suite) — SQLite's locking semantics will not exercise this path meaningfully. Confirm the target DSN before running; do not point at any shared/staging/production PostgreSQL instance. |
| RV-12 | `cd apps/api && php artisan test --filter=PosDeliveryConcurrencyTest` | Delivery/refund interaction concurrency (POS-2 scope) | Confirms concurrent delivery-status and refund operations do not corrupt stock or restock caps. | Same isolation requirement as RV-11. |

## Frontend tests (not yet mapped to specific requirements pending further reading)

| # | Command | Target requirement(s) | Expected evidence if executed | Environment precondition |
|---|---|---|---|---|
| RV-13 | `cd apps/web && npm test -- src/app/pos/page.test.tsx` | D7 (void-before-payment client behavior), general POS UI correctness | Confirms the cart/void/checkout UI logic in `page.tsx` behaves as read; file itself not yet read this session. | Standard local frontend test run (Jest/Vitest — exact runner not yet confirmed from `package.json` this session); no external environment needed for a unit/component test. |
| RV-14 | `cd apps/web && npm test -- src/app/pos/noncash.test.tsx` | D6 (client-side) | Not yet read. | Same as RV-13. |
| RV-15 | `cd apps/web && npm test -- src/app/pos/refund.test.tsx` | D7/D8 (client-side) | Not yet read. | Same as RV-13. |
| RV-16 | `cd apps/web && npm test -- src/app/pos/delivery.test.tsx` | Delivery scope (client-side) | Not yet read. | Same as RV-13. |

## Explicit exclusions from this register
- **No `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `db:wipe`, destructive seed, or truncation command is listed here.** If any test above requires a fresh schema, the correct and safe approach is the project's standard isolated test database (as already configured for `RefreshDatabase`-based Feature tests), never a direct destructive command against an environment whose isolation has not been explicitly confirmed by the user.
- The QA-4 isolated browser E2E harness (`000dedf`, most recent commit) is a candidate for real-browser (E5) verification of POS flows, but reconciling it against `docs/pocket/spec/2026-09-30-siklus-pemesanan-e2e/siklus-pemesanan-e2e.md` has not yet been done in this audit; no E2E command is listed here until that reconciliation identifies the correct, safe invocation.
- Hardware-dependent scenarios (USB HID barcode scanner, camera, receipt printer) cannot be verified by any command in this register. They remain **Pending — Hardware Not Available** regardless of software test results.

## Preconditions for execution, restated
- Any execution of items in this register requires explicit user approval before running.
- Confirm the active `.env`/DSN for `apps/api` resolves to an isolated, purpose-built, non-shared database before running RV-11/RV-12 in particular — concurrency tests are the highest-risk category in this list if accidentally pointed at a shared instance.
- `POS_WRITES_ENABLED` must not be toggled in any shared environment as a side effect of test setup; the test files read this session set `config(['pos.writes_enabled' => true])` only within the test process's own config, which does not affect `.env` or any other process.

## Status update 2026-12-04 (Checkpoints D and E)

| RV | Item | Status |
|---|---|---|
| RV-D1 | PostgreSQL concurrency for B2B cancellation compensation (`B2bOrderCancellationConcurrencyTest`). | EXECUTED - PASS on the disposable PostgreSQL (see TEST_EXECUTION_REPORT Phase 4 and 5). |
| RV-E1 | Backup/restore drill (`scripts/pg-backup-restore-drill.sh`). | EXECUTED - PASS, small fictional dataset only. Production-size timing NOT EXECUTED. |
| RV-E2 | Local bounded latency baseline (P50/P95/P99). | EXECUTED - local, non-production-representative. Production-representative run NOT EXECUTED. |
| RV-E3 | nginx security headers against a running proxy (`nginx -t`, `curl -I`). | NOT EXECUTED (the live compose stack was deliberately not touched). |
| RV-E4 | `ci.yml` on a GitHub runner. | NOT EXECUTED (no push authorized). |
| RV-E5 | PostgreSQL `migrate:rollback` rehearsal for `2026_12_05_000001`. | NOT EXECUTED. |
| RV-E6 | Dynamic security scan / penetration test. | NOT EXECUTED. |
