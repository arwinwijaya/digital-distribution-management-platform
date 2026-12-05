# Performance Verification (BD-05 rate limits, BD-06 P95 budgets)

Status: **LOCAL PRODUCTION-LIKE, NOT PRODUCTION.** Every number in this document was measured on a developer laptop running an isolated Docker stack that mimics the production topology (nginx, php-fpm with OPcache, PostgreSQL 16). It is evidence about the application's behaviour under a modelled load on that machine. It is not a production measurement, not a capacity guarantee, and not a compliance claim against any budget. The BD-05 and BD-06 values remain **PROPOSED** decisions.

Date of measurement: 2026-12-05. Code under test: HEAD `aa6ca2c` plus the uncommitted request-validation changes in the working tree at that time (the image was built from the working tree, not from a registry).

This document replaces the earlier single-client `php -S` baseline for the purposes of BD-05/BD-06. `php -S` is single-threaded and its numbers are not production latency (see `docs/testing/PERFORMANCE_BUDGET_PROPOSAL.md`).

Contents: 1 Summary, 2 Environment, 3 Workload model, 4 Dataset, 5 Results, 6 BD-06 budget comparison, 7 Rate limits (BD-05), 8 Capacity and php-fpm, 9 OPcache, 10 Database, 11 Concurrency (locks, races), 12 Findings and recommended actions, 13 Caching notes, 14 Variance and noise, 15 Limitations / NOT VERIFIED, 16 Reproduction, Appendix (full per-operation tables).

---

## 1. Summary

All figures LOCAL PRODUCTION-LIKE, NOT PRODUCTION.

| Question | Result |
|---|---|
| Do the 9 BD-06 P95 budgets hold at the **modelled load** (about 5 requests/s, 33 users)? | Yes, MET for all 9 lines in both x1 runs (worst x1 P95 per line is 1.6x to 10x under budget; per-line figures in section 6). Login was measured at baseline only. |
| At **2x stress** (about 10 requests/s, 66 users)? | Yes, MET for all 9 lines (worst P95 across 3 runs 624 ms, delivery update, vs budget 1000 ms; the worst runs carried measurement-sampler overhead, see section 14). |
| At **4x** (about 20 requests/s)? | NOT MET. One run survived with P95 1.2 to 1.9 s on most lines and a listen queue up to 47; three further 4x runs collapsed into 30 s client timeouts (31 % to 80 % failed requests). The single-node capacity knee on this machine sits between about 10 and 20 requests/s. |
| Default `API_RATE_LIMIT_PER_MINUTE=60`? | No 429 under the modelled per-user load (max 18 to 20 requests per user per 60 s). It does produce 429 for a plausible page load: an outlet user paging an order list (12 requests every 6 s) hit 429 in 5 of 10 page loads. |
| Category limits (lookup 180, report 30, POS checkout 30, payment verify 20, reverse 10 per minute)? | 0 x 429 and no latency change under the modelled load (modelled maxima are 8, 4, 2, 4 per minute; reverse is not exercised by the model). |
| Biggest bottleneck? | CPU of the 2-CPU API container with `pm.max_children=5`, and (separately) data-growth-sensitive aggregate queries behind the dashboard. Not memory, not DB connections, not I/O. |
| OPcache? | Decisive. With OPcache disabled the same x1 load gives P95 4070 ms instead of 174 ms (23x) and the API container burns 120 % CPU instead of 17 %. It was verified active in the measured runs. |
| Application defects? | No functional defect found. Four performance/robustness candidates with evidence (section 12): lock-order inversion that deadlocks (absorbed by retries), `order_id` collisions (absorbed by retries), `GET /deliveries` N+1 pattern, `GET /payments` N+1 pattern. None were fixed here. |

---

## 2. Environment

LOCAL PRODUCTION-LIKE, NOT PRODUCTION.

| Item | Value |
|---|---|
| Host | Windows 11 Pro laptop, Docker Desktop 29.9.3 (Linux VM with 4 CPUs, about 8 GB RAM). The load generator, Docker Desktop, the IDE and the (idle) dev stack all shared this host. Real hardware, NUMA, disk and network are not representative. |
| Stack | Isolated compose project `ddpperf` (`scripts/perf/compose.perf.yml`), loopback ports only. The existing dev stack and test database were not touched. |
| API image | `ddpperf-api:local`, built from `apps/api/Dockerfile` (working tree). PHP 8.3.37, SAPI `fpm-fcgi`, Laravel 11, `APP_DEBUG=false`, `LOG_LEVEL=warning`, config/route/event caches warmed by the repo entrypoint. |
| nginx | `nginx:1.27-alpine`, generated from the repo `docker/nginx/default.conf` with the Next.js upstream removed and fpm-status endpoints added. Plain HTTP (no TLS). |
| Database | `postgres:16-alpine`, `max_connections=100`, `shared_buffers=128MB` (default), `pg_stat_statements` enabled, `track_io_timing=on`, `log_lock_waits=on`. Data on a named Docker volume. |
| Redis | `redis:7-alpine` (cache, session, queue driver `redis`, as in the production compose). |
| Resource limits | api 2 CPUs / 1 GB; db 1.5 CPUs / 1.5 GB; redis 0.5 CPU / 256 MB; nginx 0.5 CPU / 128 MB. |
| php-fpm | `pm=dynamic`, `pm.max_children=5`, `start_servers=2`, `min_spare_servers=1`, `max_spare_servers=3`, `process_idle_timeout=10s`. This is the image default; the repo's `docker/api/fpm-pool.conf` only sets `clear_env=no`. Varied to 16 in some runs (section 8). |
| OPcache (verified through an fpm-served probe, not CLI) | `opcache.enable=1`, `validate_timestamps=0`, `memory_consumption=192`, `interned_strings_buffer=16`, `max_accelerated_files=20000`, JIT off. Hit rate 99.98 %, 993 scripts cached, cache not full. Disabled deliberately in section 9. |
| Rate limits | Default stack value `API_RATE_LIMIT_PER_MINUTE=60` (compose default; the repository default is not changed). The harness raised it to 100000 for most runs so the latency numbers are not contaminated by 429s, and ran the default separately (section 7). Category limiters were set only through `API_RATE_LIMIT_*` environment overrides in the perf stack. |
| Auth | Real `POST /api/auth/login`, real JWTs. Load users were created at the default bcrypt cost (12); seeding used a cheap cost only for the seeding step. |
| Secrets | Throwaway, generated per stack, never committed or printed. |
| Teardown | Containers, volumes, networks and the image removed and verified (0 `ddpperf` resources remain). |

---

## 3. Workload model (PROPOSED, parameterised)

This model is an **assumption** made for this verification, not measured production traffic. Stakeholders should replace the rates with real figures (the generator takes a `--scale` multiplier; the per-role rates are constants at the top of `scripts/perf/load.mjs`).

Per virtual user at scale 1 (open-loop, jittered +/-30 %, so slow responses do not reduce offered load):

| Role (VUs at x1) | Behaviour |
|---|---|
| Cashier (8) | barcode lookup about every 10 s; one cash POS checkout about every 45 s |
| Outlet (15) | catalogue browse every 15 s; own order list every 30 s; credit every 60 s; create order every 60 s; pay (transfer) every 45 s once an order is Delivered |
| Admin (4) | approve every 20 s; assign delivery every 30 s; verify payments every 20 s; inventory/product/ledger query every 20 s; order list every 30 s; dashboard every 45 s |
| Driver (3) | delivery list every 15 s; start then deliver every 10 s |
| Finance (2) | payment list every 40 s; invoice list every 20 s; invoice detail every 25 s; finance metrics every 60 s (finance cannot verify, RBAC returns 403) |
| Report user (1) | one heavy report/analytics call every 20 s, rotating over insight, invoice PDF, AI segmentation, AI recommendations, sales performance, geographic, suppliers, stock planning |
| Every VU | `GET /auth/me` about every 90 s |

Orders flow through the real pipeline (outlet creates, admin approves, admin assigns a driver, driver starts and delivers, outlet pays, admin verifies). Maker-checker holds (creator is not verifier).

| Scale | VUs | Offered load | Per-user requests/min (mean, p95, max of any 60 s window) |
|---|---:|---:|---|
| x1 (modelled load) | 33 | about 5 req/s (about 300/min) | 9.3, 18, 20 |
| x2 (stress) | 66 | about 10 req/s | 9.3, 18, 20 |
| x4 (overload probe) | 132 | about 20 req/s | 9.2, 17, 19 |
| Baseline | 1 sequential client | 10.4 req/s (closed loop, no concurrency) | n/a |

Run protocol: 30 s warm-up discarded, 240 s measured window (120 s for the OPcache runs, 180 s for two x4 sampler runs). Login latency is measured separately with 30 paced logins because the real login throttle (10/min per account, 30/min per IP) would otherwise dominate.

---

## 4. Dataset

LOCAL PRODUCTION-LIKE, NOT PRODUCTION. Synthetic data created through the real HTTP kernel by `scripts/drill/seed-business-data.php` at scale 6 (phases A to F completed; phase G, a set of negative tests, aborted on a seeder-side assumption and is irrelevant here).

| Table | At start of campaign | At end of campaign |
|---|---:|---:|
| products | 1,920 | 1,920 |
| outlets | 723 | 723 |
| users | 709 | 747 |
| B2B orders | 2,010 | 4,295 |
| POS orders | 1,021 | 2,763 |
| order items | 7,569 | 15,922 |
| invoices | 2,701 | 6,318 |
| payments | 2,154 | 4,552 |
| stock movements | 10,867 | 19,418 |
| audit logs | 14,055 | 22,867 |
| deliveries | 1,488 | 2,535 |
| database size | 30 MB | 45 MB |

Important: the load runs themselves create orders (about 3,000 requests that create an order or a checkout plus about 280 in the race test), so **the dataset more than doubled during the campaign** (3.0k to 7.1k orders). Later runs therefore ran against more data than earlier runs. This is a confounder for run-to-run comparison (section 14) and also a free data-growth probe (section 10). The whole database fits in `shared_buffers` (no block reads from disk in any run), so I/O behaviour at real data volume is NOT VERIFIED.

