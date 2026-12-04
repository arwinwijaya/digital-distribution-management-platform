# Test Execution Report — remediation continuation 2026-12-03

Evidence record for the business-process-compliance remediation. It reports only what was executed in this session; anything not listed under "Executed" has **no** new evidence. Evidence levels follow `docs/audit/business-process/05_REQUIREMENT_TRACEABILITY_MATRIX.md` (E4 = newly executed automated test; E5 = real-browser E2E; E6 = business acceptance). E4 is not a compliance score.

## Authorization and environment

- **Authorized scope (user answer, 2026-12-03):** PHPUnit on in-memory SQLite and Jest. **Not authorized:** PostgreSQL concurrency suite, QA-4 browser E2E.
- Host: Windows 11, PHP 8.3.26, Node v24.22.1. Git baseline for runs B0/J0: `HEAD 239248001d015a0f416d7a735f067e2e357ad44c`, clean working tree (the audit baseline `000dedf` is one docs-only commit behind; no application code changed between them).
- Backend isolation: `apps/api/phpunit.xml.dist` forces `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` (`force="true"`), `APP_ENV=testing`, array cache/session/mail, sync queue. The operational `.env` (`DB_HOST=db`) is therefore not used by PHPUnit. A `TestDatabaseGuardTest` exists in the suite. POS writes were enabled only inside test processes via `config(['pos.writes_enabled' => true])`; `.env`/shared defaults unchanged (`POS_WRITES_ENABLED` stays off). No external payment/WhatsApp/courier provider is configured under test.
- The Docker dev stack (api/db/nginx/queue/scheduler) and a `ddp-pgtest` container were running on the host and were **not** used or modified.
- Jest note: the default `jest` run includes `apps/web/order-flow.test.js`, a real-HTTP order-flow suite that starts **its own** PHP built-in server on a free port with a temporary SQLite database (`APP_ENV=testing`); it does not touch the dev stack. It is not a browser E2E (no E5 evidence).

## Executed

| Run | Command (from) | Tree | Window (UTC+7) | Result |
|---|---|---|---|---|
| **B0** backend baseline | `php artisan test --filter='PosCheckoutTest\|PosNonCashCheckoutTest\|PosRefundTest\|PosB2bIsolationTest\|PosBarcodeLookupTest\|PosTechnicalOutletBoundaryTest\|PosDeliveryTest\|PosTechnicalOutletTest\|PosTechnicalOutletMessagingTest\|RbacPosCatalogTest\|PosFoundationTest\|FinancialReportingDatesTest\|TrustedProxyTest'` (`apps/api`) | HEAD `2392480`, clean | 09:30:37–09:41:42 | **128 passed, 921 assertions, 0 failed, 0 skipped**, 579.36 s, exit 0. All 13 classes reported `PASS`. 8 PHPUnit doc-comment-metadata deprecation WARNs in unrelated test files (`Phase9AdapterFallbackTest`, `FieldOpsIntegrationTest`, `TestDatabaseGuardTest`); they did not fail the run. |
| **J0** Jest baseline | `npx jest --ci` (`apps/web`) | HEAD `2392480`, clean | 09:35:31–09:51:32 (overlapped B0 until 09:41:42) | 120 suites: **118 passed, 2 failed**; 953 tests: **945 passed, 8 failed**; 806.88 s. All POS/dummy/navigation/sidebar/delivery suites passed. Failures: `src/app/admin/outlets/page.test.tsx` (2 tests: a 5000 ms timeout and `Unable to find an element with the text: Warung Asri`) and `order-flow.test.js` (6 tests, `TimeoutError`; it overlapped the PHPUnit run (B0) and **has not been re-run in isolation**). |
| RED | `php artisan test --filter=PosWalkInBuyerTest` before implementation | baseline + new test only | before implementation | 13 failed / 2 passed (the 2 passes were vacuous: unknown fields ignored; RBAC denial). |
| **B1** backend post-change regression | same filter as B0 plus `PosWalkInBuyerTest` | working tree with D3 changes (uncommitted) | 10:25–10:42 | **143 passed, 997 assertions, 0 failed, 0 skipped**, 664.75 s, exit 0 (= 128 baseline + 15 new). |
| **J1** Jest D3 + regression | `npx jest --ci src/app/pos src/dummy src/lib/navigation.test.ts src/components/Sidebar.test.tsx src/app/delivery src/app/admin/outlets` (`apps/web`) | working tree with D3 changes | started 10:44:04 | 31 suites: **29 passed, 2 failed**; 252 tests: **249 passed, 3 failed**; 249.83 s. New: `pos/walkin.test.tsx` 4/4, `dummy/pos-walkin.test.ts` 5/5. Failures: `outlets/page.test.tsx` (same 2 as J0) and `outlets/channel.test.tsx` (1 test, 5000 ms timeout; it passed in J0). The outlets files import nothing from the POS modules that were changed. |
| Static | `npx tsc --noEmit` (`apps/web`); `vendor/bin/pint --test <touched PHP>` (`apps/api`) | working tree | — | tsc: no errors. Pint: pass (after normalising CRLF→LF on two files that my edit tooling had converted). |

