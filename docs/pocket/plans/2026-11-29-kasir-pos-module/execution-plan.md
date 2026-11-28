# EXECUTION PLAN — Kasir / POS Module

**Date:** 2026-11-29  
**Spec:** docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md  
**Status:** draft  
**Total tasks:** 27

---

## Execution Overview

### Recommended Order
```
T1 → T2 → T3,T4 (parallel) → T5,T6,T7,T8,T9,T10,T11,T12 (parallel, subject to file serialization) → T13 → T14 → T15,T16,T17,T18 (parallel) → T19 → T20 → T21,T22,T23 (parallel) → T24 → T25 → T26 → T27
```

### Parallelizable Groups
| Group | Tasks | Unblocked After |
|-------|-------|-----------------|
| A | T3, T4 | T2 |
| B | T5–T12 | T3,T4 (serialize shared files) |
| C | T8, T9 | T7 |
| D | T11–T13 | T10 |
| E | T15–T18 | T14 |
| F | T21–T23 | T20 |

### Constraints Reminder
**Architecture:** Option A dedicated POS orchestration only. Existing B2B creation, `PaymentService` Delivered/Partially Paid gate, credit semantics, and endpoint response contracts remain unchanged. Checkout creates canonical Order (`source=pos`, `Paid`), OrderItems, paid Invoice, Payment, POS metadata, stock decrement, audit and hold consumption atomically. Refund is immutable and leaves original Payment untouched. DB operations require stable product lock order, server prices, integer minor units, idempotency and PostgreSQL concurrency evidence. Migrations must work on PostgreSQL and SQLite.
**Out-of-scope:** new payment gateway, offline queue, per-outlet stock, partial refund, tax, item discounts, manual pricing, customer entity, direct ESC/POS/service/hardware, and changing Docker/compose.
**Assumptions at risk (surface at approval):** use an explicit POS outlet flag/config and no phone/territory; keep POS out of outlet score/credit/forecast/recommendation/geography/segmentation/WhatsApp but include its physical demand in stock planning; invoice metrics exclude POS from collection/overdue/outstanding and include it in sales/payments; source-split dashboard additions preserve old keys; add Refunded/refunded statuses and restate original period; generic B2B lists exclude POS while invoice show/PDF can authorize `kasir:read`; retain globally unique idempotency through namespaced hashes and raw POS key metadata; merge duplicate order item lines. Camera package/device compatibility, Laravel 11 docs/runtime parity, pipeline production registration, and PostgreSQL runtime availability are unverified.
**Sequencing:** Dependency order shown is recommended; Pocket enforces actual parallelism and sequencing. Files shared across tasks (especially `routes/api.php`, `AnalyticsService.php`, `RbacMatrixSeeder.php`, `Sidebar.tsx`, `dummy/rbac.ts`) must be serialized; do not parallelize two tasks that edit the same file.

