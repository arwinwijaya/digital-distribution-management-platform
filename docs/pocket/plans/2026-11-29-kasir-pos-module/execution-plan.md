# EXECUTION PLAN — Kasir / POS Module

**Date:** 2026-11-29  
**Spec:** docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md  
**Status:** draft  
**Total tasks:** 28

---

## Execution Overview

### Recommended Order
```
T1 → T2 → T3,T4 → T5–T12 (serialize shared files) → T13 → T14 → T15 → T16 → T17 → T18 → T19 → T20 → T21 → T22,T23 (disjoint UI files) → T24 → T25 → T26,T27 → T28
```

### Parallelizable Groups
| Group | Tasks | Unblocked After |
|---|---|---|
| A | T3,T4 | T2; shared controller audit only, serialize writes if necessary |
| B | T5,T6,T7,T8,T9,T10,T11,T12 | T3/T4 as annotated and disjoint files only |
| C | T22,T23 | T21 and relevant backend prerequisites; disjoint files only |
| D | T26,T27 | T26 after T25; T27 after T5/T19 |

### Constraints Reminder
**Architecture:** Option A dedicated POS orchestration only. Existing B2B creation, `PaymentService` Delivered/Partially Paid gate, credit semantics, and endpoint response contracts remain unchanged. Checkout creates canonical Order (`source=pos`, `Paid`), OrderItems, paid Invoice, Payment, POS metadata, stock decrement, audit and hold consumption atomically. Refund is immutable and leaves original Payment untouched. DB operations require stable product lock order, server prices, integer minor units, idempotency and PostgreSQL concurrency evidence. Migrations must work on PostgreSQL and SQLite.
**Out-of-scope:** new payment gateway, offline queue, per-outlet stock, partial refund, tax, item discounts, manual pricing, customer entity, direct ESC/POS/service/hardware, and changing Docker/compose.
**Assumptions at risk (surface at approval):** use an explicit POS outlet flag/config and no contactable phone/territory (schema phone sentinel only if safe); keep POS out of outlet score/credit/forecast/recommendation/geography/segmentation/WhatsApp but include its physical demand in stock planning; invoice metrics exclude POS from collection/overdue/outstanding and include it in sales/payments; source-split dashboard additions preserve old keys; add Refunded/refunded statuses and restate original period; generic B2B lists exclude POS while invoice show/PDF can authorize `kasir:read`; retain globally unique idempotency through namespaced hashes and raw POS key metadata; merge duplicate order item lines. Camera package/device compatibility, Laravel 11 docs/runtime parity, pipeline production registration, and PostgreSQL runtime availability are unverified.
**Sequencing:** Dependency order shown is recommended; Pocket enforces actual parallelism and sequencing. Files shared across tasks (especially `routes/api.php`, `AnalyticsService.php`, `RbacMatrixSeeder.php`, `Sidebar.tsx`, `dummy/rbac.ts`) must be serialized; do not parallelize two tasks that edit the same file.

### File Structure Map
```
T1: Define additive POS foundation and server kill switch
  Create: apps/api/database/migrations/2026_11_29_000001_add_pos_foundation.php (created by T1)
  Create: apps/api/config/pos.php (created by T1)
  Create: apps/api/app/Http/Middleware/RequirePosWrites.php (created by T1)
  Modify: apps/api/app/Models/Order.php
  Modify: apps/api/app/Models/Outlet.php
  Test: apps/api/tests/Feature/PosFoundationTest.php (created by T1)
T2: Synchronize Kasir RBAC catalog and navigation
  Modify: apps/api/app/Models/MenuDefinition.php
  Modify: apps/api/database/seeders/RbacMatrixSeeder.php
  Create: apps/api/database/migrations/2026_11_29_000002_provision_pos_rbac.php (created by T2)
  Test: apps/api/tests/Feature/RbacAiActionsCatalogTest.php
  Test: apps/api/tests/Feature/RbacFieldOpsCatalogTest.php
  Test: apps/api/tests/Feature/RbacMatrixEndpointTest.php
  Test: apps/api/tests/Feature/RbacTestInfraTest.php
  Modify: apps/web/src/dummy/rbac.ts
  Test: apps/api/tests/Feature/RbacPosCatalogTest.php (created by T2)
  Test: apps/web/src/dummy/rbac.test.ts
T3: Guard B2B Order, invoice, payment, delivery and async mutation paths
  Modify: apps/api/app/Http/Controllers/OrderController.php
  Modify: apps/api/app/Http/Controllers/PaymentController.php
  Modify: apps/api/app/Http/Controllers/DeliveryController.php
  Modify: apps/api/app/Http/Controllers/WhatsAppController.php
  Modify: apps/api/app/Services/InvoiceBackfillService.php
  Modify: apps/api/app/Services/PaymentService.php
  Modify: apps/api/app/Services/InvoiceService.php
  Modify: apps/api/app/Services/RecommendationActionService.php
  Modify: apps/api/app/Http/Requests/StorePaymentRequest.php
  Test: apps/api/tests/Feature/PosB2bIsolationTest.php (created by T3)
T4: Protect the technical seller outlet across selectors, deletion and outlet logic
  Create: apps/api/database/migrations/2026_11_29_000003_protect_pos_seller.php (created by T4)
  Create: apps/api/app/Console/Commands/ProvisionPosSeller.php (created by T4)
  Create: apps/api/app/Rules/NonTechnicalOutlet.php (created by T4)
  Modify: apps/api/app/Models/Outlet.php
  Modify: apps/api/app/Http/Controllers/AdminOutletController.php
  Modify: apps/api/app/Http/Controllers/SalesOutletController.php
  Modify: apps/api/app/Http/Controllers/AIController.php
  Modify: apps/api/app/Http/Controllers/CreditLimitController.php
  Modify: apps/api/app/Http/Controllers/TerritoryController.php
  Modify: apps/api/app/Http/Controllers/MarketplaceController.php
  Modify: apps/api/app/Http/Requests/StoreSalesOrderRequest.php
  Modify: apps/api/app/Http/Requests/StoreRecommendationActionRequest.php
  Test: apps/api/tests/Feature/PosTechnicalOutletTest.php (created by T4)
T5: Isolate POS in dashboard aggregates and add additive source split
  Modify: apps/api/app/Services/AnalyticsService.php
  Test: apps/api/tests/Feature/PosReportingDashboardTest.php (created by T5)
T6: Exclude POS invoices from receivables and collection metrics
  Modify: apps/api/app/Services/InvoiceMetricsService.php
  Test: apps/api/tests/Feature/PosReportingInvoiceMetricsTest.php (created by T6)
T7: Filter geographic and outlet-scoring analytics from POS
  Modify: apps/api/app/Services/GeographicAnalyticsService.php
  Modify: apps/api/app/Services/OutletScoringService.php
  Test: apps/api/tests/Feature/PosReportingGeographyTest.php (created by T7)
T8: Exclude POS from sales-performance and outlet segmentation
  Modify: apps/api/app/Services/SalesPerformanceService.php
  Modify: apps/api/app/Services/SegmentationService.php
  Test: apps/api/tests/Feature/PosReportingSalesSegmentationTest.php (created by T8)
T9: Exclude POS from forecast and recommendation projections
  Modify: apps/api/app/Services/ForecastService.php
  Modify: apps/api/app/Services/RecommendationService.php
  Test: apps/api/tests/Feature/PosReportingForecastRecommendationsTest.php (created by T9)
T10: Exclude POS from measurement; preserve credit service
  Modify: apps/api/app/Services/MeasurementService.php
  Test: apps/api/tests/Feature/PosReportingCreditMeasurementTest.php (created by T10)
T11: Preserve POS demand in global stock planning
  Test: apps/api/tests/Feature/PosReportingStockPlanningTest.php (created by T11)
T12: Isolate reminders and outbound outlet broadcasts from POS
  Modify: apps/api/app/Services/InvoiceReminderCandidateSelector.php
  Modify: apps/api/app/Services/InvoiceReminderClaimService.php
  Modify: apps/api/app/Services/WhatsAppOutboundService.php
  Test: apps/api/tests/Feature/PosAsyncIsolationTest.php (created by T12)
T13: Add POS barcode persistence, uniqueness and deterministic lookup
  Create: apps/api/database/migrations/2026_11_29_000004_add_product_barcode.php (created by T13)
  Modify: apps/api/app/Models/Product.php
  Modify: apps/api/app/Http/Controllers/AdminProductController.php
  Modify: apps/api/app/Http/Requests/StoreProductRequest.php
  Modify: apps/api/app/Http/Requests/UpdateProductDetailsRequest.php
  Modify: apps/api/app/Services/ProductPriceService.php
  Create: apps/api/app/Services/PosLookupService.php (created by T13)
  Create: apps/api/app/Http/Controllers/PosLookupController.php (created by T13)
  Modify: apps/api/routes/api.php
  Test: apps/api/tests/Feature/PosBarcodeLookupTest.php (created by T13)
T14: Implement owned persisted holds and audited void
  Create: apps/api/database/migrations/2026_11_29_000005_create_pos_holds_and_audit_events.php (created by T14)
  Create: apps/api/app/Models/PosHold.php (created by T14)
  Create: apps/api/app/Models/PosAuditEvent.php (created by T14)
  Create: apps/api/app/Services/PosHoldService.php (created by T14)
  Create: apps/api/app/Http/Controllers/PosHoldController.php (created by T14)
  Create: apps/api/app/Http/Requests/StorePosHoldRequest.php (created by T14)
  Modify: apps/api/routes/api.php
  Test: apps/api/tests/Feature/PosHoldTest.php (created by T14)
T15: Implement atomic idempotent cash checkout and stock locking
  Create: apps/api/database/migrations/2026_11_29_000006_create_pos_sales.php (created by T15)
  Create: apps/api/app/Models/PosSale.php (created by T15)
  Create: apps/api/app/Services/PosCheckoutService.php (created by T15)
  Create: apps/api/app/Services/PosCartPricing.php (created by T15)
  Modify: apps/api/app/Services/InvoiceService.php
  Create: apps/api/app/Http/Controllers/PosCheckoutController.php (created by T15)
  Create: apps/api/app/Http/Requests/StorePosCheckoutRequest.php (created by T15)
  Modify: apps/api/routes/api.php
  Test: apps/api/tests/Feature/PosCheckoutTest.php (created by T15)
T16: Add verified non-cash checkout and reusable-reference protection
  Create: apps/api/database/migrations/2026_11_29_000007_add_pos_payment_verification.php (created by T16)
  Modify: apps/api/app/Services/PosCheckoutService.php
  Modify: apps/api/app/Models/PosSale.php
  Modify: apps/api/app/Http/Requests/StorePosCheckoutRequest.php
  Modify: apps/api/app/Http/Controllers/PosCheckoutController.php
  Test: apps/api/tests/Feature/PosVerifiedPaymentTest.php (created by T16)
T17: Implement POS walk-in and existing-outlet buyer metadata
  Create: apps/api/database/migrations/2026_11_29_000008_add_pos_buyer_metadata.php (created by T17)
  Modify: apps/api/app/Services/PosCheckoutService.php
  Modify: apps/api/app/Models/PosSale.php
  Modify: apps/api/app/Http/Requests/StorePosCheckoutRequest.php
  Test: apps/api/tests/Feature/PosBuyerTest.php (created by T17)
T18: Build POS history, invoice access and browser-ready receipt/PDF
  Create: apps/api/app/Http/Controllers/PosHistoryController.php (created by T18)
  Modify: apps/api/app/Http/Controllers/InvoiceController.php
  Create: apps/api/app/Services/PosReceiptService.php (created by T18)
  Create: apps/api/app/Http/Middleware/AuthorizeInvoiceSource.php (created by T18)
  Modify: apps/api/resources/views/invoices/pdf.blade.php
  Modify: apps/api/routes/api.php
  Test: apps/api/tests/Feature/PosInvoiceReceiptTest.php (created by T18)
T19: Implement immutable full refund with audited restock
  Create: apps/api/database/migrations/2026_11_29_000009_create_pos_refunds.php (created by T19)
  Create: apps/api/app/Models/PosRefund.php (created by T19)
  Modify: apps/api/app/Models/Invoice.php
  Create: apps/api/app/Services/PosRefundService.php (created by T19)
  Create: apps/api/app/Http/Controllers/PosRefundController.php (created by T19)
  Create: apps/api/app/Http/Requests/StorePosRefundRequest.php (created by T19)
  Modify: apps/api/routes/api.php
  Test: apps/api/tests/Feature/PosRefundTest.php (created by T19)
T20: Add client POS API contract and isolated in-memory dummy/live store
  Create: apps/web/src/app/kasir/api.ts (created by T20)
  Create: apps/web/src/app/kasir/posStore.ts (created by T20)
  Test: apps/web/src/app/kasir/posStore.test.ts (created by T20)
T21: Build Kasir transaction entry, lookup, cart and discount UI
  Create: apps/web/src/app/kasir/page.tsx (created by T21)
  Create: apps/web/src/app/kasir/components/Cart.tsx (created by T21)
  Create: apps/web/src/app/kasir/components/ProductSearch.tsx (created by T21)
  Create: apps/web/src/app/kasir/components/DiscountControl.tsx (created by T21)
  Test: apps/web/src/app/kasir/page.test.tsx (created by T21)
T22: Build holds, history, refund and device settings screens
  Create: apps/web/src/app/kasir/holds/page.tsx (created by T22)
  Create: apps/web/src/app/kasir/history/page.tsx (created by T22)
  Create: apps/web/src/app/kasir/settings/page.tsx (created by T22)
  Create: apps/web/src/app/kasir/components/Receipt.tsx (created by T22)
  Create: apps/web/src/app/kasir/receipt-print.css (created by T22)
  Modify: apps/web/src/app/kasir/page.tsx
  Test: apps/web/src/app/kasir/settings-receipt.test.tsx (created by T22)
  Test: apps/web/src/app/kasir/refund.test.tsx (created by T22)
T23: Implement deterministic USB HID/manual scan and safe optional camera
  Create: apps/web/src/app/kasir/components/ScannerInput.tsx (created by T23)
  Modify: apps/web/src/app/kasir/components/ProductSearch.tsx
  Modify: apps/web/package.json
  Modify (only if optional camera ships): package-lock.json
  Test: apps/web/src/app/kasir/scanner.test.ts (created by T23)
T24: Document future printer integration boundary
  Create: docs/printer-integration.md (created by T24)
T25: Add POS route/menu regression and parity verification
  Modify: apps/api/routes/api.php
  Modify: apps/web/src/components/Sidebar.tsx
  Create: apps/web/src/app/kasir/layout.tsx (created by T25)
  Modify: apps/web/src/app/kasir/settings/page.tsx
  Test: apps/web/src/app/kasir/navigation.test.tsx (created by T25)
  Test: apps/api/tests/Feature/PosRouteAuthorizationTest.php (created by T25)
T26: Prove POS concurrency, rollback and numbering on PostgreSQL
  Test: apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php
  Test: apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php (created by T26)
T27: Verify real refund-to-dashboard restatement
  Test: apps/api/tests/Feature/PosRefundDashboardIntegrationTest.php (created by T27)
T28: Verify acceptance and report operator readiness
  Create: docs/pocket/plans/2026-11-29-kasir-pos-module/release-verification.md (created by T28)
```