### Open failures (reported, not hidden) — see the Phase 2 addendum at the end for their later disposition

- `outlets/page.test.tsx` (2) and `outlets/channel.test.tsx` (1): all three fail with test-level timeouts (`Exceeded timeout of 5000 ms`) or a text lookup that follows a slow render; the page test fails identically before and after my changes and in isolation. **Cause not confirmed** — slow cold import on a loaded host is the leading hypothesis but was not proven; the tests were not modified. Needs a re-run on an idle machine / CI.
- `order-flow.test.js` (6): timeouts while the host was saturated; **not re-run alone** in this session.

## Not executed (no new evidence)

| Item | Status | Reason |
|---|---|---|
| RV-11 `PosRefundConcurrencyTest`, RV-12 `PosDeliveryConcurrencyTest` and the whole `Concurrency` suite on PostgreSQL | **BLOCKED** | Not authorized; `ddp-pgtest` (postgres:16-alpine, 127.0.0.1 only, no volumes, created 2026-12-01) has not been confirmed disposable by the user. SQLite cannot evidence lock behaviour. Gate G3 stays open. |
| QA-4 browser E2E harness | **BLOCKED** | Not authorized; harness not yet read to confirm it spins its own stack. No E5 evidence. |
| Full backend suite (`php artisan test` without a filter) | NOT RUN | Only the POS/reporting/RBAC/proxy classes above were run (~11 min for 143 tests on this host). Other modules have no new evidence. |
| Security scans (composer/npm audit, image scan), performance baselines, backup restore test | NOT RUN | Out of authorized scope this session. |
| Physical barcode scanner / printer | PENDING — hardware not available | Cannot be evidenced by software tests. |

## Host observation

PID 16444 (`grep.exe`, ~6,100 CPU-seconds, started 08:02 before this session) was still consuming roughly 60% of one core when sampled at 10:53 (CPU time rose from ~6,141 s to ~7,386 s during the session). It was not started by this session and was left untouched; it likely inflated test durations and may explain the timeout-style failures.

## Phase 2 addendum (2026-12-03, after Checkpoints A and B)

Supersedes the "Open failures" and the PostgreSQL / QA-4 rows of "Not executed" above **only where stated here**. Status vocabulary: PASSED / FAILED / SKIPPED / BLOCKED / FLAKY / NOT EXECUTED.

### Isolated PostgreSQL (authorized by the user in Phase 2)