### File Structure Map
```
Foundation/source/technical outlet/kill switch (spec S4, S6, S8, S10)
  Create: apps/api/database/migrations/*_add_pos_source_and_outlet_configuration.php (T1)
  Create: apps/api/config/pos.php (T1)
  Modify: apps/api/app/Models/Order.php, apps/api/app/Models/Outlet.php (T1)
  Test: apps/api/tests/Feature/PosFoundationTest.php (T1)
RBAC (S10)
  Modify: apps/api/app/Models/MenuDefinition.php, apps/api/database/seeders/RbacMatrixSeeder.php, apps/web/src/dummy/rbac.ts, apps/web/src/components/Sidebar.tsx (T2)
  Test: apps/api/tests/Feature/RbacPosCatalogTest.php, apps/web/src/dummy/rbac.test.ts, apps/web/src/components/Sidebar.test.tsx (T2)
B2B source isolation (S10)
  Modify: apps/api/app/Http/Controllers/OrderController.php, apps/api/app/Services/{InvoiceBackfillService,PaymentService,InvoiceService}.php, apps/api/app/Http/Requests/StorePaymentRequest.php, apps/api/app/Http/Controllers/{DeliveryController,WhatsAppController}.php, apps/api/app/Services/{RecommendationActionService,InvoiceReminderCandidateSelector}.php (T3)
  Test: apps/api/tests/Feature/PosB2bIsolationTest.php (T3)
Technical outlet rule (S6,S10)
  Modify: apps/api/app/Models/Outlet.php, apps/api/app/Http/Controllers/{AdminOutletController,SalesOutletController,AIController,CreditLimitController,TerritoryController,MeasurementController,MarketplaceController}.php, apps/api/app/Http/Requests/{StoreSalesOrderRequest,StoreRecommendationActionRequest}.php (T4)
  Test: apps/api/tests/Feature/PosTechnicalOutletTest.php (T4)
Reporting (S9)
  Modify and test individually: apps/api/app/Services/{AnalyticsService,InvoiceMetricsService,GeographicAnalyticsService,RecommendationService,SegmentationService,OutletScoringService,SalesPerformanceService,CreditLimitService,ForecastService,StockPlanningService,InvoiceReminderCandidateSelector,WhatsAppOutboundService}.php and related consumers (T5-T10)
  Test: apps/api/tests/Feature/PosReporting{Dashboard,InvoiceMetrics,Geo,Recommendations,Segmentation,Scoring,Sales,Credit,Forecast,Stock,Async}.php (T5-T10)
POS API/data (S1-S8,S13)
  Create: apps/api/app/Models/{PosSale,PosHold,PosRefund,PosAuditEvent}.php, apps/api/app/Services/{PosLookupService,PosHoldService,PosCheckoutService,PosRefundService,PosReceiptService}.php, apps/api/app/Http/Controllers/PosController.php, apps/api/app/Http/Requests/Pos*.php, apps/api/database/migrations/*_create_pos_tables_and_barcode.php (T11-T19)
  Modify: apps/api/routes/api.php (T12,T14,T19 serialized), apps/api/app/Services/InvoiceService.php, apps/api/app/Http/Controllers/InvoiceController.php (T18)
  Test: apps/api/tests/Feature/Pos{BarcodeLookup,Hold,Checkout,Payment,Buyer,InvoiceReceipt,Refund}.php (T11-T19)
Frontend (S1-S7,S11-S13)
  Create: apps/web/src/app/kasir/**, apps/web/src/app/kasir/api.ts, apps/web/src/app/kasir/posStore.ts, apps/web/src/app/kasir/receipt-print.css (T20-T25)
  Modify: apps/web/src/components/Sidebar.tsx, apps/web/src/dummy/rbac.ts, apps/web/src/dummy/mutations.ts (T2,T20 serialized)
  Test: apps/web/src/app/kasir/**/*.test.tsx, *.test.ts (T20-T25)
Verification/cutover (S4,S8,S10,S12)
  Create: apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php, apps/api/tests/Feature/PosCutoverTest.php, docs/printer-integration.md (T26-T27)
```

---

## Pocket Packets

---

### Task 1: Define additive POS foundation and server kill switch [prereq]

## OBJECTIVE
1. RED: `POS schema foundations and write kill switch` — Test file `apps/api/tests/Feature/PosFoundationTest.php`; Level integration; Given preexisting B2B rows, When migrations run on SQLite and PostgreSQL, Then old rows default to source b2b and source/outlet configuration fields exist without changing B2B semantics. Exercise migrate/rollback-safe additive schema using Laravel migrations. Test doubles: none. Expected RED: schema has no source or technical POS distinction. Run: `cd apps/api && php artisan test --filter PosFoundationTest`.
2. RED: `POS writes disabled until explicit cutover` — same test file; Level integration; Given POS writes default disabled, When a POS write is attempted, Then 503 and no writes. Exercise config-backed middleware/service boundary; doubles: none. Expected RED: no POS kill switch. Run: `cd apps/api && php artisan test --filter PosFoundationTest`.
3. Implement SQLite/PostgreSQL-compatible additive migration and explicit named outlet scope/technical flag or config, safe protected outlet provisioning contract, and default-off `config/pos.php` write gate; verify both migrations in test environment, refactor green, commit.

## REFERENCES LOADED
Spec S4,S6,S10, rollback plan; `apps/api/database/migrations/2024_01_04_000000_create_orders_table.php`; `apps/api/app/Models/{Order,Outlet}.php`; `apps/api/app/Services/InvoiceService.php`; `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`; Laravel 11.x transaction docs via Context7 (documentation only, runtime behavior unverified).

## WHY THIS APPROACH
Complexity: deep. Justification: shared schema contract and rollout safety precede all POS code.

