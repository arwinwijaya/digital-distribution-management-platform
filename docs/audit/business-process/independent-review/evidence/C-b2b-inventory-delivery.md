# Review C: B2B Order Lifecycle, Inventory, Delivery (read-only, validated against source 2026-12-04)

Scope: apps/api (Laravel 11), apps/web. Method: graphify orientation, then source. Existing audit docs treated as claims. No tests, artisan or builds were run; test coverage statements come from reading test names/bodies only ("NOT VERIFIED at runtime"). Approved decisions respected: POS D1-D8, BD-07, BD-08. Pending BD-01/02/03/05/06/09-12 untouched. Anything marked PROPOSED is not policy.

Abbreviations: OCS = `OrderCreationService`, ISV = `InvoiceService`, SLS = `StockLedgerService`, OC = `OrderController`, DC = `DeliveryController`, PS = `PaymentService`.

---------------------------------------------------------------------
## 0. The five "binding points" answered (ACTUAL behaviour)

| Question | Actual point | Evidence |
|---|---|---|
| Order financially binding | **At creation (status `New`)**, before any approval. Credit is consumed and price frozen the moment the outlet/sales rep POSTs. | OCS::create:81-83 (`assertCanPlace` then `reservePreparedProducts` then `persistOrder`); CreditLimitService::assertCanPlace:25-27 counts `New` orders |
| Stock reserved vs deducted | **No separate reservation exists.** Stock is physically decremented in `products.stock_quantity` at creation and mirrored as ledger `order_deduction`. "Reserve" and "deduct" are the same event. Approval and delivery do not touch stock. | OCS::reservePreparedProducts:275-284; persistOrder:378-380 |
| Invoice generated | **At admin approval** (`New` to `Confirmed`), same transaction. Not at delivery. Invoice number `INV-YYYYMMDD-<order pk>`, unique `order_id`. | OC::approveInTransaction:296-299; ISV::createForApprovedOrder:23-55 |
| Receivable recognised | **Three different moments depending on the report**: credit exposure at creation (`New`); `AnalyticsService` "outstanding" at creation (`New`); `InvoiceMetricsService` / invoice list at approval (invoice `unpaid`). Payment is only accepted after `Delivered`. | CreditLimitService:25-27; AnalyticsService:26; InvoiceMetricsService:15; PS::validatePayableOrder:146 |
| Delivery created | **Never automatically.** A human (admin, sales, or platform_owner with `delivery:edit`) POSTs `/deliveries` for a `Confirmed` order. Delivery is the only way to reach `Delivered`, and `Delivered` is the only status in which payment can be recorded. | DC::store:76-143, :100; StoreDeliveryRequest::authorize; DC::updateStatus:206-208; PS:146 |
| Revenue in reporting | Dashboard "sales" = every order not in {Cancelled, Canceled, Rejected, Invalid} by `created_at`, so **unapproved `New` orders count as revenue**. Sales-target achievement counts only Confirmed/Delivered/Paid/Partially Paid. Collections are by payment verified date. | AnalyticsService::orderQuery:384-390; SalesPerformanceService::ACHIEVEMENT_STATUSES:16-21 |

---------------------------------------------------------------------
## 1. Topic A: B2B order lifecycle

### (a) AS-IS state table

Order statuses in code: `New`, `Confirmed`, `Delivered`, `Partially Paid`, `Paid`, `Cancelled`. There is NO `Rejected`, `Submitted`, `Dispatched`, `Returned`, `Closed`. Rejection = admin cancel. Closure = `Paid`.