---

## Pocket Packets

---

### Task 1: Define additive POS foundation and server kill switch [prereq]

## OBJECTIVE
Steps:
1. Write failing test for: POS schema foundations and write kill switch (`pos_t01_boundary_1`).
   Test file: `apps/api/tests/Feature/PosFoundationTest.php`
   Level: integration
   Test intent: Given preexisting B2B rows, When migrations run on SQLite and PostgreSQL, Then old rows default to source b2b and source/outlet configuration fields exist without changing B2B semantics
   Exercise through: migration runner with seeded legacy DB, or middleware directly with request and callback spy; route verification follows T14.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: old rows default to source b2b and source/outlet configuration fields exist without changing B2B semantics is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t01_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t01_boundary_1` to verify PASS, then refactor while green.

4. Write failing test for: POS writes disabled until explicit cutover (`pos_t01_boundary_2`).
   Test file: `apps/api/tests/Feature/PosFoundationTest.php`
   Level: integration
   Test intent: Given POS writes default disabled, When a POS write is attempted, Then 503 and no writes
   Exercise through: migration runner with seeded legacy DB, or middleware directly with request and callback spy; route verification follows T14.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 503 and no writes is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t01_boundary_2`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t01_boundary_2` to verify PASS, then refactor while green.

7. Complete task within scope: Implement SQLite/PostgreSQL-compatible additive migration and explicit named outlet scope/technical flag or config, provisioning contract (implementation T4), and default-off `config/pos.php` write gate; verify both migrations in test environment, refactor green, commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 1 define additive pos foundation and server kill switch`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S4,S6,S10, rollback plan; `apps/api/database/migrations/2024_01_04_000000_create_orders_table.php`; `apps/api/app/Models/{Order,Outlet}.php`; `apps/api/app/Services/InvoiceService.php`; `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`; Laravel 11.x transaction docs via Context7 (documentation only, runtime behavior unverified).

## WHY THIS APPROACH
Complexity: deep. Justification: shared schema contract and rollout safety precede all POS code.

## SANDWICH CONTEXT
[CRITICAL: Existing B2B records and contracts must remain unchanged; POS writes are rejected by default.]
You are implementing the POS foundation for the approved spec.
Files in scope: `apps/api/database/migrations/2026_11_29_000001_add_pos_foundation.php`, `apps/api/config/pos.php`, `apps/api/app/Http/Middleware/RequirePosWrites.php`, `apps/api/app/Models/Order.php`, `apps/api/app/Models/Outlet.php`, `apps/api/tests/Feature/PosFoundationTest.php`.
Available after: none (prereq).
Architecture rule: additive PostgreSQL/SQLite-compatible schema, no global outlet scope, no schema rollback after POS records exist.
[RESTATE: Existing B2B records and contracts must remain unchanged; POS writes are rejected by default.]

## DELIVERABLE
Given existing orders, When migration runs, Then their source is b2b. Given kill switch off, When POS write is attempted, Then 503 and no mutation.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: POS RBAC matrix mirrors canonical catalog and defaults (`pos_t02_boundary_1`).
   Test file: `apps/api/tests/Feature/RbacPosCatalogTest.php`
   Level: unit
   Test intent: Given five new keys, When seeder/matrix is evaluated, Then admin/owner have intended edit, finance read history only, others none, with old keys unchanged and count assertions reconciled
   Exercise through: RBAC migration/seeder and real matrix endpoint.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: admin/owner have intended edit, finance read history only, others none, with old keys unchanged and count assertions reconciled is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t02_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t02_boundary_1` to verify PASS, then refactor while green.

4. Write failing test for: Dummy RBAC list and sidebar match POS permissions (`pos_t02_boundary_2`).
   Test file: `apps/web/src/dummy/rbac.test.ts`
   Level: unit
   Test intent: Given roles and menu keys, When FE matrix/sidebar renders, Then 25 existing keys plus POS five keys align and only allowed users see four Kasir submenus
   Exercise through: the real dummy role permission resolver.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: 25 existing keys plus POS five keys align and only allowed users see four Kasir submenus is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/dummy/rbac.test.ts --runInBand -t pos_t02_boundary_2`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/dummy/rbac.test.ts --runInBand -t pos_t02_boundary_2` to verify PASS, then refactor while green.

7. Complete task within scope: Update MenuDefinition, RbacMatrixSeeder, count/parity tests, FE MENU_KEYS and dummy permissions (Sidebar implementation T25); five keys are `kasir`, `kasir_discount`, `kasir_verify`, `kasir_refund`, `kasir_settings`. Admin/owner edit all; finance read base only. Verify green and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 2 synchronize kasir rbac catalog and navigation`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S10; `apps/api/app/Models/MenuDefinition.php`; `apps/api/database/seeders/RbacMatrixSeeder.php`; `apps/api/tests/Feature/RbacAiActionsCatalogTest.php`; `apps/web/src/dummy/rbac.ts`, `apps/web/src/dummy/rbac.test.ts`; `apps/web/src/components/Sidebar.tsx`, `Sidebar.test.tsx`.

## WHY THIS APPROACH
Complexity: standard. Justification: backend/FE catalog and existing parity assertions must remain synchronized.

## SANDWICH CONTEXT
[CRITICAL: API authorization is authoritative; frontend visibility never grants access.]
You are implementing Kasir RBAC for the approved spec.
Files in scope: `apps/api/app/Models/MenuDefinition.php`, `apps/api/database/seeders/RbacMatrixSeeder.php`, `apps/api/database/migrations/2026_11_29_000002_provision_pos_rbac.php`, `apps/api/tests/Feature/RbacAiActionsCatalogTest.php`, `apps/api/tests/Feature/RbacFieldOpsCatalogTest.php`, `apps/api/tests/Feature/RbacMatrixEndpointTest.php`, `apps/api/tests/Feature/RbacTestInfraTest.php`, `apps/web/src/dummy/rbac.ts`, `apps/api/tests/Feature/RbacPosCatalogTest.php`, `apps/web/src/dummy/rbac.test.ts`.
Available after: T1.
Architecture rule: preserve existing access levels and no role enum changes.
[RESTATE: API authorization is authoritative; frontend visibility never grants access.]

## DELIVERABLE
Given finance, When accessing Kasir, Then history only. Given unprivileged role, Then no menu/API access.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: five keys, exact defaults, reconcile 24/25 comments/tests and derive expected non-none cells from named permissions rather than a stale fixed total.
Must-not-have: new role, UI-only authorization.
Open question risks: none beyond approval assumptions in overview.
Rollback note: hide menu and deny writes server-side.

## STOP CONDITIONS
Done when API/FE parity tests pass (Sidebar in T25). Escalate if existing access changes.

---

### Task 3: Guard B2B Order, invoice, payment, delivery and async mutation paths [depends: T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Order POS di alur B2B (`pos_spec_55`).
   Test file: `apps/api/tests/Feature/PosB2bIsolationTest.php`
   Level: integration
   Test intent: Given order source=pos / When endpoint approve/cancel/payment/delivery B2B dipanggil / Then ditolak (tidak boleh dimutasi lewat alur B2B)
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: ditolak (tidak boleh dimutasi lewat alur B2B) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_55`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_55` to verify PASS, then refactor while green.

4. Write failing test for: POS excluded from generic order/payment lists (`pos_generic_lists`).
   Test file: `apps/api/tests/Feature/PosB2bIsolationTest.php`
   Level: integration
   Test intent: Given mixed ledger rows / When requesting paginated /orders and /payments / Then only B2B rows and counts appear
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: only B2B rows and counts appear is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_generic_lists`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_generic_lists` to verify PASS, then refactor while green.

7. Complete task within scope: Implement early source guards in `OrderController` show/approve/cancel/list, `InvoiceBackfillService::backfill` before `synchronizeAmounts`, `PaymentService::record` and `lockOrderForPayment`, `StorePaymentRequest`, `InvoiceService::cancelOrder`, `DeliveryController::store/updateStatus`, `WhatsAppController::notify`, `RecommendationActionService::executeDraftOrder` (invoice reminder scope belongs to T12); generic B2B order lists default to source=b2b. Preserve POS show access through kasir history. Verify routes and async consumers and commit. Scope /orders and /payments before pagination; include PaymentController.php in scope. Keep PaymentService Delivered/Partially Paid validation. Skip invoice backfill/recommendation/WhatsApp effects and leave the ordinary B2B workflow intact. Run the focused and affected legacy suites; commit `feat(pos): implement task 3 guard b2b order invoice payment delivery and async mutation paths`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S10; preflight source-isolation audit; `apps/api/app/Http/Controllers/{OrderController,DeliveryController,WhatsAppController}.php`; `apps/api/app/Services/{PaymentService,InvoiceService,InvoiceBackfillService,RecommendationActionService,InvoiceReminderCandidateSelector}.php`; `apps/api/app/Http/Requests/StorePaymentRequest.php`; `apps/api/routes/api.php`.

## WHY THIS APPROACH
Complexity: deep. Justification: broad stateful B2B boundary, with silent invoice-backfill rewrite as highest-risk defect.

## SANDWICH CONTEXT
[CRITICAL: POS orders never enter or mutate through B2B lifecycle services.]
You are implementing source isolation for the approved spec.
Files in scope: `apps/api/app/Http/Controllers/OrderController.php`, `apps/api/app/Http/Controllers/PaymentController.php`, `apps/api/app/Http/Controllers/DeliveryController.php`, `apps/api/app/Http/Controllers/WhatsAppController.php`, `apps/api/app/Services/InvoiceBackfillService.php`, `apps/api/app/Services/PaymentService.php`, `apps/api/app/Services/InvoiceService.php`, `apps/api/app/Services/RecommendationActionService.php`, `apps/api/app/Http/Requests/StorePaymentRequest.php`, `apps/api/tests/Feature/PosB2bIsolationTest.php`.
Available after: T2.
Architecture rule: reject POS before lock/write; retain generic B2B contracts.
[RESTATE: POS orders never enter or mutate through B2B lifecycle services.]

## DELIVERABLE
Given POS order, When B2B approval/payment/delivery/cancel or backfill is invoked, Then rejected/skipped with original POS ledger unchanged.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: Outlet POS di daftar outlet (`pos_spec_56`).
   Test file: `apps/api/tests/Feature/PosTechnicalOutletTest.php`
   Level: integration
   Test intent: Given a registered technical seller with canonical POS ledger rows and an ordinary control outlet / When authorized admin queries selectors, attempts `Outlet::delete()` for the seller, and attempts direct database deletion for the seller / Then HTTP selectors omit the seller, both deletion attempts are rejected while the seller and its Order, Invoice and Payment rows remain identical, and ordinary B2B outlet deletion retains its existing behavior.
   Exercise through: Laravel HTTP selector routes for visibility; separately call the Eloquent delete path and issue direct SQL deletion in rollback-isolated database tests to verify model and database-level protection. Persist named fixtures and compare seller/ledger snapshots after each attempt. Use only the canonical ledger tables and the restrictive seller registration from this packet; do not reference the future `PosSale` table. Run the identical assertions against SQLite and PostgreSQL.
   Test doubles: none for authorization, model deletion, foreign keys or database. Use canonical ledger fixtures; no nonexistent DELETE HTTP route and no mocked persistence.
   Expected RED: prior to seller-specific protection the selector exposes the seller and/or its model/SQL delete is not rejected, allowing the seller or linked POS ledger to be removed; keep selector, model-delete and SQL-delete datasets independently assertable.