---

## 5. Results

LOCAL PRODUCTION-LIKE, NOT PRODUCTION. All latencies are client-observed milliseconds through nginx on loopback (server time plus queueing, no network). Percentiles with fewer than about 30 samples are close to the maximum and are noisy.

### 5.1 Overall, by load level

| Run (label) | Load | Window | Requests | Throughput | P50 | P95 | P99 | 429 | Other 4xx | 5xx | Client/net errors |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| a-baseline | single client | per-op blocks | 3,590 | 10.4 rps (sequential) | 51 | 151 | 271 | 0 | 46 (harness: see note) | 0 | 0 |
| b-load-x1 | modelled load | 240 s | 1,232 | 5.1 rps | 53 | 154 | 254 | 0 | 0 | 0 | 0 |
| b2-load-x1 (repeat) | modelled load | 240 s | 1,205 | 5.0 rps | 71 | 216 | 366 | 0 | 0 | 0 | 0 |
| d-limit60-x1 | modelled load, default 60/min limit | 240 s | 1,193 | 5.0 rps | 49 | 145 | 225 | 0 | 0 | 0 | 0 |
| f-categories-x1 | modelled load, category limits | 240 s | 1,208 | 5.0 rps | 61 | 186 | 321 | 0 | 0 | 0 | 0 |
| c-load-x2 (heavy sampler) | 2x | 240 s | 2,457 | 10.2 rps | 69 | 385 | 603 | 0 | 0 | 0 | 0 |
| c2-load-x2-nosampler | 2x, no sampler | 240 s | 2,444 | 10.2 rps | 57 | 201 | 417 | 0 | 0 | 0 | 0 |
| c3-x2-default-light | 2x, light sampler | 240 s | 2,438 | 10.2 rps | 44 | 130 | 217 | 0 | 0 | 0 | 0 |
| k-x4-default-light | 4x, light sampler | 240 s | 4,850 | 20.2 rps | 83 | 1,386 | 2,221 | 0 | 0 | 0 | 0 |
| k4-x4-default-sample | 4x, heavy sampler | 180 s | 3,283 | 18.2 rps | 21,205 | 29,165 | 29,734 | 0 | 0 | 0 | 2,637 (80 %) |
| g-fpm16-x2 / g2 | 2x, `max_children=16` | 240 s | 2,434 / 2,397 | 10.1 / 10.0 rps | 66 / 70 | 335 / 334 | 980 / 763 | 0 | 0 | 0 | 0 |
| k2-x4-fpm16-light / k3 | 4x, `max_children=16` | 240 / 180 s | 4,664 / 3,329 | 19.4 / 18.5 rps | 11,218 / 19,756 | 26,558 / 29,277 | 28,791 / 39,362 | 0 | 0 | 0 | 1,487 (32 %) / 2,488 (75 %) |
| h-opcache-off-x1 | modelled load, OPcache off | 120 s | 596 | 5.0 rps | 269 | 4,070 | 4,930 | 0 | 0 | 0 | 0 |
| i-opcache-on-x1 | modelled load, OPcache on | 120 s | 606 | 5.1 rps | 52 | 174 | 376 | 0 | 0 | 0 | 0 |

Notes:

- "Client/net errors" are requests that did not complete within the 30 s client timeout. At 4x these are saturation, not HTTP 5xx: the server returned **0 x 5xx in every run**.
- The baseline's 46 "other 4xx" were harness issues, not application errors: two missing admin accounts in the login block (re-run separately, section 5.2) and two report endpoints (`ai_segmentation`, `ai_recommendations`) that were called with a role that is not allowed. Those two are therefore "-" in the baseline table and were measured in the load runs with a report-role user.
- Throughput equals offered load in every non-collapsed run, so the numbers are latency at a fixed offered rate, not maximum throughput.

### 5.2 (a) Baseline: single sequential client

3,590 requests, 100 to 200 per operation, 20 discarded warm-up requests per block. Dataset at the start of the campaign (about 3.0k orders). Login measured separately (30 paced logins, 8 admin and 2 cashier accounts, bcrypt cost 12).

| Operation | n | P50 ms | P95 ms | P99 ms | max ms |
|---|---:|---:|---:|---:|---:|
| login (a-login) | 30 | 277 | 399 | 576 | 576 |
| auth_me | 200 | 24 | 32 | 38 | 126 |
| lookup (barcode) | 200 | 36 | 65 | 104 | 199 |
| product_search | 200 | 59 | 118 | 157 | 186 |
| inventory | 200 | 35 | 57 | 168 | 173 |
| outlet_products | 200 | 38 | 54 | 144 | 190 |
| stock_movements | 200 | 35 | 50 | 160 | 200 |
| checkout (POS) | 100 | 100 | 266 | 319 | 457 |
| order_create | 100 | 85 | 135 | 269 | 550 |
| approve | 100 | 82 | 179 | 220 | 220 |
| delivery_assign | 100 | 90 | 282 | 405 | 786 |
| delivery_start | 100 | 81 | 207 | 260 | 281 |
| delivery_done | 100 | 83 | 145 | 228 | 233 |
| delivery_list | 200 | 62 | 103 | 214 | 227 |
| payment_create | 100 | 81 | 194 | 233 | 248 |
| payment_verify | 100 | 74 | 100 | 188 | 196 |
| invoice_detail | 200 | 47 | 68 | 109 | 160 |
| invoice_list | 200 | 42 | 78 | 149 | 186 |
| dashboard | 100 | 83 | 213 | 268 | 282 |
| finance_metrics | 100 | 51 | 80 | 145 | 170 |
| credit | 200 | 39 | 105 | 168 | 235 |
| orders_admin | 200 | 48 | 78 | 146 | 193 |
| outlet_orders | 200 | 51 | 113 | 177 | 239 |
| report_insight | 20 | 222 | 427 | 472 | 472 |
| report_invoice_pdf | 20 | 103 | 136 | 146 | 146 |
| report_sales_performance | 20 | 56 | 83 | 84 | 84 |
| report_geographic | 20 | 37 | 53 | 173 | 173 |
| report_suppliers | 20 | 38 | 73 | 84 | 84 |
| report_stock_planning | 20 | 37 | 53 | 57 | 57 |

### 5.3 (b) Modelled load (x1) and (c) 2x stress: P95 per operation

P95 in ms, with sample count of the x1 run in brackets (so small-sample rows are visible). Full P50/P95/P99/rps tables for the key runs are in the Appendix. The x1 pair (b, b2) is an identical-configuration repeat. The x2 triple (c, c2, c3) differ only in how much measurement overhead was running (c: docker stats and psql sampler at 1 Hz, c2: none, c3: fpm-status poll only).

| Operation | baseline | x1 (b) | x1 repeat (b2) | x2 (c, heavy sampler) | x2 (c2, no sampler) | x2 (c3, light sampler) |
|---|---:|---:|---:|---:|---:|---:|
| approve | 179 (100) | 148 (47) | 226 (48) | 507 (99) | 223 (96) | 157 (96) |
| auth_me | 32 (200) | 78 (86) | 100 (89) | 178 (173) | 86 (175) | 65 (177) |
| checkout | 266 (100) | 197 (41) | 309 (44) | 564 (84) | 320 (88) | 163 (84) |
| credit | 105 (200) | 73 (61) | 219 (59) | 255 (120) | 112 (120) | 66 (116) |
| dashboard | 213 (100) | 106 (21) | 142 (23) | 580 (45) | 271 (42) | 142 (42) |
| delivery_assign | 282 (100) | 205 (35) | 217 (30) | 511 (64) | 241 (64) | 113 (63) |
| delivery_done | 145 (100) | 159 (29) | 214 (26) | 624 (61) | 213 (58) | 194 (58) |
| delivery_list | 103 (200) | 296 (49) | 469 (48) | 552 (98) | 390 (97) | 243 (96) |
| delivery_start | 207 (100) | 159 (32) | 366 (28) | 476 (59) | 226 (61) | 117 (61) |
| finance_metrics | 80 (100) | 118 (7) | 115 (9) | 453 (14) | 346 (15) | 77 (15) |
| inventory | 57 (200) | 229 (16) | 176 (13) | 179 (26) | 125 (29) | 42 (28) |
| invoice_detail | 68 (200) | 206 (19) | 307 (19) | 317 (39) | 136 (41) | 124 (37) |
| invoice_list | 78 (200) | 140 (25) | 180 (24) | 230 (48) | 215 (47) | 69 (48) |
| lookup | 65 (200) | 100 (189) | 135 (190) | 267 (393) | 164 (389) | 60 (384) |
| order_create | 135 (100) | 181 (55) | 232 (58) | 490 (120) | 233 (120) | 156 (126) |
| orders_admin | 78 (200) | 119 (32) | 172 (32) | 378 (62) | 184 (62) | 109 (64) |
| outlet_orders | 113 (200) | 120 (120) | 186 (120) | 281 (235) | 153 (240) | 102 (243) |
| outlet_products | 54 (200) | 134 (239) | 137 (238) | 313 (486) | 155 (478) | 86 (480) |
| payment_create | 194 (100) | 191 (27) | 355 (25) | 570 (53) | 317 (52) | 160 (52) |
| payment_verify | 100 (100) | 195 (46) | 204 (24) | 320 (56) | 196 (51) | 150 (50) |
| payments_list | n/a | 256 (12) | 395 (12) | 734 (26) | 359 (27) | 179 (25) |
| product_search | 118 (200) | 113 (16) | 134 (11) | 375 (32) | 260 (37) | 129 (27) |
| stock_movements | 50 (200) | 160 (16) | 257 (23) | 390 (39) | 310 (30) | 85 (42) |
| report_insight | 427 (20) | 98 (1) | 112 (1) | 504 (3) | 252 (3) | 132 (3) |
| report_invoice_pdf | 136 (20) | 116 (1) | 127 (1) | 174 (3) | 115 (3) | 226 (3) |
| report_sales_performance | 83 (20) | 127 (2) | 136 (2) | 507 (3) | 85 (3) | 163 (3) |
| report_geographic | 53 (20) | 78 (2) | 113 (2) | 363 (3) | 330 (3) | 36 (3) |
| report_suppliers | 73 (20) | 66 (1) | 37 (1) | 166 (3) | 51 (3) | 72 (3) |
| report_stock_planning | 53 (20) | 37 (1) | 144 (1) | 242 (3) | 64 (3) | 32 (3) |
| report_ai_segmentation | not measured | 70 (2) | 115 (2) | 166 (3) | 459 (3) | 83 (3) |
| report_ai_recommendations | not measured | 60 (2) | 90 (2) | 104 (4) | 182 (4) | 176 (3) |
| **overall** | 151 (3,590) | 154 (1,232) | 216 (1,205) | 385 (2,457) | 201 (2,444) | 130 (2,438) |