| State / transition | Trigger and actor | Guard | Side effects (order / invoice / payment / credit / inventory / delivery / reporting / audit) | Source |
|---|---|---|---|---|
| (none) to `New` | `POST /orders` (outlet user, `rbac:orders:edit`) or `POST /sales/orders` (sales, own territory only) | FormRequest: items array, distinct product, qty>=1; idempotency identity; product active + supplier active; `stock_quantity >= qty`; promotion window/min order; credit check on post-discount total | order+items+history; **stock decremented + `order_deduction` ledger row per line**; credit consumed (New counts); no invoice, no payment, no delivery; reporting: counted as sales (dashboard) and as outstanding (analytics); audit: none for creation itself (only `order.channel_unresolved` when no channel) | OCS::create:32-86, persistOrder:341-390; StoreOrderRequest; SalesOrderController |
| `New` to `Confirmed` | `PUT /orders/{id}/approve`: admin, or platform_owner with `admin_orders:edit` (BD-07) | `canManage(admin_orders)`; POS rejected; row lock; New only. Confirmed replay = idempotent (no 2nd history row); other state = 422. **No re-check of stock, credit, price or product activity** | status history; **invoice created** (unpaid, due = today + outlet term, default 7d); stock/credit unchanged; WhatsApp notification after commit; audit `order.approved`, `invoice.created` | OC::approve:244-264, approveInTransaction:286-312 |
| `Confirmed` to `Delivered` | Delivery `delivered` by driver / assigning sales / admin / owner | delivery state machine; `recipient_name` and `proof_of_delivery_url` required (format `url` only); order row locked | status history "Delivery completed"; **payments now allowed**; audit `delivery.status_changed` | DC::updateStatus:155-216; UpdateDeliveryStatusRequest |
| `Delivered` to `Partially Paid` / `Paid` | Payment recorded/verified (finance etc.) | maker-checker; amount <= balance | order.paid_amount, invoice paid/balance, credit freed | PS::settle:263-290 |
| `Partially Paid`/`Paid` to `Delivered` | Payment reversal | `payments_reverse`; refused on cancelled order | recomputed from effective payments | PS::runReverse:381-420 |
| `New`/`Confirmed` to `Cancelled` | `PUT /orders/{id}/cancel`: admin or owner with `orders:edit` (`CancelOrderRequest`). Outlet cannot cancel its own order. | no payment row of any status; invoice (if any) unpaid/partially_paid; status not Delivered/Paid/Cancelled; delivery not `started_at`/in_progress/delivered; one transaction | status history; invoice cancelled, balance 0; unstarted delivery closed `failed`; **stock returned via `order_cancellation` rows, each reversing one `order_deduction` (unique `reverses_movement_id`)**; credit freed; audit `order.cancelled` (reason, restored units) | OC::cancel:371-386; ISV::cancelOrder:73-135, releaseWarehouseGoods:141-163; SLS::compensateOrderDeductions:109-145 |
| `Delivered`/started delivery cancel | same endpoint | 409 "use the return workflow" | nothing changes | ISV:144-150 |
| Return / closure | **No endpoint, status, table or UI** | n/a | n/a | grep: no B2B return code; BD-08 states workflow "not specified" |

### (b) Controls that exist and work (by reading)
- Server-side price from `products.price`; client cannot set price (OCS::prepareProducts:259).
- Outlet row lock then product locks in ascending id then promotion lock; credit check inside same transaction (OCS:39, 231-236, 69, 81). Credit consumption is serialized per outlet.
- Idempotency: outlet-namespaced key, SHA-256 payload fingerprint (v2 incl. promotion), 422 on payload mismatch, unique-race retry (OCS:34-106).
- Approval: order row lock plus unique invoice `order_id`; two concurrent approvals yield one history row and one invoice (InvoiceConcurrencyTest, OrderConcurrencyTest by name).
- Cancellation atomic: status+invoice+delivery+ledger one `DB::transaction`; compensation driven by ledger rows not by status (SLS:112-120); DB-level uniqueness prevents double restore.
- POS rows excluded from B2B paths (`PosOrderNotB2bException`).

### (c) Exception scenarios