2. Run test — verify FAIL on SQLite: `cd apps/api && php artisan test --filter=pos_spec_56`; require that the selector, model-delete and raw-delete datasets execute and fail on their behavioral assertions.
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_56` to verify PASS on SQLite, then refactor while green. Also run `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Feature --filter=pos_spec_56`; require the same deletion datasets to execute against PostgreSQL with zero skips.

4. Complete task within scope: Add explicit named scope/shared nontechnical-outlet validation rule (no global scope); hide in AdminOutlet/SalesOutlet/AI selectors, StoreSalesOrderRequest, CreditLimitController, StoreRecommendationActionRequest, territory assignment, measurement, marketplace/public listing; Protect only the technical seller with a restrictive FK to the registered seller plus a model guard; do not rewrite ordinary B2B outlet cascades. Outlet phone is required in schema: use a reserved non-contact sentinel only if verified safe and never resolve it as a recipient; otherwise report NEEDS_CONTEXT. No territory or real phone. Run the focused and affected legacy suites; commit `feat(pos): implement task 4 protect the technical seller outlet across selectors deletion and outlet logic`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S10; `apps/api/app/Models/Outlet.php`; preflight consumer audit; `apps/api/app/Http/Controllers/{AdminOutletController,SalesOutletController,AIController,CreditLimitController,TerritoryController,MeasurementController,MarketplaceController}.php`; `apps/api/app/Http/Requests/{StoreSalesOrderRequest,StoreRecommendationActionRequest}.php`; outlet FK migrations.

## WHY THIS APPROACH
Complexity: deep. Justification: outlet semantics are spread across selectors, writes and cascade constraints.

## SANDWICH CONTEXT
[CRITICAL: POS seller outlet is infrastructure, not a buyer or analytics/credit entity.]
You are implementing technical outlet protection.
Files in scope: `apps/api/database/migrations/2026_11_29_000003_protect_pos_seller.php`, `apps/api/app/Console/Commands/ProvisionPosSeller.php`, `apps/api/app/Rules/NonTechnicalOutlet.php`, `apps/api/app/Models/Outlet.php`, `apps/api/app/Http/Controllers/AdminOutletController.php`, `apps/api/app/Http/Controllers/SalesOutletController.php`, `apps/api/app/Http/Controllers/AIController.php`, `apps/api/app/Http/Controllers/CreditLimitController.php`, `apps/api/app/Http/Controllers/TerritoryController.php`, `apps/api/app/Http/Controllers/MarketplaceController.php`, `apps/api/app/Http/Requests/StoreSalesOrderRequest.php`, `apps/api/app/Http/Requests/StoreRecommendationActionRequest.php`, `apps/api/tests/Feature/PosTechnicalOutletTest.php`.
Available after: T2 (transitively T1).
Architecture rule: named scope/rule only; no global scope that breaks validation or POS access. The test creates canonical source=pos Order, Invoice and Payment rows against the seller; use those existing POS-linked rows to prove the seller restriction protects history without depending on future PosSale schema.
[RESTATE: POS seller outlet is infrastructure, not a buyer or analytics/credit entity.]

## DELIVERABLE
Given technical outlet, When any buyer/selector/assignment path uses it, Then absent or rejected. When deletion is attempted, Then blocked while POS history exists.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: Satu penjualan POS (`pos_spec_48`).
   Test file: `apps/api/tests/Feature/PosReportingDashboardTest.php`
   Level: integration
   Test intent: Given satu checkout POS total 90000 dan tidak ada order lain / Then Total Penjualan 90000, Total Pembayaran 90000, outstanding 0, pembagian sumber POS=90000
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Total Penjualan 90000, Total Pembayaran 90000, outstanding 0, pembagian sumber POS=90000 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_48`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_48` to verify PASS, then refactor while green.

4. Complete task within scope: Implement explicit source and refunded-status filters in AnalyticsService order/payment/outlet queries and source split additively. Add `Refunded` to excluded statuses; do not mutate Payment. Verify and commit. Seed paid/refunded ledger rows here; T14 proves actual holds do not affect aggregates, T27 proves real refund restatement. Run the focused and affected legacy suites; commit `feat(pos): implement task 5 isolate pos in dashboard aggregates and add additive source split`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9,D5,D8; preflight AnalyticsService query audit; `apps/api/app/Services/AnalyticsService.php`; `apps/api/tests/Feature/AnalyticsTest.php`; `apps/api/app/Models/Order.php`.

## WHY THIS APPROACH
Complexity: deep. Justification: financial aggregates and historical period restatement interact with source and status semantics.

## SANDWICH CONTEXT
[CRITICAL: POS counted once; a refund reverses original-period contribution and never mutates original Payment.]
You are implementing dashboard source isolation.
Files in scope: `apps/api/app/Services/AnalyticsService.php`, `apps/api/tests/Feature/PosReportingDashboardTest.php`.
Available after: T3,T4.
Architecture rule: preserve existing response keys, add source split; no refund-period negative accounting.
[RESTATE: POS counted once; a refund reverses original-period contribution and never mutates original Payment.]

## DELIVERABLE
Given completed POS sale/refund, When dashboard periods are queried, Then D5/D8 totals hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: POS invoice never counts as outstanding overdue or collection time (`pos_t06_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingInvoiceMetricsTest.php`
   Level: integration
   Test intent: Given paid POS invoice and ordinary B2B unpaid/paid invoices, When metrics requested, Then POS excluded from collection time, overdue, outstanding; sale/payment contribution is counted only in the agreed source-separated totals
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: POS excluded from collection time, overdue, outstanding; sale/payment contribution is counted only in the agreed source-separated totals is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t06_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t06_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Implement source-aware InvoiceMetricsService filtering and add `refunded` status handling. Verify existing finance metrics contract and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 6 exclude pos invoices from receivables and collection metrics`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9; `apps/api/app/Services/InvoiceMetricsService.php`; `apps/api/app/Http/Controllers/FinanceMetricsController.php`; existing InvoiceMetrics tests. `Invoice::statuses()` has explicit status list. No DB constraint on order/invoice statuses was found; DB check constraints inspected apply to users role and invoice-template singleton, not order/invoice/payment statuses.

## WHY THIS APPROACH
Complexity: standard. Justification: independent finance-aggregate contract.

## SANDWICH CONTEXT
[CRITICAL: a POS paid invoice must not be interpreted as B2B receivable.]
You are isolating invoice metrics.
Files in scope: `apps/api/app/Services/InvoiceMetricsService.php`, `apps/api/tests/Feature/PosReportingInvoiceMetricsTest.php`.
Available after: T3.
Architecture rule: source filter explicitly; no generic B2B contract regression.
[RESTATE: a POS paid invoice must not be interpreted as B2B receivable.]