- Environment: `ddp-pgtest` (postgres:16-alpine, bound to 127.0.0.1, tmpfs, no volumes) confirmed disposable by inspection; test DB `ddp_test` for parity runs, random `ddp_payment_race_<hex>` databases for concurrency runs (created and dropped by the harness). Credentials come from the environment and are not recorded here. POS writes were enabled only in child server processes of the harness.
- **Real concurrent-transaction tests** (two PHP servers, one database): `phpunit -c phpunit.pgsql.xml --testsuite Concurrency`, window 11:58:05–12:03:46: **PASSED 24 tests, 130 assertions, 0 failures, 0 skipped.** Per class: `DeliveryConcurrencyTest` 1, `InvoiceConcurrencyTest` 1, `InvoiceReminderPostgresConcurrencyTest` 1, `OrderConcurrencyTest` 2, `PaymentConcurrencyTest` 1, `PaymentLifecycleConcurrencyTest` 9, **`PosDeliveryConcurrencyTest` 2 (RV-12)**, **`PosRefundConcurrencyTest` 2 (RV-11)**, `PrePilotConcurrencyCompatibilityTest` 3, `WhatsAppPostgresConcurrencyTest` 2.
- **New** `PosCheckoutConcurrencyTest` (6 tests: last-units oversell, same-key race, same-key/different-payload race, duplicate non-cash reference, stock adjustment vs checkout, D3 walk-in race). First run: **FAILED 1 of 6** (`test_the_same_key_with_a_different_payload_is_never_replayed_as_the_other_request`). Defect fixed in `PosCheckoutService::checkout()`. After the fix: **PASSED 6/6, 58 assertions**, plus three repeat runs of a 3-test subset (31 assertions each, all passed). A later Pint-only reformat of this test file has not been re-run yet (**NOT EXECUTED since the reformat**).
- **Ordinary PostgreSQL parity** (not concurrency): POS / reporting / RBAC classes, 136 tests, 979 assertions, 0 failures, **0 skipped** (`PosCheckoutTest` 8, `PosNonCashCheckoutTest` 10, `PosRefundTest` 10, `PosB2bIsolationTest` 13, `PosBarcodeLookupTest` 12, `PosDeliveryTest` 22, `PosFoundationTest` 2, `PosTechnicalOutletTest` 7, `PosTechnicalOutletMessagingTest` 6, `RbacPosCatalogTest` 2, `FinancialReportingDatesTest` 11) — this run was before `PosWalkInBuyerTest`, so D3 on PostgreSQL is evidenced by the migration check and the walk-in race test, not by that count. These counts are parity evidence and are **not** concurrency evidence.
- D3 migration `2026_12_03_000002_create_pos_buyer_details` applied and its schema/constraints (unique `order_id`, FK, nullable name/phone) inspected on the isolated PostgreSQL.

### Defect found by the new PostgreSQL race test

Same idempotency key, different payload, two simultaneous requests: the loser hit the unique violation and was answered with a **200 replay of the other request's receipt**. The catch path now compares the payload fingerprint and returns a 422 idempotency conflict. No financial or stock data was wrong (one sale was created); the defect was a misleading response. Files: `apps/api/app/Services/PosCheckoutService.php`.

### Jest (Checkpoint A)

| Test | Isolated re-run | Result | Class of cause |
|---|---|---|---|
| `outlets/page.test.tsx` (2) | yes | PASSED | Cold dynamic import of the page graph (~5.4 s measured, 11.2 s under load) charged to the first test's 5 s budget; second test cascades. Fixed by a `beforeAll` warm-up import (60 s). No assertion or timeout change. |
| `outlets/channel.test.tsx` (1) | yes | PASSED | Same. |
| `order-flow.test.js` (6) | yes, alone (302 s) | PASSED 6/6 | Contention: the failing run overlapped the PHPUnit run. |
| `products/page.test.tsx` (1, new in this effort) | yes (3 tests) | PASSED alone; **FLAKY** under a loaded full run | Single 5 s timeout inside a loaded run; to be re-checked in the final regression. |

Not proven: why `npx` added 40–85 s while the host was slow (not reproduced under synthetic CPU or disk load). `node ../../node_modules/jest/bin/jest.js` avoids the wrapper.

### Browser E2E (Checkpoint C / C.1)

Environment: isolated QA-4 stack (throw-away `ddp_e2e_*` DB on `ddp-pgtest`, 3 PHP backends behind a pool, `next dev`), Playwright 1.48 / Edge, 1 worker, **PHP OPcache verified active by the harness**, `API_RATE_LIMIT_PER_MINUTE=600` for the throw-away stack only. Every run has a manifest and lifecycle phases under `apps/web/test-results/e2e-runs/<id>/`.