Reading: median latency is flat from baseline to 2x (P50 24 to 100 ms for the budgeted operations). The P95 growth comes from short queueing bursts in the 5-worker fpm pool and from the sampler. Under the modelled load, the heavy report calls are rare (1 to 4 samples per run), so their percentiles here are indicative only.

---

## 6. BD-06 budget comparison

Budgets from `docs/testing/PERFORMANCE_BUDGET_PROPOSAL.md` (PROPOSED, not approved). Values are the P95 in ms of the runs named. "Worst" is the highest P95 over the listed runs. Product search is the worst of its four mapped operations (`product_search`, `inventory`, `outlet_products`, `stock_movements`); delivery update is the worst of `delivery_start` and `delivery_done`. All LOCAL PRODUCTION-LIKE, NOT PRODUCTION; "met" means met on this local stack under this model, not that the production system meets it.

| Operation (BD-06) | P95 budget | Baseline | x1 (b) | x1 (b2) | x2 (c) | x2 (c2) | x2 (c3) | x4 (k, 1 surviving run) | Verdict |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---|
| Authentication login | 1,500 | 399 | not run in load | not run in load | not run in load | not run in load | not run in load | not measured | **MET** at baseline (single paced client, bcrypt cost 12); **not measured under concurrent load** (logins are throttled by design, so a concurrent login storm was not modelled) |
| Session `/auth/me` | 300 | 32 | 78 | 100 | 178 | 86 | 65 | 1,624 | **MET** at x1 and x2 (worst 178); **NOT MET** at x4 |
| Barcode lookup | 300 | 65 | 100 | 135 | 267 | 164 | 60 | 1,237 | **MET** at x1 and x2 (worst 267, close to budget in the heavily sampled run); **NOT MET** at x4 |
| Product search | 500 | 118 | 229 | 257 | 390 | 310 | 129 | 1,467 | **MET** at x1 and x2 (worst 390); **NOT MET** at x4 |
| POS checkout | 1,000 | 266 | 197 | 309 | 564 | 320 | 163 | 1,579 | **MET** at x1 and x2 (worst 564); **NOT MET** at x4 |
| Payment verification | 1,000 | 100 | 195 | 204 | 320 | 196 | 150 | 340 | **MET** at x1, x2 and, for this line, in the surviving x4 run (340); the other three x4 runs collapsed (not measured per operation) |
| Invoice detail | 500 | 68 | 206 | 307 | 317 | 136 | 124 | 1,510 | **MET** at x1 and x2 (worst 317, n=19 to 41 samples); **NOT MET** at x4 |
| Delivery update | 1,000 | 207 | 159 | 366 | 624 | 226 | 194 | 1,083 | **MET** at x1 and x2 (worst 624); **NOT MET** at x4 |
| Dashboard | 1,500 | 213 | 106 | 142 | 580 | 271 | 142 | 1,858 | **MET** at x1 and x2 (worst 580); **NOT MET** at x4. See the data-growth sensitivity (section 10): P50 rose from 83 ms to 293 ms as the dataset went from 3k to 7k orders |

Caveats that apply to every "MET":

- The budgets were evaluated at 33 and 66 users on a laptop. Production user counts, hardware and data volume are unknown (section 15).
- Several lines have small samples (invoice detail 19 to 41, dashboard 21 to 45, payment verify 24 to 56 per run). A P95 over about 20 samples is near the maximum.
- The "NOT MET at x4" figures come from one surviving run; three others did not complete. They indicate where the knee is, not a steady-state profile.
- Report/AI endpoints and the unbounded delivery list are outside the BD-06 budget table; no budget exists for them (section 12 recommends adding one).

---

## 7. Rate limits (BD-05)

The relevant mechanics (from `RouteServiceProvider`, `config/api.php`, `LimitLoginAttempts`):

- A global `api` limiter applies to authenticated API traffic, keyed by user id (IP fallback), default `API_RATE_LIMIT_PER_MINUTE=60`.
- Opt-in category limiters exist and are disabled (null) by default: `API_RATE_LIMIT_{LOOKUP,REPORT,POS_CHECKOUT,PAYMENT_VERIFY,PAYMENT_REVERSE}_PER_MINUTE`.
- A separate login limiter keys by IP and account.

### 7.1 Observed demand under the modelled load (LOCAL PRODUCTION-LIKE, NOT PRODUCTION)

Maximum requests by a single user in any 60 s sliding window (same in x1, x2 and x4, as the model scales users, not per-user behaviour):

| Category | Users | Mean/min | p95 of per-user max | Max in 60 s |
|---|---:|---:|---:|---:|
| All authenticated requests | 33 (x1) | 9.3 | 18 | 20 |
| Barcode lookup | 8 cashiers | 5.9 | 7 to 8 | 8 |
| POS checkout | 8 cashiers | 1.3 | 2 | 2 |
| Payment verify | 4 admins | 1.2 to 2.9 | 3 to 4 | 4 |
| Reports | 7 users | 1.4 | 4 | 4 |
| Payment reversal | not exercised | n/a | n/a | n/a |

### 7.2 429 behaviour at the default 60/min versus other settings

| Scenario | Setting | Result |
|---|---|---|
| Modelled load x1 (`d-limit60-x1`) | default 60/min, no category limits | 1,193 requests, **0 x 429**, 0 errors, P95 145 ms. Per-user peak 18/min is well below 60. |
| Modelled load x1 (`f-categories-x1`) | general effectively unlimited, lookup 180, report 30, POS checkout 30, payment verify 20, reverse 10 per minute | 1,208 requests, **0 x 429**, 0 errors, P95 186 ms. |
| Page-load probe, outlet dashboard, natural page | default 60/min | 10 page loads of 3 requests each, **0 x 429**. |
| Page-load probe, admin dashboard | default 60/min | 10 page loads of 3 requests, **0 x 429**. |
| Page-load probe, outlet with many orders (an order list paged 10 times, plus credit and me) | default 60/min, one page load every 6 s | 12 requests per page load (120/min), **429 on 5 of 10 page loads, first at load 6; 15 of 75 requests were 429**. |
| Everything else in the matrix | general 100000 | 0 x 429 in all runs. |

Interpretation: 60/min is sufficient for the modelled per-user behaviour but is a thin margin for a single user who reloads a list-heavy page. The page-load probe is a synthetic worst case (the same outlet reloading every 6 s and paging through 10 pages), not measured behaviour of a real front end. 429 responses carry a `Retry-After` header (confirmed in the middleware source; the header value was not asserted in the load run).

### 7.3 Recommendations (PROPOSED, not applied; production default of 60/min left unchanged)

| Category | Current default | Observed per-user peak (model) | PROPOSED value (per user per minute) | Evidence and status |
|---|---|---:|---:|---|
| General authenticated API | 60 | 20 | **120** | About 6x the modelled peak and enough for a 12-request page load every 6 s (120/min is the edge: a heavier page would still be limited). **429 behaviour at 120 was not tested.** Decide with real front-end request counts per page. |
| Barcode lookup | none (general) | 8 | **180** | Tested at 180: 0 x 429. A cashier scanning continuously at 1 per second is 60/min; 180 leaves room for rescans. |
| Reports / analytics | none (general) | 4 | **30** | Tested at 30: 0 x 429. These are the most expensive endpoints (insight P50 222 ms at about 3k orders and 427 ms at about 7k); a lower category limit protects the database. |
| POS checkout | none (general) | 2 | **30** | Tested at 30: 0 x 429. One checkout every 2 s per cashier is already unrealistic. |
| Payment verification | none (general) | 4 | **20** | Tested at 20: 0 x 429. |
| Payment reversal | none (general) | not exercised | **10** | **Not tested** (the model has no reversals). Proposed from risk, not from measurement. |
| Login | existing login limiter (10/min per account+IP, 30/min per IP) | paced | unchanged | Working as designed; not stressed. Behind nginx with `TRUSTED_PROXIES=""`, IP-keyed limits would key on the proxy address. This was **not verified**; check before relying on per-IP limits in production. |

The limiter is keyed per user, so these values cap one user's request rate; they do not protect the node from aggregate overload. Aggregate protection is a capacity matter (section 8).

---

## 8. Capacity, php-fpm saturation, CPU and memory

LOCAL PRODUCTION-LIKE, NOT PRODUCTION. The API container is capped at 2 CPUs and the whole thing shares 4 host CPUs with the load generator, so the knee below is specific to this machine.

| Run | php-fpm active max / mean (of 5 workers unless noted) | Listen queue max (samples with queue) | API CPU mean / max (% of 1 CPU, limit 200) | DB CPU mean / max (limit 150) | API / DB memory max (MB) | PG sessions max (limit 100) | Deadlocks |
|---|---|---|---|---|---|---|---:|
| b2 (x1) | 3 / 1.4 | 0 (0 of 235) | 18 / 43 | 16 / 48 | 59 / 89 | 4 | 0 |
| c (x2, heavy sampler) | 5 / 1.9 | 5 (11 of 233) | 44 / 132 | 40 / 110 | 63 / 91 | 5 | 0 |
| c3 (x2, light sampler) | 3 / 1.6 | 3 (2 of 237) | n/a | n/a | n/a | n/a | n/a |
| k (x4, light sampler) | 5 / 2.7 | **47 (39 of 223)** | n/a | n/a | n/a | n/a | n/a |
| k4 (x4, heavy sampler) | 5 / 5 | **461** | 152 / 188 | 127 / 158 | 72 / 114 | 6 | 0 |
| g (x2, `max_children=16`) | 14 / 2.0 | 1 | 36 / 126 | 35 / 178 | 116 / 111 | 11 | 0 |
| k3 (x4, `max_children=16`) | 16 / 16 | **496** | 178 / 219 | 140 / 161 | 126 / 132 | 17 | 0 |
| d (x1, limit 60) | 3 / 1.2 | 0 | 15 / 49 | 14 / 37 | 64 / 93 | 3 | 0 |
| f (x1, categories) | 3 / 1.4 | 1 | 19 / 94 | 15 / 39 | 66 / 94 | 3 | 0 |