## SANDWICH CONTEXT
[CRITICAL: Existing B2B records and contracts must remain unchanged; POS writes are rejected by default.]
You are implementing the POS foundation for the approved spec.
Files in scope: migrations, config/pos.php, Order/Outlet models, foundation test.
Available after: none (prereq).
Architecture rule: additive PostgreSQL/SQLite-compatible schema, no global outlet scope, no schema rollback after POS records exist.
[RESTATE: Existing B2B records and contracts must remain unchanged; POS writes are rejected by default.]

## DELIVERABLE
Given existing orders, When migration runs, Then their source is b2b. Given kill switch off, When POS write is attempted, Then 503 and no mutation.

## QUALITY BAR
Must-have: safe idempotent configuration; named scope; write-off default; tests both SQLite/PostgreSQL migration behavior.
Must-not-have: B2B lifecycle mutation, Docker changes, POS record destruction rollback.
Open question risks: flag/config implementation and technical outlet provisioning are planning assumptions; report NEEDS_CONTEXT if user-facing behavior changes.
Rollback note: disable menu and server writes; keep historical POS data.
Red flags: generic/global scope; existing-row source ambiguity.

## STOP CONDITIONS
Done when migration/source and kill-switch tests pass. Uncertain when no safe seller outlet can be configured. Escalate on any B2B schema/contract break.

---

### Task 2: Synchronize Kasir RBAC catalog and navigation [depends: T1]

## OBJECTIVE
1. RED: `POS RBAC matrix mirrors canonical catalog and defaults` — Test file `apps/api/tests/Feature/RbacPosCatalogTest.php`; Level integration; Given five new keys, When seeder/matrix is evaluated, Then admin/owner have intended edit, finance read history only, others none, with old keys unchanged and count assertions reconciled. Exercise seeder + RBAC endpoint. Doubles: none. Expected RED: no POS keys and current count assertions stale. Run: `cd apps/api && php artisan test --filter RbacPosCatalogTest`.
2. RED: `Dummy RBAC list and sidebar match POS permissions` — Test file `apps/web/src/dummy/rbac.test.ts`; Level unit; Given roles and menu keys, When FE matrix/sidebar renders, Then 25 existing keys plus POS five keys align and only allowed users see four Kasir submenus. Exercise pure RBAC and Sidebar. Doubles: auth store only. Expected RED: FE menu lacks invoice_template and POS keys. Run: `cd apps/web && npx jest src/dummy/rbac.test.ts src/components/Sidebar.test.tsx --runInBand`.
3. Update MenuDefinition, RbacMatrixSeeder, count/parity tests, FE MENU_KEYS, dummy permissions, Sidebar; five keys are `kasir`, `kasir_discount`, `kasir_verify`, `kasir_refund`, `kasir_settings`. Admin/owner edit all; finance read base only. Verify green and commit.

## REFERENCES LOADED
Spec S10; `apps/api/app/Models/MenuDefinition.php`; `apps/api/database/seeders/RbacMatrixSeeder.php`; `apps/api/tests/Feature/RbacAiActionsCatalogTest.php`; `apps/web/src/dummy/rbac.ts`, `apps/web/src/dummy/rbac.test.ts`; `apps/web/src/components/Sidebar.tsx`, `Sidebar.test.tsx`.

## WHY THIS APPROACH
Complexity: standard. Justification: backend/FE catalog and existing parity assertions must remain synchronized.

## SANDWICH CONTEXT
[CRITICAL: API authorization is authoritative; frontend visibility never grants access.]
You are implementing Kasir RBAC for the approved spec.
Files in scope: named catalog/seeder/tests and dummy RBAC/Sidebar files.
Available after: T1.
Architecture rule: preserve existing access levels and no role enum changes.
[RESTATE: API authorization is authoritative; frontend visibility never grants access.]

## DELIVERABLE
Given finance, When accessing Kasir, Then history only. Given unprivileged role, Then no menu/API access.

## QUALITY BAR
Must-have: five keys, exact defaults, reconcile 24/25 comments/tests and non-none matrix count 89.
Must-not-have: new role, UI-only authorization.
Open question risks: none beyond approval assumptions in overview.
Rollback note: hide menu and deny writes server-side.

## STOP CONDITIONS
Done when API/FE parity and Sidebar tests pass. Escalate if existing access changes.

---

### Task 3: Guard B2B Order, invoice, payment, delivery and async mutation paths [depends: T2] [test-risk]

