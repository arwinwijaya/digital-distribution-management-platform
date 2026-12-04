# Performance Budget Proposal (BD-06) and Measurement Protocol

Status: **PROPOSED engineering targets. Not approved, not enforced, no compliance is claimed.** Registered as BD-06 in `docs/audit/business-process/12_BUSINESS_DECISION_REGISTER.md`. These numbers are internal engineering targets chosen for this product's interactive screens; they are not an industry standard and are not derived from a measured production workload. A target is only "met" when the protocol below has been executed on the reference environment and the result is recorded in `TEST_EXECUTION_REPORT.md`.

## Proposed P95 targets (server response time, ms)

| Operation | Endpoint(s) | P95 target |
|---|---|---:|
| Authentication login | `POST /api/auth/login` | 1500 |
| Session / permissions | `GET /api/auth/me` | 300 |
| Barcode lookup | `GET /api/pos/lookup?code=` | 300 |
| Product search | product / inventory search endpoints | 500 |
| POS checkout | `POST /api/pos/checkout` | 1000 |
| Payment verification | `POST /api/payments/{id}/verify` | 1000 |
| Invoice detail | `GET /api/invoices/{id}` | 500 |
| Delivery update | `PATCH /api/deliveries/{id}/status` | 1000 |
| Dashboard | `GET /api/analytics/dashboard` | 1500 |

This table replaces the earlier proposal in the remediation backlog (login 1500, auth/me 300, product search 300, barcode 200, product list 500, POS checkout 1000, order create 1000, payment verify 800, invoice detail 500, inventory 500, delivery assign 800, dashboard 1500). Operations not in the table (order create, product list, inventory, delivery assign) have no proposed target until one is requested.

Login is intentionally slow: password hashing (bcrypt cost), the login throttle and the audit write are security controls and must not be weakened to meet a number.

## What must NOT be traded for speed

Password hashing cost, authorization and RBAC checks, `lockForUpdate()` row locking and stable lock order, DB transactions, idempotency keys and payload hashes, server-authoritative money calculation, audit-log writes, rate limiting. A budget miss is fixed by measuring and removing real waste (queries, N+1, missing indexes, runtime configuration), never by removing a control.

## Reference environment (must be recorded with every result)

- PHP version, SAPI, `php -v`, and the **effective** OPcache state of the serving process (`extension_loaded('Zend OPcache')`, `opcache_get_status()['opcache_enabled']`, `validate_timestamps`, `memory_consumption`). A `-d opcache.enable_cli=1` flag is a silent no-op when the extension is not loaded.
- Server model: production-like is `php-fpm` behind nginx (repository Docker image). `php -S` is single-threaded and is only an E2E convenience; its numbers are not production latency.
- PostgreSQL 16 on the same host or network tier as production would use; not SQLite. Record `shared_buffers`, whether data is on tmpfs, and whether the dataset fits in memory.
- Host: CPU count, RAM, free memory at start, other workloads running. Browser/Jest/PHPUnit must not run concurrently.
- Application: git commit, working-tree clean/dirty, `APP_DEBUG=false`, `LOG_LEVEL`, cache/queue/session drivers, `API_RATE_LIMIT_*` values (rate limits must be set so they are not what is being measured, and that setting recorded).

## Dataset

Record the row counts per table. Minimum for a meaningful run: 50 outlets, 500 products, 20 000 orders with 2 items average, 20 000 invoices, 30 000 payments, 100 000 stock movements, 100 000 audit-log rows, 5 000 POS transactions. The seeded E2E fixture (a handful of rows) is **only** valid for functional checks and per-request SQL counts, never for a P95 claim. Production-size data has not been produced yet.

## Concurrency

Report each operation at concurrency 1 (latency floor), then at the expected peak (initial proposal: 5 simultaneous cashiers for POS lookup/checkout, 10 simultaneous interactive users for read endpoints). Concurrency against `php -S` is not meaningful; use `php-fpm` with the production pool settings.

## Warm-up and measurement method

1. Start from a freshly started stack; run 20 discarded warm-up requests per operation (OPcache, route cache, DB plan cache, connection setup).
2. Authenticate once and reuse the token (except for the login operation itself, which uses valid credentials and respects the login throttle).
3. Run at least 200 measured requests per operation and concurrency level (100 minimum for expensive writes, with unique idempotency keys and enough stock/credit that no request is rejected for business reasons).
4. Record per operation: n, error rate (non-2xx and non-expected 4xx), min, median, P95, P99, max, and for the server side the SQL statement count and total SQL time (query log or `DB::listen`).
5. Report the result as PASSED / FAILED / NOT EXECUTED against the proposed target and keep the raw samples. Never raise a timeout to hide latency.
6. Re-run after any performance change under the same conditions and report before/after.

## Evidence so far (local, not production-representative)

| Date | Measurement | Result | Scope limits |
|---|---|---|---|
| 2026-12-04 | `GET /api/health`, `php -S`, SQLite, PHP 8.3.26 ZTS Windows, **no OPcache** (the local `php.ini` has `;zend_extension=opcache`), 40 requests after 5 warm-up | min 574 / median 1409 / P95 3487 / max 3683 ms | Single-threaded built-in server, framework boot only. |
| 2026-12-04 | same, **`-d zend_extension=opcache -d opcache.enable_cli=1`** | min 32 / median 57 / P95 77 / max 80 ms | Same. |
| 2026-12-04 | `GET /api/auth/me` unauthenticated (full middleware stack, 401 path), no OPcache vs OPcache | median 4609 / P95 6779 ms vs median 50 / P95 76 ms | Not the authenticated `/auth/me` with a database read of the user; not representative of the 300 ms target. |
| 2026-12-04 | `-d opcache.enable_cli=1` only (extension not loaded), 12 requests | median 897 / P95 1109 ms (same order as no OPcache) | Confirms the flag alone is a no-op. |
| 2026-12-03 | Isolated E2E stack (PostgreSQL, 3 `php -S` backends, OPcache active): E2E API calls | 150 to 700 ms each; 1 to 11 SQL, 3 to 28 ms SQL per request on the small fixture | Fixture-sized data, one user, no concurrency study; not a P95 claim. |

No budget in this document is currently verified.
