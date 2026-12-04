# Reviewer A: Master data, customer/outlet, sales channel, credit and receivables

Scope: read-only review of source at HEAD 96362a6. No test, artisan, docker, npm or composer was run. Test evidence below is "file read, not executed by me". Existing audit docs were treated as claims. Approved decisions (POS D1-D8, BD-07, BD-08) are not overridden. Pending ones (BD-01/02/03/05/06/09-12) are not decided here. Anything labelled PROPOSED is not approved.

Notation: `Class::method`, `file:line` (lines approximate where marked ~), API endpoint in backticks.

---
## 1. Product / SKU / barcode master data

### (a) AS-IS
1. List: `GET /admin/products` (`AdminProductListController::index`, menu `admin_products:read`, routes/api.php:105). Single read: `GET /admin/products/{id}` (`AdminProductController::show`) exposes `barcode`; the default `Product` serialization hides it (`Product::$hidden`).
2. Create: `POST /admin/products` (`admin_products:edit`, api.php:107). `StoreProductRequest` requires name, sku (unique), price >= 0; barcode optional (<=64 chars, unique, edge-trimmed through `Product::normalizeCode`). `ProductPriceService::createProduct` writes the product; if initial stock > 0 it mirrors an `ADJUSTMENT` into the stock ledger and audits `product.created`.
3. Metadata edit: `PATCH /admin/products/{id}/details` (`UpdateProductDetailsRequest`, `ProductPriceService::updateDetails`). Row lock; a stock change writes a ledger `ADJUSTMENT` (note "Penyesuaian stok lewat edit produk"); audits `product.updated`. Price is deliberately NOT accepted here.
4. Price: `PATCH /admin/products/{id}` (`updatePrice`). Row lock, writes `product_price_histories` (old/new/changed_by), audits `product.price_changed`. No-op when unchanged.
5. Deactivate: `DELETE /admin/products/{id}` is a soft delete (`deactivate`, audit `product.deactivated`). Reactivation is `is_active=true` through the details endpoint. Hard delete does not exist.
6. Purchasability: `Product::isPurchasable` / `scopePurchasable` = active AND (no supplier OR supplier `subscription_status=active`). Used by B2B `OrderCreationService::prepareProducts` and POS `PosCheckoutService::run`.
7. Barcode: `products.barcode` nullable string, unique (migration 2026_11_29_000004; leading zeros preserved; rollback refused while barcodes exist). POS lookup `GET /pos/lookup` (`PosLookupService::lookup`): exact barcode, then exact SKU, then name search; exact hit is final; non-purchasable returns "unavailable".
8. Order snapshots: `order_items.unit_price` and `product_name_snapshot` are frozen at creation (`persistOrder`, `populateProductSnapshot`), so later price/name edits do not rewrite history.

### (b) Existing controls
- Route gate `rbac:admin_products:*` plus controller `assertAdminOrOwner`.
- Price history and audit on create, price, update, deactivate.
- Stock changes always ledgered (`StockLedgerService::mirror`).
- DB unique on sku and barcode; barcode rollback guard; supplier-gated purchasability.
- Row locks on price/detail edits.

### (c) Exceptions
- Duplicate sku/barcode: 422 by validation, DB unique as backstop.
- Deactivating a product that sits on an open B2B order: allowed. The order keeps its snapshot lines; new orders are refused with "no longer available".
- Barcode of one product equal to the sku of another: lookup returns the barcode owner, with no warning (no cross-column uniqueness).
- Supplier subscription lapses: its products silently become unorderable (B2B and POS); no notification.

### (d) Test evidence (read, not run)
`AdminProductManagementTest`, `AdminProductPriceTest`, `AdminProductShowTest`, `AdminProductListBarcodeTest`, `ProductTest`, `PosBarcodeLookupTest`, `OrderTest::test_inactive_supplier_product_cannot_be_ordered_but_supplierless_product_can`, `AuditCoverageTest`. Audit doc 13 records D-MD-01 as passed (E4); I did not re-verify that.

