# Representative business-data restore drill: report

Status: **executed once on 2026-12-05 against the disposable `ddp-pgtest` container. Result: PASSED (every check passed, exit code 0).**

This is a **measured restore time on a representative-but-small synthetic dataset**. It is **not an approved RTO**, **no RPO is claimed** (BD-09 is still pending an owner decision), and **nothing here proves behavior at production volume**. It replaces the technical drill in `docs/operations/BACKUP_DR_RUNBOOK.md` (`scripts/pg-backup-restore-drill.sh`, tiny dataset, zero orders) as the stronger piece of evidence, and does not replace it as a script.

## What was run

`scripts/pg-business-restore-drill.sh` (scale 1.0, default 4 seed workers). Full console output of the run: kept outside the repository (scratchpad `bizdrill-run.log`); the figures quoted below are copied from it and from the drill's `figures.pre.txt` / `figures.post.txt`.

Cycle: create a uniquely named source database (`ddp_bizdrill_<hex>`) on the disposable container, migrate and run the base seeders, seed synthetic business data **through the real application HTTP kernel** (controllers, requests, policies, services, audit), reconcile (PRE), re-run the seed to prove idempotency, `pg_dump -Fc`, AES-256 encrypt, SHA-256, verify and decrypt, `pg_restore` into a **new** database (`ddp_bizdrill_restore_<hex>`), reconcile again (POST) and diff, run structural checks, run an application (`php -S`) read and write smoke test against the restored database, then drop both databases.

## Environment and limitations

| Item | Value |
|---|---|
| Host | Windows 11, Git Bash (MINGW64), PHP 8.3.26 |
| Database | PostgreSQL 16.15 in the disposable Docker container `ddp-pgtest`, bound to 127.0.0.1, **tmpfs storage, zero volume mounts** |
| Data | **Synthetic and fictional.** No production or personal data. Deterministic (seed constant in the script) |
| Crypto | `openssl enc -aes-256-cbc -pbkdf2`, per-run random passphrase (never printed or stored), SHA-256 of the encrypted file |
| Application keys | Throwaway `APP_KEY` / `JWT_SECRET` per run |

Limitations, stated plainly:

- **tmpfs storage.** Disk I/O is memory speed. A real VPS volume (and network copy from off-host storage) will be slower. Restore time on production hardware will differ.
- **Small dataset.** 10,075 rows in 59 tables, a 15.8 MB database. Production size is unknown and larger. Restore time does not scale linearly (index builds, WAL, vacuum, disk throughput all matter).
- **Single-host logical backup.** `pg_dump` / `pg_restore` only. **No WAL archiving, no PITR**, no replication, no off-host copy, no backup scheduling or failure alerting were exercised.
- **Restore was single-job** (`pg_restore` without `-j`).
- `api_storage` (uploaded files), Redis and `.env` restore are **not covered** by this drill.
- Concurrency during backup (writes while `pg_dump` runs) was not exercised.
- The synthetic data is built by scripted scenarios. It covers the business states listed below, but it is not a statistical sample of real usage.
- The seed runs with four worker processes, so surrogate ids depend on interleaving. Counts, totals and per-order outcomes are deterministic and are what the reconciliation compares; ids themselves are not claimed to be identical across runs.
- The PRE-vs-POST comparison proves the restore reproduces the source. The invariants prove the business rules hold in both. Neither proves the business rules are the right ones.

## Dataset composition

Seeded through the application (HTTP kernel in-process; 2,806 requests, 62,622 SQL statements). One documented non-API write: `users.territory_id` for sales representatives (no endpoint exists for it).

| Entity | Count |
|---|---:|
| Users (platform owner 1, admin 2, finance 2, sales 3, driver 3, supplier 2, outlet 112) | 125 |
| Products (all with SKU and barcode) | 320 |
| Sales channels (3 created by the drill, the rest from base seeders) | 6 |
| Outlets (110 self-registered and 10 admin-created by the drill, the rest from base seeders) | 123 |
| Credit limits | 74 (sum 310,550,000,000) |
| Orders | 505 (335 B2B, 170 POS) |
| Order items | 1,258 |
| Invoices | 450 |
| Payments | 365 (320 completed, 15 pending verification, 10 rejected, 20 reversed) |
| Payment reversals | 20 |
| Deliveries | 248 (203 delivered, 19 failed, 13 in progress, 13 assigned) |
| Stock movements (ledger) | 1,820 |
| POS refunds | 37 |
| Audit log rows | 2,371 |

B2B order states: New 40, Confirmed 60, Delivered 65, Paid 95, Partially Paid 40, Cancelled 35 (all 35 with compensation: 92 `order_cancellation` ledger rows, 610 units restored, each linked to its deduction by `reverses_movement_id`). B2B scenarios cover cancellation from New, Approved and Assigned, failed delivery, rejected and pending-verification payments, reversals by the owner, and maker-checker denial.

POS: 170 sales (cash 109, bank transfer 40, QRIS 21; walk-in, buyer-outlet, pickup and delivery with assigned / in progress / delivered / failed outcomes) and 37 refunds (full and partial, with and without restock; 200 of 343 units restocked).

Expected refusals were also exercised and audited (credit limit, insufficient stock, inactive product, idempotency payload mismatch, 403 on wrong role, cancelling a paid order, double refund, failed login): 20 verified.

Seed time by phase: master data 0.5 s, products and stock 38.5 s, outlets and credit 23.4 s, orders and POS (4 workers) 118.4 s, refusals 0.8 s.

### Row counts per table (source database, before backup; identical after restore)

| Table | Rows |
|---|---:|
| ab_experiment_assignments | 0 |
| ab_experiments | 0 |
| app_settings | 3 |
| audit_logs | 2371 |
| credit_limits | 74 |
| data_metric_definitions | 0 |
| data_pipeline_runs | 0 |
| data_snapshot_values | 0 |
| data_snapshots | 0 |
| deliveries | 248 |
| delivery_location_pings | 0 |
| delivery_status_histories | 700 |
| driver_profiles | 3 |
| forecast_actuals | 0 |
| forecast_calibrations | 0 |
| invoice_reminders | 0 |
| invoice_templates | 1 |
| invoices | 450 |
| menu_definitions | 32 |
| migrations | 80 |
| operational_events | 0 |
| order_items | 1258 |
| order_status_history | 1210 |
| orders | 505 |
| outlets | 123 |
| password_reset_tokens | 0 |
| payment_methods | 6 |
| payment_reversals | 20 |
| payments | 365 |
| pos_buyer_details | 74 |
| pos_delivery_details | 17 |
| pos_delivery_return_items | 9 |
| pos_delivery_returns | 3 |
| pos_refund_items | 103 |
| pos_refunds | 37 |
| pos_seller_outlets | 1 |
| product_price_histories | 0 |
| products | 320 |
| promotions | 0 |
| recommendation_action_events | 0 |
| recommendation_actions | 0 |
| recommendation_events | 0 |
| replenishment_plan_items | 0 |
| replenishment_plans | 0 |
| revenue_lift_snapshots | 0 |
| role_assignment_audits | 0 |
| role_menu_access | 106 |
| sales_channels | 6 |
| sales_targets | 0 |
| sales_visits | 0 |
| sessions | 0 |
| stock_movements | 1820 |
| suppliers | 2 |
| telescope_entries | 0 |
| telescope_entries_tags | 0 |
| telescope_monitoring | 0 |
| territories | 3 |
| users | 125 |
| whatsapp_messages | 0 |