Findings:

1. **x1 and x2 are comfortable.** At x1 the pool never queues and mean API CPU is about 0.18 CPU for 5 requests/s. At x2 the pool reaches all 5 workers briefly (queue up to 5 for a few seconds), and that is exactly where the P95 growth in section 5.3 comes from.
2. **Knee between about 10 and 20 requests/s.** At x4 the listen queue reaches 47 in the one run that survived (P50 still 83 ms, P95 1.4 s), and in the other three x4 runs the queue went to 460 to 500, latency went to the 30 s client timeout, and 32 % to 80 % of requests failed. API and DB CPU both ran at 75 % to 110 % of their caps, so the system is CPU-bound, not memory-bound.
3. **More workers did not help.** `max_children=16` at x2 was slower than the default (P95 335 ms versus 130 to 201 ms; P99 980 ms versus 217 to 417 ms) and at x4 it collapsed as well (P50 11 s to 20 s). With a 2-CPU container, 16 PHP workers plus 17 DB sessions mainly increase contention. Do not raise `pm.max_children` without adding cores; size it to cores (and to DB connections), then measure.
4. **No memory pressure.** API container memory peaked at 126 MB (16 workers) and 72 MB (5 workers); DB at 132 MB. PostgreSQL sessions peaked at 17 of 100.
5. **Per-request CPU rose with concurrency** (about 0.18 CPU at 5 rps versus about 1.5 to 1.8 CPU at about 18 rps, both including sampler overhead), consistent with contention and queueing rather than linear scaling.
6. The repeated collapse of every x4 run after the first suggests that once the queue builds, an open-loop generator cannot recover on a constrained box. A closed-loop load test would show a gentler degradation; this was not run.

---

## 9. OPcache on versus off

Same stack, modelled load x1, 120 s windows, only `opcache.enable` changed (verified in the fpm SAPI through the probe: `opcache.enable=0` versus `1`).

| Metric | OPcache **off** (`h-opcache-off-x1`) | OPcache **on** (`i-opcache-on-x1`) |
|---|---:|---:|
| Requests / throughput | 596 / 5.0 rps | 606 / 5.1 rps |
| Overall P50 | 269 ms | 52 ms |
| Overall P95 | **4,070 ms** | **174 ms** |
| Overall P99 | 4,930 ms | 376 ms |
| auth_me P50 / P95 | 237 / 3,076 | 32 / 57 |
| lookup P50 / P95 | 216 / 4,070 | 35 / 107 |
| checkout P50 / P95 | 388 / 5,014 | 99 / 194 |
| dashboard P50 / P95 | 258 / 4,447 | 97 / 376 |
| API CPU mean / max | **120 % / 220 %** | 17.5 % / 58 % |
| fpm listen queue max | 16 | 0 |
| Verdict for BD-06 | every budgeted line NOT MET | all MET |

With OPcache off, the same 5 requests/s saturate the 2-CPU container. **OPcache must be verified active in the serving (fpm) process in every performance run**; the CLI SAPI has its own setting and can mislead. The repository image enables it (`validate_timestamps=0`, 192 MB), and that setting was active in all other runs.

---

## 10. Database

LOCAL PRODUCTION-LIKE, NOT PRODUCTION. Data from `pg_stat_statements`, `pg_stat_database`, `pg_stat_activity` wait-event sampling, `pg_locks` and the PostgreSQL log (`log_lock_waits=on`).

### 10.1 General

- **Cache behaviour:** in every run `blks_read` was 0 and `temp_files` was 0. Everything came from `shared_buffers`. The 45 MB database trivially fits; this says nothing about a real data volume.
- **Connections:** peak 4 to 6 sessions at x1 to x4 with 5 workers, 17 with 16 workers, versus `max_connections=100`. No connection pressure.
- **Lock waits:** 0 lock-wait samples in x1, x2 and x4 runs (234, 231 and 130 samples respectively). Lock contention appeared only in the deliberate race test (section 11).
- **Hot statements** (pg_stat_statements, run `c2`, x2): the ranking by total time is led by two payment aggregations behind the dashboard and finance metrics, then product listing, `audit_logs` inserts, `stock_movements` inserts and admin order listing.

| Statement (shape) | Calls | Mean ms | Max ms | Total ms |
|---|---:|---:|---:|---:|
| `SUM(payments.amount)` grouped by `DATE(COALESCE(verified_at, created_at))` joined to orders (dashboard/finance) | 51 | 16.0 | 90 | 814 |
| `SUM(payments.amount)` joined to orders, status filter (dashboard/finance) | 55 | 10.7 | 31 | 588 |
| Product listing (supplier-aware, paginated) | 256 | 1.9 | 13 | 498 |
| `INSERT INTO audit_logs` | 543 | 0.87 | 17 | 470 |
| `INSERT INTO stock_movements` | 440 | 0.87 | 21 | 381 |
| `SELECT * FROM orders WHERE source = ? ORDER BY created_at DESC LIMIT ? OFFSET ?` | 71 | 4.9 | 29 | 345 |
| Per-outlet sales aggregate (`orders` join `outlets`) | 51 | 5.9 | 44 | 300 |
| `SELECT * FROM users WHERE id = ?` (auth on each request) | 5,526 | 0.05 | 9 | 282 |

The database is not the bottleneck at these loads: the heaviest statement averages 16 ms and the API is CPU-bound in PHP.

### 10.2 EXPLAIN (ANALYZE, BUFFERS) of the main read queries

I replayed 11 GET endpoints in-process, captured every SQL statement with bindings (`scripts/perf/capture-sql.php`), and ran EXPLAIN on them at the end of the campaign (about 7.1k orders). Statements per request (in-process replay, one pass):

| Endpoint | SQL statements | Notes |
|---|---:|---|
| `/auth/me` | 3 | |
| `/pos/lookup` | 4 | |
| `/analytics/dashboard` | 13 | about 290 ms of SQL in the replay at 7k orders |
| `/analytics/insight` | 23 | about 355 ms of SQL |
| `/finance/metrics` | 12 | |
| `/admin/orders?limit=20` | 7 | |
| `/admin/products?search=` | 8 | |
| `/invoices?limit=20` | 6 | |
| `/payments?limit=20` | about 69 | N+1 loading pattern (section 12) |
| `/deliveries` | about 421 | N+1 loading pattern, see section 12 |

At about 7k orders the planner uses sequential scans on `orders` (6.8k rows) and `payments` (4.5k rows) for the dashboard queries; each costs 5 to 51 ms (the most expensive single statement is a payments aggregate at about 51 ms). That is cheap now. The plans are sequential because the tables are small, not because an index is missing; **whether an index would be used at 10x to 100x the data is NOT VERIFIED**.

### 10.3 Missing-index candidates (evidence only; no schema change made)

| Candidate | Evidence | Strength |
|---|---|---|
| `orders(source, created_at DESC, id DESC)` | Admin order listing filters on `source` and sorts by `created_at`: seq scan on 4,295 rows with top-N sort, 16.5 ms in EXPLAIN, mean 4.9 ms (max 29 ms) in pg_stat_statements. Existing indexes cover `(created_at,id)` and `(status,created_at)` but not `source`. | Weak today, relevant with growth. |
| `payments(status, verified_at)` or an expression index on `COALESCE(verified_at, created_at)` | Dashboard/finance aggregates seq-scan `payments` (4.5k rows) at 26 to 51 ms; the `COALESCE(...)` in the date filter prevents plain index use. | Weak today; the `COALESCE` pattern should be reviewed regardless. |
| Date-range filter on `orders.created_at` for dashboard | A `(status, created_at)` index exists; the planner still chose seq scans at 6.8k rows (a 30-day window covers about 97 % of rows). | Not an index problem at this data shape. |
| `delivery_status_histories(delivery_id, created_at)` | Index exists; the planner seq-scanned (6.9k rows, 20 ms) because the batched `IN` list covered most deliveries. | Not missing; symptom of the unbounded delivery list. |

No candidate is supported by evidence strong enough to recommend adding an index now. Re-run section 10.2 at a representative data volume first.

### 10.4 Data-growth sensitivity (single client, admin token, about 7k orders)

`scripts/perf` probe at the end of the campaign versus the same operations at the start (about 3k orders), one client, warm:

| Operation | P50 at about 3k orders | P50 at about 7k orders | P95 at about 7k orders |
|---|---:|---:|---:|
| dashboard | 83 | 293 | 414 |
| insight | 222 | 427 | 727 |
| finance_metrics | 51 | 92 | 122 |
| orders_admin | 48 | 68 | 94 |
| payments_list | n/a | 141 | 236 |
| invoice_list | 42 | 55 | 88 |
| product_search | 59 | 121 | 227 |
| lookup | 36 | 60 | 86 |
| `GET /deliveries` (no pagination, admin) | n/a | **3,519** | 4,868 (6 samples) |

Orders grew about 2.3x. The dashboard's median grew about 3.5x and insight about 1.9x. The dashboard was still inside its 1500 ms budget at 7k orders in a quiet single-client probe, but its trend is the most data-sensitive of the budgeted lines. Extrapolation beyond 7k orders is not supported by this data.

---

## 11. Concurrency: lock waits, deadlocks and races

LOCAL PRODUCTION-LIKE, NOT PRODUCTION. A dedicated race test (`r-race`, 3 rounds) fires contended bursts on 3 hot SKUs: 48 concurrent POS checkouts, 45 concurrent order creations, 90 approvals of 45 orders (each approved twice concurrently), 44 cancel-versus-assign pairs, and 12 concurrent verifications of one payment. Wait events were sampled every about 40 ms.