| Scenario | Expected | Actual | Test coverage (by reading) |
|---|---|---|---|
| Insufficient stock | 422, no order, no stock change | 422 "Insufficient stock. Only N remain" (OCS:253); nothing persisted | **No dedicated B2B feature test found** (grep of OrderTest/Concurrency: no "insufficient"; only draft-order action test `ExecuteDraftOrderTest:131` and POS). Code path is simple; coverage gap. |
| Simultaneous purchases of limited stock (two different outlets) | exactly one succeeds | Product `lockForUpdate` before check (OCS:231-236) makes this correct by design | **No B2B race test.** Only same-identity race (`OrderConcurrencyTest`) and POS last-units race (`PosCheckoutConcurrencyTest:95`). NOT VERIFIED at runtime. |
| Credit limit exceeded | 422, no order, no stock | 422 `credit_limit` before stock write (OCS:81-82) | `PaymentTest:130`, `:212` (zero limit rejected before mutation). No credit race test (two concurrent orders same outlet) found; code serializes via outlet lock. |
| Unauthorized approval | 403 | 403 for outlet/finance/sales; owner only with matrix edit | `OrderTest:245`, `PlatformOwnerWriteAuthorizationTest` |
| Cancel before stock deduction | no restore | N/A in practice: deduction happens at creation; legacy orders without ledger row restore nothing | `B2bOrderCancellationInventoryTest::..never_affected_inventory..` |
| Cancel after deduction, before dispatch (New/Confirmed, delivery none/assigned) | stock restored once, invoice cancelled, delivery closed | as expected | 13 feature tests + 2 PG race tests (names read) |
| Cancel after dispatch / delivered | refuse | 409 | `..goods_that_left_the_warehouse_are_never_restocked..` |
| Failed delivery (B2B) | defined recovery | **No recovery**, see C-01 | none for B2B (only POS `PosDeliveryTest:270`) |
| Customer rejection at door | partial/full rejection recorded, credit note or return | **Not representable**; driver can only mark `failed` (all-or-nothing) or `delivered` | none |
| Returned damaged goods (B2B) | quarantine, no saleable restock | no workflow; only manual stock `adjustment` with free-text reason | none (POS has `pos_delivery_returns`, restock only saleable qty) |
| Invoice failure | order not confirmed without invoice | approval is one transaction; invoice create failure rolls back status; 3 retries on QueryException (OC:270-279) | `InvoiceTest:81` retry reuse; `InvoiceConcurrencyTest` |
| Duplicate invoice | impossible | unique `order_id` + lock | `InvoiceConcurrencyTest` |

### (d) Findings (Topic A)

**C-01 (P1) B2B failed delivery is a dead end; stock, credit and invoice stay committed forever.**
- Expected: after `failed` there is a defined path: re-dispatch, cancel with restock/return, or write-off.
- Actual: `deliveries.order_id` is UNIQUE (migration 2026_09_08_000012) and `DC::store:103` refuses a second delivery. `Delivery::canTransition` treats `failed` as terminal (Delivery:81-88). `ISV::releaseWarehouseGoods:148` refuses cancel when `started_at !== null`, and a delivery that fails after `in_progress` always has `started_at`. Result: order stays `Confirmed`, stock stays deducted, credit stays consumed (Confirmed counts), invoice stays unpaid and goes overdue, payment cannot be recorded (needs `Delivered`). Only a delivery that failed from `assigned` (never started) can still be cancelled.
- Root cause: BD-08 intentionally refused dispatched goods "until a return workflow is approved"; the failed-delivery case was folded into that without a status path. Docs 07/08 describe the terminal state as a feature and do not flag the stuck order.
- Impact: every field failure (customer closed, refused, driver breakdown) creates a permanently frozen order, an overdue receivable for goods never received, and an outlet credit line locked until someone edits data. Frequency is operational, not theoretical.
- Remediation (PROPOSED, needs decision): minimal, no return policy invented: allow admin to cancel an order whose only delivery is `failed` AND whose failure record has an explicit "goods back in warehouse" confirmation; or allow a second delivery attempt after `failed`. Both need business choice.
- Business decision: what happens to goods and receivable after a failed B2B delivery (re-attempt vs cancel+restock vs return inspection). Extends BD-08 scope.
- Acceptance: a failed delivery leaves the order in a documented, actionable state; no invoice remains collectible for undelivered goods; ledger/balance reconcile; tests for each branch.