Empty tables are listed on purpose: they are part of the schema that must be restored (analytics, forecasting, experiments, sessions, Telescope and similar are not populated by this drill).

## Timings and sizes (measured)

| Step | Time | Size |
|---|---:|---|
| Create, migrate (80 migrations), base seeders | 11.3 s | |
| Seed (4 workers) | 183.2 s | 15,809,559 bytes (database) |
| Seed re-run (idempotency check, nothing changed) | 32.6 s | |
| Reconciliation (503 figures) | 1.4 s per run | |
| `pg_dump -Fc` | 1.2 s | 445,949 bytes |
| AES-256 encryption | 0.3 s | 445,968 bytes |
| AES-256 decryption (after checksum verification) | 0.4 s | |
| `pg_restore` (single job, includes index builds) | 2.0 s | 15,678,487 bytes (restored database) |
| Post-restore verification (reconciliation, schema diff, audit trigger tests) | about 1.2 s reconciliation plus schema diff | |
| Application smoke tests (server start, read and write) | 12.7 s | |
| **Restore path total (decrypt + restore + reconcile)** | **3.6 s** | |
| Whole drill, wall clock | 4 min 52 s | |

The dump is small because the custom format is compressed and stores index definitions rather than index data. Treat these as numbers for this dataset on this host only.

## Reconciliation: PRE (source) vs POST (restored)

503 figures from `scripts/drill/reconcile.sql`, one `name|value` row each: per-table row counts, per-table content hashes (md5 of the sorted row text), business totals, status counts, payment, invoice and credit figures, stock ledger sums, cancellation compensation, POS figures, audit action counts, schema inventory, sequence positions and 127 invariants (violation counts, must be 0).

**Result: all 503 figures identical before and after the restore (`diff` empty). All 127 invariants held on the source and on the restored database.**

Additional structural checks, all passed:

- Seed re-run changed nothing (all 503 figures identical).
- No plaintext marker in the encrypted backup (positive control present in the plain dump). Checksum verified. Decrypted dump byte-identical to the original.
- No unvalidated constraint; foreign keys (86) have no orphans; every sequence is at or beyond the maximum of its column.
- Schema-only dumps of source and restored database identical (4,682 lines: tables, constraints, indexes, sequences, triggers, functions). Five enum-style CHECK constraints / index predicates are deparsed differently by PostgreSQL after a restore (semantically equal); the script compares those by name and allowed values and says so in its output.
- `audit_logs_guard_trigger` present after restore. `UPDATE` and `DELETE` on `audit_logs` are refused by the restored trigger and the row count stays 2,371.

### Full PRE vs POST table

Columns: figure name, value in the source before backup (PRE), value in the restored database (POST), and whether they match.