### (e) Findings
**A-01 (P2) No way to assign a supplier to a product through the API.**
- Expected: master data can set the owning supplier, which drives marketplace visibility and purchasability.
- Actual: `StoreProductRequest` and `UpdateProductDetailsRequest` have no `supplier_id`; `createProduct` and `updateDetails` whitelist no such key; routes/api.php has no supplier CRUD. Admin-created products are always supplier-less.
- Impact: such products are purchasable regardless of any supplier subscription. Whether they appear in `GET /marketplace/products` was NOT VERIFIED (I did not read `MarketplaceController` joins).
- Fix: add supplier assignment (and a supplier master) or document that suppliers are seed/import only.
- Decision: is the supplier a managed master or reference data only?

**A-02 (P3) Barcode and SKU hygiene.**
- No barcode format or check-digit validation (opaque string, by design for POS scanning).
- Uniqueness is case-sensitive, so "ABC" and "abc" coexist.
- No barcode-versus-SKU cross-collision guard.
- Fix: optional normalization and a cross-column check. Decision: are SKU/barcode case-insensitive and may a barcode equal another product's SKU?

**A-03 (P3) Stock editable from the product form with no reason.**
- `updateDetails` accepts `stock_quantity` and ledgers it, but there is no mandatory reason, unlike `POST /admin/stock-movements`.
- Impact: a second, weaker adjustment path. The ledger stays correct, so this is a control-consistency issue only.
- Fix: route stock changes through one reasoned path, or require a note.

**A-04 (P3) No product master attributes beyond name, price, category (free text), description.**
- No UoM or pack size, no cost price, no tax class, no category master.
- Not a defect; a capability gap to confirm against the target business.

### (f) Recommendation: **IMPROVE**
The core lifecycle (price history, soft delete, ledgered stock, snapshot at order) is sound. The gaps are supplier assignment and hygiene.

### (g) Maturity: **3 (Integrated)**
Evidence: audit, ledger and price-history integration; POS and B2B share `isPurchasable`.

---
## 2. Sales Channel concept

### (a) AS-IS
1. What it is: an attribution dimension. `sales_channels(code,name,type,is_active)`, with types `pos_pusat, offline_store, marketplace, direct_sales, whatsapp, distributor, other` (`SalesChannel::TYPES`). It is neither a customer nor a marketplace integration nor a distributor entity.
2. Master CRUD: `GET/POST/PATCH/DELETE /admin/sales-channels` (`SalesChannelController`, gated `admin_products:*`, api.php:84-87). A referenced channel is deactivated instead of deleted, with an audit entry. All writes are audited.
3. B2B assignment: `OrderCreationService::persistOrder` calls `SalesChannelResolver::resolve`. Precedence: outlet `default_sales_channel_id` if active, then `B2B-SALES` (sales rep) or `B2B-OUTLET` (outlet), then NULL. The client value is ignored; a NULL result still accepts the order and audits `order.channel_unresolved`.
4. Override: `PATCH /admin/orders/{id}/sales-channel` (`OrderController::overrideChannel`). Admin/owner, mandatory reason, refuses cancelled and POS orders, audits previous and new channel.
5. POS: `PosCheckoutService::resolveChannel`. The cashier may pass `sales_channel_id` (any active channel), defaulting to `POS-PUSAT`. Options come from `GET /pos/options`.
6. Reading: orders list `include_channel=1` and `sales_channel_id` filter (CH-2). Per-outlet default: `PATCH /admin/outlets/{id}` (`default_sales_channel_id`).
7. UI: the nav item "Sales Channel" (`lib/navigation.ts:71`, key `marketplace`) opens `/sales-channels`, which renders `SalesChannelManager` plus `MarketplaceCatalog` (the supplier/product catalog). `/marketplace` redirects there.

### (b) Controls
- Server-side assignment, immutable on replay, audited override, deactivate-not-delete, unique code regex, outlet default must be an active channel.