| Burst (per round) | Result | Latency P50 / P95 / max (ms), range over 3 rounds |
|---|---|---|
| 48 checkouts on hot SKUs | 48 x 201 in every round | 1,444-1,746 / 2,664-3,568 / up to 3,692 |
| 45 order creations on hot SKUs | 45 x 201 in every round | 1,364-1,818 / 2,380-3,548 / up to 3,667 |
| 90 double approvals | 90 x 200 in every round (idempotent) | 1,456-2,211 / 2,585-3,855 / up to 3,956 |
| 44 cancel vs assign | 22 x 200 (cancel) plus 22 x 422 in rounds 1 and 2; round 3: 22 x 200, 10 x 201 (assign won the race), 12 x 422 | 532-1,106 / 918-2,287 / up to 2,466 |
| 12 concurrent verifies of one payment | 2 x 200 and 10 x 409 in round 1 | 133 / 293 / 293 |

Invariants checked afterwards: **0 products with negative stock; 0 mismatches between stock ledger and stock quantity; no payment with more than one `payment.verified` audit row.** No 5xx occurred.

Cost of correctness: 344 of 574 samples saw lock waits (mostly `Lock:transactionid` and `Lock:tuple`), up to 4 ungranted locks at once, and hot-SKU operations took 1.4 to 3.9 s at 45 to 90 simultaneous requests. This is expected for row-locked stock on a few hot SKUs; it is not a budget line, but it shows that a promotion-day burst on one SKU serialises. Real hot-SKU concurrency is unknown.

Deadlocks observed over the whole campaign (`pg_stat_database.deadlocks` total 3, details in the PostgreSQL log):

1. Two during seeding with 5 parallel order workers.
2. One during an x4 run, plus 1.5 s waits on `SELECT ... FROM outlets WHERE id = ? FOR UPDATE`.

All three had the same shape: one transaction held an `orders` or `outlets` row lock and waited for the other, which was inserting an invoice (needing a key-share lock on `outlets` through the foreign key) while the first was running the credit-limit check (`select total_amount, paid_amount from orders where outlet_id = ? and status in (...) for update`). The application's retry loops (3 attempts in the approval transaction and in order creation) absorbed every one: **no request failed with 5xx**, but each deadlock stalled the victim for the 1 s `deadlock_timeout` plus a retry.

---

## 12. Findings and recommended actions

None of these were fixed (new files only was a constraint of this task). Severity is for engineering triage, not a risk acceptance.

| ID | Finding | Evidence | Suggested action |
|---|---|---|---|
| P-1 | **OPcache is a hard dependency for the budgets.** Without it P95 is 23x worse and the API saturates at 5 rps. | Section 9. | Keep it enabled and add a startup/health assertion (fpm-served `opcache_get_status`) to the deploy checklist. |
| P-2 | **Capacity knee at about 10 to 20 rps on a 2-CPU API container with 5 workers.** Beyond it, latency collapses to timeouts, with no 5xx or 429 as a signal. | Section 8. | Decide the expected peak rps (needs real traffic). Size cores first, then `pm.max_children`; do not raise workers on the same cores. Add a listen-queue alert (`/fpm-status`). |
| P-3 | **Lock-order inversion between order creation (credit-limit check) and approval (invoice insert), causing deadlocks.** Absorbed by retries, each costs at least 1 s. | Three deadlocks in the PostgreSQL log (section 11). Lock order: `outlets FOR UPDATE` then `orders FOR UPDATE`, versus order lock then invoice insert needing key-share on `outlets`. | Acquire locks in one documented order (outlet first) in both paths, then re-run `r-race` and watch `pg_stat_database.deadlocks`. Keep the retries. |
| P-4 | **`order_id` collision.** `Order::generateUniqueOrderId` uses `substr(uniqid(), -5)`, which is the lowest bits of a microsecond clock, so concurrent creates collide. One `orders_order_id_unique` violation occurred during an x4 run (`ORD-20261205-4EC6B`); the retry absorbed it. | PostgreSQL log, section 11. | Use a random or sequence-based suffix. If all 3 retries collide the client would see a 500; this was not observed. |
| P-5 | **`GET /deliveries` issues about 421 SQL statements per request** (five per-row lookups repeated about 78 times: delivery, POS delivery details, returns, refunds, users) and took 3.5 s median at 2.5k deliveries for an admin. No pagination parameter was used in the replay. The driver list in the model is cheaper (P95 103 ms at baseline, 296 to 469 ms at x1 on the larger dataset). | Section 10.2 and 10.4. | Paginate and eager-load. Add a BD-06 budget for the admin delivery list. Not a budget line today, so no breach is claimed. |
| P-6 | **`GET /payments` N+1 loading** (about 69 statements for 20 rows; `order_items` and `payment_reversals` loaded per payment). P95 256 to 734 ms across runs, the slowest of the common list endpoints. | Section 10.2, section 5.3. | Eager-load relations. Not a budget line. |
| P-7 | **Dashboard is the most data-sensitive budgeted line** (P50 83 to 293 ms for a 2.3x data increase, SQL-dominated, no caching). Inside budget at 7k orders. | Section 10.4. | Re-measure at a representative volume; consider caching (section 13). |
| P-8 | **60/min is tight for list-heavy page loads** (429 on 5 of 10 loads in the synthetic probe). | Section 7.2. | Decide BD-05 with real page request counts; PROPOSED values in section 7.3. |
| P-9 | Harness/seeder observations (not application defects): the drill seeder's negative test `drill-neg-pos-3` assumes a duplicate check across payment methods while the application checks per method. | `seed.log`. | Fix the seeder's assumption when it is next touched. |

No functional defect was found: no 5xx under any load level, no negative stock, no ledger mismatch, no double verification.

---

## 13. Caching notes

- **Opcode caching:** see section 9. It is the largest single effect measured.
- **Application cache (Redis):** the cache driver is Redis in the stack. The dashboard, insight and finance aggregates were recomputed per request in the replay (13 to 23 statements, no cache hit observed). Short-TTL caching (30 to 60 s) of these read-only aggregates would remove their dependency on data volume. The effect was **not measured**.
- **HTTP caching:** not examined; the API is authenticated per user and no `Cache-Control` strategy was evaluated.
- **PostgreSQL buffer cache:** everything was resident (0 block reads). Cold-cache behaviour is NOT VERIFIED.
- **Per-request overhead:** every request performed 1 to 2 user lookups (`users WHERE id = ?`, 5,526 calls in the x2 run at 0.05 ms) and the role/menu checks. This is small in SQL time but is part of the PHP CPU cost per request.

---

## 14. Variance and noise (honesty section)

- **Repeat of the key run:** `b-load-x1` and `b2-load-x1` are identical configurations. Overall P95 was 154 ms versus 216 ms (40 % apart) and P50 53 versus 71 ms. Per-operation P95 differed by up to 2x (credit 73 versus 219, delivery_start 159 versus 366). Both stay under every budget, but a single run's per-operation P95 is not a stable number. Treat differences below roughly 40 % between any two runs as noise.
- **Sampler overhead is real.** The x2 run with the heavy sampler (docker stats and psql every second) had P95 385 ms; the same configuration with no sampler had 201 ms and with a light sampler 130 ms. The heavy-sampler runs are included for the system tables but are an upper bound for latency. The cleanest x2 latency estimate is 130 to 201 ms (overall P95).
- **Dataset growth between runs.** The database more than doubled across the campaign (section 4), so later runs saw more data than earlier ones. The baseline ran on the smallest dataset and is therefore partly advantaged against the load runs. Comparisons between baseline and load per operation (for example `delivery_list`, `inventory`) mix concurrency and data growth effects and cannot be separated here.
- **Shared host.** The load generator, Docker Desktop and the IDE shared 4 CPUs. Windows scheduling noise is not controlled. Run order also mattered (the 4x runs were last and went through rapid image/configuration changes between them).
- **Small samples.** Report endpoints had 1 to 4 samples per load run; invoice detail, dashboard and finance metrics 7 to 45. Use them as indications.
- **Open-loop load.** The generator keeps the offered rate when the server slows down. This exposes saturation honestly (no coordinated omission) but exaggerates collapse compared with real clients that slow down when responses are slow.
- **Single iteration of the 4x series.** One x4 run survived, three collapsed; I did not run enough x4 repeats to say where exactly the knee is, only that it lies between about 10 and 20 rps here.

---

## 15. Limitations and what remains NOT VERIFIED

- **Real hardware:** laptop VM with 4 vCPUs; production CPU, memory, disk (NVMe versus network storage) and noisy neighbours are unknown. NOT VERIFIED.
- **Network and TLS:** loopback plain HTTP. TLS handshakes, real-client latency, proxies and CDN are not included. NOT VERIFIED.
- **Real data volume and distribution:** 1,920 products, 723 outlets, about 7k orders. Production volume is not known to this verification; indexes, plans and the dashboard cost at 10x to 100x are NOT VERIFIED.
- **Soak and endurance:** the longest window was 4 minutes. Memory growth, log growth, queue depth, bloat, autovacuum, connection leaks and OPcache fragmentation over hours or days are NOT VERIFIED.
- **Browser rendering and front-end performance:** not measured; the page-load probe counts API requests only, and its request pattern is an assumption, not captured from the front end. NOT VERIFIED.
- **Workload realism:** the model is a proposed assumption (section 3). Real peaks (opening hours, promotions, month-end reports) may differ by an order of magnitude.
- **Concurrent login load:** not modelled (throttled by design); only paced single-client login latency is measured.
- **Report/AI endpoint behaviour under load:** only 1 to 4 samples per run.
- **Payment reversal path and background jobs/queue workers:** not exercised.
- **Backup, restore and replication impact on latency:** not measured.
- **php-fpm tuning beyond `max_children`** (`pm=static`, `max_requests`, slowlog) and **PgBouncer/connection pooling:** not tested.
- **Multi-node and failover:** not tested.
- **Per-IP rate limiting behind a proxy** with `TRUSTED_PROXIES=""`: not verified (section 7.3).