**C-02 (P1) No B2B pickup/self-collection path; every order must carry a delivery record to be payable.**
- Expected: pickup orders confirmed without a delivery record and still payable (user rule: pickup must not create delivery records).
- Actual: B2B orders have no `fulfillment_method` (column exists but only POS writes it; OCS never sets it). `Delivered` is reachable only via a delivery row (DC:206) and payment requires `Delivered` (PS:146). A B2B pickup therefore needs a fake delivery with a driver, recipient and proof URL, or the invoice can never be paid in-system. (POS correctly separates pickup/handover from delivery; that part is correct and must stay.)
- Impact: pickup customers either force fictitious delivery records (polluting delivery metrics/POD) or receivables stay unpayable. NOT VERIFIED whether the business has B2B pickup customers at all.
- Remediation (PROPOSED): decide first whether B2B pickup is a real process. If yes, add an explicit fulfilment method on the B2B order and a "handed over" transition that does not create a `deliveries` row.
- Business decision: does B2B pickup exist; who confirms hand-over; what proof.
- Acceptance: pickup order reaches payable state with zero delivery rows.

**C-03 (P2) Stock is deducted before approval; unapproved orders can drain inventory with no expiry.**
- Actual: deduction at `New` (OCS:82). No TTL, no per-outlet cap beyond an optional credit limit; "no configured limit = unlimited" (CreditLimitService:20-22). A single outlet (or a mistaken sales-rep order) can zero a product until an admin cancels.
- Impact: availability shown to other outlets/POS understates real stock; no reservation visibility ("reserved vs on-hand" cannot be distinguished: single number).
- Remediation (PROPOSED, DEFER pending decision): either keep deduct-at-creation and add visibility (reserved = sum of deductions on New orders) and an aged-New-order alert; or move to reserve-at-creation/deduct-at-approval (BD-08 explicitly left this open). Do not change without approval.
- Business decision: reservation vs deduction timing, auto-expiry of unapproved orders, mandatory credit limit.
- Acceptance: report of stock held by unapproved orders; chosen policy documented and tested.

**C-04 (P2) Three inconsistent definitions of "sales" and "receivable".**
- Actual: dashboard sales include `New` (AnalyticsService:384-390); sales-target achievement excludes `New` (SalesPerformanceService:16-21); invoice metrics begin at approval (InvoiceMetricsService:15); analytics "outstanding" includes `New` and `Confirmed` (AnalyticsService:26). Revenue is thus recognised at order creation in the owner dashboard although the order is only "binding" to stock and credit, not yet accepted by the supplier admin.
- Impact: owner dashboard sales overstate versus accepted/delivered business; a cancelled-after-reporting order disappears retroactively (no event). Rep commission/achievement and dashboard disagree.
- Remediation (PROPOSED): decide the recognition event (creation, approval or delivery) and apply one status list everywhere via a shared constant. Do not invent accounting policy.
- Acceptance: one documented definition, shared constant, test asserting dashboard, achievement and invoice metrics agree for the same dataset.

**C-05 (P2) Invoice issue/due clock and dunning start at approval, not at delivery.**
- Actual: `due_date = approval date + term` (ISV:37-46). `InvoiceReminderCandidateSelector:23` selects unpaid invoices with no order-status filter, so reminders/overdue flags can fire for goods still undelivered (or, with C-01, never delivered).
- Impact: customers dunned for undelivered goods; overdue metrics inflated. Payment is also blocked until delivered, so the customer may be unable to pay when "overdue".
- Remediation (PROPOSED): decide whether term runs from approval or delivery; exclude non-Delivered orders from reminders/overdue. Business decision needed on term start.
- Acceptance: reminder selector and overdue count ignore invoices whose order is not `Delivered`/`Partially Paid`, or due date re-based at delivery per decision.

**C-06 (P2) No UI for order cancellation (BD-08) or B2B delivery reassignment.**
- Actual: grep of `apps/web/src` finds no call to `/orders/{id}/cancel` and no cancel control in `app/admin/orders/page.tsx`; `MOVEMENT_LABEL` already contains `order_cancellation` (inventory/api.ts:24). `PATCH /deliveries/{id}/driver` is POS-only: `reassign` calls `assertDeliveryOrder` which throws for B2B (DC:245, PosDeliveryService:92-97). A B2B driver who cannot attend cannot be replaced.
- Impact: approved cancellation compensation is reachable only by API; unreachable for operators, so stuck orders (C-01) persist; wrong-driver B2B assignment requires cancel and recreate.
- Remediation: add admin cancel dialog with reason; allow reassignment of an `assigned` B2B delivery with history and audit (mirrors the POS pattern, no new policy).
- Acceptance: UI cancel exercises the API and shows restored units; B2B reassign test with history row.