### (c) Exceptions
- No active default or source channel: order accepted unattributed and audited.
- Channel renamed or deactivated after use: history keeps the id.
- POS cashier picks a non-POS channel: accepted.

### (d) Tests (read, not run)
`B2bSalesChannelTest` (14 tests: precedence, client value ignored, replay stability, unresolvable channel, override rules, POS refused, legacy NULL, list opt-in/filter), plus POS checkout tests for the default channel.

### (e) Findings
**A-05 (P3) Channel code is both a key and editable, and the resolver depends on two literal codes.**
- `StoreSalesChannelRequest` allows changing `code` and deactivating `B2B-OUTLET` / `B2B-SALES` (`SalesChannelResolver` looks them up by code).
- Impact: renaming or deactivating one silently turns all new orders for that source unattributed. It is audited per order, but no admin warning exists.
- Fix: lock the code or `is_active` of the two system channels, or surface a health warning.

**A-06 (P3) POS channel is not constrained to POS-compatible types.**
- `PosCheckoutRequest` only checks that `sales_channel_id` exists; the service checks only `is_active`. A cashier may tag a POS sale as `B2B-OUTLET`.
- Impact: channel reports (when built) mix sources. `orders.source` remains the reliable B2B/POS split.
- Fix: PROPOSED: restrict POS selection to specific channel types. Decision: SYSTEM_DESIGN section 39 item 4 (does POS need a first-class channel entity) is still open.

**A-07 (P2) Concept conflation in the UI and no channel reporting.**
- The "Sales Channel" menu shares one page and one permission key (`marketplace`) with the internal supplier catalog. SYSTEM_DESIGN section 17 states the catalog is not a sales channel, and section 39 item 1 leaves the naming undecided.
- Channel is captured but there is no sales-by-channel analytic; `AnalyticsService` contains no channel dimension (grep found none). The value exists only as an order-list column and filter.
- Impact: users cannot tell the concepts apart; the captured attribution is not used for decisions.
- Fix: split the supplier catalog and the channel master into separate pages/labels; add a channel breakdown to sales reporting.
- Decision: business owner on terminology (open decision 1).

### (f) Recommendation: **IMPROVE** (separate marketplace from channel; use the data)
### (g) Maturity: **3 (Integrated)** for capture and governance; reporting use is level 1. Overall 3.

---
## 3. Outlet / customer management

### (a) AS-IS
1. Self-registration (public): `POST /auth/register` (`AuthController::registerOutlet`, `RegisterOutletRequest`). One transaction creates a `User` (role `outlet`, active) and an `Outlet` (active, `category=lainnya`, no territory, no credit limit) and returns a JWT. No approval step. The phone is canonicalised and must be unique (`outlets.canonical_phone` unique).
2. Authenticated registration: `POST /outlets` (`OutletController::store`). Any authenticated role except finance can create an active outlet, not linked to a user (`user_id` prohibited).
3. Admin creation: `POST /admin/outlets` (`AdminOutletController::store`). `StoreAdminOutletRequest` requires category (8 values), optional territory, `is_active`. Audits `outlet.created`.
4. Update and activation: `PATCH /admin/outlets/{id}` (`UpdateOutletRequest`: name, phone, category, territory, address, lat/lng, `is_active`, `default_sales_channel_id`). `assertCanManage('outlets')` (BD-07). Audit `outlet.updated`. The UI offers a deactivate confirmation (`apps/web/src/app/admin/outlets/page.tsx:~185`). There is no delete endpoint.
5. Terms: `PUT|POST /admin/outlets/{id}/payment-terms` (1-90 days, default 7, `OutletController::updatePaymentTerms`). Not audited. No UI (`apps/web` has no call to `payment-terms`).
6. Classification: `category` (warung, minimarket, ...) and a computed `score` (`OutletScoringService`: 0.4 volume + 0.3 frequency + 0.3 recency, delivered orders in 90 days).
7. Address and delivery: one address plus lat/lng per outlet. B2B delivery uses that single address (`DeliveryController` ~line 512, `RoutingService`). Only POS delivery carries a per-order address (`pos_delivery_details`).
8. Sales rep path: `GET /sales/outlets` (active, non-technical, own territory) and `POST /sales/orders` (`SalesOrderController::store`, territory binding, `NonTechnicalOutlet` rule).
9. Walk-in vs outlet buyer at POS: `PosCheckoutService::resolveBuyer` (existing non-technical outlet) or walk-in. The optional `walk_in_name` / `walk_in_phone` go to `pos_buyer_details`, one row per POS order, only when supplied (migration 2026_12_03_000002). `PosCheckoutRequest` forbids walk-in fields when an outlet buyer is chosen. Nothing creates an `Outlet`, `User` or any customer record from walk-in data; the only readers of `PosBuyerDetail` are `PosCheckoutService` (checked by grep). The audit payload carries `walk_in_identity_captured` as a flag only.
10. Technical POS seller: an inactive, hidden outlet (`is_pos_seller`) excluded by `nonTechnical()` from outlet CRUD, credit, terms, sales, messaging, and protected from deletion (model event plus FK).