---

## 16. Reproduction

Files (new, all under `scripts/perf/`):

| File | Purpose |
|---|---|
| `compose.perf.yml` | Isolated compose project `ddpperf` with resource limits and rate-limit environment overrides |
| `perf-stack.sh` | Lifecycle: `init`, `build`, `up`, `seed [scale]`, `set KEY=VALUE`, `apply`, `psql`, `down` (verifies nothing remains) |
| `opcache-status.php` | Read-only probe served through php-fpm to verify OPcache in the serving process |
| `setup-load-users.php` | Creates the load users; refuses any database not named `ddp_bizdrill_<hex>` on 127.0.0.1 |
| `load.mjs` | Load generator: modes `tokens`, `baseline`, `load`, `pageload`, `probe`, `race`; samplers for fpm-status, `pg_stat_activity`, `pg_locks`, `docker stats`; `pg_stat_statements` and OPcache capture |
| `report.mjs` | Renders markdown tables from the raw JSON (per run, `--compare`, `--system`) |
| `capture-sql.php` | Replays GET endpoints in-process and prints each SQL statement with bindings, for EXPLAIN |

Typical sequence (set `PERF_DIR` to a directory outside the repository; it holds the throwaway secrets and results):

```
export PERF_DIR=<dir outside repo>
scripts/perf/perf-stack.sh init && scripts/perf/perf-stack.sh build && scripts/perf/perf-stack.sh up
scripts/perf/perf-stack.sh seed 6
node scripts/perf/load.mjs --env $PERF_DIR/stack.env --out $PERF_DIR/results --mode tokens --maxscale 4
node scripts/perf/load.mjs --env $PERF_DIR/stack.env --out $PERF_DIR/results --mode baseline --label a-baseline
node scripts/perf/load.mjs --env $PERF_DIR/stack.env --out $PERF_DIR/results --mode load --scale 1 --duration 240 --warmup 30 --sample --label b-load-x1
scripts/perf/perf-stack.sh set PERF_RATE_GENERAL=60 && scripts/perf/perf-stack.sh apply   # default-limit run
node scripts/perf/report.mjs $PERF_DIR/results --compare b-load-x1 b2-load-x1 c2-load-x2-nosampler
scripts/perf/perf-stack.sh down
```

The raw per-run JSON (one file per run plus per-request samples and sampler output), the EXPLAIN output, the captured SQL and the PostgreSQL log excerpt were kept in the session scratchpad, not in the repository. The Appendix reproduces the per-operation tables of the key runs so the evidence survives. Re-running the sequence regenerates all of it.

---

## Appendix: per-operation tables of the key runs

All LOCAL PRODUCTION-LIKE, NOT PRODUCTION. Columns: operation, count, rps, P50, P95, P99, max (ms), 429, other 4xx, 5xx, network errors.

#### a-baseline  (baseline, scale 1, window 343.668s; overall n=3590, 10.4 rps, P50 50.7, P95 150.6, P99 270.7, 429: 0, errors: 1.3%)

| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| approve | 100 | 0.3 | 81.7 | 178.8 | 220.3 | 220.4 | 0 | 0 | 0 | 0 |
| auth_me | 200 | 0.6 | 24.2 | 31.6 | 37.6 | 126.3 | 0 | 0 | 0 | 0 |
| checkout | 100 | 0.3 | 99.5 | 266.4 | 319.3 | 457.1 | 0 | 0 | 0 | 0 |
| credit | 200 | 0.6 | 39.2 | 105.2 | 167.6 | 235.3 | 0 | 0 | 0 | 0 |
| dashboard | 100 | 0.3 | 82.7 | 213.4 | 267.9 | 281.6 | 0 | 0 | 0 | 0 |
| delivery_assign | 100 | 0.3 | 89.5 | 282 | 405 | 786.4 | 0 | 0 | 0 | 0 |
| delivery_done | 100 | 0.3 | 82.8 | 144.8 | 228.4 | 233.1 | 0 | 0 | 0 | 0 |
| delivery_list | 200 | 0.6 | 61.6 | 103.1 | 213.5 | 226.7 | 0 | 0 | 0 | 0 |
| delivery_start | 100 | 0.3 | 81.2 | 207.2 | 260.2 | 280.5 | 0 | 0 | 0 | 0 |
| finance_metrics | 100 | 0.3 | 51 | 80.3 | 145.2 | 169.6 | 0 | 0 | 0 | 0 |
| inventory | 200 | 0.6 | 34.9 | 56.9 | 167.5 | 172.6 | 0 | 0 | 0 | 0 |
| invoice_detail | 200 | 0.6 | 47 | 68.2 | 109.1 | 160.4 | 0 | 0 | 0 | 0 |
| invoice_list | 200 | 0.6 | 41.7 | 77.9 | 148.5 | 185.7 | 0 | 0 | 0 | 0 |
| login | 30 | 0.1 | 278 | 513.1 | 771.4 | 771.4 | 0 | 6 | 0 | 0 |
| lookup | 200 | 0.6 | 35.8 | 64.5 | 103.7 | 199 | 0 | 0 | 0 | 0 |
| order_create | 100 | 0.3 | 84.5 | 135.1 | 268.6 | 549.8 | 0 | 0 | 0 | 0 |
| orders_admin | 200 | 0.6 | 47.9 | 77.8 | 146.1 | 192.8 | 0 | 0 | 0 | 0 |
| outlet_orders | 200 | 0.6 | 50.5 | 112.6 | 176.6 | 239.3 | 0 | 0 | 0 | 0 |
| outlet_products | 200 | 0.6 | 38.3 | 54.3 | 143.5 | 190.4 | 0 | 0 | 0 | 0 |
| payment_create | 100 | 0.3 | 80.7 | 193.6 | 233 | 247.6 | 0 | 0 | 0 | 0 |
| payment_verify | 100 | 0.3 | 74.4 | 100.2 | 187.8 | 195.7 | 0 | 0 | 0 | 0 |
| product_search | 200 | 0.6 | 59 | 118.3 | 157.4 | 186 | 0 | 0 | 0 | 0 |
| report_ai_recommendations | 20 | 0.1 | - | - | - | - | 0 | 20 | 0 | 0 |
| report_ai_segmentation | 20 | 0.1 | - | - | - | - | 0 | 20 | 0 | 0 |
| report_geographic | 20 | 0.1 | 37.1 | 53.3 | 172.6 | 172.6 | 0 | 0 | 0 | 0 |
| report_insight | 20 | 0.1 | 221.5 | 427 | 471.5 | 471.5 | 0 | 0 | 0 | 0 |
| report_invoice_pdf | 20 | 0.1 | 103.3 | 135.6 | 146.2 | 146.2 | 0 | 0 | 0 | 0 |
| report_sales_performance | 20 | 0.1 | 56.1 | 83.1 | 83.9 | 83.9 | 0 | 0 | 0 | 0 |
| report_stock_planning | 20 | 0.1 | 36.6 | 52.8 | 57.4 | 57.4 | 0 | 0 | 0 | 0 |
| report_suppliers | 20 | 0.1 | 38 | 73 | 84.1 | 84.1 | 0 | 0 | 0 | 0 |
| stock_movements | 200 | 0.6 | 34.5 | 49.7 | 159.8 | 200.1 | 0 | 0 | 0 | 0 |

#### b-load-x1  (load, scale 1, window 240s; overall n=1232, 5.1 rps, P50 52.7, P95 153.6, P99 254.1, 429: 0, errors: 0%)

| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| approve | 47 | 0.2 | 75.8 | 147.7 | 282.4 | 282.4 | 0 | 0 | 0 | 0 |
| auth_me | 86 | 0.4 | 32.4 | 77.6 | 189.8 | 189.8 | 0 | 0 | 0 | 0 |
| checkout | 41 | 0.2 | 88.7 | 196.8 | 337.8 | 337.8 | 0 | 0 | 0 | 0 |
| credit | 61 | 0.3 | 39.5 | 72.5 | 137.2 | 137.2 | 0 | 0 | 0 | 0 |
| dashboard | 21 | 0.1 | 73 | 106.1 | 215.1 | 215.1 | 0 | 0 | 0 | 0 |
| delivery_assign | 35 | 0.1 | 77.5 | 205.3 | 251.8 | 251.8 | 0 | 0 | 0 | 0 |
| delivery_done | 29 | 0.1 | 74.8 | 159 | 291.8 | 291.8 | 0 | 0 | 0 | 0 |
| delivery_list | 49 | 0.2 | 89.4 | 295.5 | 540.3 | 540.3 | 0 | 0 | 0 | 0 |
| delivery_start | 32 | 0.1 | 74.4 | 158.9 | 308.6 | 308.6 | 0 | 0 | 0 | 0 |
| finance_metrics | 7 | 0 | 54.5 | 118.4 | 118.4 | 118.4 | 0 | 0 | 0 | 0 |
| inventory | 16 | 0.1 | 37.9 | 229.4 | 229.4 | 229.4 | 0 | 0 | 0 | 0 |
| invoice_detail | 19 | 0.1 | 52.1 | 206.1 | 206.1 | 206.1 | 0 | 0 | 0 | 0 |
| invoice_list | 25 | 0.1 | 46.2 | 140.2 | 166.9 | 166.9 | 0 | 0 | 0 | 0 |
| lookup | 189 | 0.8 | 34.5 | 100.1 | 178.8 | 190.2 | 0 | 0 | 0 | 0 |
| order_create | 55 | 0.2 | 81.1 | 180.6 | 314.4 | 314.4 | 0 | 0 | 0 | 0 |
| orders_admin | 32 | 0.1 | 54.6 | 119.4 | 142.8 | 142.8 | 0 | 0 | 0 | 0 |
| outlet_orders | 120 | 0.5 | 50.7 | 120 | 239.3 | 254.1 | 0 | 0 | 0 | 0 |
| outlet_products | 239 | 1 | 39.7 | 134 | 229.8 | 282.8 | 0 | 0 | 0 | 0 |
| payment_create | 27 | 0.1 | 77.2 | 190.7 | 222.6 | 222.6 | 0 | 0 | 0 | 0 |
| payment_verify | 46 | 0.2 | 75.4 | 195.4 | 249.3 | 249.3 | 0 | 0 | 0 | 0 |
| payments_list | 12 | 0.1 | 111.4 | 256.2 | 256.2 | 256.2 | 0 | 0 | 0 | 0 |
| product_search | 16 | 0.1 | 63.6 | 112.8 | 112.8 | 112.8 | 0 | 0 | 0 | 0 |
| report_ai_recommendations | 2 | 0 | 48.4 | 60.1 | 60.1 | 60.1 | 0 | 0 | 0 | 0 |
| report_ai_segmentation | 2 | 0 | 56.6 | 70 | 70 | 70 | 0 | 0 | 0 | 0 |
| report_geographic | 2 | 0 | 37.8 | 77.5 | 77.5 | 77.5 | 0 | 0 | 0 | 0 |
| report_insight | 1 | 0 | 97.5 | 97.5 | 97.5 | 97.5 | 0 | 0 | 0 | 0 |
| report_invoice_pdf | 1 | 0 | 115.6 | 115.6 | 115.6 | 115.6 | 0 | 0 | 0 | 0 |
| report_sales_performance | 2 | 0 | 46.2 | 127.4 | 127.4 | 127.4 | 0 | 0 | 0 | 0 |
| report_stock_planning | 1 | 0 | 36.9 | 36.9 | 36.9 | 36.9 | 0 | 0 | 0 | 0 |
| report_suppliers | 1 | 0 | 65.8 | 65.8 | 65.8 | 65.8 | 0 | 0 | 0 | 0 |
| stock_movements | 16 | 0.1 | 38.3 | 160.4 | 160.4 | 160.4 | 0 | 0 | 0 | 0 |