| Run | Result | Note |
|---|---|---|
| `10fd81e0` (OPcache NOT active) | 37 passed / 5 failed / 1 not run | Failures were latency (API 2-20 s per request) plus the "no access while /auth/me pending" UI defect. |
| `478078dd` (OPcache active, limiter 60) | 38 passed / 4 failed / 1 not run | Latency gone (calls 150-700 ms). Revealed: 429 from the 60/min limiter (d-E, j), stale rows after Reset Simulation (i), owner 403 on invoices (g). |
| `c58b2529` (OPcache active, limiter 600) | **41 passed / 2 failed**, 5.2 min | Failures: g (owner invoices 403, open product defect), i (stale spec expectation after DM-3). |
| `5b7fa65d` spec `i` only, after spec correction | 7/7 passed | Subset run, not a full run. |

Per-spec (run `c58b2529`): a 2/2, b 1/1, d 4/4, i 6/7 at that time (7/7 afterwards), j 5/5, k 23/23, g 0/1. Gate G4 stays **PENDING**: a final full run is required after the owner decides C1-RBAC-01. Gate G3 must be re-evidenced on the final tree (Checkpoint F).

Jest: full web suite 125 suites / 996 tests green after the changes; new tests: `lib/me.test.ts` (10), `lib/role-sync.test.ts` (13), `AccessNotice.test.ts` (10), `inventory/page.test.tsx` Reset-refresh regressions (2, verified RED without the fix). PHPUnit: `ApiRateLimitConfigTest` 2/2, Pint clean on changed PHP. Harness: `node --test scripts/e2e-lifecycle.test.js` 11/11.

Not executed: interrupt-path (SIGTERM) and repeated-cleanup live tests of the harness (covered by unit tests only).

## Phase 3 addendum (2026-12-04): final baseline certification of Checkpoints C and C.1

Supersedes the "G4 stays PENDING" and "G3 must be re-evidenced" statements above. Vocabulary: PASSED / FAILED / SKIPPED / BLOCKED / NOT EXECUTED. Host: Windows 11, PHP 8.3.26 ZTS, Node v24, ~12.6 GB free RAM at each start (minimum 4 GB), one heavy workload at a time. Secrets and credentials are never recorded.

Revisions: `54eb205` (backend, PostgreSQL, Jest, tsc, build) and `0f7af92` (browser). Between them only `docs/audit/business-process/12_BUSINESS_DECISION_REGISTER.md` changed, so application code and tests are identical. All runs had a clean working tree except the targeted g+i+j+k run (see below).