## OBJECTIVE
1. RED: `B2B routes reject POS source without locking/mutating seller outlet` — Test file `apps/api/tests/Feature/PosB2bIsolationTest.php`; Level integration; Given source=pos order, When confirm/cancel/approve, delivery, payment, WhatsApp, or POS invoice backfill/reminder path is invoked, Then B2B mutation is rejected or async consumer skips it before outlet locking or invoice synchronization. Exercise public HTTP routes and service commands. Doubles: external WhatsApp transport only. Expected RED: existing B2B flows accept source-unaware order. Run: `cd apps/api && php artisan test --filter PosB2bIsolationTest`.
2. Implement early source guards in `OrderController` show/approve/cancel/list, `InvoiceBackfillService::backfill` before `synchronizeAmounts`, `PaymentService::record` and `lockOrderForPayment`, `StorePaymentRequest`, `InvoiceService::cancelOrder`, `DeliveryController::store/updateStatus`, `WhatsAppController::notify`, `RecommendationActionService::executeDraftOrder`, and `InvoiceReminderCandidateSelector`; generic B2B order lists default to source=b2b. Preserve POS show access through kasir history. Verify routes and async consumers and commit.

## REFERENCES LOADED
Spec S10; preflight source-isolation audit; `apps/api/app/Http/Controllers/{OrderController,DeliveryController,WhatsAppController}.php`; `apps/api/app/Services/{PaymentService,InvoiceService,InvoiceBackfillService,RecommendationActionService,InvoiceReminderCandidateSelector}.php`; `apps/api/app/Http/Requests/StorePaymentRequest.php`; `apps/api/routes/api.php`.

## WHY THIS APPROACH
Complexity: deep. Justification: broad stateful B2B boundary, with silent invoice-backfill rewrite as highest-risk defect.

## SANDWICH CONTEXT
[CRITICAL: POS orders never enter or mutate through B2B lifecycle services.]
You are implementing source isolation for the approved spec.
Files in scope: specified B2B controllers, services, request, and feature test.
Available after: T2.
Architecture rule: reject POS before lock/write; retain generic B2B contracts.
[RESTATE: POS orders never enter or mutate through B2B lifecycle services.]

## DELIVERABLE
Given POS order, When B2B approval/payment/delivery/cancel or backfill is invoked, Then rejected/skipped with original POS ledger unchanged.

## QUALITY BAR
Must-have: regression tests for all listed boundaries, idempotent callbacks skip POS safely.
Must-not-have: weakening PaymentService Delivered gate or invoice B2B lifecycle.
Open question risks: async registration/callback production caller unverified; consumer filtering is still required for future registration.
Rollback note: server gate can reject writes without removing history.

## STOP CONDITIONS
Done when all source boundaries have a failing-before/passing-after regression. Escalate if route authorization requires changing legacy contracts.

---

### Task 4: Protect the technical seller outlet across selectors, deletion and outlet logic [depends: T2] [test-risk]

## OBJECTIVE
1. RED: `Technical outlet is not a buyer or ordinary outlet` — Test file `apps/api/tests/Feature/PosTechnicalOutletTest.php`; Level integration; Given technical seller outlet, When listed, assigned, used for credit/recommendation/measurement/marketplace or deleted, Then it is excluded/rejected and cannot cascade-delete POS rows; ordinary active outlets remain selectable. Exercise relevant API and model deletion path. Doubles: none. Expected RED: selectors are unfiltered and FK cascades can delete. Run: `cd apps/api && php artisan test --filter PosTechnicalOutletTest`.
2. Add explicit named scope/shared nontechnical-outlet validation rule (no global scope); hide in AdminOutlet/SalesOutlet/AI selectors, StoreSalesOrderRequest, CreditLimitController, StoreRecommendationActionRequest, territory assignment, measurement, marketplace/public listing; protect model deletion and FK restrict behavior with SQLite/Postgres parity. Verify, commit.

## REFERENCES LOADED
Spec S6,S10; `apps/api/app/Models/Outlet.php`; preflight consumer audit; `apps/api/app/Http/Controllers/{AdminOutletController,SalesOutletController,AIController,CreditLimitController,TerritoryController,MeasurementController,MarketplaceController}.php`; `apps/api/app/Http/Requests/{StoreSalesOrderRequest,StoreRecommendationActionRequest}.php`; outlet FK migrations.