**C-07 (P3) Outlet cannot cancel or withdraw its own `New` order.**
- Actual: `CancelOrderRequest` needs admin/owner (BD-07 matrix). A customer's mistaken order holds stock/credit until an admin acts. Business decision: allow outlet self-cancel while `New`. Label: question, not defect.

**C-08 (P3) Delivery vs cancel lock-order inversion (deadlock possible on PostgreSQL).**
- Actual: `ISV::cancelOrder` locks order (:79) then delivery (:143); `DC::updateStatus` locks delivery (:180) then order (:196) when completing (`delivered`). A simultaneous cancel and "delivered" can deadlock; PostgreSQL aborts one with 40P01, surfacing as a 500 (updateStatus has no retry; approval has). No data corruption (rollback), no test for this pair (`DeliveryConcurrencyTest` covers delivered vs payment only). NOT VERIFIED at runtime.
- Remediation: lock order row first in `updateStatus` for B2B as POS already does (:167-175), or retry on 40P01. Acceptance: PG race test cancel vs delivered, one 409/422 and no 500.

**C-09 (P3) Sales role can assign deliveries for any Confirmed order, and the assigner may also mark it delivered.**
- Actual: `StoreDeliveryRequest` allows role `sales` without territory check; `canMutate` lets the assigning sales user set `delivered` (DC:440-445). The status that unlocks payment and credit release can be set by the person who sold/assigned it, with only a URL as POD. No segregation of duty; no verification that the URL is a real upload (`url` rule only; upload endpoint stores `proof_of_delivery` separately). Severity P3: fraud exposure, not a calculation bug. Decision: whether delivered must be by the assigned driver only.

### (e) Recommendation: **IMPROVE** (core transactional creation/approval/cancel is sound; lifecycle ends are missing: failed delivery, pickup, returns, definitions).
### (f) Maturity: **3/5** (creation, idempotency, approval, cancellation are production-grade by design and test names; failed/returned/pickup branches absent; no runtime verification by me).
### (g) Correct and must stay unchanged
- Single transaction for create (outlet lock, product lock ascending, credit before stock, idempotent replay).
- Approval is idempotent and creates exactly one invoice.
- BD-08 compensation design: ledger-driven, `reverses_movement_id` unique, 409 for dispatched/delivered, any payment row blocks cancel.
- Payment only after Delivered; maker-checker; reversal does not rewrite fulfilment.
- POS isolation from B2B paths.

---------------------------------------------------------------------
## 2. Topic B: Inventory and warehouse

### (a) AS-IS ledger table (`products.stock_quantity` = balance of record; `stock_movements` = append-only ledger, no DB guard)

| Movement type | Trigger / actor | Guard | Effect | Source |
|---|---|---|---|---|
| `stock_in` / `stock_out` / `adjustment` | `POST /admin/stock-movements`, `rbac:admin_products:edit` (any holder: admin, owner if matrix) | reason 3-255 chars required; idempotency key required (unique); product row lock; balance never below 0; qty <= 1,000,000 | balance and ledger row in one transaction; audit `stock.<type>` | InventoryController::store; SLS::move:39-83 |
| product create with stock | Admin product create | none beyond product validation | ledger `adjustment` ("Stok awal") | ProductPriceService::createProduct:63-65 |
| product edit stock | Admin edit product (absolute value) | `min:0`; product lock | ledger `adjustment` with fixed reason "Penyesuaian stok lewat edit produk"; audit | ProductPriceService::updateDetails:77-94 |
| `order_deduction` | B2B order creation | stock >= qty under lock | -qty per line, referenced to order | OCS::persistOrder:378 |
| `order_cancellation` | B2B cancel | see Topic A | +qty reversing one deduction | SLS:109-145 |
| `pos_sale` | POS checkout | stock >= qty under lock | -qty | PosCheckoutService:207-208 |
| `pos_refund` | POS refund | only confirmed saleable returned qty | +qty | SLS::restock:89-98 |