| Run | Tree | Engine / env | Result | Skips | Duration | Exit |
|---|---|---|---|---|---|---|
| Backend full `php artisan test` | `54eb205` clean | SQLite in-memory (`phpunit.xml.dist`) | **PASSED 1016 tests, 6906 assertions, 0 failed** | **26 skipped:** 25 PostgreSQL-only concurrency tests (no race database on SQLite) + 1 opt-in 100-user benchmark | 963.9 s | 0 |
| PostgreSQL `Concurrency` suite | `54eb205` clean | isolated `ddp-pgtest` (postgres:16-alpine, tmpfs, 127.0.0.1) | **PASSED 30 tests, 188 assertions** (RV-11, RV-12, `PosCheckoutConcurrencyTest` 6, payment lifecycle, invoice, delivery, WhatsApp) | **0** (no skip notice in the PHPUnit summary) | 4:49 | 0 |
| PostgreSQL parity (`Feature` filter: Pos, PaymentLifecycle, PaymentTest, Invoice, Rbac, FinancialReportingDates, ApiRateLimit, TrustedProxy, AuthMe, FinanceAccess) | `54eb205` clean | same | **PASSED 356 tests, 2624 assertions**; 7 PHPUnit doc-comment-metadata deprecations (existing, not failures) | 0 | ~14 min | 0 |
| Jest full `jest --ci` | `54eb205` clean | jsdom + the `order-flow` HTTP suite | **PASSED 125 suites, 1000 tests** | 0 | 233 s | 0 |
| `npx tsc --noEmit` (`npm run lint`) | `54eb205` clean | | **PASSED** (no output) | | ~5 s | 0 |
| ESLint | | | **NOT EXECUTED: not configured** (`npm run lint` is `tsc --noEmit`; no ESLint config exists) | | | |
| `next build` | `54eb205` clean | production build | **PASSED**, all routes generated | | ~30 s | 0 |
| Browser E2E targeted g+i+j+k, run `7b65e415` | `aa58dd0`, only a new untracked docs file | isolated PG + OPcache, 1 worker | **PASSED 36/36**, 1.9 min | 0 | 1.9 min | 0 |
| **Browser E2E FULL, run `b271a496`** | **`0f7af92`, `dirty:false`** | isolated PG, 3 `php -S` backends behind the pool, `next dev`, OPcache verified, `API_RATE_LIMIT_PER_MINUTE=600` (throw-away stack only) | **PASSED 43 expected / 43 passed / 0 failed / 0 skipped / 0 flaky**, retries 0 | 0 | 155 s run, 2.6 min | 0 |
| Spec g alone, run `82579b12` | `66ea27d` clean | same | PASSED 1/1 (13.2 s), first proof that BD-04 fixed the owner reversal | 0 | | 0 |
| Harness interrupt, run `c97e6946` | `0f7af92` | same, SIGTERM during RUNNING | exit **130**, phase INTERRUPTED, cleanup DONE (database dropped), 0 listeners, lock removed, 0 Playwright browser processes, only `ddp_test` left | n/a | | 130 |

Manifests and reports: `apps/web/test-results/e2e-runs/<run id>/` (`manifest.json`, `results.json`, `junit.xml`; git-ignored). Playwright per-test artifacts are git-ignored and overwritten by later runs.

### Classification of the two non-passing results of the earlier run `c58b2529`
- Spec `g` (timeout 90 s): **application defect**, BD-04 (`platform_owner` got 403 on `GET /invoices`). The failure screenshot and trace of that run were overwritten by later runs, so the causal chain "Payments page rejects its whole load when invoices fail" was **not re-observed from the original artifacts**; it is supported by the code path (`loadPaymentsList` throws on a non-OK invoices response) and by the fix: the spec passes after BD-04 without any change to the Payments page.
- Spec `i` (text not found): two **application defects** (stale simulated rows after Reset Simulation) plus a **test defect** (stale expectation after DM-3), fixed earlier; passes in runs `5b7fa65d`, `7b65e415`, `b271a496`.

### Targeted TDD evidence (RED then GREEN)
`InvoiceOwnerAuthorizationTest` RED 4/10 then 10/10; `ApiRateLimitCategoriesTest` RED 6 of 8 then 7/7; `me.test.ts` timeout tests RED then 12/12 (`me` + `role-sync` 25/25). Related regression after BD-04: `Invoice|Payment|Rbac|FinanceAccess|AuthMe|FinanceMetrics` 248 passed / 13 skipped / 0 failed (SQLite); after BD-05: `ApiRateLimit|LoginRateLimit|TrustedProxy|PosCheckoutTest|PosRefundTest|PaymentLifecycleTest|RbacRouteEnforcementTest` 82 passed.

### Local OPcache measurements (not production-representative)
See `docs/testing/PERFORMANCE_BUDGET_PROPOSAL.md`: `/api/health` median 1409 ms (P95 3487) without OPcache vs 57 ms (P95 77) with it; `/api/auth/me` unauthenticated 4609 vs 50 ms; `-d opcache.enable_cli=1` alone has no effect.

### What this does not establish
Business UAT (E6), hardware scanner/printer acceptance, production performance (no php-fpm / production-size P95), deployment OPcache and edge/proxy topology, security scans, backup/restore, and the opt-in 100-user benchmark are NOT EXECUTED. BD-01, BD-02, BD-03, BD-05 (values) and BD-06 are not approved.