## WHY THIS APPROACH
Complexity: deep. Justification: outlet semantics are spread across selectors, writes and cascade constraints.

## SANDWICH CONTEXT
[CRITICAL: POS seller outlet is infrastructure, not a buyer or analytics/credit entity.]
You are implementing technical outlet protection.
Files in scope: named outlet model/migration/controllers/requests and tests.
Available after: T2.
Architecture rule: named scope/rule only; no global scope that breaks validation or POS access.
[RESTATE: POS seller outlet is infrastructure, not a buyer or analytics/credit entity.]

## DELIVERABLE
Given technical outlet, When any buyer/selector/assignment path uses it, Then absent or rejected. When deletion is attempted, Then blocked while POS history exists.

## QUALITY BAR
Must-have: SQLite/PostgreSQL delete guard parity; exclude from marketplace/public and territories; no territory or phone.
Must-not-have: hide real outlets or use buyer outlet as orders.outlet_id.
Open question risks: technical outlet identity flag/config is an assumption; report if existing outlet model cannot safely represent.
Rollback note: preserve seller outlet and all history.

## STOP CONDITIONS
Done when selector, validation, assignment and deletion tests pass. Escalate on unsafe cascade semantics.

---

### Task 5: Isolate POS in dashboard aggregates and add additive source split [depends: T3,T4] [test-risk]

## OBJECTIVE
1. RED: `POS contributes once to total, payment and source split but never receivable` — Test file `apps/api/tests/Feature/PosReportingDashboardTest.php`; Level integration; Given one POS Paid order/payment and no B2B orders, When dashboard is queried, Then sales/payments count once, outstanding is zero, source totals split POS/B2B without removing existing response keys. Exercise dashboard endpoint + AnalyticsService queries. Doubles: none. Expected RED: no source split and source filters are absent. Run: `cd apps/api && php artisan test --filter PosReportingDashboardTest`.
2. RED: `Refund restates original month` — same test; Level integration; Given November POS sale and December full refund, When November and December are queried, Then original sales/payment contribution disappears from November and December has no negative sale. Exercise dashboard aggregates and immutable refund record. Doubles: none. Expected RED: no refund projection. Run: `cd apps/api && php artisan test --filter PosReportingDashboardTest`.
3. Implement explicit source and refunded-status filters in AnalyticsService order/payment/outlet queries and source split additively. Add `Refunded` to excluded statuses; do not mutate Payment. Verify and commit.

## REFERENCES LOADED
Spec S9,D5,D8; preflight AnalyticsService query audit; `apps/api/app/Services/AnalyticsService.php`; `apps/api/tests/Feature/AnalyticsTest.php`; `apps/api/app/Models/Order.php`.

## WHY THIS APPROACH
Complexity: deep. Justification: financial aggregates and historical period restatement interact with source and status semantics.

## SANDWICH CONTEXT
[CRITICAL: POS counted once; a refund reverses original-period contribution and never mutates original Payment.]
You are implementing dashboard source isolation.
Files in scope: AnalyticsService and dashboard integration test.
Available after: T3,T4.
Architecture rule: preserve existing response keys, add source split; no refund-period negative accounting.
[RESTATE: POS counted once; a refund reverses original-period contribution and never mutates original Payment.]

## DELIVERABLE
Given completed POS sale/refund, When dashboard periods are queried, Then D5/D8 totals hold.

## QUALITY BAR
Must-have: orders, payments, outlet performance source filters; refunded-order exclusion; November/December regression.
Must-not-have: count POS receivable or mutate original payment.
Open question risks: status projection is a labeled assumption for approval.
Rollback note: feature gate blocks writes; read records retained.

## STOP CONDITIONS
Done when both source split and cross-period tests pass. Escalate if aggregate contracts cannot be extended additively.

---

### Task 6: Exclude POS invoices from receivables and collection metrics [depends: T3] [test-risk]

## OBJECTIVE
1. RED: `POS invoice never counts as outstanding overdue or collection time` — Test file `apps/api/tests/Feature/PosReportingInvoiceMetricsTest.php`; Level integration; Given paid POS invoice and ordinary B2B unpaid/paid invoices, When metrics requested, Then POS excluded from collection time, overdue, outstanding; sale/payment contribution is counted only in the agreed source-separated totals. Exercise FinanceMetrics endpoint/service. Doubles: none. Expected RED: invoice metrics aggregate all invoices indiscriminately. Run: `cd apps/api && php artisan test --filter PosReportingInvoiceMetricsTest`.
2. Implement source-aware InvoiceMetricsService filtering and add `refunded` status handling. Verify existing finance metrics contract and commit.