| Figure | PRE | POST | Match |
|---|---|---|---|
| audit.action.auth.login.success | 11 | 11 | PASS |
| audit.action.auth.login_failed.failure | 1 | 1 | PASS |
| audit.action.credit_limit.updated.success | 74 | 74 | PASS |
| audit.action.delivery.status_changed.success | 447 | 447 | PASS |
| audit.action.invoice.created.success | 280 | 280 | PASS |
| audit.action.order.approved.success | 280 | 280 | PASS |
| audit.action.order.cancelled.success | 35 | 35 | PASS |
| audit.action.outlet.created.success | 10 | 10 | PASS |
| audit.action.payment.recorded.success | 195 | 195 | PASS |
| audit.action.payment.rejected.success | 10 | 10 | PASS |
| audit.action.payment.reversed.success | 20 | 20 | PASS |
| audit.action.payment.verified.success | 116 | 116 | PASS |
| audit.action.payment.verify_denied.failure | 5 | 5 | PASS |
| audit.action.payment_method.created.success | 1 | 1 | PASS |
| audit.action.pos.checkout.success | 170 | 170 | PASS |
| audit.action.pos.delivery_assigned.success | 13 | 13 | PASS |
| audit.action.pos.delivery_return_recorded.success | 3 | 3 | PASS |
| audit.action.pos.noncash_checkout_failed.failure | 1 | 1 | PASS |
| audit.action.pos.refund.success | 37 | 37 | PASS |
| audit.action.product.created.success | 320 | 320 | PASS |
| audit.action.product.deactivated.success | 2 | 2 | PASS |
| audit.action.sales_channel.created.success | 3 | 3 | PASS |
| audit.action.settings.updated.success | 1 | 1 | PASS |
| audit.action.stock.adjustment.success | 18 | 18 | PASS |
| audit.action.stock.stock_in.success | 196 | 196 | PASS |
| audit.action.stock.stock_out.success | 36 | 36 | PASS |
| audit.action.territory.created.success | 3 | 3 | PASS |
| audit.action.territory.outlet_assigned.success | 83 | 83 | PASS |
| audit.count | 2371 | 2371 | PASS |
| audit.guard_function.present | 1 | 1 | PASS |
| audit.trigger.present | 1 | 1 | PASS |
| cancel.compensation.rows | 92 | 92 | PASS |
| cancel.compensation.units | 610 | 610 | PASS |
| cancel.orders | 35 | 35 | PASS |
| cancel.orders.with_compensation | 35 | 35 | PASS |
| count.audit_logs | 2371 | 2371 | PASS |
| count.credit_limits | 74 | 74 | PASS |
| count.deliveries | 248 | 248 | PASS |
| count.invoices | 450 | 450 | PASS |
| count.order_items | 1258 | 1258 | PASS |
| count.orders | 505 | 505 | PASS |
| count.orders.b2b | 335 | 335 | PASS |
| count.orders.pos | 170 | 170 | PASS |
| count.outlets | 123 | 123 | PASS |
| count.payment_reversals | 20 | 20 | PASS |
| count.payments | 365 | 365 | PASS |
| count.pos_refunds | 37 | 37 | PASS |
| count.products | 320 | 320 | PASS |
| count.products.with_barcode | 320 | 320 | PASS |
| count.sales_channels | 6 | 6 | PASS |
| count.stock_movements | 1820 | 1820 | PASS |
| count.users | 125 | 125 | PASS |
| credit.limits.count | 74 | 74 | PASS |
| credit.limits.sum | 310550000000 | 310550000000 | PASS |
| credit.outlet.000004 | 7700000000/329840000/7370160000 | 7700000000/329840000/7370160000 | PASS |
| credit.outlet.000005 | 1850000000/282600000/1567400000 | 1850000000/282600000/1567400000 | PASS |
| credit.outlet.000007 | 4700000000/254850000/4445150000 | 4700000000/254850000/4445150000 | PASS |
| credit.outlet.000008 | 1600000000/46690000/1553310000 | 1600000000/46690000/1553310000 | PASS |
| credit.outlet.000010 | 7700000000/231100000/7468900000 | 7700000000/231100000/7468900000 | PASS |
| credit.outlet.000011 | 1750000000/265250000/1484750000 | 1750000000/265250000/1484750000 | PASS |
| credit.outlet.000013 | 6400000000/0/6400000000 | 6400000000/0/6400000000 | PASS |
| credit.outlet.000014 | 1750000000/142420000/1607580000 | 1750000000/142420000/1607580000 | PASS |
| credit.outlet.000016 | 5900000000/224200600/5675799400 | 5900000000/224200600/5675799400 | PASS |
| credit.outlet.000017 | 2000000000/45600000/1954400000 | 2000000000/45600000/1954400000 | PASS |
| credit.outlet.000019 | 6600000000/33900000/6566100000 | 6600000000/33900000/6566100000 | PASS |
| credit.outlet.000020 | 2500000000/516801200/1983198800 | 2500000000/516801200/1983198800 | PASS |
| credit.outlet.000022 | 7200000000/81950050/7118049950 | 7200000000/81950050/7118049950 | PASS |
| credit.outlet.000023 | 2450000000/145957500/2304042500 | 2450000000/145957500/2304042500 | PASS |
| credit.outlet.000025 | 7900000000/631650350/7268349650 | 7900000000/631650350/7268349650 | PASS |
| credit.outlet.000026 | 2100000000/68040000/2031960000 | 2100000000/68040000/2031960000 | PASS |
| credit.outlet.000028 | 6500000000/467300000/6032700000 | 6500000000/467300000/6032700000 | PASS |
| credit.outlet.000029 | 1650000000/198974000/1451026000 | 1650000000/198974000/1451026000 | PASS |
| credit.outlet.000031 | 7400000000/188665000/7211335000 | 7400000000/188665000/7211335000 | PASS |
| credit.outlet.000032 | 1850000000/451537300/1398462700 | 1850000000/451537300/1398462700 | PASS |
| credit.outlet.000034 | 7100000000/277100000/6822900000 | 7100000000/277100000/6822900000 | PASS |
| credit.outlet.000035 | 2300000000/9750000/2290250000 | 2300000000/9750000/2290250000 | PASS |
| credit.outlet.000037 | 4600000000/0/4600000000 | 4600000000/0/4600000000 | PASS |
| credit.outlet.000038 | 1800000000/146650000/1653350000 | 1800000000/146650000/1653350000 | PASS |
| credit.outlet.000040 | 4300000000/0/4300000000 | 4300000000/0/4300000000 | PASS |
| credit.outlet.000041 | 2200000000/470965000/1729035000 | 2200000000/470965000/1729035000 | PASS |
| credit.outlet.000043 | 6800000000/203290000/6596710000 | 6800000000/203290000/6596710000 | PASS |
| credit.outlet.000044 | 2100000000/437450000/1662550000 | 2100000000/437450000/1662550000 | PASS |
| credit.outlet.000046 | 7000000000/174808182/6825191818 | 7000000000/174808182/6825191818 | PASS |
| credit.outlet.000047 | 1800000000/145700000/1654300000 | 1800000000/145700000/1654300000 | PASS |
| credit.outlet.000049 | 4000000000/113150000/3886850000 | 4000000000/113150000/3886850000 | PASS |
| credit.outlet.000050 | 2150000000/213632000/1936368000 | 2150000000/213632000/1936368000 | PASS |
| credit.outlet.000052 | 4100000000/0/4100000000 | 4100000000/0/4100000000 | PASS |
| credit.outlet.000053 | 2100000000/159292000/1940708000 | 2100000000/159292000/1940708000 | PASS |
| credit.outlet.000055 | 6400000000/140000000/6260000000 | 6400000000/140000000/6260000000 | PASS |
| credit.outlet.000056 | 2050000000/144200000/1905800000 | 2050000000/144200000/1905800000 | PASS |
| credit.outlet.000058 | 6700000000/422448000/6277552000 | 6700000000/422448000/6277552000 | PASS |
| credit.outlet.000059 | 2150000000/148496044/2001503956 | 2150000000/148496044/2001503956 | PASS |
| credit.outlet.000061 | 7100000000/323400000/6776600000 | 7100000000/323400000/6776600000 | PASS |
| credit.outlet.000062 | 1500000000/353248000/1146752000 | 1500000000/353248000/1146752000 | PASS |
| credit.outlet.000064 | 7100000000/267000000/6833000000 | 7100000000/267000000/6833000000 | PASS |
| credit.outlet.000065 | 2350000000/0/2350000000 | 2350000000/0/2350000000 | PASS |
| credit.outlet.000067 | 7800000000/264100000/7535900000 | 7800000000/264100000/7535900000 | PASS |
| credit.outlet.000068 | 1750000000/347976000/1402024000 | 1750000000/347976000/1402024000 | PASS |
| credit.outlet.000070 | 5500000000/25100000/5474900000 | 5500000000/25100000/5474900000 | PASS |
| credit.outlet.000071 | 2050000000/145050000/1904950000 | 2050000000/145050000/1904950000 | PASS |
| credit.outlet.000073 | 7900000000/0/7900000000 | 7900000000/0/7900000000 | PASS |
| credit.outlet.000074 | 2300000000/136700000/2163300000 | 2300000000/136700000/2163300000 | PASS |
| credit.outlet.000076 | 6700000000/279150000/6420850000 | 6700000000/279150000/6420850000 | PASS |
| credit.outlet.000077 | 1900000000/138950000/1761050000 | 1900000000/138950000/1761050000 | PASS |
| credit.outlet.000079 | 6900000000/151022000/6748978000 | 6900000000/151022000/6748978000 | PASS |
| credit.outlet.000080 | 1700000000/208300000/1491700000 | 1700000000/208300000/1491700000 | PASS |
| credit.outlet.000082 | 6900000000/0/6900000000 | 6900000000/0/6900000000 | PASS |
| credit.outlet.000083 | 1750000000/211200000/1538800000 | 1750000000/211200000/1538800000 | PASS |
| credit.outlet.000085 | 7000000000/148936050/6851063950 | 7000000000/148936050/6851063950 | PASS |
| credit.outlet.000086 | 2250000000/0/2250000000 | 2250000000/0/2250000000 | PASS |
| credit.outlet.000088 | 6800000000/90650000/6709350000 | 6800000000/90650000/6709350000 | PASS |
| credit.outlet.000089 | 1800000000/294400000/1505600000 | 1800000000/294400000/1505600000 | PASS |
| credit.outlet.000091 | 7300000000/76000000/7224000000 | 7300000000/76000000/7224000000 | PASS |
| credit.outlet.000092 | 2400000000/63600000/2336400000 | 2400000000/63600000/2336400000 | PASS |
| credit.outlet.000094 | 7300000000/73164026/7226835974 | 7300000000/73164026/7226835974 | PASS |
| credit.outlet.000095 | 1500000000/28787500/1471212500 | 1500000000/28787500/1471212500 | PASS |
| credit.outlet.000097 | 5300000000/186764000/5113236000 | 5300000000/186764000/5113236000 | PASS |
| credit.outlet.000098 | 1500000000/413250000/1086750000 | 1500000000/413250000/1086750000 | PASS |
| credit.outlet.000100 | 6600000000/66171000/6533829000 | 6600000000/66171000/6533829000 | PASS |
| credit.outlet.000101 | 1700000000/190350050/1509649950 | 1700000000/190350050/1509649950 | PASS |
| credit.outlet.000103 | 7200000000/255400000/6944600000 | 7200000000/255400000/6944600000 | PASS |
| credit.outlet.000104 | 2250000000/0/2250000000 | 2250000000/0/2250000000 | PASS |
| credit.outlet.000106 | 6000000000/245000000/5755000000 | 6000000000/245000000/5755000000 | PASS |
| credit.outlet.000107 | 2400000000/120600000/2279400000 | 2400000000/120600000/2279400000 | PASS |
| credit.outlet.000109 | 4400000000/225218000/4174782000 | 4400000000/225218000/4174782000 | PASS |
| credit.outlet.000110 | 2050000000/0/2050000000 | 2050000000/0/2050000000 | PASS |
| credit.outlet.000112 | 4300000000/218500000/4081500000 | 4300000000/218500000/4081500000 | PASS |
| credit.outlet.000113 | 2150000000/0/2150000000 | 2150000000/0/2150000000 | PASS |
| credit.outlets_over_limit | 0 | 0 | PASS |
| credit.outlets_with_outstanding | 63 | 63 | PASS |
| credit.outstanding.sum.all_outlets | 19700824702 | 19700824702 | PASS |
| credit.outstanding.sum.limited_outlets | 13362243852 | 13362243852 | PASS |
| deliveries.status.assigned | 13 | 13 | PASS |
| deliveries.status.delivered | 203 | 203 | PASS |
| deliveries.status.failed | 19 | 19 | PASS |
| deliveries.status.in_progress | 13 | 13 | PASS |
| hash.ab_experiment_assignments | empty | empty | PASS |
| hash.ab_experiments | empty | empty | PASS |
| hash.app_settings | bc28b24afe15c99232c83fc11a016a5d | bc28b24afe15c99232c83fc11a016a5d | PASS |
| hash.audit_logs | f2112275686ff8b951c15317a1e3baaa | f2112275686ff8b951c15317a1e3baaa | PASS |
| hash.credit_limits | dc1f18b774335b2b0c90c61ba5511501 | dc1f18b774335b2b0c90c61ba5511501 | PASS |
| hash.data_metric_definitions | empty | empty | PASS |
| hash.data_pipeline_runs | empty | empty | PASS |
| hash.data_snapshot_values | empty | empty | PASS |
| hash.data_snapshots | empty | empty | PASS |
| hash.deliveries | 0e90db5dde4d99cc065baf6b53d51051 | 0e90db5dde4d99cc065baf6b53d51051 | PASS |
| hash.delivery_location_pings | empty | empty | PASS |
| hash.delivery_status_histories | 947ffd1d045e6da7cb1e182be6da3e5c | 947ffd1d045e6da7cb1e182be6da3e5c | PASS |
| hash.driver_profiles | 6bfadfcd1c72a78af1f49461276dc890 | 6bfadfcd1c72a78af1f49461276dc890 | PASS |
| hash.forecast_actuals | empty | empty | PASS |
| hash.forecast_calibrations | empty | empty | PASS |
| hash.invoice_reminders | empty | empty | PASS |
| hash.invoice_templates | d83a40508ab51ebdd8f2a28f5e89b1fa | d83a40508ab51ebdd8f2a28f5e89b1fa | PASS |
| hash.invoices | 24634d0dc7acbac37f0d6ac4b0426f8c | 24634d0dc7acbac37f0d6ac4b0426f8c | PASS |
| hash.menu_definitions | 57f3c721d0defcb5004fdb582a2ca693 | 57f3c721d0defcb5004fdb582a2ca693 | PASS |
| hash.migrations | edb2a43dd74faa25ad22a030739573a1 | edb2a43dd74faa25ad22a030739573a1 | PASS |
| hash.operational_events | empty | empty | PASS |
| hash.order_items | 13b3927a02409f1f1a5fce02054a1030 | 13b3927a02409f1f1a5fce02054a1030 | PASS |
| hash.order_status_history | 06ccde7b0de168977b8fcb5d22406f4d | 06ccde7b0de168977b8fcb5d22406f4d | PASS |
| hash.orders | 31c39778135bc43ba6a2e90f0b3b2e2c | 31c39778135bc43ba6a2e90f0b3b2e2c | PASS |
| hash.outlets | 2cddadd1ad3d6e73efc6f87e8c70dffc | 2cddadd1ad3d6e73efc6f87e8c70dffc | PASS |
| hash.password_reset_tokens | empty | empty | PASS |
| hash.payment_methods | e82282a336add4312e5ade2d9a7ac10d | e82282a336add4312e5ade2d9a7ac10d | PASS |
| hash.payment_reversals | fa9136ccb6e7fe01de71a98ad0f933b6 | fa9136ccb6e7fe01de71a98ad0f933b6 | PASS |
| hash.payments | e98ed56b837e0ded50ff341d9c914521 | e98ed56b837e0ded50ff341d9c914521 | PASS |
| hash.pos_buyer_details | 1288d413c217dbda98712220c36ace6e | 1288d413c217dbda98712220c36ace6e | PASS |
| hash.pos_delivery_details | 5731ece6b7c4e62348a552bb7fdb4e69 | 5731ece6b7c4e62348a552bb7fdb4e69 | PASS |
| hash.pos_delivery_return_items | 003c3033c6878cbd8d3d9373c42d3158 | 003c3033c6878cbd8d3d9373c42d3158 | PASS |
| hash.pos_delivery_returns | a87683be8bab25fbc512602460162019 | a87683be8bab25fbc512602460162019 | PASS |
| hash.pos_refund_items | 2e92026515901662d7e31b21eb8ede4f | 2e92026515901662d7e31b21eb8ede4f | PASS |
| hash.pos_refunds | b744b80b9b2d9a0e0a9c98700fc92aa5 | b744b80b9b2d9a0e0a9c98700fc92aa5 | PASS |
| hash.pos_seller_outlets | d6b1da5a7eb1f8a0cdba96001eecf8bc | d6b1da5a7eb1f8a0cdba96001eecf8bc | PASS |
| hash.product_price_histories | empty | empty | PASS |
| hash.products | ef795c25e729a3ac231072cbedf8bc1a | ef795c25e729a3ac231072cbedf8bc1a | PASS |
| hash.promotions | empty | empty | PASS |
| hash.recommendation_action_events | empty | empty | PASS |
| hash.recommendation_actions | empty | empty | PASS |
| hash.recommendation_events | empty | empty | PASS |
| hash.replenishment_plan_items | empty | empty | PASS |
| hash.replenishment_plans | empty | empty | PASS |
| hash.revenue_lift_snapshots | empty | empty | PASS |
| hash.role_assignment_audits | empty | empty | PASS |
| hash.role_menu_access | 8d6c69c870988ed91b396e89b918d30b | 8d6c69c870988ed91b396e89b918d30b | PASS |
| hash.sales_channels | 9610e0af653f640cc9243d34da472f7b | 9610e0af653f640cc9243d34da472f7b | PASS |
| hash.sales_targets | empty | empty | PASS |
| hash.sales_visits | empty | empty | PASS |
| hash.sessions | empty | empty | PASS |
| hash.stock_movements | 797b9712a2a69a30719c16829b2948af | 797b9712a2a69a30719c16829b2948af | PASS |
| hash.suppliers | 6e7bc17fadb1123c7ffbc80bb8dc615c | 6e7bc17fadb1123c7ffbc80bb8dc615c | PASS |
| hash.telescope_entries | empty | empty | PASS |
| hash.telescope_entries_tags | empty | empty | PASS |
| hash.telescope_monitoring | empty | empty | PASS |
| hash.territories | e4155cd1825c8d140ec2dee35f3dd5c2 | e4155cd1825c8d140ec2dee35f3dd5c2 | PASS |
| hash.users | c8ae37a3df043c39f3e04f537cf6a9f3 | c8ae37a3df043c39f3e04f537cf6a9f3 | PASS |
| hash.whatsapp_messages | empty | empty | PASS |
| inv.balance.amount.open | 154859229.02 | 154859229.02 | PASS |
| inv.balance.amount.open.b2b | 154859229.02 | 154859229.02 | PASS |
| inv.orders.paid_amount | 236156925.48 | 236156925.48 | PASS |
| inv.paid.amount | 236156925.48 | 236156925.48 | PASS |
| inv.total.amount | 411203656.50 | 411203656.50 | PASS |
| invariant.audit_guard_function_missing | 0 | 0 | PASS |
| invariant.audit_trigger_missing | 0 | 0 | PASS |
| invariant.b2b_deduction_vs_items | 0 | 0 | PASS |
| invariant.cancel_compensation_for_non_cancelled_order | 0 | 0 | PASS |
| invariant.cancel_compensation_not_matching_original | 0 | 0 | PASS |
| invariant.cancel_duplicate_compensation | 0 | 0 | PASS |
| invariant.cancel_reverses_on_non_cancellation_row | 0 | 0 | PASS |
| invariant.cancel_uncompensated_deduction | 0 | 0 | PASS |
| invariant.cancel_with_payment_rows | 0 | 0 | PASS |
| invariant.cancelled_invoice_with_balance | 0 | 0 | PASS |
| invariant.constraints_not_validated | 0 | 0 | PASS |
| invariant.credit_outlet_missing | 0 | 0 | PASS |
| invariant.delivery_per_order_gt_one | 0 | 0 | PASS |
| invariant.effective_payment_without_verification_trail | 0 | 0 | PASS |
| invariant.effective_payments_exceed_invoice_total | 0 | 0 | PASS |
| invariant.fk_orphans.ab_experiment_assignments.ab_experiment_assignments_experiment_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.ab_experiments.ab_experiments_created_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.app_settings.app_settings_updated_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.audit_logs.audit_logs_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.credit_limits.credit_limits_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.data_snapshot_values.data_snapshot_values_metric_definition_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.data_snapshot_values.data_snapshot_values_snapshot_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.data_snapshots.data_snapshots_run_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.deliveries.deliveries_assigned_by_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.deliveries.deliveries_driver_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.deliveries.deliveries_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.delivery_location_pings.delivery_location_pings_delivery_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.delivery_status_histories.delivery_status_histories_actor_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.delivery_status_histories.delivery_status_histories_delivery_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.driver_profiles.driver_profiles_service_territory_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.driver_profiles.driver_profiles_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.invoice_reminders.invoice_reminders_invoice_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.invoices.invoices_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.invoices.invoices_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.order_items.order_items_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.order_items.order_items_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.order_status_history.order_status_history_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.orders.orders_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.orders.orders_pos_buyer_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.orders.orders_promotion_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.orders.orders_sales_channel_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.orders.orders_sales_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.outlets.outlets_default_sales_channel_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.outlets.outlets_territory_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.outlets.outlets_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payment_reversals.payment_reversals_payment_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payment_reversals.payment_reversals_reversed_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payments.payments_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payments.payments_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payments.payments_recorded_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payments.payments_rejected_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.payments.payments_verified_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_buyer_details.pos_buyer_details_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_delivery_details.pos_delivery_details_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_delivery_return_items.pos_delivery_return_items_order_item_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_delivery_return_items.pos_delivery_return_items_pos_delivery_return_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_delivery_returns.pos_delivery_returns_delivery_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_delivery_returns.pos_delivery_returns_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_delivery_returns.pos_delivery_returns_recorded_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_refund_items.pos_refund_items_order_item_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_refund_items.pos_refund_items_pos_refund_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_refund_items.pos_refund_items_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_refunds.pos_refunds_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_refunds.pos_refunds_payment_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_refunds.pos_refunds_refunded_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.pos_seller_outlets.pos_seller_outlets_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.product_price_histories.product_price_histories_changed_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.product_price_histories.product_price_histories_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.products.products_supplier_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.promotions.promotions_created_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.promotions.promotions_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_action_events.recommendation_action_events_actor_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_action_events.recommendation_action_events_recommendation_action_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_actions.recommendation_actions_approved_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_actions.recommendation_actions_created_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_actions.recommendation_actions_executed_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_actions.recommendation_actions_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_actions.recommendation_actions_source_event_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_events.recommendation_events_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.recommendation_events.recommendation_events_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.replenishment_plan_items.replenishment_plan_items_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.replenishment_plan_items.replenishment_plan_items_replenishment_plan_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.replenishment_plans.replenishment_plans_approved_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.replenishment_plans.replenishment_plans_created_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.replenishment_plans.replenishment_plans_supplier_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.revenue_lift_snapshots.revenue_lift_snapshots_experiment_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.role_assignment_audits.role_assignment_audits_actor_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.role_assignment_audits.role_assignment_audits_target_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.role_menu_access.role_menu_access_menu_key_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.sales_targets.sales_targets_created_by_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.sales_targets.sales_targets_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.sales_visits.sales_visits_outlet_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.sales_visits.sales_visits_sales_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.stock_movements.stock_movements_product_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.stock_movements.stock_movements_reverses_movement_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.stock_movements.stock_movements_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.suppliers.suppliers_user_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.telescope_entries_tags.telescope_entries_tags_entry_uuid_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.users.users_territory_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.whatsapp_messages.whatsapp_messages_order_id_foreign | 0 | 0 | PASS |
| invariant.fk_orphans.whatsapp_messages.whatsapp_messages_outlet_id_foreign | 0 | 0 | PASS |
| invariant.invalid_indexes | 0 | 0 | PASS |
| invariant.invoice_balance_not_total_minus_paid | 0 | 0 | PASS |
| invariant.invoice_paid_vs_effective_payments | 0 | 0 | PASS |
| invariant.invoice_status_inconsistent | 0 | 0 | PASS |
| invariant.maker_checker_reverser_is_recorder_or_verifier | 0 | 0 | PASS |
| invariant.maker_checker_verifier_is_recorder | 0 | 0 | PASS |
| invariant.new_order_with_invoice_or_payment | 0 | 0 | PASS |
| invariant.order_paid_vs_effective_payments | 0 | 0 | PASS |
| invariant.pos_order_payment_invoice_cardinality | 0 | 0 | PASS |
| invariant.pos_order_status_not_paid | 0 | 0 | PASS |
| invariant.pos_order_total_vs_items_and_fee | 0 | 0 | PASS |
| invariant.pos_refund_item_exceeds_sold | 0 | 0 | PASS |
| invariant.pos_refund_movement_without_refund | 0 | 0 | PASS |
| invariant.pos_refund_restoration_mismatch | 0 | 0 | PASS |
| invariant.pos_refund_vs_payment | 0 | 0 | PASS |
| invariant.pos_refund_while_delivery_in_progress | 0 | 0 | PASS |
| invariant.pos_refunds_per_order_gt_one | 0 | 0 | PASS |
| invariant.pos_sale_ledger_vs_items | 0 | 0 | PASS |
| invariant.receivable_vs_invoice_balance | 0 | 0 | PASS |
| invariant.reversal_record_for_non_reversed_payment | 0 | 0 | PASS |
| invariant.reversed_payment_without_reversal_record | 0 | 0 | PASS |
| invariant.sequence_behind_max_of_column | 0 | 0 | PASS |
| invariant.stock_balance_vs_ledger_sum | 0 | 0 | PASS |
| invariant.stock_last_balance_after | 0 | 0 | PASS |
| invariant.stock_negative_balance | 0 | 0 | PASS |
| invariant.stock_running_balance | 0 | 0 | PASS |
| invoices.status.cancelled | 20 | 20 | PASS |
| invoices.status.paid | 265 | 265 | PASS |
| invoices.status.partially_paid | 40 | 40 | PASS |
| invoices.status.unpaid | 125 | 125 | PASS |
| orders.status.b2b.Cancelled | 35 | 35 | PASS |
| orders.status.b2b.Confirmed | 60 | 60 | PASS |
| orders.status.b2b.Delivered | 65 | 65 | PASS |
| orders.status.b2b.New | 40 | 40 | PASS |
| orders.status.b2b.Paid | 95 | 95 | PASS |
| orders.status.b2b.Partially Paid | 40 | 40 | PASS |
| orders.status.pos.Paid | 170 | 170 | PASS |
| pay.effective.amount | 236156925.48 | 236156925.48 | PASS |
| pay.effective.amount.b2b | 125396882.98 | 125396882.98 | PASS |
| pay.effective.amount.pos | 110760042.50 | 110760042.50 | PASS |
| pay.effective.count | 320 | 320 | PASS |
| pay.pending.amount | 16233500.50 | 16233500.50 | PASS |
| pay.reversed.amount | 21405010.00 | 21405010.00 | PASS |
| payments.status.completed | 320 | 320 | PASS |
| payments.status.pending_verification | 15 | 15 | PASS |
| payments.status.rejected | 10 | 10 | PASS |
| payments.status.reversed | 20 | 20 | PASS |
| pos.buyer_details | 74 | 74 | PASS |
| pos.deliveries.returns_recorded | 3 | 3 | PASS |
| pos.net_sales.restated | 82960533.00 | 82960533.00 | PASS |
| pos.refunds.amount | 27799509.50 | 27799509.50 | PASS |
| pos.refunds.count | 37 | 37 | PASS |
| pos.refunds.units_restocked | 200 | 200 | PASS |
| pos.refunds.units_sold | 343 | 343 | PASS |
| pos.sales.by_method.bank_transfer.amount | 27459009.50 | 27459009.50 | PASS |
| pos.sales.by_method.bank_transfer.count | 40 | 40 | PASS |
| pos.sales.by_method.cash.amount | 67469026.50 | 67469026.50 | PASS |
| pos.sales.by_method.cash.count | 109 | 109 | PASS |
| pos.sales.by_method.qris.amount | 15832006.50 | 15832006.50 | PASS |
| pos.sales.by_method.qris.count | 21 | 21 | PASS |
| pos.sales.count | 170 | 170 | PASS |
| pos.sales.delivery_fee.total | 255000.00 | 255000.00 | PASS |
| pos.sales.total | 110760042.50 | 110760042.50 | PASS |
| rows.ab_experiment_assignments | 0 | 0 | PASS |
| rows.ab_experiments | 0 | 0 | PASS |
| rows.app_settings | 3 | 3 | PASS |
| rows.audit_logs | 2371 | 2371 | PASS |
| rows.credit_limits | 74 | 74 | PASS |
| rows.data_metric_definitions | 0 | 0 | PASS |
| rows.data_pipeline_runs | 0 | 0 | PASS |
| rows.data_snapshot_values | 0 | 0 | PASS |
| rows.data_snapshots | 0 | 0 | PASS |
| rows.deliveries | 248 | 248 | PASS |
| rows.delivery_location_pings | 0 | 0 | PASS |
| rows.delivery_status_histories | 700 | 700 | PASS |
| rows.driver_profiles | 3 | 3 | PASS |
| rows.forecast_actuals | 0 | 0 | PASS |
| rows.forecast_calibrations | 0 | 0 | PASS |
| rows.invoice_reminders | 0 | 0 | PASS |
| rows.invoice_templates | 1 | 1 | PASS |
| rows.invoices | 450 | 450 | PASS |
| rows.menu_definitions | 32 | 32 | PASS |
| rows.migrations | 80 | 80 | PASS |
| rows.operational_events | 0 | 0 | PASS |
| rows.order_items | 1258 | 1258 | PASS |
| rows.order_status_history | 1210 | 1210 | PASS |
| rows.orders | 505 | 505 | PASS |
| rows.outlets | 123 | 123 | PASS |
| rows.password_reset_tokens | 0 | 0 | PASS |
| rows.payment_methods | 6 | 6 | PASS |
| rows.payment_reversals | 20 | 20 | PASS |
| rows.payments | 365 | 365 | PASS |
| rows.pos_buyer_details | 74 | 74 | PASS |
| rows.pos_delivery_details | 17 | 17 | PASS |
| rows.pos_delivery_return_items | 9 | 9 | PASS |
| rows.pos_delivery_returns | 3 | 3 | PASS |
| rows.pos_refund_items | 103 | 103 | PASS |
| rows.pos_refunds | 37 | 37 | PASS |
| rows.pos_seller_outlets | 1 | 1 | PASS |
| rows.product_price_histories | 0 | 0 | PASS |
| rows.products | 320 | 320 | PASS |
| rows.promotions | 0 | 0 | PASS |
| rows.recommendation_action_events | 0 | 0 | PASS |
| rows.recommendation_actions | 0 | 0 | PASS |
| rows.recommendation_events | 0 | 0 | PASS |
| rows.replenishment_plan_items | 0 | 0 | PASS |
| rows.replenishment_plans | 0 | 0 | PASS |
| rows.revenue_lift_snapshots | 0 | 0 | PASS |
| rows.role_assignment_audits | 0 | 0 | PASS |
| rows.role_menu_access | 106 | 106 | PASS |
| rows.sales_channels | 6 | 6 | PASS |
| rows.sales_targets | 0 | 0 | PASS |
| rows.sales_visits | 0 | 0 | PASS |
| rows.sessions | 0 | 0 | PASS |
| rows.stock_movements | 1820 | 1820 | PASS |
| rows.suppliers | 2 | 2 | PASS |
| rows.telescope_entries | 0 | 0 | PASS |
| rows.telescope_entries_tags | 0 | 0 | PASS |
| rows.telescope_monitoring | 0 | 0 | PASS |
| rows.territories | 3 | 3 | PASS |
| rows.users | 125 | 125 | PASS |
| rows.whatsapp_messages | 0 | 0 | PASS |
| schema.constraints.total | 202 | 202 | PASS |
| schema.foreign_keys | 86 | 86 | PASS |
| schema.indexes | 182 | 182 | PASS |
| schema.sequences | 52 | 52 | PASS |
| schema.tables | 59 | 59 | PASS |
| schema.triggers.user_defined | audit_logs.audit_logs_guard_trigger,data_snapshot_values.data_snapshot_values_published_immutable_delete,data_snapshot_values.data_snapshot_values_published_immutable_insert,data_snapshot_values.data_snapshot_values_published_immutable_update,data_snapshots.data_snapshots_published_immutable_delete,data_snapshots.data_snapshots_published_immutable_update | audit_logs.audit_logs_guard_trigger,data_snapshot_values.data_snapshot_values_published_immutable_delete,data_snapshot_values.data_snapshot_values_published_immutable_insert,data_snapshot_values.data_snapshot_values_published_immutable_update,data_snapshots.data_snapshots_published_immutable_delete,data_snapshots.data_snapshots_published_immutable_update | PASS |
| seq.ab_experiment_assignments_id_seq.last_value | null | null | PASS |
| seq.ab_experiments_id_seq.last_value | null | null | PASS |
| seq.audit_logs_id_seq.last_value | 2371 | 2371 | PASS |
| seq.credit_limits_id_seq.last_value | 74 | 74 | PASS |
| seq.data_metric_definitions_id_seq.last_value | null | null | PASS |
| seq.data_pipeline_runs_id_seq.last_value | null | null | PASS |
| seq.data_snapshot_values_id_seq.last_value | null | null | PASS |
| seq.data_snapshots_id_seq.last_value | null | null | PASS |
| seq.deliveries_id_seq.last_value | 248 | 248 | PASS |
| seq.delivery_location_pings_id_seq.last_value | null | null | PASS |
| seq.delivery_status_histories_id_seq.last_value | 700 | 700 | PASS |
| seq.driver_profiles_id_seq.last_value | 3 | 3 | PASS |
| seq.forecast_actuals_id_seq.last_value | null | null | PASS |
| seq.forecast_calibrations_id_seq.last_value | null | null | PASS |
| seq.invoice_reminders_id_seq.last_value | null | null | PASS |
| seq.invoice_templates_id_seq.last_value | 1 | 1 | PASS |
| seq.invoices_id_seq.last_value | 450 | 450 | PASS |
| seq.migrations_id_seq.last_value | 80 | 80 | PASS |
| seq.operational_events_id_seq.last_value | null | null | PASS |
| seq.order_items_id_seq.last_value | 1258 | 1258 | PASS |
| seq.order_status_history_id_seq.last_value | 1210 | 1210 | PASS |
| seq.orders_id_seq.last_value | 505 | 505 | PASS |
| seq.outlets_id_seq.last_value | 123 | 123 | PASS |
| seq.payment_methods_id_seq.last_value | 6 | 6 | PASS |
| seq.payment_reversals_id_seq.last_value | 20 | 20 | PASS |
| seq.payments_id_seq.last_value | 365 | 365 | PASS |
| seq.pos_buyer_details_id_seq.last_value | 74 | 74 | PASS |
| seq.pos_delivery_details_id_seq.last_value | 17 | 17 | PASS |
| seq.pos_delivery_return_items_id_seq.last_value | 9 | 9 | PASS |
| seq.pos_delivery_returns_id_seq.last_value | 3 | 3 | PASS |
| seq.pos_refund_items_id_seq.last_value | 103 | 103 | PASS |
| seq.pos_refunds_id_seq.last_value | 37 | 37 | PASS |
| seq.pos_seller_outlets_id_seq.last_value | 1 | 1 | PASS |
| seq.product_price_histories_id_seq.last_value | null | null | PASS |
| seq.products_id_seq.last_value | 320 | 320 | PASS |
| seq.promotions_id_seq.last_value | null | null | PASS |
| seq.recommendation_action_events_id_seq.last_value | null | null | PASS |
| seq.recommendation_actions_id_seq.last_value | null | null | PASS |
| seq.recommendation_events_id_seq.last_value | null | null | PASS |
| seq.replenishment_plan_items_id_seq.last_value | null | null | PASS |
| seq.replenishment_plans_id_seq.last_value | null | null | PASS |
| seq.revenue_lift_snapshots_id_seq.last_value | null | null | PASS |
| seq.role_assignment_audits_id_seq.last_value | null | null | PASS |
| seq.sales_channels_id_seq.last_value | 6 | 6 | PASS |
| seq.sales_targets_id_seq.last_value | null | null | PASS |
| seq.sales_visits_id_seq.last_value | null | null | PASS |
| seq.stock_movements_id_seq.last_value | 1820 | 1820 | PASS |
| seq.suppliers_id_seq.last_value | 2 | 2 | PASS |
| seq.telescope_entries_sequence_seq.last_value | null | null | PASS |
| seq.territories_id_seq.last_value | 3 | 3 | PASS |
| seq.users_id_seq.last_value | 125 | 125 | PASS |
| seq.whatsapp_messages_id_seq.last_value | null | null | PASS |
| stock.movement.adjustment.rows | 178 | 178 | PASS |
| stock.movement.adjustment.units | 269470 | 269470 | PASS |
| stock.movement.order_cancellation.rows | 92 | 92 | PASS |
| stock.movement.order_cancellation.units | 610 | 610 | PASS |
| stock.movement.order_deduction.rows | 835 | 835 | PASS |
| stock.movement.order_deduction.units | -5628 | -5628 | PASS |
| stock.movement.pos_refund.rows | 60 | 60 | PASS |
| stock.movement.pos_refund.units | 200 | 200 | PASS |
| stock.movement.pos_sale.rows | 423 | 423 | PASS |
| stock.movement.pos_sale.units | -1411 | -1411 | PASS |
| stock.movement.stock_in.rows | 196 | 196 | PASS |
| stock.movement.stock_in.units | 359423 | 359423 | PASS |
| stock.movement.stock_out.rows | 36 | 36 | PASS |
| stock.movement.stock_out.units | -483 | -483 | PASS |
| stock.total_units | 622181 | 622181 | PASS |
| users.role.admin | 2 | 2 | PASS |
| users.role.driver | 3 | 3 | PASS |
| users.role.finance | 2 | 2 | PASS |
| users.role.outlet | 112 | 112 | PASS |
| users.role.platform_owner | 1 | 1 | PASS |
| users.role.sales | 3 | 3 | PASS |
| users.role.supplier | 2 | 2 | PASS |