## Phase 4 - Checkpoint D certification (2026-12-04, candidate `81ae2f5`, working tree clean)

Code commits since the previous certified baseline `0f7af92`: `e637786` (owner read parity), `efd451a` (BD-07 matrix-granular owner writes, audit-log immutability, settings history), `f5277e0` (BD-08 stock compensation + additive migration + PostgreSQL race tests), `e4f703f` (frontend parity), then documentation commits `3081d10`, `779f99e`, `81ae2f5`. Every run below was executed sequentially on `81ae2f5` (`git status` clean before each run; no other heavy workload ran concurrently).

| Run | Engine / env | Result | Skips | Duration |
|---|---|---|---|---|
| Backend full `phpunit` | SQLite in-memory (`phpunit.xml.dist`) | **PASSED 1090 tests, 7215 assertions, 0 failed**, 8 pre-existing PHPUnit deprecations | **28** (PostgreSQL-only race tests and the opt-in benchmark; they run in the next two rows) | 27:50 |
| PostgreSQL parity `--testsuite Unit,Feature` | isolated `ddp-pgtest` (postgres:16-alpine, tmpfs, 127.0.0.1), DB `ddp_test` | **PASSED 1055 tests, 7170 assertions, 0 failed** | **0** | 19:18 |
| PostgreSQL `--testsuite Concurrency` | same; random `ddp_payment_race_<hex>` databases created and dropped by the harness | **PASSED 32 tests, 198 assertions** (30 earlier + 2 new BD-08 races) | **0** | 5:04 |
| Jest full | jsdom + `order-flow` HTTP suite | **PASSED 125 suites, 1002 tests** | 0 | 289 s |
| `npx tsc --noEmit` (`npm run lint`) | | **PASSED** | | ~17 s |
| ESLint | | **NOT EXECUTED: not configured** (no ESLint config exists; `npm run lint` is `tsc --noEmit`) | | |
| `next build` | production build | **PASSED** | | ~1 min |
| **Browser E2E FULL, run `f86485b1`** | isolated QA-4 stack (throw-away `ddp_e2e_f86485b1`, 3 `php -S` backends behind the pool, `next dev`, OPcache verified, `API_RATE_LIMIT_PER_MINUTE=600` for that stack only), 1 worker | **PASSED 43 / 43, 0 failed, 0 skipped**, manifest `git.commit=81ae2f5`, `dirty:false`, result `PASSED`, cleanup `DONE` (database dropped) | 0 | 3.8 min |

Manifest and reports: `apps/web/test-results/e2e-runs/f86485b1/` (git-ignored).

### TDD evidence (RED then GREEN)
- `PlatformOwnerWriteAuthorizationTest`: 6 of 18 failed before the change (plus one test-data error), 19/19 after. `AdminGovernanceAuthorizationTest`: 3 of 9 failed (settings previous values, audit immutability), 9/9 after. `B2bOrderCancellationInventoryTest`: 10 of 13 failed, 13/13 after. Web: `operations` and `data-intelligence` owner tests failed, then 32/32.
- Related suites after each change: 447 (authorization), 166 (audit/settings/POS delivery/RBAC), 208 (cancellation/invoice/pilot/delivery) tests, all green; BD-08 and BD-07 feature suites also green on PostgreSQL (55 tests).
- Migration `2026_12_05_000001` ran up, `rollback --step=1`, up again on a scratch SQLite file; it also runs in `migrate:fresh` on PostgreSQL (every PostgreSQL run above). A `migrate:rollback` on PostgreSQL was not executed separately.

### What this run does not establish
The browser E2E suite does not drive the new owner write actions or the cancellation flow; those are covered at API level (SQLite and PostgreSQL). Business UAT (E6), hardware, production-size performance, deployment OPcache/proxy topology, security scanning, backup/restore remain NOT EXECUTED here (Checkpoint E tracks them).


## Phase 5 - Final regression and release-baseline certification (2026-12-04, times UTC+7)