### (b) Controls verified by reading
- Negative stock: prevented in application (move:65-68, prepareProducts:253, POS:133). **No DB CHECK constraint** on `products.stock_quantity` (migration: plain integer default 0) and no trigger protecting `stock_movements` from UPDATE/DELETE (only `audit_logs` has one; migration 2026_12_05_000002). Defence-in-depth gap.
- Ledger completeness: every code path that changes `stock_quantity` found by grep is mirrored (OCS, POS, refund, move, product create/edit, compensation). Opening stock is not invented (SLS docblock): pre-ledger orders restore nothing (BD-08 documented).
- Duplicate movement prevention: `idempotency_key` unique (manual), `reverses_movement_id` unique (compensation); order deduction has no unique key but is protected by order idempotency.
- Traceability: `reference_type/reference_id`, `user_id`, `balance_after`; inventory UI lists movements with Indonesian labels incl. cancellation.
- Atomicity/concurrency: all movements under product row lock; ascending-id lock order shared by creation and compensation; PG tests: double cancel restores once, cancel vs stock-in consistent (B2bOrderCancellationConcurrencyTest, names read); POS adjustment vs checkout never oversells.
- Balance reconciliation: **exists only as a test** (`test_ledger_and_balance_reconcile...`). No runtime reconciliation command/report (grep: no reconcile code in app). Drift (manual DB edit, pre-ledger data) is undetectable by operators.

### (c) Exception scenarios
| Scenario | Expected | Actual | Coverage |
|---|---|---|---|
| Receipt of goods | traceable receipt with source (supplier/PO) | `stock_in` with free-text reason only; no supplier/PO/cost reference | `AdminModulesTest:72` |
| Physical count difference | counted vs system variance with approval | single `adjustment` with signed qty; no count document, no approver, no variance reason code | not tested beyond adjustment |
| Damaged goods | non-saleable bucket | none: only `stock_out` with free-text; POS refund defaults 0 restock (correct); B2B none | POS: `PosRefundTest`; B2B none |
| Simultaneous manual adjustment vs order | no lost update | product lock; PG test exists for POS vs adjustment and cancel vs stock-in | yes (names) |
| Stock edit via product form racing order | no lost update | `updateDetails` locks product and writes absolute value, delta mirrored | `AdminModulesTest:108` |

### (d) Findings (Topic B)

**C-10 (P2) Two uncontrolled manual stock-change paths with no approval, categorised reason or variance record.**
- Actual: `adjustment`/`stock_out` of up to +/-1,000,000 units by anyone with `admin_products:edit`; the same permission governs catalog edits. Product edit form can also set absolute stock with a fixed reason (ProductPriceService:88). No reason codes (damage, theft, count correction, receipt), no second approver, no cap.
- Impact: shrinkage and write-offs cannot be analysed or audited by category; single-actor fraud has no friction (audit log and ledger do record who/when, which is a mitigating control).
- Remediation (PROPOSED): structured reason code enum plus optional threshold approval; remove absolute stock from the product edit form or force it through the ledger endpoint. Decision: thresholds, who approves.
- Acceptance: every manual movement carries a reason code; product edit cannot change stock outside the ledger flow.

**C-11 (P2) No physical-vs-digital reconciliation capability and no DB-level protection of the ledger.**
- Actual: see (b). No stocktake (opname), no variance report, no "ledger sum != balance" check, no CHECK `stock_quantity >= 0`, no append-only trigger on `stock_movements`.
- Remediation (PROPOSED, low-risk): read-only reconciliation report/command (SUM(quantity_change) vs balance, excluding pre-ledger opening) plus PG/SQLite CHECK >= 0 and an append-only trigger mirroring `audit_logs`; stocktake workflow only after a decision.
- Acceptance: report identifies drift per product; DB refuses negative balance and ledger mutation.

**C-12 (P2, decision) Reserved vs available stock is not distinguishable.** See C-03; also `/products` availability and WhatsApp catalog read `stock_quantity` directly (MarketplaceController:68, WhatsAppOutboundService:116), so uncollected `New`/`Confirmed` orders reduce displayed availability immediately (consistent but unlabeled).