## Smoke tests on the restored database

`php -S` on a free 127.0.0.1 port serves the application against the restored database only (OPcache on, POS writes enabled for this server only). 41 checks, **41 passed, 0 failed**. Each check also verifies the outcome independently with SQL.

Read: health; `/auth/me` with RBAC map; admin order list total and order detail with items and history; invoice list and detail (paid amount matches the database); inventory total; stock movement total; payments total; deliveries; POS transactions total; audit log total; outlet-scoped order list; credit limit and outstanding match SQL.

Write: B2B order create, replay of the same idempotency key (no second deduction), approve (one unpaid invoice), assign driver, driver delivers, finance cash payment (order Paid, invoice paid), owner reversal (receivable restored, a reversed payment cannot be verified again), B2B cancel (stock restored, one compensation row linked by `reverses_movement_id`, second cancel refused with 409); POS checkout, replay (idempotent), full refund with restock (one `pos_refund` ledger row, original order unchanged), second refund refused (409); new rows receive ids beyond the restored maximums (sequences continue); stock ledger still reconciles; audit rows written through the normal path. All invariants still held afterwards (3 orders, 5 stock movements and 17 audit rows were added by the smoke writes).

## Application defects found

None. No application defect was observed in this run or in the earlier small-scale validation runs of the drill. (Two non-defects that affected the drill scripts only: `pg_dump` 16.15 emits a random `\restrict` token line, and PostgreSQL deparses a few enum-style CHECK constraints and one partial-index predicate differently after a restore. Both are normalized in the schema comparison, openly.)