## DELIVERABLE
Given POS paid/refunded invoices, When finance metrics load, Then outstanding and overdue ignore them.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: Technical seller and POS buyer are absent from geographic and scoring metrics (`pos_t07_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingGeographyTest.php`
   Level: integration
   Test intent: Given POS sale using technical seller plus selected buyer outlet, When geographic stage and outlet score run, Then neither seller nor buyer's POS volume contaminates outlet metrics
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: neither seller nor buyer's POS volume contaminates outlet metrics is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t07_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t07_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Add explicit source and technical-outlet exclusions in GeographicAnalyticsService and OutletScoringService; preserve stock demand for separate T11. Verify callback/service and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 7 filter geographic and outletscoring analytics from pos`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S9; `apps/api/app/Services/{GeographicAnalyticsService,OutletScoringService}.php`; `DataPipelineService`; tests GeographicAnalyticsTest/OutletScoringTest. No production registerStage caller found; only test setup callbacks were found.

## WHY THIS APPROACH
Complexity: standard. Justification: separate operational analytics modules share outlet projection risk.

## SANDWICH CONTEXT
[CRITICAL: POS is not outlet performance or geographic buyer demand.]
You are filtering POS from geography and scoring.
Files in scope: `apps/api/app/Services/GeographicAnalyticsService.php`, `apps/api/app/Services/OutletScoringService.php`, `apps/api/tests/Feature/PosReportingGeographyTest.php`.
Available after: T4.
Architecture rule: explicit filters, not global scopes.
[RESTATE: POS is not outlet performance or geographic buyer demand.]

## DELIVERABLE
Given POS sale under technical seller/buyer metadata, When geography/scoring run, Then POS contributes to neither outlet.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: POS not attributed to sales staff or outlet segment (`pos_t08_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingSalesSegmentationTest.php`
   Level: integration
   Test intent: Given POS orders and B2B comparison fixtures, When sales performance and segmentation run, Then POS and its technical outlet/buyer do not affect commission, sales targets or segments
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: POS and its technical outlet/buyer do not affect commission, sales targets or segments is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t08_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t08_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Add explicit source/technical outlet filters to SalesPerformanceService and SegmentationService; verify ordinary B2B totals unchanged and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 8 exclude pos from salesperformance and outlet segmentation`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S9; `apps/api/app/Services/{SalesPerformanceService,SegmentationService}.php`; current eligible status lists; existing feature tests.

## WHY THIS APPROACH
Complexity: standard. Justification: two distinct attribution consumers with one shared POS exclusion rule.

## SANDWICH CONTEXT
[CRITICAL: POS never creates B2B seller commission or outlet segments.]
You are isolating sales and segmentation analytics.
Files in scope: `apps/api/app/Services/SalesPerformanceService.php`, `apps/api/app/Services/SegmentationService.php`, `apps/api/tests/Feature/PosReportingSalesSegmentationTest.php`.
Available after: T4.
Architecture rule: source-aware explicit filtering; preserve B2B semantics.
[RESTATE: POS never creates B2B seller commission or outlet segments.]

## DELIVERABLE
Given POS and B2B fixtures, When sales/segments run, Then only B2B is attributed.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: Analitik non-dasbor (`pos_spec_51`).
   Test file: `apps/api/tests/Feature/PosReportingForecastRecommendationsTest.php`
   Level: integration
   Test intent: Given Forecast/Rekomendasi/Segmentasi/Skor outlet / Then tidak memasukkan Order source=pos pada outlet POS atau pembeli
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tidak memasukkan Order source=pos pada outlet POS atau pembeli is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_51`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_51` to verify PASS, then refactor while green.

4. Complete task within scope: Filter POS orders and technical outlet/buyer data in ForecastService and RecommendationService and any direct consumer identified in source audit. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 9 exclude pos from forecast and recommendation projections`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9; `apps/api/app/Services/{ForecastService,RecommendationService}.php`; existing tests; source-isolation audit.

## WHY THIS APPROACH
Complexity: standard. Justification: forecast/recommendation outputs are downstream of source-aware order projections.

## SANDWICH CONTEXT
[CRITICAL: POS demand is not B2B forecast or outlet recommendation evidence.]
You are filtering two analytical projections.
Files in scope: `apps/api/app/Services/ForecastService.php`, `apps/api/app/Services/RecommendationService.php`, `apps/api/tests/Feature/PosReportingForecastRecommendationsTest.php`.
Available after: T4.
Architecture rule: explicit source filters preserve shared stock but isolate buyer analytics.
[RESTATE: POS demand is not B2B forecast or outlet recommendation evidence.]

## DELIVERABLE
Given POS appended to unchanged B2B history, When projection runs, Then B2B projection remains unchanged.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: test technical outlet and buyer outlet exclusion.
Must-not-have: remove POS stock decrement.
Open question risks: consumer inventory must be checked for relation/raw SQL paths.
Rollback note: disable POS writes; retain history.

## STOP CONDITIONS
Done when focused and existing forecast/recommendation tests pass.

---

### Task 10: Exclude POS from measurement; preserve credit service [depends: T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: POS is not credit exposure or B2B measurement input (`pos_t10_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingCreditMeasurementTest.php`
   Level: integration
   Test intent: Given paid POS order under seller plus buyer outlet, When credit exposure and measurement pipeline run, Then no POS amount affects credit or B2B measurements
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: no POS amount affects credit or B2B measurements is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t10_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t10_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Scope MeasurementService only. Leave CreditLimitService unchanged; prove seller and separate buyer ID invariants with T4 and T17. Run the focused and affected legacy suites; commit `feat(pos): implement task 10 exclude pos from creditlimit and measurement paths`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S9; `apps/api/app/Services/{CreditLimitService,MeasurementService}.php`; `apps/api/app/Http/Controllers/CreditLimitController.php`; pipeline test setup.

## WHY THIS APPROACH
Complexity: standard. Justification: high-risk financial exposure and pipeline metrics need explicit tests.

## SANDWICH CONTEXT
[CRITICAL: POS sales never create buyer credit or B2B measurements.]
You are excluding POS from credit/measurement.
Files in scope: `apps/api/app/Services/MeasurementService.php`, `apps/api/tests/Feature/PosReportingCreditMeasurementTest.php`.
Available after: T4.
Architecture rule: preserve existing B2B credit gates.
[RESTATE: POS sales never create buyer credit or B2B measurements.]

## DELIVERABLE
Given POS order, When credit/measurement runs, Then neither treats it as B2B payable or outlet purchase.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Verification-only: preserve the existing product-level StockPlanningService demand calculation. Write the focused test `apps/api/tests/Feature/PosReportingStockPlanningTest.php` with real Order/OrderItem/Product fixtures: mixed B2B+POS Paid movement contributes once per canonical product and seller is not a dimension. Detect a regression by temporarily excluding source=pos locally, then restore the routine and confirm the test passes. Assert current stock reads the canonical quantity. Do not invent a preship failure or rewrite demand math.

Run verification: `cd apps/api && php artisan test --filter PosReportingStockPlanningTest`. Commit `test(pos): pin global stock planning demand`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec D1,S9; `apps/api/app/Services/StockPlanningService.php`; product global stock model; no production pipeline registration caller found.

## WHY THIS APPROACH
Complexity: standard. Justification: stock planning is the explicit exception to general POS analytics exclusion.

## SANDWICH CONTEXT
[CRITICAL: POS decrements the shared global inventory and remains relevant to replenishment.]
You are implementing stock-planning source semantics.
Files in scope: `apps/api/tests/Feature/PosReportingStockPlanningTest.php`.
Available after: T3.
Architecture rule: product demand may include POS; outlet performance cannot.
[RESTATE: POS decrements the shared global inventory and remains relevant to replenishment.]

## DELIVERABLE
Given POS stock sale, When replenishment calculated, Then global demand includes it without seller/buyer outlet attribution.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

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
Steps:
1. Write failing test for: POS invoices/orders cannot trigger B2B reminder or outlet broadcast (`pos_t12_boundary_1`).
   Test file: `apps/api/tests/Feature/PosAsyncIsolationTest.php`
   Level: integration
   Test intent: Given a POS paid invoice and technical outlet, When reminder selection or WhatsApp outbound target selection runs, Then it is omitted and no message/claim is created; ordinary B2B overdue target remains
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: it is omitted and no message/claim is created; ordinary B2B overdue target remains is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t12_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t12_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Filter source=pos and technical outlet in InvoiceReminderCandidateSelector, InvoiceReminderClaimService and WhatsAppOutboundService selection/targets as appropriate. Verify existing async retry tests and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 12 isolate reminders and outbound outlet broadcasts from pos`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9,S10; preflight audit; `apps/api/app/Services/{InvoiceReminderCandidateSelector,InvoiceReminderClaimService,WhatsAppOutboundService}.php`; existing reminder and WhatsApp tests.

## WHY THIS APPROACH
Complexity: standard. Justification: background/async side effects need independent negative proof.

## SANDWICH CONTEXT
[CRITICAL: POS receipts are not B2B receivable reminders or outlet broadcasts.]
You are isolating async consumers.
Files in scope: `apps/api/app/Services/InvoiceReminderCandidateSelector.php`, `apps/api/app/Services/InvoiceReminderClaimService.php`, `apps/api/app/Services/WhatsAppOutboundService.php`, `apps/api/tests/Feature/PosAsyncIsolationTest.php`.
Available after: T3,T4.
Architecture rule: skip POS before claim, queue or external side effect.
[RESTATE: POS receipts are not B2B receivable reminders or outlet broadcasts.]

## DELIVERABLE
Given POS invoice/order, When async selection runs, Then no B2B reminder/broadcast is created.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: ordinary B2B candidates still work; fake external transport only.
Must-not-have: send external communication during POS processing.
Open question risks: no production DataPipeline stage registry caller found.
Rollback note: history/audit retained.

## STOP CONDITIONS
Done when selectors and existing async regressions pass.

---

### Task 13: Add POS barcode persistence, uniqueness and deterministic lookup [depends: T1]

## OBJECTIVE
Steps:
1. Write failing test for: Produk nonaktif atau supplier tidak aktif (`pos_spec_04`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: Given produk tidak lolos isPurchasable() / When dicari lewat barcode / Then ditolak dengan pesan "Produk tidak tersedia" dan tidak masuk keranjang
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: ditolak dengan pesan "Produk tidak tersedia" dan tidak masuk keranjang is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_04`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_04` to verify PASS, then refactor while green.

4. Write failing test for: Set barcode (`pos_spec_65`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: When admin menyimpan barcode "0001234" pada produk / Then tersimpan persis "0001234"
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tersimpan persis "0001234" is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_65`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_65` to verify PASS, then refactor while green.

7. Write failing test for: Barcode duplikat (`pos_spec_66`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: Then 422
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_66`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_66` to verify PASS, then refactor while green.

10. Write failing test for: Hasil lookup ganda (SKU sama dengan barcode produk lain) (`pos_spec_67`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: Then barcode eksak diprioritaskan; ambigu ditampilkan sebagai pilihan
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: barcode eksak diprioritaskan; ambigu ditampilkan sebagai pilihan is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_67`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_67` to verify PASS, then refactor while green.

13. Complete task within scope: Add nullable string barcode with SQLite/PostgreSQL uniqueness, admin permission validation, and PosLookupService barcode exact→SKU exact→name search; normalize edge whitespace but preserve leading zeroes. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 13 add pos barcode persistence uniqueness and deterministic lookup`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S13; `apps/api/app/Models/Product.php`; `AdminProductController.php`, `StoreProductRequest.php`, `UpdateProductDetailsRequest.php`; migrations and product tests.

## WHY THIS APPROACH
Complexity: standard. Justification: persistent canonical lookup crosses model, admin write boundary and DB uniqueness.

## SANDWICH CONTEXT
[CRITICAL: barcode is an opaque string; never cast/normalize away leading zeroes.]
You are implementing POS product lookup.
Files in scope: `apps/api/database/migrations/2026_11_29_000004_add_product_barcode.php`, `apps/api/app/Models/Product.php`, `apps/api/app/Http/Controllers/AdminProductController.php`, `apps/api/app/Http/Requests/StoreProductRequest.php`, `apps/api/app/Http/Requests/UpdateProductDetailsRequest.php`, `apps/api/app/Services/ProductPriceService.php`, `apps/api/app/Services/PosLookupService.php`, `apps/api/app/Http/Controllers/PosLookupController.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosBarcodeLookupTest.php`.
Available after: T1.
Architecture rule: use canonical Product and current isPurchasable semantics.
[RESTATE: barcode is an opaque string; never cast/normalize away leading zeroes.]

## DELIVERABLE
Given barcode inputs, When stored/looked up, Then unique string semantics and required precedence hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: exact case-sensitive barcode, exact SKU, name search, ambiguity handling, both DB migration checks.
Must-not-have: duplicate product records or numeric barcode conversion.
Open question risks: barcode column ceiling 64 is spec-bound; camera not part of core.
Rollback note: retain product/history; disable POS routes.

## STOP CONDITIONS
Done when persistence, lookup and admin regressions pass on SQLite/PostgreSQL.

---

### Task 14: Implement owned persisted holds and audited void [depends: T13,T2,T5] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Tahan keranjang (`pos_spec_13`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given keranjang berisi 3 item / When kasir menahan transaksi / Then tersimpan di Transaksi Tertahan; stok produk tidak berubah; jumlah Order/Invoice/Payment tidak bertambah
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tersimpan di Transaksi Tertahan; stok produk tidak berubah; jumlah Order/Invoice/Payment tidak bertambah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_13`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_13` to verify PASS, then refactor while green.

4. Write failing test for: Lanjutkan keranjang (`pos_spec_14`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given keranjang tertahan milik kasir yang sama / When dilanjutkan / Then item, pembeli, dan diskon dipulihkan; harga terkini ditampilkan untuk ditinjau ulang dan item yang tidak tersedia ditandai
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: item, pembeli, dan diskon dipulihkan; harga terkini ditampilkan untuk ditinjau ulang dan item yang tidak tersedia ditandai is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_14`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_14` to verify PASS, then refactor while green.

7. Write failing test for: Akses keranjang tertahan orang lain (`pos_spec_15`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given keranjang tertahan milik kasir B / When kasir A mencoba mengambil via id / Then 404; akses hold hanya untuk pemilik, termasuk saat checkout atau void
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 404; akses hold hanya untuk pemilik, termasuk saat checkout atau void is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_15`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_15` to verify PASS, then refactor while green.

10. Write failing test for: Void hold (`pos_spec_41`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given hold tersimpan aktif milik kasir dengan kasir:edit / When kasir mengirim alasan void yang valid / Then hold ditutup secara teraudit dan tidak bisa di-checkout; tidak ada perubahan finansial atau stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: hold ditutup secara teraudit dan tidak bisa di-checkout; tidak ada perubahan finansial atau stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_41`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_41` to verify PASS, then refactor while green.

13. Write failing test for: Keranjang tertahan (`pos_spec_50`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given 5 keranjang tertahan / Then tidak ada perubahan pada metrik
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tidak ada perubahan pada metrik is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_50`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_50` to verify PASS, then refactor while green.

16. Complete task within scope: Implement PosHold/PosAuditEvent models, service/controller endpoints, payload snapshot, owner isolation, no expiry, repeat hold updates same hold, explicit reasoned void, and atomic consumed/void state; do not create financial records or reserve stock. Feature writes remain default off. With five actual holds created through HTTP, assert the before/after dashboard output is unchanged. Check authorized hold/void with default-off config returns 503 and has no side effects. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 14 implement owned persisted holds and audited void`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S3,S4,S8,S10; `OrderCreationService.php`, `OrderItem.php`, `OrderController.php`, DB transaction patterns, existing concurrency support.

## WHY THIS APPROACH
Complexity: deep. Justification: ownership, persisted state and checkout/void race.

## SANDWICH CONTEXT
[CRITICAL: holds are not Orders and never reserve stock or enter financial metrics.]
You are implementing persisted POS holds.
Files in scope: `apps/api/database/migrations/2026_11_29_000005_create_pos_holds_and_audit_events.php`, `apps/api/app/Models/PosHold.php`, `apps/api/app/Models/PosAuditEvent.php`, `apps/api/app/Services/PosHoldService.php`, `apps/api/app/Http/Controllers/PosHoldController.php`, `apps/api/app/Http/Requests/StorePosHoldRequest.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosHoldTest.php`.
Available after: T13,T2,T5.
Architecture rule: owner-only, explicit void, no auto-expiry, one atomic winner for terminal state.
[RESTATE: holds are not Orders and never reserve stock or enter financial metrics.]

## DELIVERABLE
Given hold/resume/void, When accessed, Then ownership and no-ledger/no-stock behavior hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: checkout/void lock ordering documented and consistent; audit actor/time/reason.
Must-not-have: hold metrics, stock reservation, creating invoice/payment.
Open question risks: none beyond idempotency integration in T15.
Rollback note: holds retained and writes disabled on rollback.

## STOP CONDITIONS
Done when hold ownership and no-financial-effects tests pass; PostgreSQL race gate remains T26.

---

### Task 15: Implement atomic idempotent cash checkout and stock locking [depends: T14,T11,T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Harga klien tidak menentukan harga jual (`pos_spec_06`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given klien mengirim ekspektasi harga 1 untuk produk berharga 5000 / When checkout / Then 409 PRICE_CHANGED dan tidak ada penjualan pada harga 1
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 409 PRICE_CHANGED dan tidak ada penjualan pada harga 1 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_06`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_06` to verify PASS, then refactor while green.

4. Write failing test for: Ekspektasi harga tidak dikirim (`pos_spec_07`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given checkout tanpa ekspektasi harga per item / When dikirim / Then 422 tanpa catatan finansial atau perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 tanpa catatan finansial atau perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_07`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_07` to verify PASS, then refactor while green.

7. Write failing test for: Qty tidak valid (`pos_spec_08`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given payload qty 0, negatif, pecahan, atau non-numerik / When checkout/validasi / Then 422 dengan pesan per baris
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dengan pesan per baris is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_08`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_08` to verify PASS, then refactor while green.

10. Write failing test for: Diskon nominal valid (`pos_spec_09`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given subtotal 100000 dan kasir punya izin diskon / When diskon 10000 dengan alasan promosi diterapkan / Then total 90000 dan audit mencatat kasir, nilai, alasan
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: total 90000 dan audit mencatat kasir, nilai, alasan is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_09`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_09` to verify PASS, then refactor while green.

13. Write failing test for: Diskon persen dan batas payable (`pos_spec_10`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given subtotal 100000 dan izin diskon / When diskon 10% dengan alasan valid diterapkan / Then total 90000; diskon 100% atau diskon positif tanpa alasan ditolak dengan 422
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: total 90000; diskon 100% atau diskon positif tanpa alasan ditolak dengan 422 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_10`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_10` to verify PASS, then refactor while green.

16. Write failing test for: Diskon melebihi subtotal (`pos_spec_11`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given subtotal 50000 / When diskon 60000 diterapkan / Then 422 dan total tidak berubah
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan total tidak berubah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
17. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_11`
18. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_11` to verify PASS, then refactor while green.

19. Write failing test for: Kasir tanpa izin diskon (`pos_spec_12`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given user tanpa `kasir_discount:edit` / When mengirim diskon > 0 / Then 403
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 403 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
20. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_12`
21. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_12` to verify PASS, then refactor while green.

22. Write failing test for: Tunai dengan kembalian (`pos_spec_16`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given keranjang total 90000, stok cukup / When checkout tunai dengan uang diterima 100000 / Then Order Paid, Invoice paid, Payment amount 90000, kembalian 10000, stok berkurang, nomor invoice terbit
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Order Paid, Invoice paid, Payment amount 90000, kembalian 10000, stok berkurang, nomor invoice terbit is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
23. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_16`
24. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_16` to verify PASS, then refactor while green.

25. Write failing test for: Uang diterima kurang (`pos_spec_17`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given total 90000 / When uang diterima 80000 / Then 422 dan tidak ada record atau perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada record atau perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
26. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_17`
27. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_17` to verify PASS, then refactor while green.

28. Write failing test for: Retry dengan key sama dan payload sama (`pos_spec_18`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given checkout berhasil dengan key K / When klien mengirim ulang key K dengan payload sama (mis. timeout) / Then respons yang sama dikembalikan; tidak ada Order/Payment kedua; stok tidak berkurang lagi
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: respons yang sama dikembalikan; tidak ada Order/Payment kedua; stok tidak berkurang lagi is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
29. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_18`
30. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_18` to verify PASS, then refactor while green.

31. Write failing test for: Key sama, payload berbeda (`pos_spec_19`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given key K sudah dipakai / When dikirim payload berbeda / Then 422 konflik idempotency
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 konflik idempotency is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
32. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_19`
33. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_19` to verify PASS, then refactor while green.

34. Write failing test for: Harga berubah setelah persetujuan kasir (`pos_spec_20`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given kasir menyetujui harga 5000 dan harga resmi berubah menjadi 6000, with separate direct-cart and owned-hold datasets / When checkout is attempted / Then 409 PRICE_CHANGED includes the current price and Order, OrderItem, Invoice, Payment, PosSale, completed-sale audit and stock snapshots are unchanged; the existing hold remains intact and unconsumed.
   Exercise through: Laravel checkout HTTP route and persisted before/after snapshots, including hold state and payload.
   Test doubles: none for authorization, pricing, transaction or database.
   Expected RED: checkout accepts the stale expected price or fails to return the specified 409 and current price before price-consent handling is implemented; the snapshots guard against rejection after partial writes.
35. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_20`
36. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_20` to verify PASS, then refactor while green.

37. Write failing test for: Produk tidak lagi dapat dijual (`pos_spec_21`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given produk yang telah masuk keranjang dinonaktifkan atau supplier tidak lagi aktif / When checkout / Then 422 per item tanpa catatan finansial atau perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 per item tanpa catatan finansial atau perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
38. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_21`
39. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_21` to verify PASS, then refactor while green.

40. Write failing test for: Keranjang kosong atau diskon menghasilkan payable nol (`pos_spec_22`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: When checkout dikirim / Then 422 dan tidak ada perubahan finansial atau stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada perubahan finansial atau stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
41. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_22`
42. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_22` to verify PASS, then refactor while green.

43. Write failing test for: Kegagalan di tengah checkout (`pos_spec_26`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given kegagalan setelah pembuatan Order sebelum Payment / Then seluruh transaksi di-rollback; tidak ada Order/stok sebagian
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: inject a test-only fault after real Order persistence and before Payment; no DB/service mock.
   Expected RED: seluruh transaksi di-rollback; tidak ada Order/stok sebagian is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
44. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_26`
45. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_26` to verify PASS, then refactor while green.

46. Write failing test for: Outlet POS tidak ada/ tidak aktif (`pos_spec_54`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given konfigurasi outlet POS hilang / When checkout / Then 503/422 dengan pesan konfigurasi, tanpa membuat data
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 503/422 dengan pesan konfigurasi, tanpa membuat data is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
47. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_54`
48. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_54` to verify PASS, then refactor while green.

49. Write failing test for: Stable duplicate line handling (`pos_duplicate_lines`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given multiple lines for one product / When expected prices agree or disagree / Then equivalent lines merge within qty limits; conflicting prices fail without writes
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: equivalent lines merge within qty limits; conflicting prices fail without writes is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
50. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_duplicate_lines`
51. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_duplicate_lines` to verify PASS, then refactor while green.

52. Complete task within scope: Implement PosCheckoutService using one transaction, lock products in stable ID order, integer minor units/2 decimals, validate expected prices and saleability, cash tender, hash canonical request, namespaced <=64-char Order/Payment idempotency keys with raw scoped POS key in metadata; create invoice per existing invoice-number convention; rollback all on exception. Route remains kill-switched. Verify and commit. Use a POS-specific paid creation method on InvoiceService; leave createForApprovedOrder() unchanged. Validate missing/inactive seller before financial writes (503/422). Inject an exception after Order persists and before Payment using a test-only Order-created listener; assert no Order, Invoice, Payment, stock, hold or audit changes. Positive discounts require permission and reason, integer half-up and audit. Distinguish 422 key conflict from 409 PRICE_CHANGED. Run the focused and affected legacy suites; commit `feat(pos): implement task 15 implement atomic idempotent cash checkout and stock locking`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S2,S4; `OrderCreationService.php`, `PaymentService.php`, `InvoiceService.php`, `Order/Invoice/Payment` models and migrations; unique order_items `(order_id,product_id)`; Context7 Laravel 11 transaction retry docs (not runtime evidence).

## WHY THIS APPROACH
Complexity: deep. Justification: financial atomicity, stock race, idempotency and canonical ledger.

## SANDWICH CONTEXT
[CRITICAL: payment, invoice, order, stock, audit and hold consume together or none do.]
You are implementing POS cash checkout.
Files in scope: `apps/api/database/migrations/2026_11_29_000006_create_pos_sales.php`, `apps/api/app/Models/PosSale.php`, `apps/api/app/Services/PosCheckoutService.php`, `apps/api/app/Services/PosCartPricing.php`, `apps/api/app/Services/InvoiceService.php`, `apps/api/app/Http/Controllers/PosCheckoutController.php`, `apps/api/app/Http/Requests/StorePosCheckoutRequest.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosCheckoutTest.php`.
Available after: T14,T11,T4.
Architecture rule: no B2B order/payment lifecycle reuse; canonical ledger source=pos.
[RESTATE: payment, invoice, order, stock, audit and hold consume together or none do.]

## DELIVERABLE
Given valid cash request, When POST checkout, Then exactly one paid sale and stock decrement; invalid/replayed cases satisfy scenarios.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: 1–9999 qty, authoritative price, lock order, integer money, key replay, stable codes, atomicity, unique line merging.
Must-not-have: stock below zero, B2B credit/delivery, unguarded write.
Open question risks: global unique key namespacing and retries need proof; SQLite is not race proof.
Rollback note: default-off gate retains records.

## STOP CONDITIONS
Done when serial feature tests pass and no partial writes occur; concurrent proof is T26 only.

---

### Task 16: Add verified non-cash checkout and reusable-reference protection [depends: T15,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Transfer terverifikasi (`pos_spec_27`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given keranjang valid dan user berizin `kasir_verify:edit` / When checkout bank_transfer dengan referensi "TRX-123", nominal terverifikasi sama dengan total server, dan verifikasi dinyatakan / Then satu pembayaran final dibuat dengan metode bank_transfer; referensi eksternal, aktor dan waktu verifikasi tersimpan; tidak mengklaim konfirmasi gateway
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: satu pembayaran final dibuat dengan metode bank_transfer; referensi eksternal, aktor dan waktu verifikasi tersimpan; tidak mengklaim konfirmasi gateway is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_27`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_27` to verify PASS, then refactor while green.

4. Write failing test for: Referensi verifikasi dipakai ulang (`pos_spec_28`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given referensi eksternal (dinormalisasi trim dan case) pernah dipakai untuk metode yang sama, termasuk penjualan yang direfund / When kasir memakai referensi itu untuk penjualan berbeda / Then 409 REFERENCE_REUSED tanpa catatan finansial tambahan; retry idempotent transaksi asli tetap replay
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 409 REFERENCE_REUSED tanpa catatan finansial tambahan; retry idempotent transaksi asli tetap replay is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_28`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_28` to verify PASS, then refactor while green.

7. Write failing test for: Non-tunai tanpa verifikasi (`pos_spec_29`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: When checkout bank_transfer tanpa referensi/verifikasi / Then 422 dan tidak ada Order/Invoice/Payment/stok berubah
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada Order/Invoice/Payment/stok berubah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_29`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_29` to verify PASS, then refactor while green.

10. Write failing test for: Dana diterima tetapi harga/stok berubah (`pos_spec_30`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given dana non-tunai terverifikasi untuk total lama / When harga/stok/total berubah sebelum finalisasi / Then 409 untuk harga/total atau 422 untuk stok, penjualan tidak final dan tidak ada stok/Payment; staf harus rekonsiliasi dana di luar sistem
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 409 untuk harga/total atau 422 untuk stok, penjualan tidak final dan tidak ada stok/Payment; staf harus rekonsiliasi dana di luar sistem is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_30`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_30` to verify PASS, then refactor while green.

13. Write failing test for: Nominal verifikasi tidak sama dengan total server (`pos_spec_31`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given non-tunai dengan nominal terverifikasi berbeda dari total server / When checkout / Then 422 tanpa catatan finansial
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 tanpa catatan finansial is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_31`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_31` to verify PASS, then refactor while green.

16. Write failing test for: Verifikator tanpa izin (`pos_spec_32`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given user tanpa `kasir_verify:edit` / When menyatakan terverifikasi / Then 403
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 403 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
17. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_32`
18. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_32` to verify PASS, then refactor while green.

19. Complete task within scope: Extend checkout service with actor self-verification permission, existing allowed payment methods, mandatory reference and exact verified amount, normalized method+reference uniqueness; verify changed price/stock leaves draft/hold and no sale. Commit. Verification = authorized cashier explicitly attests they checked the official channel, with method, reference and exact amount. Persist actor/time/reference; no gateway, no claimed provider proof. Match normalized method+reference even for refunded sales; replay before duplicate check; no ledger change on failure or price/stock conflict. Run the focused and affected legacy suites; commit `feat(pos): implement task 16 add verified noncash checkout and reusablereference protection`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S5; `PaymentService.php`, StorePaymentRequest, Payment model, RBAC middleware patterns, POS checkout task.

## WHY THIS APPROACH
Complexity: deep. Justification: verified money and reference uniqueness are financially sensitive.

## SANDWICH CONTEXT
[CRITICAL: no non-cash payment is finalized without same-actor verification of exact server total.]
You are adding verified non-cash payments.
Files in scope: `apps/api/database/migrations/2026_11_29_000007_add_pos_payment_verification.php`, `apps/api/app/Services/PosCheckoutService.php`, `apps/api/app/Models/PosSale.php`, `apps/api/app/Http/Requests/StorePosCheckoutRequest.php`, `apps/api/app/Http/Controllers/PosCheckoutController.php`, `apps/api/tests/Feature/PosVerifiedPaymentTest.php`.
Available after: T15,T2.
Architecture rule: no gateway claims; verified metadata only.
[RESTATE: no non-cash payment is finalized without same-actor verification of exact server total.]

## DELIVERABLE
Given verified noncash, When checkout succeeds, Then one payment records reference/actor/time; invalid verification causes no writes.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: permission precedes validation, normalized uniqueness across refunded refs, idempotent replay priority.
Must-not-have: fake gateway confirmation or supervisor override.
Open question risks: no new payment method outside currently allowed existing set without approval.
Rollback note: disable POS writes; never release used references.

## STOP CONDITIONS
Done when positive and negative verification/reference tests pass.

---

### Task 17: Implement POS walk-in and existing-outlet buyer metadata [depends: T16,T4]

## OBJECTIVE
Steps:
1. Write failing test for: Walk-in (`pos_spec_33`).
   Test file: `apps/api/tests/Feature/PosBuyerTest.php`
   Level: integration
   Test intent: Given tidak ada pembeli dipilih / When checkout / Then Order.outlet_id = outlet POS, metadata customer_type=walk_in
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Order.outlet_id = outlet POS, metadata customer_type=walk_in is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_33`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_33` to verify PASS, then refactor while green.

4. Write failing test for: Outlet pembeli dipilih (`pos_spec_34`).
   Test file: `apps/api/tests/Feature/PosBuyerTest.php`
   Level: integration
   Test intent: Given outlet aktif id 7 bukan outlet teknis / When checkout / Then metadata customer_outlet_id=7; Order.outlet_id tetap outlet POS; penjualan tidak masuk skor/segmentasi/kredit outlet 7 (A5)
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: metadata customer_outlet_id=7; Order.outlet_id tetap outlet POS; penjualan tidak masuk skor/segmentasi/kredit outlet 7 (A5) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_34`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_34` to verify PASS, then refactor while green.

7. Write failing test for: Outlet pembeli tidak aktif, tidak ada, atau outlet teknis (`pos_spec_35`).
   Test file: `apps/api/tests/Feature/PosBuyerTest.php`
   Level: integration
   Test intent: When checkout dengan id tersebut / Then 422 dan tidak ada data yang ditulis
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada data yang ditulis is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_35`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_35` to verify PASS, then refactor while green.

10. Complete task within scope: Add buyer metadata validation and technical outlet resolution to POS checkout without treating buyer as credit customer. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 17 implement pos walkin and existingoutlet buyer metadata`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6; Outlet model and shared rule from T4; checkout request/service; schema foundation T1.

## WHY THIS APPROACH
Complexity: standard. Justification: metadata buyer and canonical seller outlet differ intentionally.

## SANDWICH CONTEXT
[CRITICAL: orders.outlet_id always identifies protected POS seller, never the buyer.]
You are adding POS buyer handling.
Files in scope: `apps/api/database/migrations/2026_11_29_000008_add_pos_buyer_metadata.php`, `apps/api/app/Services/PosCheckoutService.php`, `apps/api/app/Models/PosSale.php`, `apps/api/app/Http/Requests/StorePosCheckoutRequest.php`, `apps/api/tests/Feature/PosBuyerTest.php`.
Available after: T16,T4.
Architecture rule: no credit, score or segmentation linkage to buyer outlet.
[RESTATE: orders.outlet_id always identifies protected POS seller, never the buyer.]

## DELIVERABLE
Given walk-in/outlet buyer, When checkout, Then seller outlet and buyer metadata are distinct and validated.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: active existing nontechnical outlet only; optional walk-in fields validated.
Must-not-have: new customer table or B2B credit effects.
Open question risks: technical seller flag/config identified in T1.
Rollback note: keep metadata and ledger.

## STOP CONDITIONS
Done when both buyer variants and invalid outlets pass.

---

### Task 18: Build POS history, invoice access and browser-ready receipt/PDF [depends: T17,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Cetak ulang (`pos_spec_39`).
   Test file: `apps/api/tests/Feature/PosInvoiceReceiptTest.php`
   Level: integration
   Test intent: Given a finalized POS sale / When an authorized reader initiates reprint / Then returned receipt data is marked "SALINAN", exactly one audit event records actor and sale, and original Order, OrderItems, Invoice, Payment, PosSale and stock snapshots remain unchanged.
   Exercise through: the real source-authorized Laravel reprint endpoint, receipt payload and database. Keep the browser-print action separate from financial state.
   Test doubles: none for authorization, receipt semantics, audit or database.
   Expected RED: the reprint path lacks the copy marker or audit event before this slice; assert both and unchanged financial rows.
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_39`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_39` to verify PASS, then refactor while green.

4. Write failing test for: Source-aware invoice authorization (`pos_invoice_auth`).
   Test file: `apps/api/tests/Feature/PosInvoiceReceiptTest.php`
   Level: integration
   Test intent: Given kasir:read without invoices:read and a legacy invoices:read control / When fetching generic list and POS/B2B detail/PDF / Then generic list stays B2B-only, cashier accesses POS only, and B2B authorization remains unchanged
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: generic list stays B2B-only, cashier accesses POS only, and B2B authorization remains unchanged is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_invoice_auth`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_invoice_auth` to verify PASS, then refactor while green.

7. Complete task within scope: Add POS sale history, invoice source exposure and `kasir:read`/admin/finance authorization; reuse invoice PDF. Provide receipt service/data for client HTML print; audit reprint. Verify no endpoint contract change; commit. Keep generic invoice index B2B-only before pagination; change detail/PDF authorization after identifying the order source without weakening B2B permissions. Assert kasir:read alone succeeds for POS. Use the canonical A4 PDF and render POS buyer metadata rather than seller as customer. Run the focused and affected legacy suites; commit `feat(pos): implement task 18 build pos history invoice access and browserready receiptpdf`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S7,S10; `InvoiceController.php`, `PdfGeneratorService.php`, Invoice routes, invoice detail/PDF parity/auth tests, ReceiptService.php (currently creates payment receipt reference only).

## WHY THIS APPROACH
Complexity: standard. Justification: access control spans POS history and existing invoice/PDF paths.

## SANDWICH CONTEXT
[CRITICAL: POS history is separate; canonical Invoice remains the only receipt/PDF data source.]
You are implementing POS history and receipts.
Files in scope: `apps/api/app/Http/Controllers/PosHistoryController.php`, `apps/api/app/Http/Controllers/InvoiceController.php`, `apps/api/app/Services/PosReceiptService.php`, `apps/api/app/Http/Middleware/AuthorizeInvoiceSource.php`, `apps/api/resources/views/invoices/pdf.blade.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosInvoiceReceiptTest.php`.
Available after: T17,T2.
Architecture rule: generic `/invoices` list remains B2B; reprint is read-only/audited.
[RESTATE: POS history is separate; canonical Invoice remains the only receipt/PDF data source.]

## DELIVERABLE
Given POS sale, When history/invoice/receipt is opened, Then canonical invoice data renders and authorized user can reprint.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: 58,80,A4 browser print data, existing invoice PDF, 404/authorization safety.
Must-not-have: new invoice ledger or printer service.
Open question risks: PDF authorization must preserve existing admin/finance behavior.
Rollback note: read-only history/PDF can remain available while writes disabled.

## STOP CONDITIONS
Done when route and PDF parity/authorization tests pass.

---

### Task 19: Implement immutable full refund with audited restock [depends: T18,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Refund penuh (`pos_spec_40`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given transaksi POS Paid dengan 2 unit barang dan Payment 90000 / When pemegang izin refund mencatat pengembalian dana penuh, alasan "Salah barang", referensi teks pengembalian (wajib juga untuk tunai), dan 1 unit kembali layak jual; nominal diturunkan dari Payment asli / Then nominal refund tepat 90000 dan stok bertambah 1; audit menyimpan aktor, waktu, transaksi asli, alasan, referensi, dan qty yang dikembalikan; Payment asli tetap tercatat dan invoice menunjukkan status refund tanpa membentuk piutang
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: nominal refund tepat 90000 dan stok bertambah 1; audit menyimpan aktor, waktu, transaksi asli, alasan, referensi, dan qty yang dikembalikan; Payment asli tetap tercatat dan invoice menunjukkan status refund tanpa membentuk piutang is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_40`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_40` to verify PASS, then refactor while green.

4. Write failing test for: Refund tanpa barang kembali (`pos_spec_42`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given refund penuh valid / When kasir mencatat 0 unit layak jual untuk semua item / Then refund tercatat, tanpa perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: refund tercatat, tanpa perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_42`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_42` to verify PASS, then refactor while green.

7. Write failing test for: Kuantitas restock melebihi penjualan (`pos_spec_43`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given transaksi menjual 2 unit produk / When refund meminta restock 3 unit / Then 422 dan tidak ada perubahan stok atau refund
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada perubahan stok atau refund is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_43`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_43` to verify PASS, then refactor while green.

10. Write failing test for: Refund dua kali (`pos_spec_44`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given an already-refunded sale with one unit actually restocked and a saved original Payment snapshot / When the same key and payload are retried, then a different key is submitted / Then the first returns the original result and the second returns 409; after each request there is exactly one PosRefund and refund audit event, no further stock increase, and no changes to the original Payment or duplicate financial rows.
   Exercise through: the real Laravel refund endpoint and database, snapshotting stock after the original success and before each repeat.
   Test doubles: none for refund orchestration, idempotency, stock or database.
   Expected RED: the existing refund handler lacks replay or already-refunded conflict behavior; status/identity assertions detect this, while persisted snapshots catch repeated side effects.
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_44`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_44` to verify PASS, then refactor while green.

13. Write failing test for: Refund tanpa izin (`pos_spec_45`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Then 403
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 403 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_45`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_45` to verify PASS, then refactor while green.

16. Write failing test for: Refund transaksi B2B lewat endpoint POS (`pos_spec_46`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Then 404/422 (hanya source=pos)
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 404/422 (hanya source=pos) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
17. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_46`
18. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_46` to verify PASS, then refactor while green.

19. Write failing test for: Refund tanpa alasan (`pos_spec_47`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Then 422
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
20. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_47`
21. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_47` to verify PASS, then refactor while green.

22. Complete task within scope: Implement PosRefundService with immutable PosRefund, exact amount from original completed Payment, one full refund per POS sale, reason/reference actor/time and per-item 0..sold restock qty; use lock transaction, retain original Payment, status `Refunded`/`refunded`, audited event; enforce POS only. Verify and commit. Full-only amount derived from original Payment; require reason and reference including cash. Record and restock only explicitly returned sellable qty 0..sold in the same transaction using stable product lock order. Same key replay; different key 409. Keep original Payment untouched. Run the focused and affected legacy suites; commit `feat(pos): implement task 19 implement immutable full refund with audited restock`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S8,D8; `Payment`, `Invoice`, `Order` status model; generic Order/invoice consumers from T3/T5/T6; DB status constraint audit (none for these columns).

## WHY THIS APPROACH
Complexity: deep. Justification: immutable finance, stock reversal and retry/race safety.

## SANDWICH CONTEXT
[CRITICAL: original Payment remains unchanged; one immutable full refund is the source of reversal.]
You are implementing POS full refund.
Files in scope: `apps/api/database/migrations/2026_11_29_000009_create_pos_refunds.php`, `apps/api/app/Models/PosRefund.php`, `apps/api/app/Models/Invoice.php`, `apps/api/app/Services/PosRefundService.php`, `apps/api/app/Http/Controllers/PosRefundController.php`, `apps/api/app/Http/Requests/StorePosRefundRequest.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosRefundTest.php`.
Available after: T18,T2.
Architecture rule: POS-only full refund, no partial money refund, one atomic restock decision.
[RESTATE: original Payment remains unchanged; one immutable full refund is the source of reversal.]

## DELIVERABLE
Given approved refund, When submitted, Then original payment retained and full refund/restock recorded once.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: reason/reference, 0..sold restock qty, source guard, idempotent replay, refunded statuses.
Must-not-have: delete original ledger, partial financial refund, B2B refund.
Open question risks: analytics/status consumers receive `Refunded`; all known consumers are filtered in preceding tasks.
Rollback note: keep immutable refund records; disable writes, never schema rollback after use.

## STOP CONDITIONS
Done when refund happy/error cases pass; race proof belongs in T26.

---

### Task 20: Add client POS API contract and isolated in-memory dummy/live store [depends: T18,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Checkout di dummy mode (`pos_spec_57`).
   Test file: `apps/web/src/app/kasir/posStore.test.ts`
   Level: unit
   Test intent: Given dummy aktif / When checkout / Then data berubah hanya di store memori, tanpa request ke API POS, dan hilang saat toggle/refresh
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: data berubah hanya di store memori, tanpa request ke API POS, dan hilang saat toggle/refresh is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_57`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_57` to verify PASS, then refactor while green.

4. Write failing test for: Live setelah dummy (`pos_spec_58`).
   Test file: `apps/web/src/app/kasir/posStore.test.ts`
   Level: unit
   Test intent: When dummy dimatikan / Then riwayat/keranjang live hanya dari API; tidak ada baris dummy
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: riwayat/keranjang live hanya dari API; tidak ada baris dummy is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_58`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_58` to verify PASS, then refactor while green.

7. Write failing test for: Keranjang saat toggle (`pos_spec_59`).
   Test file: `apps/web/src/app/kasir/posStore.test.ts`
   Level: unit
   Test intent: Given keranjang aktif di dummy / When mode dialihkan / Then keranjang dikosongkan setelah konfirmasi; logout atau ganti akun tidak memulihkan keranjang akun sebelumnya; respons lookup yang terlambat dari mode lama diabaikan
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: keranjang dikosongkan setelah konfirmasi; logout atau ganti akun tidak memulihkan keranjang akun sebelumnya; respons lookup yang terlambat dari mode lama diabaikan is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_59`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_59` to verify PASS, then refactor while green.

10. Complete task within scope: Define typed `/kasir/*` API client and session/mode/account-scoped store, stale-request cancellation/generation guards, no dummy writes; verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 20 add client pos api contract and isolated inmemory dummylive store`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S11; `apps/web/src/dummy/{useDummyStore,mutations,rbac}.ts`; `apps/web/src/lib/api.ts`; existing dummy-mode and invoice tests.

## WHY THIS APPROACH
Complexity: standard. Justification: frontend mode/auth lifecycle state must be independent of live backend mutations.

## SANDWICH CONTEXT
[CRITICAL: dummy mode never sends POS writes and never leaks data into live mode.]
You are building POS FE state/API contract.
Files in scope: `apps/web/src/app/kasir/api.ts`, `apps/web/src/app/kasir/posStore.ts`, `apps/web/src/app/kasir/posStore.test.ts`.
Available after: T18,T2 (contract anchored in backend task).
Architecture rule: clear/cart-scope on mode/user transition and ignore stale async responses.
[RESTATE: dummy mode never sends POS writes and never leaks data into live mode.]

## DELIVERABLE
Given mode/account transitions, When state/actions execute, Then no cross-mode or cross-account cart/data leak occurs.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: zero API write mock calls in dummy; verify live-only records and stale-response guard.
Must-not-have: new offline queue or API writes from dummy.
Open question risks: none.
Rollback note: disable POS nav and server writes.

## STOP CONDITIONS
Done when state/API unit tests pass.

---

### Task 21: Build Kasir transaction entry, lookup, cart and discount UI [depends: T20,T13,T16,T17,T2]

## OBJECTIVE
Steps:
1. Write failing test for: Scan barcode menambah produk (`pos_spec_01`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given produk "Teh Botol" aktif, barcode "0123456789012", stok 10 / When kasir memindai "0123456789012" / Then keranjang berisi "Teh Botol" qty 1 dan nol di depan tidak hilang
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: keranjang berisi "Teh Botol" qty 1 dan nol di depan tidak hilang is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_01`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_01` to verify PASS, then refactor while green.

4. Write failing test for: Scan berulang yang disengaja menaikkan qty (`pos_spec_02`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given keranjang berisi "Teh Botol" qty 1 / When barcode yang sama dipindai lagi / Then qty menjadi 2 (tidak ada baris duplikat)
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: qty menjadi 2 (tidak ada baris duplikat) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_02`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_02` to verify PASS, then refactor while green.

7. Write failing test for: Barcode tidak dikenal (`pos_spec_03`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given tidak ada produk dengan kode "999" / When "999" dipindai / Then tampil "Produk tidak ditemukan" dan keranjang tidak berubah
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: tampil "Produk tidak ditemukan" dan keranjang tidak berubah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_03`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_03` to verify PASS, then refactor while green.

10. Write failing test for: Qty melebihi stok (`pos_spec_05`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given stok "Teh Botol" = 2 dan keranjang qty 2 / When kasir menambah qty menjadi 3 / Then ditolak dengan pesan stok tersisa 2
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: ditolak dengan pesan stok tersisa 2 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_05`
12. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_05` to verify PASS, then refactor while green.

13. Write failing test for: Pasca-checkout (`pos_spec_36`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given checkout berhasil / Then layar menampilkan nomor invoice, total, metode, tautan ke /invoices/{id}, tombol cetak struk dan unduh PDF
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: layar menampilkan nomor invoice, total, metode, tautan ke /invoices/{id}, tombol cetak struk dan unduh PDF is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_36`
15. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_36` to verify PASS, then refactor while green.

16. Complete task within scope: Show invoice number, total, method, canonical invoice link and enabled receipt/PDF actions from T18 data. Implement accessible desktop/tablet entry/cart UI with server errors/review flow, permission-gated transaction discount, walk-in/existing outlet selection, cash and noncash submission; preserve cart on recoverable 409/422. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 21 build kasir transaction entry lookup cart and discount ui`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S2,S4-S6; Sidebar/nav; `apps/web/src/app/{orders,payments}` patterns; POS API/store T20; Next.js 16.3.4 docs URL exact-version returned 200, not runtime proof.

## WHY THIS APPROACH
Complexity: deep. Justification: core cashier workflow and permission/server conflict handling.

## SANDWICH CONTEXT
[CRITICAL: client price is expectation only; final total and permission enforcement are server-authoritative.]
You are implementing Kasir transaction entry.
Files in scope: `apps/web/src/app/kasir/page.tsx`, `apps/web/src/app/kasir/components/Cart.tsx`, `apps/web/src/app/kasir/components/ProductSearch.tsx`, `apps/web/src/app/kasir/components/DiscountControl.tsx`, `apps/web/src/app/kasir/page.test.tsx`.
Available after: T20,T13,T16,T17,T2.
Architecture rule: canonical API/store; no local fabricated confirmation in live mode.
[RESTATE: client price is expectation only; final total and permission enforcement are server-authoritative.]

## DELIVERABLE
Given cashier, When cart/checkout interaction occurs, Then UI accurately expresses server cart state, tender and permissions.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: integer-friendly currency display, accessible controls, loading/error/review states, no manual price.
Must-not-have: tax, item discounts, direct payment confirmation.
Open question risks: exact device layout remains responsive desktop/tablet design choice.
Rollback note: hide nav and reject writes.

## STOP CONDITIONS
Done when component tests cover search/cart/discount/checkout affordances and no UI regression.

---

### Task 22: Build holds, history, refund and device settings screens [depends: T21,T14,T18,T19,T2]

## OBJECTIVE
Steps:
1. Write failing test for: Cetak struk 80 mm dari browser (`pos_spec_37`).
   Test file: `apps/web/src/app/kasir/settings-receipt.test.tsx`
   Level: integration
   Test intent: Given pengaturan ukuran 80 mm / When pratinjau/cetak / Then HTML khusus dengan lebar 80 mm dan CSS cetak; tanpa layanan lokal
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: HTML khusus dengan lebar 80 mm dan CSS cetak; tanpa layanan lokal is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_37`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_37` to verify PASS, then refactor while green.

4. Write failing test for: Printer tidak tersedia (`pos_spec_38`).
   Test file: `apps/web/src/app/kasir/settings-receipt.test.tsx`
   Level: integration
   Test intent: When dialog cetak dibatalkan atau tidak ada printer / Then transaksi tetap final; struk dapat dicetak ulang dari Riwayat
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: transaksi tetap final; struk dapat dicetak ulang dari Riwayat is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_38`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_38` to verify PASS, then refactor while green.

7. Write failing test for: Full refund controls (`pos_refund_ui`).
   Test file: `apps/web/src/app/kasir/refund.test.tsx`
   Level: integration
   Test intent: Given refund permissions and a POS history entry / When opening the full refund dialog / Then allowed users can provide reason, reference and sellable return counts; unauthorized users cannot submit
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: allowed users can provide reason, reference and sellable return counts; unauthorized users cannot submit is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/refund.test.tsx --runInBand -t pos_refund_ui`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/refund.test.tsx --runInBand -t pos_refund_ui` to verify PASS, then refactor while green.

10. Write failing test for: Supported sizes and isolated preferences (`pos_paper_preferences`).
   Test file: `apps/web/src/app/kasir/settings-receipt.test.tsx`
   Level: integration
   Test intent: Given two different devices or users / When setting paper width / Then 58/80/A4 print from one invoice and preferences stay device/user scoped
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: 58/80/A4 print from one invoice and preferences stay device/user scoped is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_paper_preferences`
12. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_paper_preferences` to verify PASS, then refactor while green.

13. Complete task within scope: Build hold/resume/history/refund/settings pages and post-checkout receipt preview/action (transaction page created by T21) and shared permission/empty/loading/error states. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 22 build holds history refund and device settings screens`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S3,S7,S8,S10,S12; POS APIs from T14,T18,T19; existing invoice routes and UI.

## WHY THIS APPROACH
Complexity: standard. Justification: POS supporting screens share navigation/data contracts but separate from transaction entry.

## SANDWICH CONTEXT
[CRITICAL: holds are owner-only; finalized-sale refund is full-only and audited.]
You are building POS secondary workflows.
Files in scope: `apps/web/src/app/kasir/holds/page.tsx`, `apps/web/src/app/kasir/history/page.tsx`, `apps/web/src/app/kasir/settings/page.tsx`, `apps/web/src/app/kasir/components/Receipt.tsx`, `apps/web/src/app/kasir/receipt-print.css`, `apps/web/src/app/kasir/page.tsx`, `apps/web/src/app/kasir/settings-receipt.test.tsx`, `apps/web/src/app/kasir/refund.test.tsx`.
Available after: T21,T14,T18,T19,T2.
Architecture rule: server authorization authoritative; reprint and history do not mutate ledger.
[RESTATE: holds are owner-only; finalized-sale refund is full-only and audited.]

## DELIVERABLE
Given existing holds/sales, When cashier browses/manages them, Then ownership, source and permission constraints hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: 58/80/A4 settings; no auto-expiry; copy label; refund full only.
Must-not-have: receipt direct hardware integration or partial refunds.
Open question risks: camera package remains separate optional task.
Rollback note: routes/nav may be disabled while historical data remains.

## STOP CONDITIONS
Done when all screen tests pass.

---

### Task 23: Implement deterministic USB HID/manual scan and safe optional camera [depends: T21] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Kamera ditolak (conditional camera slice; omit as not shipped if compatibility fails) (`pos_spec_60`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given izin kamera ditolak atau konteks tidak aman / Then tampil pesan jelas dan input manual/HID tetap berfungsi
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: tampil pesan jelas dan input manual/HID tetap berfungsi is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_60`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_60` to verify PASS, then refactor while green.

4. Write failing test for: Scanner HID mengetik cepat lalu Enter (`pos_spec_61`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given fokus pada kolom lookup / When scanner mengetik kode lengkap dan mengakhirinya dengan Enter / Then nilai utuh dikonsumsi sekali dan input dibersihkan, tanpa deteksi berdasarkan kecepatan karakter
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: nilai utuh dikonsumsi sekali dan input dibersihkan, tanpa deteksi berdasarkan kecepatan karakter is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_61`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_61` to verify PASS, then refactor while green.

7. Write failing test for: Enter kosong tidak menambah qty (`pos_spec_62`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given kode sudah dikonsumsi dan input dikosongkan / When Enter kedua datang tanpa kode baru / Then diabaikan; kode lengkap yang dikirim ulang, termasuk saat lookup pertama masih menunggu, tetap dihitung sebagai scan berikutnya
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: diabaikan; kode lengkap yang dikirim ulang, termasuk saat lookup pertama masih menunggu, tetap dihitung sebagai scan berikutnya is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_62`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_62` to verify PASS, then refactor while green.

10. Write failing test for: Kamera melihat barcode sama pada beberapa frame (conditional camera slice; omit as not shipped if compatibility fails) (`pos_spec_63`).
   Test file: `apps/web/src/app/kasir/scanner.test.ts`
   Level: integration
   Test intent: Given sesi kamera telah menerima satu kode / When decoder mengirim kode yang sama lagi dari sesi itu / Then qty tidak bertambah sampai kasir menekan "Scan lagi"; kamera berhenti saat dialog ditutup atau mode berganti
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: qty tidak bertambah sampai kasir menekan "Scan lagi"; kamera berhenti saat dialog ditutup atau mode berganti is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_63`
12. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/scanner.test.ts --runInBand -t pos_spec_63` to verify PASS, then refactor while green.

13. Complete task within scope: Implement HID/manual robust input and session de-dup; camera is optional and only add `@zxing/browser` as final work in this task after verifying installed React/Next compatibility and target device; record unresolved compatibility and keep core path independent. Verify and commit. HID is a focused string-input Enter submission, no speed heuristic. Queue separate complete scans during pending lookup. Camera cases are conditional on optional target-device/compatibility spike; if deferred, record both scenarios as not shipped, not passed. Run the focused and affected legacy suites; commit `feat(pos): implement task 23 implement deterministic usb hidmanual scan and safe optional camera`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S12; Next 16.3.4/React 18.3.1 manifests; target-device/package compatibility unverified; `@zxing/browser` documentation previously inspected but no runtime device proof.

## WHY THIS APPROACH
Complexity: standard. Justification: timing, duplicate suppression and media permission boundary.

## SANDWICH CONTEXT
[CRITICAL: camera is optional; manual/HID lookup remains fully functional without camera dependencies or permissions.]
You are implementing scanner interactions.
Files in scope: `apps/web/src/app/kasir/components/ScannerInput.tsx`, `apps/web/src/app/kasir/components/ProductSearch.tsx`, `apps/web/package.json` (only if optional camera ships), `package-lock.json` (modify only if optional camera ships), `apps/web/src/app/kasir/scanner.test.ts`. If camera compatibility is not verified and the feature is deferred, do not change package manifests or lockfile.
Available after: T21.
Architecture rule: every scan source uses same lookup; no speed-heuristic to distinguish HID.
[RESTATE: camera is optional; manual/HID lookup remains fully functional without camera dependencies or permissions.]

## DELIVERABLE
Given HID/manual/camera input, When code is consumed, Then repeat/empty/error behavior follows spec.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: preserve leading zeroes; same code frame suppressed until Scan Again; stop camera on close/mode switch.
Must-not-have: core dependency on camera, full offline mode.
Open question risks: device/package compatibility unverified; omit camera if compatibility cannot be proven.
Rollback note: disable camera while manual/HID remain.

## STOP CONDITIONS
Done when HID tests pass; camera tests only required if package is included.

---

### Task 24: Document future printer integration boundary [depends: T22] [no-tdd — structural task]

## OBJECTIVE
1. Write `docs/printer-integration.md` describing future browser receipt integration, approved integration seam, supported widths/data source, security/privacy, and explicitly excluded direct ESC/POS/local service/hardware management.
2. Verify links and scope: `rg -n "ESC/POS|58|80|invoice" docs/printer-integration.md`.
3. Commit: `docs(pos): document printer integration boundary`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S7,S12; `apps/web/src/app/kasir/receipt-print.css`; Invoice/PDF contract.

## WHY THIS APPROACH
Complexity: lightweight. Justification: documentation-only nonbehavioral task.

## SANDWICH CONTEXT
[CRITICAL: do not implement or promise local printer hardware support.]
You are documenting a future integration seam.
Files in scope: `docs/printer-integration.md`.
Available after: T22.
Architecture rule: current printing is browser print/PDF only.
[RESTATE: do not implement or promise local printer hardware support.]

## DELIVERABLE
Given future implementer, When document read, Then supported browser print boundary and exclusions are clear.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
[no-tdd — structural task]
Must-have: no direct printer integration implementation.
Must-not-have: ESC/POS, local service or device management in scope.
Open question risks: none.
Rollback note: doc may be revised without data impact.

## STOP CONDITIONS
Done when document exists and link/scope check passes.

---

### Task 25: Add POS route/menu regression and parity verification [depends: T21,T22,T23,T24]

## OBJECTIVE
Steps:
1. Write failing test for: Role tanpa akses (`pos_spec_52`).
   Test file: `apps/web/src/app/kasir/navigation.test.tsx`
   Level: integration
   Test intent: Given user role outlet/supplier/driver/sales / When memanggil endpoint kasir / Then 403 dan menu Kasir tidak tampil di Sidebar
   Exercise through: rendered Sidebar plus HTTP response from companion PosRouteAuthorizationTest.
   Test doubles: session/RBAC fixture and HTTP transport only.
   Expected RED: 403 dan menu Kasir tidak tampil di Sidebar is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_52`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_52` to verify PASS, then refactor while green.

4. Write failing test for: Menu tampil sesuai RBAC (`pos_spec_53`).
   Test file: `apps/web/src/app/kasir/navigation.test.tsx`
   Level: integration
   Test intent: Given admin dengan kasir=edit / Then Sidebar menampilkan Kasir dengan 4 sub-menu sesuai izin
   Exercise through: rendered Sidebar with actual menu resolver.
   Test doubles: session fixture only.
   Expected RED: Sidebar menampilkan Kasir dengan 4 sub-menu sesuai izin is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_53`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_53` to verify PASS, then refactor while green.

7. Write failing test for: Pengaturan tidak dapat dipakai tanpa izin (`pos_spec_64`).
   Test file: `apps/web/src/app/kasir/navigation.test.tsx`
   Level: integration
   Test intent: Given a user with kasir access but no kasir_settings:edit / When opening settings by direct URL or navigation / Then controls are absent, options cannot write browser preferences, and any server settings writer (if present) returns 403
   Exercise through: rendered Sidebar, route guard and settings page.
   Test doubles: session fixture only.
   Expected RED: settings route/control is not capability-gated yet.
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_64`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_64` to verify PASS, then refactor while green.

10. Write failing test for: POS rejects stale JWT (`pos_stale_jwt`).
   Test file: `apps/api/tests/Feature/PosRouteAuthorizationTest.php`
   Level: integration
   Test intent: Given a stale JWT / When requesting any protected POS route / Then auth rejects without persisted effects
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: auth rejects without persisted effects is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_stale_jwt`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_stale_jwt` to verify PASS, then refactor while green.

13. Complete task within scope: Implement permission-aware Sidebar with Transaksi, Tertahan, Riwayat and Pengaturan Perangkat; finance read-only sees Riwayat; settings requires kasir_settings:edit. Keep settings device/user-scoped in browser, do not add a settings API unless it has a spec-backed need. Verify every server endpoint uses auth:api, reject.stale_jwt, appropriate rbac middleware and server-side feature gate on writes; add contract regression only for newly introduced routes. Run focused API/web tests and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 25 add pos routemenu regression and parity verification`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S10-S12; `apps/api/routes/api.php`, RBAC middleware/tests; FE Sidebar and dummy RBAC parity tests.

## WHY THIS APPROACH
Complexity: standard. Justification: cross-layer RBAC contract needs independent integration verification.

## SANDWICH CONTEXT
[CRITICAL: every POS server operation enforces API-side auth, feature gate and granular permission.]
You are verifying POS authorization and navigation.
Files in scope: `apps/api/routes/api.php`, `apps/web/src/components/Sidebar.tsx`, `apps/web/src/app/kasir/layout.tsx`, `apps/web/src/app/kasir/settings/page.tsx`, `apps/web/src/app/kasir/navigation.test.tsx`, `apps/api/tests/Feature/PosRouteAuthorizationTest.php`.
Available after: T21,T22,T23,T24.
Architecture rule: frontend cannot substitute for server authorization.
[RESTATE: every POS server operation enforces API-side auth, feature gate and granular permission.]

## DELIVERABLE
Given each role/path, When request/navigation occurs, Then only assigned capability appears or succeeds.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: unauthorized tests before payload validation; stale JWT, read/edit/granular permissions.
Must-not-have: B2B role expansion.
Open question risks: current auth middleware is known; test legacy behavior.
Rollback note: hide menu + reject writes.

## STOP CONDITIONS
Done when route matrix and FE nav tests pass.

---

### Task 26: Prove POS concurrency, rollback and numbering on PostgreSQL [depends: T15,T16,T19,T25] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Void bersaing dengan checkout (`pos_spec_23`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given satu hold aktif dan checkout serta void dikirim bersamaan / Then tepat satu transisi berhasil; yang kalah 409 tanpa efek finansial/stok
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
2. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_23`
3. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_23` to verify PASS, then refactor while green.

4. Write failing test for: Hold sama difinalisasi lewat dua key (`pos_spec_24`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given dua permintaan checkout konkuren untuk hold yang sama / Then hanya satu yang berhasil; key lain mendapat 409 tanpa menambah catatan atau mengurangi stok
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
5. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_24`
6. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_24` to verify PASS, then refactor while green.

7. Write failing test for: Dua kasir menjual stok terakhir bersamaan (`pos_spec_25`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given stok 1 dan dua checkout bersamaan / Then satu berhasil, satu 422 stok tidak cukup, stok akhir 0 (tidak negatif)
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
8. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_25`
9. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_25` to verify PASS, then refactor while green.

10. Write failing test for: Identical checkout race (`pos_checkout_key_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given same key and payload on two PostgreSQL workers / When requests overlap / Then one checkout commits and one replays its committed response
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
11. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_checkout_key_race`
12. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_checkout_key_race` to verify PASS, then refactor while green.

13. Write failing test for: Duplicate full refund race (`pos_refund_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given two PostgreSQL requests for one refund / When they overlap / Then one refund/restock and correct replay or conflict; Payment unchanged
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
14. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_refund_race`
15. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_refund_race` to verify PASS, then refactor while green.

16. Write failing test for: Noncash reference race (`pos_reference_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given distinct requests with same method and normalized reference / When they overlap / Then one commits, one returns REFERENCE_REUSED and no duplicate Payment exists
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
17. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_reference_race`
18. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_reference_race` to verify PASS, then refactor while green.

19. Write failing test for: Concurrent invoice numbering (`pos_number_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given two distinct valid checkouts with sufficient stock / When they commit concurrently / Then both succeed with distinct invoice/receipt numbers and unique canonical keys
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
20. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_number_race`
21. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_number_race` to verify PASS, then refactor while green.

22. Write PostgreSQL integration verification for forced HTTP checkout rollback (`pos_pg_rollback`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given a valid owned-hold checkout, inject a test-only exception after the Order and its items are persisted and before Payment. Prove the hook reached that point, the HTTP request failed for the injected reason, and a fresh PostgreSQL connection sees no new Order, OrderItem, Invoice, Payment, PosSale or checkout audit, no stock change, and an unchanged, unconsumed hold. Retry the same key with the injection off and assert exactly one commit.
   Exercise through: Laravel HTTP checkout entry point, real transaction and migrated PostgreSQL; commit fixtures before the request and use independent post-request read-back, not an outer test transaction that can mask partial commits.
   Test doubles: deterministic temporary test-only exception; do not mock the checkout service, database, lock or transaction. No provider or network dependency.
   Expected RED: on disposable PostgreSQL, a temporary defect that commits the first ledger write outside the transaction must fail the persisted no-write assertion. T15 may already pass; do not manufacture a failing fixture or commit the defect.
23. Run test — verify FAIL under the controlled rollback mutation only: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_pg_rollback`. Remove the mutation; if T15 already provides rollback and mutation is not performed, record this as additional verification, not a failing baseline.
24. Verify PASS against the unmodified implementation with `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_pg_rollback`; require a positive executed count, actual PostgreSQL and no skip. Refactor test harness while green.

25. Complete task within scope: Subclass `Tests\Feature\Support\PostgresConcurrencyFeatureCase` and add only minimal test-only overlap/failure hooks; setup requires migrated `whatsapp_messages` and `invoice_reminders` and may skip unavailable DB. Add technical seller fixtures, then run the dedicated class and affected legacy suites. Verify actual worker overlap in each race, plus independent read-back in the forced rollback test. SQLite read-back is not concurrency evidence. Commit `test(pos): verify PostgreSQL concurrency and checkout rollback`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S4,S5,S8; `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`; `phpunit.pgsql.xml`; existing Order/Payment/Invoice concurrency tests. SQLite race harness is file-backed retry/read-back only; skipped PostgreSQL is not release proof.

## WHY THIS APPROACH
Complexity: deep. Justification: real locking/idempotency race behavior cannot be established with SQLite.

## SANDWICH CONTEXT
[CRITICAL: PostgreSQL concurrency tests must execute non-skipped to satisfy production release gate.]
You are proving POS database race safety.
Files in scope: `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`, `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`.
Available after: T15,T16,T19,T25.
Architecture rule: no DB/lock/service mocks; use actual PostgreSQL multi-process execution.
[RESTATE: PostgreSQL concurrency tests must execute non-skipped to satisfy production release gate.]

## DELIVERABLE
Given all race contenders, When PostgreSQL requests overlap, Then one consistent terminal ledger state exists. Given forced HTTP checkout failure after a write and before Payment, When the PostgreSQL transaction aborts, Then independent read-back shows the unchanged ledger, stock and hold, and a same-key retry can commit exactly once.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: checkout-vs-void, hold double checkout, last stock, refund twice, reference reuse, invoice numbering, and forced HTTP rollback with independent PostgreSQL read-back; zero required skips.
Must-not-have: use SQLite success to claim concurrent safety.
Open question risks: PostgreSQL availability and CI execution must be verified.
Rollback note: if race fails, keep server kill switch off.

## STOP CONDITIONS
Done only when dedicated PostgreSQL suite is green and non-skipped. Otherwise report blocker, leave POS disabled.

---

### Task 27: Verify real refund-to-dashboard restatement [depends: T5,T19] [test-risk]

## OBJECTIVE
Verification-only for “Refund lintas periode merevisi periode asli” (scenario 49). Add `apps/api/tests/Feature/PosRefundDashboardIntegrationTest.php`: use real checkout/refund/dashboard endpoints and DB. Checkout on Nov 29, verify sale/payment and POS trend totals with B2B control; refund Dec 2 using an approved cashier, reload both periods. Assert original November sales/payment disappear, December never shows a negative sale/payment, B2B unchanged, audit date Dec 2 and original Payment immutable. No query or ledger mocks. Verify the test detects breaking mutations of the refund status update or original-payment source filter; revert mutation before reporting green. If it fails on actual code, fix T5/T19 rather than weakening the test.

Run verification: `cd apps/api && php artisan test --filter PosRefundDashboardIntegrationTest`. Commit `test(pos): prove refund dashboard restatement`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9 scenario 49; `apps/api/app/Services/AnalyticsService.php`; `apps/api/app/Services/PosRefundService.php` (created by T19).

## WHY THIS APPROACH
Complexity: standard. A seeded Refunded row cannot prove the real state transition or month-to-month behavior.

## SANDWICH CONTEXT
[CRITICAL: keep Payment immutable; refund restates the original period.]
Files in scope: `apps/api/tests/Feature/PosRefundDashboardIntegrationTest.php`.
Available after: T5,T19.
[RESTATE: keep Payment immutable; refund restates the original period.]

## DELIVERABLE
Given a real November checkout, When refunded in December, Then November sale/payment are restated and the immutable audit dates the refund in December.
Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: actual public endpoint and persisted rows, fixed clock, both report windows and B2B control.
Must-not-have: payment mutation or compensating negative sale.
Rollback note: keep ledger; disable writes if verification fails.

## STOP CONDITIONS
Done only when the end-to-end assertion passes and is sensitive to removing the exclusion.

---

### Task 28: Verify acceptance and report operator readiness [depends: T26,T27,T5,T6,T7,T8,T9,T10,T11,T12,T18,T19,T25] [test-risk]

## OBJECTIVE
Verification-only: run all focused 67-scenario checks (identify deferred optional camera scenarios separately), SQLite and PostgreSQL migration/legacy suites, Jest and browser acceptance. Run `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter PosPostgresConcurrencyTest`; zero required POS skips and positive test count. Verify default-off HTTP writes have no side effects using T14/T25 tests; do not enable production. Record evidence and commit `docs(pos): record release verification`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec scenarios S1–S13; all focused tests from preceding tasks; rollback plan; verification-before-completion skill; PostgreSQL concurrency harness.

## WHY THIS APPROACH
Complexity: deep. Justification: final operational release gate only after backend, UI, source consumers and PostgreSQL races.

## SANDWICH CONTEXT
[CRITICAL: do not enable POS until every source isolation and PostgreSQL concurrency gate passes non-skipped.]
You are performing the POS launch gate.
Files in scope: `docs/pocket/plans/2026-11-29-kasir-pos-module/release-verification.md`.
Available after: required backend/reporting/auth/concurrency tasks.
Architecture rule: switch stays disabled on any failure; never destructively rollback history.
[RESTATE: do not enable POS until every source isolation and PostgreSQL concurrency gate passes non-skipped.]

## DELIVERABLE
Given all approved scenarios and release gates, When cutover is approved, Then report readiness to the designated operator; deployment config is not changed by this task.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: all 67 scenarios map to test intent; migrations on SQLite/PostgreSQL; non-skipped race gate; dashboard/async/source audit.
Must-not-have: cutover by passing SQLite suite alone; camera/printer hardware requirement.
Open question risks: camera compatibility, pipeline registration and external docs/runtime distinction remain documented.
Rollback note: immediately disable nav and server POS writes, preserve read history/audit/ledger; don't rollback schema after records.

## STOP CONDITIONS
Done only after full acceptance/regression suites and PostgreSQL release gate pass; any skip/failure means kill switch remains off.

---

## Scenario-to-task traceability

| Spec scenario | Primary verification packet |
|---|---|
| 1. Scan barcode menambah produk | T21 |
| 2. Scan berulang yang disengaja menaikkan qty | T21 |
| 3. Barcode tidak dikenal | T21 |
| 4. Produk nonaktif atau supplier tidak aktif | T13 |
| 5. Qty melebihi stok | T21 |
| 6. Harga klien tidak menentukan harga jual | T15 |
| 7. Ekspektasi harga tidak dikirim | T15 |
| 8. Qty tidak valid | T15 |
| 9. Diskon nominal valid | T15 |
| 10. Diskon persen dan batas payable | T15 |
| 11. Diskon melebihi subtotal | T15 |
| 12. Kasir tanpa izin diskon | T15 |
| 13. Tahan keranjang | T14 |
| 14. Lanjutkan keranjang | T14 |
| 15. Akses keranjang tertahan orang lain | T14 |
| 16. Tunai dengan kembalian | T15 |
| 17. Uang diterima kurang | T15 |
| 18. Retry dengan key sama dan payload sama | T15 |
| 19. Key sama, payload berbeda | T15 |
| 20. Harga berubah setelah persetujuan kasir | T15 |
| 21. Produk tidak lagi dapat dijual | T15 |
| 22. Keranjang kosong atau diskon menghasilkan payable nol | T15 |
| 23. Void bersaing dengan checkout | T26 |
| 24. Hold sama difinalisasi lewat dua key | T26 |
| 25. Dua kasir menjual stok terakhir bersamaan | T26 |
| 26. Kegagalan di tengah checkout | T15 |
| 27. Transfer terverifikasi | T16 |
| 28. Referensi verifikasi dipakai ulang | T16 |
| 29. Non-tunai tanpa verifikasi | T16 |
| 30. Dana diterima tetapi harga/stok berubah | T16 |
| 31. Nominal verifikasi tidak sama dengan total server | T16 |
| 32. Verifikator tanpa izin | T16 |
| 33. Walk-in | T17 |
| 34. Outlet pembeli dipilih | T17 |
| 35. Outlet pembeli tidak aktif, tidak ada, atau outlet teknis | T17 |
| 36. Pasca-checkout | T21 |
| 37. Cetak struk 80 mm dari browser | T22 |
| 38. Printer tidak tersedia | T22 |
| 39. Cetak ulang | T18 |
| 40. Refund penuh | T19 |
| 41. Void hold | T14 |
| 42. Refund tanpa barang kembali | T19 |
| 43. Kuantitas restock melebihi penjualan | T19 |
| 44. Refund dua kali | T19 |
| 45. Refund tanpa izin | T19 |
| 46. Refund transaksi B2B lewat endpoint POS | T19 |
| 47. Refund tanpa alasan | T19 |
| 48. Satu penjualan POS | T5 |
| 49. Refund lintas periode merevisi periode asli | T27 |
| 50. Keranjang tertahan | T14 |
| 51. Analitik non-dasbor | T9 |
| 52. Role tanpa akses | T25 |
| 53. Menu tampil sesuai RBAC | T25 |
| 54. Outlet POS tidak ada/ tidak aktif | T15 |
| 55. Order POS di alur B2B | T3 |
| 56. Outlet POS di daftar outlet | T4 |
| 57. Checkout di dummy mode | T20 |
| 58. Live setelah dummy | T20 |
| 59. Keranjang saat toggle | T20 |
| 60. Kamera ditolak | T23 (conditional camera) |
| 61. Scanner HID mengetik cepat lalu Enter | T23 |
| 62. Enter kosong tidak menambah qty | T23 |
| 63. Kamera melihat barcode sama pada beberapa frame | T23 (conditional camera) |
| 64. Pengaturan tidak dapat dipakai tanpa izin | T25 |
| 65. Set barcode | T13 |
| 66. Barcode duplikat | T13 |
| 67. Hasil lookup ganda (SKU sama dengan barcode produk lain) | T13 |

## Plan Summary

| Task | Name | Depends | Complexity | Key verification |
|---|---|---|---|---|
| T1 | Define additive POS foundation and server kill switch | prereq | deep | Packet-specific checks |
| T2 | Synchronize Kasir RBAC catalog and navigation | T1 | standard | Packet-specific checks |
| T3 | Guard B2B Order, invoice, payment, delivery and async mutation paths | T2 | deep | 55 |
| T4 | Protect the technical seller outlet across selectors, deletion and outlet logic | T2 | deep | 56 |
| T5 | Isolate POS in dashboard aggregates and add additive source split | T3,T4 | deep | 48 |
| T6 | Exclude POS invoices from receivables and collection metrics | T3 | standard | Packet-specific checks |
| T7 | Filter geographic and outlet-scoring analytics from POS | T4 | standard | Packet-specific checks |
| T8 | Exclude POS from sales-performance and outlet segmentation | T4 | standard | Packet-specific checks |
| T9 | Exclude POS from forecast and recommendation projections | T4 | standard | 51 |
| T10 | Exclude POS from measurement; preserve credit service | T4 | standard | Packet-specific checks |
| T11 | Preserve POS demand in global stock planning | T3 | standard | Packet-specific checks |
| T12 | Isolate reminders and outbound outlet broadcasts from POS | T3,T4 | standard | Packet-specific checks |
| T13 | Add POS barcode persistence, uniqueness and deterministic lookup | T1 | standard | 4, 65, 66, 67 |
| T14 | Implement owned persisted holds and audited void | T13,T2,T5 | deep | 13, 14, 15, 41, 50 |
| T15 | Implement atomic idempotent cash checkout and stock locking | T14,T11,T4 | deep | 6, 7, 8, 9, 10, 11, 12, 16, 17, 18, 19, 20, 21, 22, 26, 54 |
| T16 | Add verified non-cash checkout and reusable-reference protection | T15,T2 | deep | 27, 28, 29, 30, 31, 32 |
| T17 | Implement POS walk-in and existing-outlet buyer metadata | T16,T4 | standard | 33, 34, 35 |
| T18 | Build POS history, invoice access and browser-ready receipt/PDF | T17,T2 | standard | 39 |
| T19 | Implement immutable full refund with audited restock | T18,T2 | deep | 40, 42, 43, 44, 45, 46, 47 |
| T20 | Add client POS API contract and isolated in-memory dummy/live store | T18,T2 | standard | 57, 58, 59 |
| T21 | Build Kasir transaction entry, lookup, cart and discount UI | T20,T13,T16,T17,T2 | deep | 1, 2, 3, 5, 36 |
| T22 | Build holds, history, refund and device settings screens | T21,T14,T18,T19,T2 | standard | 37, 38 |
| T23 | Implement deterministic USB HID/manual scan and safe optional camera | T21 | standard | 60, 61, 62, 63 |
| T24 | Document future printer integration boundary | T22 | lightweight | Packet-specific checks |
| T25 | Add POS route/menu regression and parity verification | T21,T22,T23,T24 | standard | 52, 53, 64 |
| T26 | Prove POS concurrency, rollback and numbering on PostgreSQL | T15,T16,T19,T25 | deep | 23, 24, 25 |
| T27 | Verify real refund-to-dashboard restatement | T5,T19 | standard | 49 |
| T28 | Verify acceptance and report operator readiness | T26,T27,T5,T6,T7,T8,T9,T10,T11,T12,T18,T19,T25 | deep | Packet-specific checks |