**C-13 (P3) Damaged/returned B2B goods have no ledger semantics.** `StockLedgerService` types contain no damaged/quarantine/return-in for B2B; pairs with C-01 and the unspecified B2B return workflow (BD-08 residual). Not a defect against approved scope; a decision item.

**Central single-inventory model:** SUFFICIENT for the evidenced requirement (one distributor stock pool shared by B2B and POS, one ledger). No genuine multi-warehouse requirement exists in the repository. Do NOT recommend multi-warehouse. The real gaps are controls (C-10/C-11) and the reserved/available distinction (C-03), not location structure.

### (e) Recommendation: **IMPROVE** (ledger core: KEEP).
### (f) Maturity: **3/5** for inventory overall: ledger/locking/BD-08 are 4/5; receipts, counts, damage, reconciliation 1-2/5.
### (g) Correct and must stay unchanged
- All balance changes go through lock + ledger in one transaction; `balance_after` snapshots.
- Unique `reverses_movement_id`; ascending-id lock discipline; POS restock only for confirmed saleable quantities; opening stock never fabricated.
- Idempotent manual movement API (key reuse with different payload = 422).

---------------------------------------------------------------------
## 3. Topic C: Delivery and fulfilment

### (a) AS-IS delivery state table

| State | Trigger / actor | Guard | Side effects | Source |
|---|---|---|---|---|
| create `assigned` | `POST /deliveries`: admin, sales, owner with `delivery:edit` | B2B order `Confirmed` only (422 otherwise); one delivery per order (DB unique + check); active driver; order row locked; POS needs admin + `assertAssignable` | delivery row, history row, `route_data` snapshot; **no audit for B2B assignment** (audit only `pos.delivery_assigned`, DC:122-124) | DC::store:76-143 |
| `assigned` to `in_progress` | driver (own), assigning sales, admin/owner | `canTransition`; row lock | `started_at` set; from now cancel is refused | Delivery::transitionTo:90-112; DC::updateStatus |
| `in_progress` to `delivered` | same | recipient name + POD URL required | `delivered_at`; order `Delivered`; payments enabled; audit `delivery.status_changed` | DC:189-208 |
| `assigned`/`in_progress` to `failed` | same | none: `failure_reason` optional for B2B (`sometimes|nullable`); POS requires >= 5 chars (DC:176) | terminal; order unchanged (still `Confirmed`) | DC:199-204; UpdateDeliveryStatusRequest |
| `assigned` to `failed` by cancel | order cancel | actor present | history "Order cancelled before dispatch" | ISV:152-155 |
| Reassign driver | `PATCH /deliveries/{id}/driver` | **POS only** (B2B throws not-B2B exception) | n/a for B2B | DC::reassign:234-272 |
| Pickup | not modelled for B2B | | | see C-02 |
| Partial fulfilment | not modelled: delivery has no per-item quantities | | | Delivery model/fillable |
| Proof upload | `POST /deliveries/{id}/proof` photo+signature, only while open, assigned driver/admin | stores on default disk, GPS optional | `proof_of_delivery`, `pod_*` | DC::uploadProof:300-339 |

### (b) Controls
- Eligibility: only `Confirmed` B2B orders (so unapproved, cancelled, paid POS orders cannot be dispatched); driver must be active `driver` role (twice validated).
- Automatic creation: **none**, human-triggered (this satisfies "pickup must not create delivery" trivially because nothing creates deliveries automatically; but see C-02 for the missing pickup completion).
- POS pickup/handover: no delivery row, correct (`PosDeliveryTest`, `EndToEndWorkflowTest:58`).
- Failed POS delivery: reason required, facts-only return record, restock only confirmed saleable (correct, keep).
- History: `delivery_status_histories` with actor and metadata; GPS pings.

### (c) Exception scenarios
| Scenario | Expected | Actual | Test |
|---|---|---|---|
| Failed delivery | recovery | dead end (C-01) | none for B2B |
| Customer rejection | reason + goods disposition | `failed` + optional text; no goods record, no partial | none |
| Partial delivery | partial qty, partial invoice/credit | impossible: all-or-nothing | none |
| Returned goods | inspect and restock saleable | none for B2B | POS only |
| Duplicate assignment | rejected | 422 plus DB unique (23000 handled) | `DeliveryConcurrencyTest` partially |
| Proof of delivery quality | verified evidence | URL only; any valid URL satisfies `delivered`; upload endpoint separate and optional | `DeliveryTest:delivered_requires_valid_proof_url` |
| Assign unconfirmed order | 422 | 422 | `DeliveryTest::test_unconfirmed_orders..` |