## REFERENCES LOADED
Spec S9; `apps/api/app/Services/InvoiceMetricsService.php`; `apps/api/app/Http/Controllers/FinanceMetricsController.php`; existing InvoiceMetrics tests. `Invoice::statuses()` has explicit status list. No DB constraint on order/invoice statuses was found; DB check constraints inspected apply to users role and invoice-template singleton, not order/invoice/payment statuses.

## WHY THIS APPROACH
Complexity: standard. Justification: independent finance-aggregate contract.

## SANDWICH CONTEXT
[CRITICAL: a POS paid invoice must not be interpreted as B2B receivable.]
You are isolating invoice metrics.
Files in scope: InvoiceMetricsService, Invoice status list/model if needed, focused tests.
Available after: T3.
Architecture rule: source filter explicitly; no generic B2B contract regression.
[RESTATE: a POS paid invoice must not be interpreted as B2B receivable.]

## DELIVERABLE
Given POS paid/refunded invoices, When finance metrics load, Then outstanding and overdue ignore them.

## QUALITY BAR
Must-have: outstanding, overdue, collection-time and status-count semantics tested.
Must-not-have: POS receivable or payment duplication.
Open question risks: source-split details remain assumption at approval.
Rollback note: retain invoices and payments.

## STOP CONDITIONS
Done when focused and existing invoice metric tests pass.

---

### Task 7: Filter geographic and outlet-scoring analytics from POS [depends: T4] [test-risk]

## OBJECTIVE
1. RED: `Technical seller and POS buyer are absent from geographic and scoring metrics` — Test file `apps/api/tests/Feature/PosReportingGeographyTest.php`; Level integration; Given POS sale using technical seller plus selected buyer outlet, When geographic stage and outlet score run, Then neither seller nor buyer's POS volume contaminates outlet metrics. Exercise service callbacks and public report output. Doubles: none. Expected RED: queries include source/technical outlet. Run: `cd apps/api && php artisan test --filter PosReportingGeographyTest`.
2. Add explicit source and technical-outlet exclusions in GeographicAnalyticsService and OutletScoringService; preserve stock demand for separate T11. Verify callback/service and commit.

## REFERENCES LOADED
Spec S6,S9; `apps/api/app/Services/{GeographicAnalyticsService,OutletScoringService}.php`; `DataPipelineService`; tests GeographicAnalyticsTest/OutletScoringTest. No production registerStage caller found; only test setup callbacks were found.

## WHY THIS APPROACH
Complexity: standard. Justification: separate operational analytics modules share outlet projection risk.

## SANDWICH CONTEXT
[CRITICAL: POS is not outlet performance or geographic buyer demand.]
You are filtering POS from geography and scoring.
Files in scope: two services and focused feature tests.
Available after: T4.
Architecture rule: explicit filters, not global scopes.
[RESTATE: POS is not outlet performance or geographic buyer demand.]

## DELIVERABLE
Given POS sale under technical seller/buyer metadata, When geography/scoring run, Then POS contributes to neither outlet.

## QUALITY BAR
Must-have: callback output and direct report test; future pipeline registration remains safe.
Must-not-have: remove POS stock demand.
Open question risks: production pipeline registration unverified; filter even if not currently registered.
Rollback note: filters can be reverted without deleting history.

## STOP CONDITIONS
Done when service outputs exclude both outlets and ordinary B2B fixtures remain.

---

### Task 8: Exclude POS from sales-performance and outlet segmentation [depends: T4] [test-risk]

## OBJECTIVE
1. RED: `POS not attributed to sales staff or outlet segment` — Test file `apps/api/tests/Feature/PosReportingSalesSegmentationTest.php`; Level integration; Given POS orders and B2B comparison fixtures, When sales performance and segmentation run, Then POS and its technical outlet/buyer do not affect commission, sales targets or segments. Exercise service/report boundary. Doubles: none. Expected RED: eligible order lists include all sources. Run: `cd apps/api && php artisan test --filter PosReportingSalesSegmentationTest`.
2. Add explicit source/technical outlet filters to SalesPerformanceService and SegmentationService; verify ordinary B2B totals unchanged and commit.