#### b2-load-x1  (load, scale 1, window 240s; overall n=1205, 5 rps, P50 70.6, P95 216.1, P99 365.6, 429: 0, errors: 0%)

| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| approve | 48 | 0.2 | 92.3 | 225.6 | 411.5 | 411.5 | 0 | 0 | 0 | 0 |
| auth_me | 89 | 0.4 | 39.4 | 99.6 | 494.5 | 494.5 | 0 | 0 | 0 | 0 |
| checkout | 44 | 0.2 | 125.6 | 308.8 | 350.7 | 350.7 | 0 | 0 | 0 | 0 |
| credit | 59 | 0.2 | 51 | 219.1 | 232.7 | 232.7 | 0 | 0 | 0 | 0 |
| dashboard | 23 | 0.1 | 105.1 | 142.4 | 174 | 174 | 0 | 0 | 0 | 0 |
| delivery_assign | 30 | 0.1 | 102 | 217 | 228.6 | 228.6 | 0 | 0 | 0 | 0 |
| delivery_done | 26 | 0.1 | 99.1 | 213.5 | 434.1 | 434.1 | 0 | 0 | 0 | 0 |
| delivery_list | 48 | 0.2 | 160.8 | 468.8 | 663.7 | 663.7 | 0 | 0 | 0 | 0 |
| delivery_start | 28 | 0.1 | 82.3 | 365.6 | 435.8 | 435.8 | 0 | 0 | 0 | 0 |
| finance_metrics | 9 | 0 | 84 | 115.3 | 115.3 | 115.3 | 0 | 0 | 0 | 0 |
| inventory | 13 | 0.1 | 37.6 | 175.6 | 175.6 | 175.6 | 0 | 0 | 0 | 0 |
| invoice_detail | 19 | 0.1 | 69.3 | 307.1 | 307.1 | 307.1 | 0 | 0 | 0 | 0 |
| invoice_list | 24 | 0.1 | 63 | 179.8 | 211.6 | 211.6 | 0 | 0 | 0 | 0 |
| lookup | 190 | 0.8 | 43.2 | 134.9 | 260.8 | 280.7 | 0 | 0 | 0 | 0 |
| order_create | 58 | 0.2 | 100.3 | 231.5 | 422.8 | 422.8 | 0 | 0 | 0 | 0 |
| orders_admin | 32 | 0.1 | 73.2 | 171.9 | 216.1 | 216.1 | 0 | 0 | 0 | 0 |
| outlet_orders | 120 | 0.5 | 65.4 | 185.6 | 274.1 | 352.7 | 0 | 0 | 0 | 0 |
| outlet_products | 238 | 1 | 52.3 | 136.6 | 184.2 | 218.8 | 0 | 0 | 0 | 0 |
| payment_create | 25 | 0.1 | 109 | 354.8 | 396.7 | 396.7 | 0 | 0 | 0 | 0 |
| payment_verify | 24 | 0.1 | 90.4 | 203.6 | 214.5 | 214.5 | 0 | 0 | 0 | 0 |
| payments_list | 12 | 0.1 | 156.9 | 395.2 | 395.2 | 395.2 | 0 | 0 | 0 | 0 |
| product_search | 11 | 0 | 63.7 | 133.9 | 133.9 | 133.9 | 0 | 0 | 0 | 0 |
| report_ai_recommendations | 2 | 0 | 84.9 | 89.6 | 89.6 | 89.6 | 0 | 0 | 0 | 0 |
| report_ai_segmentation | 2 | 0 | 55 | 114.8 | 114.8 | 114.8 | 0 | 0 | 0 | 0 |
| report_geographic | 2 | 0 | 88.7 | 113.4 | 113.4 | 113.4 | 0 | 0 | 0 | 0 |
| report_insight | 1 | 0 | 112.3 | 112.3 | 112.3 | 112.3 | 0 | 0 | 0 | 0 |
| report_invoice_pdf | 1 | 0 | 127.1 | 127.1 | 127.1 | 127.1 | 0 | 0 | 0 | 0 |
| report_sales_performance | 2 | 0 | 106.3 | 136.4 | 136.4 | 136.4 | 0 | 0 | 0 | 0 |
| report_stock_planning | 1 | 0 | 143.9 | 143.9 | 143.9 | 143.9 | 0 | 0 | 0 | 0 |
| report_suppliers | 1 | 0 | 37 | 37 | 37 | 37 | 0 | 0 | 0 | 0 |
| stock_movements | 23 | 0.1 | 61.1 | 257.3 | 342.8 | 342.8 | 0 | 0 | 0 | 0 |

#### c2-load-x2-nosampler  (load, scale 2, window 240s; overall n=2444, 10.2 rps, P50 56.6, P95 201, P99 416.9, 429: 0, errors: 0%)

| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| approve | 96 | 0.4 | 76.9 | 222.8 | 494.6 | 494.6 | 0 | 0 | 0 | 0 |
| auth_me | 175 | 0.7 | 33.3 | 85.5 | 207.7 | 208.2 | 0 | 0 | 0 | 0 |
| checkout | 88 | 0.4 | 96.6 | 319.6 | 659.2 | 659.2 | 0 | 0 | 0 | 0 |
| credit | 120 | 0.5 | 40.1 | 111.6 | 329.1 | 380.6 | 0 | 0 | 0 | 0 |
| dashboard | 42 | 0.2 | 98.4 | 271 | 681.5 | 681.5 | 0 | 0 | 0 | 0 |
| delivery_assign | 64 | 0.3 | 86.8 | 240.5 | 518.6 | 518.6 | 0 | 0 | 0 | 0 |
| delivery_done | 58 | 0.2 | 82.6 | 213.4 | 252.4 | 252.4 | 0 | 0 | 0 | 0 |
| delivery_list | 97 | 0.4 | 102.7 | 389.7 | 505.1 | 505.1 | 0 | 0 | 0 | 0 |
| delivery_start | 61 | 0.3 | 82.3 | 226.1 | 764.4 | 764.4 | 0 | 0 | 0 | 0 |
| finance_metrics | 15 | 0.1 | 66.7 | 345.6 | 345.6 | 345.6 | 0 | 0 | 0 | 0 |
| inventory | 29 | 0.1 | 38.7 | 125 | 397.6 | 397.6 | 0 | 0 | 0 | 0 |
| invoice_detail | 41 | 0.2 | 54.3 | 136 | 194.3 | 194.3 | 0 | 0 | 0 | 0 |
| invoice_list | 47 | 0.2 | 45 | 214.8 | 419.6 | 419.6 | 0 | 0 | 0 | 0 |
| lookup | 389 | 1.6 | 39.4 | 163.7 | 384.9 | 474.3 | 0 | 0 | 0 | 0 |
| order_create | 120 | 0.5 | 85.8 | 232.7 | 569.5 | 620.4 | 0 | 0 | 0 | 0 |
| orders_admin | 62 | 0.3 | 52.4 | 184.1 | 373.7 | 373.7 | 0 | 0 | 0 | 0 |
| outlet_orders | 240 | 1 | 52 | 153 | 198.5 | 465.6 | 0 | 0 | 0 | 0 |
| outlet_products | 478 | 2 | 43.9 | 155.3 | 309.2 | 419 | 0 | 0 | 0 | 0 |
| payment_create | 52 | 0.2 | 88 | 316.7 | 553.3 | 553.3 | 0 | 0 | 0 | 0 |
| payment_verify | 51 | 0.2 | 78 | 196.3 | 298.8 | 298.8 | 0 | 0 | 0 | 0 |
| payments_list | 27 | 0.1 | 117.8 | 358.8 | 479.6 | 479.6 | 0 | 0 | 0 | 0 |
| product_search | 37 | 0.2 | 56.8 | 259.7 | 359.7 | 359.7 | 0 | 0 | 0 | 0 |
| report_ai_recommendations | 4 | 0 | 57.6 | 182.4 | 182.4 | 182.4 | 0 | 0 | 0 | 0 |
| report_ai_segmentation | 3 | 0 | 42.9 | 458.7 | 458.7 | 458.7 | 0 | 0 | 0 | 0 |
| report_geographic | 3 | 0 | 37.3 | 329.9 | 329.9 | 329.9 | 0 | 0 | 0 | 0 |
| report_insight | 3 | 0 | 137.2 | 251.8 | 251.8 | 251.8 | 0 | 0 | 0 | 0 |
| report_invoice_pdf | 3 | 0 | 111.3 | 114.8 | 114.8 | 114.8 | 0 | 0 | 0 | 0 |
| report_sales_performance | 3 | 0 | 58.2 | 84.7 | 84.7 | 84.7 | 0 | 0 | 0 | 0 |
| report_stock_planning | 3 | 0 | 40.1 | 64.1 | 64.1 | 64.1 | 0 | 0 | 0 | 0 |
| report_suppliers | 3 | 0 | 39 | 50.9 | 50.9 | 50.9 | 0 | 0 | 0 | 0 |
| stock_movements | 30 | 0.1 | 44.4 | 309.8 | 344.5 | 344.5 | 0 | 0 | 0 | 0 |