### (b) Controls
- Phone uniqueness by canonical form; `user_id` can never be injected; territory binding for sales; POS seller isolation (two layers); BD-07 granular write authorization; admin create/update audited; walk-in PII kept out of audit, listings, analytics and generic order serializers.

### (c) Exceptions
- Deactivated outlet (`is_active=false`): see A-08.
- Duplicate phone: 422.
- POS buyer outlet inactive: accepted by `resolveBuyer` (it only checks non-technical).
- A POS sale to an outlet buyer does not appear in that outlet's purchase history (`pos_buyer_outlet_id` is referenced only in `PosCheckoutService`). This is consistent with D4/D5 but should be a conscious choice.

### (d) Tests (read, not run)
`OutletTest`, `AdminOutletTest` (46 cases, including deactivate preserving orders), `SalesOutletsTest`, `SalesOrderTest`, `OutletScoringTest`, `PaymentTermTest`, `PosTechnicalOutletBoundaryTest`, `PosTechnicalOutletTest`, `PosTechnicalOutletMessagingTest`, `PosWalkInBuyerTest` (11 cases: no customer/outlet created, blank = absent, outlet+walk-in rejected, replay, PII not in audit/history/orders), frontend `outlets/page.test.tsx`. No test asserts what an inactive outlet may or may not do when ordering.

### (e) Findings
**A-08 (P1) `outlets.is_active` is not enforced when placing B2B orders.**
- Expected: a deactivated outlet cannot place new orders (that is what "Nonaktifkan" implies; the UI text only promises that history is retained).
- Actual: `OrderController::store`, `SalesOrderController::store` and `OrderCreationService::create` never read `is_active`. `StoreSalesOrderRequest` checks existence and non-technical only. `/sales/outlets` hides inactive outlets, but `POST /sales/orders` with the id still works. Deactivating the outlet also does not deactivate its login (`users.is_active` is separate).
- Root cause: the flag was added for listing and filtering and never wired into the order guard.
- Impact: the natural control for a delinquent or closed customer is ineffective. Each order still needs admin approval, which limits the damage.
- Fix: reject in `OrderCreationService::create` (single choke point for outlet, sales and AI-draft execution) and add a test.
- Decision: does "inactive" mean no new orders only, or also no login and no payments/reminders? PROPOSED: block new orders only, keep payments and history.

**A-09 (P2) Unreviewed outlet creation paths.**
- `POST /auth/register` makes an immediately active outlet and user with no approval or verification.
- `POST /outlets` lets any non-finance authenticated user (driver, sales, supplier, kasir, outlet) create orphan active outlets. It is not audited (the admin path is).
- Impact: master-data pollution and phone-number squatting (unique canonical phone blocks the real customer). Ordering by the orphan is not possible (no linked user, no territory), so the risk is data quality.
- Fix: audit both paths; restrict `POST /outlets` to roles that need it or retire it (it is described as a legacy route); decide on an approval state for self-registration.
- Decision: open registration with admin activation, or open and active?