### (d) Findings (Topic C): see C-01, C-02, C-06, C-08, C-09 above, plus

**C-14 (P3) B2B delivery assignment and failure are not audited and failure reason is optional.** Audit exists for status change (`delivery.status_changed`), POS assignment and reassignment, but B2B assignment writes only a `delivery_status_histories` row (no `audit_logs`) (DC:112-131), and `failure_reason` is not required for B2B `failed` (rule `sometimes|nullable`) while it is for POS. Remediation: require reason (>= 5 chars) for B2B `failed`, audit B2B assignment. Acceptance: 422 without reason; audit row present.

**C-15 (P3) Partial fulfilment and per-item delivery are not supported.** Decision item only: whether the business ever ships partially; if not, record that all-or-nothing is intended. Do not build without a requirement.

### (e) Recommendation: **IMPROVE** (state machine and POS split: KEEP; add failed/pickup/reassign paths after decisions).
### (f) Maturity: **2/5** for B2B delivery (happy path and cancellation guards work; failed, rejected, partial, pickup, reassign missing). POS delivery 4/5.
### (g) Correct and must stay unchanged
- Delivery eligibility = Confirmed only; one delivery per order (DB unique).
- Order status only advances to Delivered through the delivery; POS orders stay `Paid` through delivery.
- Closure of an unstarted delivery on cancel, with history.
- POS pickup/handover creating no delivery row; POS failed-delivery return/refund semantics.

---------------------------------------------------------------------
## 4. Validation of existing audit claims

| Claim (docs) | Verdict |
|---|---|
| BD-08 compensation atomic, ledger-driven, unique reversal, dispatched = 409 (07/09/12) | CONFIRMED by source reading (ISV:73-163, SLS:109-145, migration). Runtime NOT VERIFIED by me. |
| "Delivery state machine independent; failed cannot be re-transitioned" (08:38) | TRUE but its consequence (stuck B2B order, C-01) is not flagged anywhere. |
| "Reservation vs deduction beyond deduct at creation is not defined" (BD-08 note) | CONFIRMED: no reservation concept exists; see C-03. |
| Doc 09 says pickup POS has no delivery | CONFIRMED; the B2B pickup gap (C-02) is not documented. |
| Credit check consumes post-discount total under outlet lock | CONFIRMED (OCS:79-81). |
| Reminders/overdue unrelated to fulfilment | NOT documented; see C-05. |

## 5. Test-coverage gaps summary (names read only)
1. B2B insufficient-stock 422 feature test (none found).
2. B2B two-outlet last-unit race (none; POS has one).
3. Credit-limit concurrent orders (none found).
4. B2B failed delivery then cancel/redispatch (none, because behaviour absent).
5. Cancel vs delivered race (none).
6. Reminder selection for undelivered orders (none found).

## 6. Decisions required (nothing here is approved)
1. B2B failed-delivery disposition and, with it, the B2B return workflow (extends BD-08). 2. Does B2B pickup exist. 3. Reservation vs deduction and expiry of unapproved orders; mandatory credit limit. 4. Recognition event for sales/receivable; start of payment term. 5. Reason codes and approval thresholds for manual stock changes. 6. Self-cancel by outlet. 7. Segregation of duty on "delivered".

## 7. Overall labels
- Topic A (order lifecycle): IMPROVE, maturity 3/5.
- Topic B (inventory): IMPROVE (ledger KEEP), maturity 3/5; central single-inventory model KEEP, no multi-warehouse.
- Topic C (delivery): IMPROVE, maturity 2/5 (B2B) / 4/5 (POS).
- Items marked NOT VERIFIED: all runtime behaviour, PG deadlock (C-08), front-end behaviour of cancel (no UI found by grep, not browser-tested), real-world B2B pickup/partial-shipment demand.