#### c3-x2-default-light  (load, scale 2, window 240s; overall n=2438, 10.2 rps, P50 43.6, P95 130.4, P99 216.9, 429: 0, errors: 0%)

| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| approve | 96 | 0.4 | 66.9 | 156.9 | 273.8 | 273.8 | 0 | 0 | 0 | 0 |
| auth_me | 177 | 0.7 | 28.1 | 64.6 | 169.8 | 173.4 | 0 | 0 | 0 | 0 |
| checkout | 84 | 0.4 | 82.6 | 163.2 | 334.2 | 334.2 | 0 | 0 | 0 | 0 |
| credit | 116 | 0.5 | 34.4 | 66.4 | 71.6 | 110.6 | 0 | 0 | 0 | 0 |
| dashboard | 42 | 0.2 | 79.6 | 141.8 | 175.4 | 175.4 | 0 | 0 | 0 | 0 |
| delivery_assign | 63 | 0.3 | 67.1 | 112.8 | 316.1 | 316.1 | 0 | 0 | 0 | 0 |
| delivery_done | 58 | 0.2 | 68.7 | 194 | 279.7 | 279.7 | 0 | 0 | 0 | 0 |
| delivery_list | 96 | 0.4 | 106.2 | 243.1 | 394.4 | 394.4 | 0 | 0 | 0 | 0 |
| delivery_start | 61 | 0.3 | 63.3 | 116.7 | 167 | 167 | 0 | 0 | 0 | 0 |
| finance_metrics | 15 | 0.1 | 56.7 | 76.5 | 76.5 | 76.5 | 0 | 0 | 0 | 0 |
| inventory | 28 | 0.1 | 31.2 | 41.6 | 42.1 | 42.1 | 0 | 0 | 0 | 0 |
| invoice_detail | 37 | 0.2 | 45.1 | 123.5 | 294.4 | 294.4 | 0 | 0 | 0 | 0 |
| invoice_list | 48 | 0.2 | 36.7 | 69.3 | 128.9 | 128.9 | 0 | 0 | 0 | 0 |
| lookup | 384 | 1.6 | 29.9 | 60.4 | 147.7 | 206.8 | 0 | 0 | 0 | 0 |
| order_create | 126 | 0.5 | 73 | 155.8 | 306.2 | 308.6 | 0 | 0 | 0 | 0 |
| orders_admin | 64 | 0.3 | 46 | 108.9 | 416.5 | 416.5 | 0 | 0 | 0 | 0 |
| outlet_orders | 243 | 1 | 44.1 | 102 | 172.9 | 244.5 | 0 | 0 | 0 | 0 |
| outlet_products | 480 | 2 | 35.2 | 86 | 163.6 | 240 | 0 | 0 | 0 | 0 |
| payment_create | 52 | 0.2 | 65.7 | 160.4 | 307.4 | 307.4 | 0 | 0 | 0 | 0 |
| payment_verify | 50 | 0.2 | 69.1 | 149.7 | 214 | 214 | 0 | 0 | 0 | 0 |
| payments_list | 25 | 0.1 | 108.3 | 179.3 | 507 | 507 | 0 | 0 | 0 | 0 |
| product_search | 27 | 0.1 | 50.1 | 129.4 | 151.1 | 151.1 | 0 | 0 | 0 | 0 |
| report_ai_recommendations | 3 | 0 | 59.5 | 176 | 176 | 176 | 0 | 0 | 0 | 0 |
| report_ai_segmentation | 3 | 0 | 48.5 | 83.2 | 83.2 | 83.2 | 0 | 0 | 0 | 0 |
| report_geographic | 3 | 0 | 32.3 | 35.8 | 35.8 | 35.8 | 0 | 0 | 0 | 0 |
| report_insight | 3 | 0 | 108.1 | 131.7 | 131.7 | 131.7 | 0 | 0 | 0 | 0 |
| report_invoice_pdf | 3 | 0 | 92.2 | 225.9 | 225.9 | 225.9 | 0 | 0 | 0 | 0 |
| report_sales_performance | 3 | 0 | 101.1 | 163.1 | 163.1 | 163.1 | 0 | 0 | 0 | 0 |
| report_stock_planning | 3 | 0 | 28.2 | 32 | 32 | 32 | 0 | 0 | 0 | 0 |
| report_suppliers | 3 | 0 | 41.2 | 71.8 | 71.8 | 71.8 | 0 | 0 | 0 | 0 |
| stock_movements | 42 | 0.2 | 33.8 | 85.3 | 93.4 | 93.4 | 0 | 0 | 0 | 0 |

#### k-x4-default-light  (load, scale 4, window 240s; overall n=4850, 20.2 rps, P50 82.7, P95 1385.8, P99 2220.5, 429: 0, errors: 0%)

| Operation | n | rps | P50 ms | P95 ms | P99 ms | max ms | 429 | other 4xx | 5xx | net err |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| approve | 191 | 0.8 | 112.9 | 1634.1 | 2061.8 | 2269.5 | 0 | 0 | 0 | 0 |
| auth_me | 341 | 1.4 | 46.3 | 1623.6 | 1938.8 | 2168.3 | 0 | 0 | 0 | 0 |
| checkout | 167 | 0.7 | 153.6 | 1578.7 | 2213.6 | 2571.8 | 0 | 0 | 0 | 0 |
| credit | 238 | 1 | 55.7 | 1385.8 | 2188.1 | 2553.1 | 0 | 0 | 0 | 0 |
| dashboard | 85 | 0.4 | 137.8 | 1858 | 2989.6 | 2989.6 | 0 | 0 | 0 | 0 |
| delivery_assign | 129 | 0.5 | 101.3 | 1548.6 | 1996.1 | 2242 | 0 | 0 | 0 | 0 |
| delivery_done | 109 | 0.5 | 105.2 | 1082.8 | 2077.9 | 2430.1 | 0 | 0 | 0 | 0 |
| delivery_list | 190 | 0.8 | 146.1 | 1438.8 | 2815.6 | 3098.9 | 0 | 0 | 0 | 0 |
| delivery_start | 119 | 0.5 | 115 | 827.7 | 2128.5 | 2993 | 0 | 0 | 0 | 0 |
| finance_metrics | 29 | 0.1 | 85.9 | 393.2 | 1790.2 | 1790.2 | 0 | 0 | 0 | 0 |
| inventory | 68 | 0.3 | 63.9 | 384.2 | 2794.3 | 2794.3 | 0 | 0 | 0 | 0 |
| invoice_detail | 75 | 0.3 | 76 | 1510.4 | 2247.8 | 2247.8 | 0 | 0 | 0 | 0 |
| invoice_list | 98 | 0.4 | 63 | 1646.8 | 2604.7 | 2604.7 | 0 | 0 | 0 | 0 |
| lookup | 773 | 3.2 | 52.3 | 1237 | 2213 | 2815 | 0 | 0 | 0 | 0 |
| order_create | 245 | 1 | 125.9 | 1348.2 | 2072.4 | 2812.8 | 0 | 0 | 0 | 0 |
| orders_admin | 128 | 0.5 | 83.6 | 1837.6 | 2785.5 | 2882.9 | 0 | 0 | 0 | 0 |
| outlet_orders | 472 | 2 | 70.9 | 822.1 | 2196.2 | 2831.5 | 0 | 0 | 0 | 0 |
| outlet_products | 966 | 4 | 57.6 | 1466.2 | 2184.2 | 2787.3 | 0 | 0 | 0 | 0 |
| payment_create | 103 | 0.4 | 106.6 | 457.2 | 1364.9 | 2788.5 | 0 | 0 | 0 | 0 |
| payment_verify | 101 | 0.4 | 99.3 | 340 | 1857.1 | 2788.3 | 0 | 0 | 0 | 0 |
| payments_list | 48 | 0.2 | 187.5 | 1904.6 | 2449.8 | 2449.8 | 0 | 0 | 0 | 0 |
| product_search | 63 | 0.3 | 77.9 | 1406.7 | 2305.4 | 2305.4 | 0 | 0 | 0 | 0 |
| report_ai_recommendations | 6 | 0 | 100.2 | 2973.7 | 2973.7 | 2973.7 | 0 | 0 | 0 | 0 |
| report_ai_segmentation | 6 | 0 | 66.1 | 359.4 | 359.4 | 359.4 | 0 | 0 | 0 | 0 |
| report_geographic | 6 | 0 | 53.4 | 1597.1 | 1597.1 | 1597.1 | 0 | 0 | 0 | 0 |
| report_insight | 6 | 0 | 336.9 | 583.9 | 583.9 | 583.9 | 0 | 0 | 0 | 0 |
| report_invoice_pdf | 6 | 0 | 248.5 | 290.1 | 290.1 | 290.1 | 0 | 0 | 0 | 0 |
| report_sales_performance | 6 | 0 | 58.9 | 2689.1 | 2689.1 | 2689.1 | 0 | 0 | 0 | 0 |
| report_stock_planning | 6 | 0 | 55 | 580 | 580 | 580 | 0 | 0 | 0 | 0 |
| report_suppliers | 5 | 0 | 74.8 | 777.1 | 777.1 | 777.1 | 0 | 0 | 0 | 0 |
| stock_movements | 65 | 0.3 | 60.2 | 1214.6 | 2467.5 | 2467.5 | 0 | 0 | 0 | 0 |