**Revision statement (read before the table).** The executable content (everything outside `docs/`, `.serena/` and `apps/web/AGENTS.md`) last changed at `af59c52`. The three later commits (`31a7a12`, `96362a6`, `fa051ed`) are documentation / knowledge-memory only; this was verified with `git diff --name-only af59c52 HEAD` (empty after excluding those paths). The phases below ran **sequentially**, but **not all on the same commit hash**; each row names the HEAD it ran on. Because the executable content is identical, the results apply to the same code, but no row claims a single SHA for the whole regression. Nothing was pushed.

| Phase | HEAD at run | Window | Duration | Result | Exit |
|---|---|---|---|---|---|
| 1 SQLite PHPUnit (original run) | `31a7a12`, clean | 12:54:28-13:12:22 | 17:52 | **FAILED**: 1110 tests, 7303 assertions, **1 failure**, 28 skipped, 8 deprecations | 1 |
| 2 PostgreSQL parity (`Unit,Feature`) | `31a7a12` | 13:12:22-13:40:19 | 27:56 | **PASSED** 1075 tests, 7260 assertions, **0 skipped**, 8 deprecations | 0 |
| 3 PostgreSQL `Concurrency` | `31a7a12` | 13:40:19-13:45:33 | 5:13 | **PASSED** 32 tests, 198 assertions, **0 skipped** | 0 |
| 4 Jest full | `31a7a12` | 13:45:33-13:50:58 | 321 s | **PASSED** 125 suites, 1002 tests | 0 |
| 5 `tsc --noEmit` | `31a7a12` | 13:50:58-13:51:52 | ~54 s | **PASSED** | 0 |
| 6 `next build` | `31a7a12` | 13:51:52-13:52:55 | ~63 s | **PASSED** | 0 |
| 7 Backup/restore drill | `31a7a12` | 13:52:55-13:59:36 | 6:41 (incl. seed and cleanup) | **PASSED** (see below) | 0 |
| 8 Browser E2E (isolated stack) | `96362a6` (executable-equivalent) | ended 14:09:44 | ~10 min incl. stack start | **PASSED 43/43**, run `c5fe2786`, rc 0 | 0 |
| 9 SQLite PHPUnit (full rerun) | `fa051ed`, `dirty=0` | 15:22:12-15:38:39 | 16:25 | **PASSED**: 1110 tests, 7305 assertions, **0 failures**, 28 skipped, 8 deprecations | 0 |
| ESLint | - | - | - | **NOT EXECUTED: not configured** (`npm run lint` is `tsc --noEmit`) | - |

Phase 8 note: the E2E run happened while HEAD was `96362a6`; its manifest records that commit. Phases 1-7 ran on `31a7a12`, Phase 8 on `96362a6`, Phase 9 on `fa051ed`.

### The SQLite failure (Phase 1) - classified INTERMITTENT, UNREPRODUCED, root cause NOT PROVEN

- Failing test: `OrderConcurrencyTest::test_concurrent_admin_approvals_append_one_confirmed_history`. One of two concurrent admin approvals received HTTP 500; the logged cause was SQLite `database is locked` (an immediate BUSY from two `php -S` servers sharing one file-backed database, which is how the SQLite race harness `SqliteHttpRaceCase` works).
- The original log is preserved unchanged: `r5-sqlite.FAILED-original.log` (scratchpad; not edited, not overwritten).
- Targeted reruns: 6/6 isolated passes of that test and 4/4 passes of its class, plus the PostgreSQL runs, the authoritative engine for concurrency (Phase 2 parity 1075 tests and Phase 3 Concurrency 32/32, 0 skipped, which include the PostgreSQL order/invoice approval race classes). Whether the named SQLite test method is executed verbatim in the PostgreSQL phases was not separately verified.
- Full SQLite rerun (Phase 9): 1110 tests, **0 failures**. Both results are kept; the rerun does not erase the failure.
- Classification: an intermittent, unreproduced concurrency failure in the SQLite race harness. It is **not** recorded as passed and it is **not** proven to be infrastructure-only; the application path it exercises is separately proven under PostgreSQL. No retry was added, no timeout raised, no assertion changed, no code changed.
- **Open question for the release owner:** is SQLite a supported runtime or a development/test engine only? Production and CI parity use PostgreSQL; `phpunit.xml.dist` uses in-memory SQLite for speed. The SQLite file-backed race harness is sensitive to BUSY errors by design; if SQLite is development-only, the SQLite concurrency tests should be treated as smoke checks and PostgreSQL as the gate. Not decided here (see roadmap item 10 in `independent-review/08_PROCESS_OPTIMIZATION_ROADMAP.md`).