## REFERENCES LOADED
Spec S6,S9; `apps/api/app/Services/{SalesPerformanceService,SegmentationService}.php`; current eligible status lists; existing feature tests.

## WHY THIS APPROACH
Complexity: standard. Justification: two distinct attribution consumers with one shared POS exclusion rule.

## SANDWICH CONTEXT
[CRITICAL: POS never creates B2B seller commission or outlet segments.]
You are isolating sales and segmentation analytics.
Files in scope: named services and tests.
Available after: T4.
Architecture rule: source-aware explicit filtering; preserve B2B semantics.
[RESTATE: POS never creates B2B seller commission or outlet segments.]

## DELIVERABLE
Given POS and B2B fixtures, When sales/segments run, Then only B2B is attributed.

## QUALITY BAR
Must-have: prove no commission/target and no segmentation contamination.
Must-not-have: change commission rules for B2B.
Open question risks: none beyond listed reporting assumptions.
Rollback note: retain records and disable POS writes.

## STOP CONDITIONS
Done when focused and existing sales/segmentation tests pass.

---

### Task 9: Exclude POS from forecast and recommendation projections [depends: T4] [test-risk]

## OBJECTIVE
1. RED: `POS never pollutes forecast or recommendations` — Test file `apps/api/tests/Feature/PosReportingForecastRecommendationsTest.php`; Level integration; Given identical B2B history with/without POS orders at technical/buyer outlets, When forecast/recommendations run, Then B2B output is identical. Exercise service/report entry points. Doubles: none. Expected RED: order queries are not source-filtered. Run: `cd apps/api && php artisan test --filter PosReportingForecastRecommendationsTest`.
2. Filter POS orders and technical outlet/buyer data in ForecastService and RecommendationService and any direct consumer identified in source audit. Verify and commit.

## REFERENCES LOADED
Spec S9; `apps/api/app/Services/{ForecastService,RecommendationService}.php`; existing tests; source-isolation audit.

## WHY THIS APPROACH
Complexity: standard. Justification: forecast/recommendation outputs are downstream of source-aware order projections.

## SANDWICH CONTEXT
[CRITICAL: POS demand is not B2B forecast or outlet recommendation evidence.]
You are filtering two analytical projections.
Files in scope: named services and focused tests.
Available after: T4.
Architecture rule: explicit source filters preserve shared stock but isolate buyer analytics.
[RESTATE: POS demand is not B2B forecast or outlet recommendation evidence.]

## DELIVERABLE
Given POS appended to unchanged B2B history, When projection runs, Then B2B projection remains unchanged.

## QUALITY BAR
Must-have: test technical outlet and buyer outlet exclusion.
Must-not-have: remove POS stock decrement.
Open question risks: consumer inventory must be checked for relation/raw SQL paths.
Rollback note: disable POS writes; retain history.

## STOP CONDITIONS
Done when focused and existing forecast/recommendation tests pass.

---

### Task 10: Exclude POS from credit-limit and measurement paths [depends: T4] [test-risk]

## OBJECTIVE
1. RED: `POS is not credit exposure or B2B measurement input` — Test file `apps/api/tests/Feature/PosReportingCreditMeasurementTest.php`; Level integration; Given paid POS order under seller plus buyer outlet, When credit exposure and measurement pipeline run, Then no POS amount affects credit or B2B measurements. Exercise controller/service and callback boundary. Doubles: none. Expected RED: existing status-based query may include Paid or seller outlet. Run: `cd apps/api && php artisan test --filter PosReportingCreditMeasurementTest`.
2. Explicitly exclude source=pos and technical outlet in CreditLimitService, MeasurementService and any direct credit endpoint calculation. Verify and commit.

## REFERENCES LOADED
Spec S6,S9; `apps/api/app/Services/{CreditLimitService,MeasurementService}.php`; `apps/api/app/Http/Controllers/CreditLimitController.php`; pipeline test setup.

## WHY THIS APPROACH
Complexity: standard. Justification: high-risk financial exposure and pipeline metrics need explicit tests.

## SANDWICH CONTEXT
[CRITICAL: POS sales never create buyer credit or B2B measurements.]
You are excluding POS from credit/measurement.
Files in scope: named services and focused tests.
Available after: T4.
Architecture rule: preserve existing B2B credit gates.
[RESTATE: POS sales never create buyer credit or B2B measurements.]