**A-10 (P2) Lifecycle gaps in the customer master.**
- No credit-eligibility flag or approval status (eligibility is implied by the existence of a credit limit row, see section 4).
- Payment-term changes are unaudited and have no UI.
- Only one delivery address per outlet.
- Fix: PROPOSED: audit payment-term changes now; treat multi-address and eligibility as business decisions.

**A-11 (P3) Outlet scoring counts only status `Delivered`.**
- `OutletScoringService` ~line 40 filters `status = Delivered`. Once an order is Paid it leaves the window on the next recalculation.
- Impact: score understates active customers that pay promptly. Recalculation timing was not traced, so impact is unquantified.
- Fix: include Paid and Partially Paid. Decision: is the score meant to measure fulfilment or purchasing?

**A-12 (P3, pending BD-03) Walk-in PII retention.** The data is stored with the order and `restrictOnDelete`, with no purge or anonymisation. The engineering default is consistent with D3. Policy is the owner's (BD-03). No new action from me.

### (f) Recommendation: **FIX** (A-08 and A-09 first; the rest IMPROVE)
### (g) Maturity: **2 (Defined)**
The documented fields and guards exist and are tested, but activation and registration governance and eligibility are not wired into the transaction path.

---
## 4. Credit and receivables

### (a) AS-IS
1. Limit assignment: `PUT|POST /admin/outlets/{id}/credit-limit` (`CreditLimitController::update`, `SetCreditLimitRequest`, `outlets:edit`, `canManage('outlets')`). `limit_amount` numeric >= 0, up to 2 decimals. `CreditLimit::updateOrCreate` (unique `outlet_id`, decimal 14,2). Audit `credit_limit.updated` with the previous value. The technical seller is excluded. There is no admin UI (`apps/web` has no call to `credit-limit` other than the outlet-facing GET; `dummy/coverage.ts` states this).
2. Reading: `GET /credit-limit` (outlet, own) and `GET /admin/outlets/{id}/credit-limit` → `CreditLimitService::summary` (limit, outstanding, available).
3. Consumption (order creation): `OrderCreationService::create` locks the outlet row (line ~39), locks products, applies the promotion, then `CreditLimitService::assertCanPlace` (line 81). Exposure = sum over this outlet's orders in status New, Confirmed, Delivered, Partially Paid of `max(0, total - paid)`, plus the new post-discount total. Over the limit gives a 422 `credit_limit`, before any stock or order write. No limit row means unlimited (`CreditLimitService.php:20`). A limit of 0 rejects everything.
4. Approval: `PUT /orders/{id}/approve` (`OrderController::approve`) New to Confirmed, creating the invoice (`InvoiceService::createForApprovedOrder`, due date = approval date + outlet term days). No credit recheck, and none is needed since exposure already counts New.
5. Payment: `POST /payments` (only Delivered / Partially Paid orders, `PaymentService`); verify/reject/reverse have maker-checker. `PaymentService::settle` derives paid amount and status from `completed` payments only. Pending, rejected and reversed payments do not reduce exposure.
6. Restoration: automatic, because exposure is derived from live order state and not stored. Cancel: `PUT /orders/{id}/cancel` (`InvoiceService::cancelOrder`) sets Cancelled, which leaves the status allow-list. Reversal: `settle` returns Paid/Partially Paid to Delivered, so the balance and exposure return. There is no separate credit ledger.
7. Overdue: `Invoice` has due_date, and `InvoiceService::isOverdue` and `InvoiceMetricsService` compute overdue counts and rates. `InvoiceReminder*` services send reminders. Nothing links overdue status to credit availability.
8. Exposure reporting: `GET /finance/metrics` (`InvoiceMetricsService`: issued, outstanding, overdue rate, collection time, status breakdown); `AnalyticsService` outstanding total and outstanding-risk list; outlet dashboard credit card.
9. Ordinary POS never creates receivables (confirmed):
   - `PosCheckoutService::run` creates the Order with `status=Paid`, `paid_amount=total`, the technical seller `outlet_id`, an invoice `status=paid, balance 0`, and a `completed` payment.
   - The credit and analytics allow-lists (`New, Confirmed, Delivered, Partially Paid`) exclude `Paid`.
   - The seller outlet cannot receive a credit limit (`nonTechnical()`).
   - POS rows are excluded from B2B order/payment lists, approve, cancel, payments and delivery status (`PosOrderNotB2bException`).
   - Residual: `CreditLimitService` itself has no explicit `source` filter. Protection is status allow-list plus seller isolation, which is adequate today but implicit.