## What this does and does not establish

Establishes: a logical backup of a database with realistic business history (B2B and POS orders in every lifecycle state, ledger, payments, reversals, credit, deliveries including failures, audit) restores into a new database with identical content, intact constraints, sequences and the audit immutability trigger, and the application serves and safely writes to it.

Does not establish:

- An RTO. The 3.6 s restore path on tmpfs with 10 thousand rows is a lower bound for mechanics, not a recovery time. The BD-09 proposal (RTO 4 h) remains unapproved and unmeasured on production data.
- An RPO. No RPO is claimed. Nightly logical dumps imply up to a day of loss; shorter needs WAL archiving, which was not tested.
- Production-volume behavior, production hardware, off-host transfer time, concurrent-write backup behavior, or restore of `api_storage`, Redis and `.env`.
- That a scheduled, monitored production backup exists. It does not (see the open gaps in `docs/operations/BACKUP_DR_RUNBOOK.md`).

## How to re-run

Preconditions: the disposable PostgreSQL container `ddp-pgtest` is running (127.0.0.1, tmpfs, no mounts, not port 5432), PHP and Composer dependencies are installed in `apps/api`, and the connection variables are exported in the shell (`DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD`; never commit or print them). The script refuses to run against anything else (compose-stack containers, mounted volumes, non-loopback hosts, an existing target database name).

```bash
# from the repository root, with DB_HOST/DB_PORT/DB_USERNAME/DB_PASSWORD exported
DRILL_OUT_DIR=/path/to/out bash scripts/pg-business-restore-drill.sh
```

Optional environment: `DRILL_SCALE` (default 1.0; use 0.08 for a quick check), `DRILL_WORKERS` (default 4), `DRILL_SKIP_IDEMPOTENCY=1`, `PGTEST_CONTAINER` (default `ddp-pgtest`), `DRILL_OUT_DIR` (keeps `figures.*.txt`, `figures.diff`, `schema.diff`, `seed-summary.json`, `smoke.log`). Exit code 0 means every check passed; non-zero means a mismatch or an unsafe environment. Both databases are dropped on exit, also on failure. Expect about 5 minutes at full scale (about 3 minutes of it seeding).

Files: `scripts/pg-business-restore-drill.sh` (orchestration), `scripts/drill/seed-business-data.php` (seed, documented in its header, deterministic and idempotent, `--rerun`), `scripts/drill/reconcile.sql` (plain-SQL figures, comparable between any two databases), `scripts/drill/smoke-restored.php` (read and write smoke test, refuses any database not named `ddp_bizdrill_restore_<hex>`).