### Skip accounting (28 skipped on SQLite = 28 explained)

| Group | Count | Why | Where it actually ran |
|---|---|---|---|
| PostgreSQL-only concurrency classes ("PostgreSQL race database is unreachable") | 23 | They require PostgreSQL | Phase 3: 32 Concurrency tests on PostgreSQL, 0 skipped |
| `WhatsAppPostgresConcurrencyTest` | 2 | PostgreSQL-only (reason inferred from the class name and the same skip mechanism; not separately re-read) | Phase 3 |
| PostgreSQL-only reminder scenarios (`InvoiceReminderPostgresScenarios`: "requires DB_CONNECTION=pgsql") | 2 | They require PostgreSQL | Phase 2/3 (0 skipped) |
| Opt-in `LoadTest` benchmark | 1 | Opt-in (100-user benchmark) | NOT EXECUTED |

23 + 2 + 2 + 1 = 28. The PostgreSQL parity run reports 0 skipped, confirming the SQLite skips were executed on PostgreSQL. 

### Backup/restore drill (Phase 7) - disposable container only

`scripts/pg-backup-restore-drill.sh` against `ddp-pgtest`: source database of 59 tables / 1297 rows; backup 297,567 bytes plain, 297,584 encrypted (AES-256), dump **2750 ms**, restore into a **new** database **5071 ms**. Checks PASSED: identical row counts per table, all constraints validated, audit immutability trigger restored, 52 sequences at or beyond the highest column value, stock ledger reconciles with balances (0 mismatches), no orphaned order items. Both drill databases and local files were removed (the live and `ddp_test` databases were never touched).

Limits: these are **measured** times on a tiny fictional dataset on a Windows host. They are **not** an RTO (none is approved, BD-09) and say nothing about RPO (no scheduled backup exists). The fixture has 0 orders, so financial/POS/B2B consistency of restored production-shaped data is NOT VERIFIED.

### E3 local baseline

The single-client local latency table (P50/P95/P99 per endpoint) is recorded in `13_REMEDIATION_BACKLOG.md` ("E3 local baseline"). It is non-production-representative and is not evidence for the BD-06 budgets.

### What this regression does not establish

Production performance; Business UAT (E6; the matrix is prepared in `independent-review/09_BUSINESS_UAT_SCENARIO_MATRIX.md`); physical scanner/printer (HW-01..04 BLOCKED); nginx headers on a running proxy; `ci.yml` on a GitHub runner (never run); a PostgreSQL `migrate:rollback` rehearsal; restored-data business consistency; dynamic security scanning; ESLint.

### Certified baseline and separate statuses

| Dimension | Status |
|---|---|
| Baseline (executable content) | `af59c52`; documentation-only commits follow it (HEAD at certification `fa051ed`, tree clean). Results per phase are bound to the HEADs in the table. |
| Functional (automated) | PASSED, with one recorded intermittent SQLite harness failure (Phase 1) and a passing full rerun (Phase 9); PostgreSQL parity and concurrency passed with 0 skipped |
| Security | Repository-level fixes verified by tests; no dynamic scan; 27 framework advisories open (BD-10) |
| Performance | Local non-representative baseline only; production NOT VERIFIED |
| Operational readiness | Partial: readiness endpoint, runbook and a passing drill; no scheduled backup, off-host copy or alerting (BD-09) |
| Business UAT | NOT EXECUTED |
| Hardware acceptance | BLOCKED |
| Production deployment approval | **NOT GRANTED** |