### (b) Controls
- Outlet-row lock serialises credit consumption; the check runs before any mutation; idempotent replay; integer-cents arithmetic; limit changes audited with previous value; BD-07 granular authorization; only effective (`completed`) payments count; POS isolation as above.

### (c) Exceptions
- Limit lowered below current exposure: accepted; new orders are blocked until exposure falls. No warning is returned.
- Order with a promotion: the check uses the post-discount total.
- Payment reversal that pushes exposure above the limit: allowed (the reversal cannot be refused); no flag.
- Cancel with any payment row: 409 (including rejected rows). Delivered or dispatched order: 409, return workflow undefined (BD-08 scope, not overridden).
- Price change after order: no effect (snapshot).

### (d) Tests (read, not run)
`PaymentTest::test_order_is_blocked_when_credit_limit_would_be_exceeded`, `test_zero_credit_limit_rejects_order_before_order_or_stock_mutation`, `test_outstanding_balance_includes_pending_and_unpaid_orders_but_excludes_paid_orders`; `PaymentLifecycleTest::test_reversing_a_fully_settled_invoice_returns_it_to_unpaid_delivered_and_restores_credit`; `B2bOrderCancellationInventoryTest::test_cancelling_a_confirmed_order_restores_each_line_and_keeps_invoice_credit_and_receivables_consistent`; `PlatformOwnerWriteAuthorizationTest` (credit limit set/deny, audited previous value); `AuditCoverageTest`; `Concurrency/OrderConcurrencyTest`, `PaymentConcurrencyTest`, `PaymentLifecycleConcurrencyTest` (PostgreSQL); `PosB2bIsolationTest`; `InvoiceMetricsTest`. No test covers a self-registered outlet with no limit, overdue-versus-credit, or the POS-in-finance-metrics case.

### (e) Findings
**A-13 (P1) Default is unlimited credit, and every newly registered outlet starts that way.**
- Expected: a new customer has no credit until a limit is deliberately assigned, or a documented default applies.
- Actual: `CreditLimitService::assertCanPlace` returns early when no row exists. Registration (`AuthController::registerOutlet`) and admin creation do not create a row. There is no UI to set a limit.
- Impact: unlimited receivable exposure per outlet; the only brake is the admin's per-order approval, which shows no exposure figure (approval does not read credit).
- Fix: PROPOSED: surface exposure and limit on the approval screen/API now; offer a default limit of 0 for new outlets (a business choice); add the admin limit UI.
- Decision: default credit for new outlets: none, fixed amount, or approval-based?

**A-14 (P2) Overdue has no effect on credit.**
- An outlet with overdue invoices can keep ordering up to its limit; only reminders exist.
- Fix: PROPOSED: a credit-hold rule (for example, block new orders when any invoice is more than N days past due). N and the exemptions are the finance owner's decision.
- Decision: credit-hold policy.

**A-15 (P2) Invoice due date starts at approval, not delivery.**
- `InvoiceService::createForApprovedOrder` sets `due_date = today + term` at approval, but payments are accepted only once the order is Delivered (`PaymentService` ~line 146).
- Impact: a slow delivery makes the invoice overdue (and counted in `overdue_rate`) before goods arrive.
- Fix: decide the term basis (approval, dispatch or delivery) and align `due_date`. I did not verify any approved term policy.