## DELIVERABLE
Given POS order, When credit/measurement runs, Then neither treats it as B2B payable or outlet purchase.

## QUALITY BAR
Must-have: direct credit controller and stage callback verification.
Must-not-have: weakening credit limit or PaymentService gates.
Open question risks: no production pipeline registration found; future stage still filtered.
Rollback note: keep ledger records.

## STOP CONDITIONS
Done when reporting/credit tests pass and B2B fixtures unchanged.

---

### Task 11: Preserve POS demand in global stock planning [depends: T3] [test-risk]

## OBJECTIVE
1. RED: `Global replenishment includes POS stock depletion without outlet attribution` — Test file `apps/api/tests/Feature/PosReportingStockPlanningTest.php`; Level integration; Given POS checkout decrements global stock and POS source order, When stock planning runs, Then physical demand/depletion informs replenishment without attributing seller outlet or buyer score. Exercise StockPlanningService callback and output. Doubles: none. Expected RED: blanket source filters would discard POS stock demand. Run: `cd apps/api && php artisan test --filter PosReportingStockPlanningTest`.
2. Explicitly encode demand semantics in StockPlanningService; exclude technical outlet attribution while preserving product-level stock movement. Verify and commit.

## REFERENCES LOADED
Spec D1,S9; `apps/api/app/Services/StockPlanningService.php`; product global stock model; no production pipeline registration caller found.

## WHY THIS APPROACH
Complexity: standard. Justification: stock planning is the explicit exception to general POS analytics exclusion.

## SANDWICH CONTEXT
[CRITICAL: POS decrements the shared global inventory and remains relevant to replenishment.]
You are implementing stock-planning source semantics.
Files in scope: StockPlanningService and focused tests.
Available after: T3.
Architecture rule: product demand may include POS; outlet performance cannot.
[RESTATE: POS decrements the shared global inventory and remains relevant to replenishment.]

## DELIVERABLE
Given POS stock sale, When replenishment calculated, Then global demand includes it without seller/buyer outlet attribution.

## QUALITY BAR
Must-have: test POS demand and ordinary B2B result.
Must-not-have: per-outlet inventory or POS outlet scoring.
Open question risks: stock-planning treatment is assumption pending user approval.
Rollback note: no historical row deletion.

## STOP CONDITIONS
Done when product replenishment includes POS and outlet segmentation does not.

---

### Task 12: Isolate reminders and outbound outlet broadcasts from POS [depends: T3,T4] [test-risk]

## OBJECTIVE
1. RED: `POS invoices/orders cannot trigger B2B reminder or outlet broadcast` — Test file `apps/api/tests/Feature/PosAsyncIsolationTest.php`; Level integration; Given a POS paid invoice and technical outlet, When reminder selection or WhatsApp outbound target selection runs, Then it is omitted and no message/claim is created; ordinary B2B overdue target remains. Exercise selectors and dispatch service. Doubles: fake queue/transport only. Expected RED: selector may use status/outlet without source filtering. Run: `cd apps/api && php artisan test --filter PosAsyncIsolationTest`.
2. Filter source=pos and technical outlet in InvoiceReminderCandidateSelector, InvoiceReminderClaimService and WhatsAppOutboundService selection/targets as appropriate. Verify existing async retry tests and commit.

## REFERENCES LOADED
Spec S9,S10; preflight audit; `apps/api/app/Services/{InvoiceReminderCandidateSelector,InvoiceReminderClaimService,WhatsAppOutboundService}.php`; existing reminder and WhatsApp tests.

## WHY THIS APPROACH
Complexity: standard. Justification: background/async side effects need independent negative proof.

## SANDWICH CONTEXT
[CRITICAL: POS receipts are not B2B receivable reminders or outlet broadcasts.]
You are isolating async consumers.
Files in scope: reminder and outbound selection services and tests.
Available after: T3,T4.
Architecture rule: skip POS before claim, queue or external side effect.
[RESTATE: POS receipts are not B2B receivable reminders or outlet broadcasts.]

## DELIVERABLE
Given POS invoice/order, When async selection runs, Then no B2B reminder/broadcast is created.

## QUALITY BAR
Must-have: ordinary B2B candidates still work; fake external transport only.
Must-not-have: send external communication during POS processing.
Open question risks: no production DataPipeline stage registry caller found.
Rollback note: history/audit retained.

## STOP CONDITIONS
Done when selectors and existing async regressions pass.