**A-16 (P2) Three different "outstanding" definitions, and no admin exposure report.**
- Credit: order-level, including unapproved New orders.
- `InvoiceMetricsService`: invoice-level, after approval only.
- `AnalyticsService`: order-level, created within the window, plus a point-in-time version for the outlet risk list.
- Impact: figures differ on different screens for the same outlet. There is no aging buckets view and no per-outlet exposure/utilisation list for admin or finance (only per-outlet GET one at a time).
- Fix: PROPOSED: define one "exposure" and one "receivable" and label each surface; add per-outlet utilisation and an aging report.

**A-17 (P2) POS invoices leak into finance invoice metrics (not into receivables).**
- Expected: the planned T6 task ("POS invoice never counts in collection time, status counts, overdue, outstanding") and D5.
- Actual: `InvoiceMetricsService::invoiceQuery` has no `source` filter and `PosReportingInvoiceMetricsTest` does not exist. POS invoices are `paid`, so `outstanding` and `overdue` are unaffected, but `issued_invoices`, `payment_status_breakdown.paid`, `collection_time.fully_collected_count` and `average_days` (POS contributes 0-day collections) include POS rows. The `/invoices` list for global roles also includes `POS-...` invoices.
- Impact: a skewed collection-time KPI and issued count; this is a reporting defect, not a receivable.
- Fix: add the source filter (B2B only, or an explicit split) and the test. No new business decision is needed (D5 is approved).

**A-18 (P2) Order cancellation (the credit-release path) has no UI and is admin/owner only.**
- `CancelOrderRequest` requires `canManage('orders')`; no non-test code in `apps/web/src` calls `PUT /orders/{id}/cancel`. An outlet cannot cancel its own New order.
- Impact: freeing credit and stock for a mistaken order needs an API call by an admin.
- Fix: PROPOSED: an admin cancel action; separately decide whether an outlet may cancel its own New orders. Decision: who may cancel, and at which statuses.

**A-19 (P3) Limit input and change hygiene.**
- No upper bound on `limit_amount` (the column is decimal 14,2, so oversized input would fail at the database); no warning when a limit is set below current exposure; payment-term change unaudited (see A-10).

### (f) Recommendation: **IMPROVE** (mechanics are strong; policy, UI and reporting are missing)
### (g) Maturity: **2 (Defined)**
Enforcement is concurrency-safe and tested on PostgreSQL, but policy (default, overdue, term basis), UI and consistent reporting are absent. The mechanics alone would rate 3-4.

---
## What is already correct and should stay unchanged
- Order-time credit check inside an outlet-locked transaction, before any mutation; exposure derived from live order state, so cancel/reversal restore it with no extra bookkeeping.
- Price/stock/audit trail for products, soft deactivation, order line snapshots, unique sku/barcode, POS lookup precedence and purchasability rules.
- Server-assigned B2B sales channel with audited override (CH-1/CH-2); deactivate-not-delete for referenced channels.
- POS isolation from B2B (status `Paid` at birth, technical seller, source filters, `PosOrderNotB2bException`) and D3 walk-in metadata kept as order metadata with no customer entity (confirmed by `PosWalkInBuyerTest` and by code: no `Outlet`/`User` is created from walk-in data).
- BD-07 `canManage` gating on credit-limit and outlet writes; BD-08 compensation.

## Not verified
- `MarketplaceController` visibility of supplier-less products (A-01 impact).
- Outlet scoring recalculation triggers (A-11 impact size).
- Any approved B2B term basis or default-credit policy (none found in the register; doc 12 says non-POS approved decisions are not yet catalogued).
- Runtime behavior (no test executed). Whether a UI exists outside `apps/web/src` for credit, terms or cancel: none found.
- Frontend approval screen exposure display: not read in depth.
