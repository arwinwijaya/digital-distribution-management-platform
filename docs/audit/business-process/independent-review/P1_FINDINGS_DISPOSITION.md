# P1 findings disposition (independent review)

Date: 2026-12-04. Scope: the six P1 findings of the independent business-process review: **C-01, C-02, A-08, A-13, R-SALES-01, R-SALES-03**.

Nothing in this document is an approval, and no application code was changed to produce it. BD-13..BD-24 are **PROPOSED**; BD-01 stays deferred; BD-02, BD-03, BD-05, BD-06 and BD-09..BD-12 stay pending. "Approved" in this document means only: POS D1-D8, BD-04, BD-07, BD-08, the six-group / fifteen-menu navigation, and requirements written in the existing plans and specs under `docs/pocket/` and `docs/architecture/`.

Method. Definitions and evidence were read from `03_BUSINESS_PROCESS_GAP_ANALYSIS.md`, `evidence/A-`, `B-`, `C-`, `D-*.md`, docs 01, 04, 05, 07, 08, 09, 10 of this folder and `../12_BUSINESS_DECISION_REGISTER.md`. Every key claim was then re-read in current source (paths relative to the repository root; `apps/api` abbreviated `api/`, `apps/web/src` abbreviated `web/`). `graphify query` was used for orientation only; its answer was too broad to rely on, so the claims below come from direct reads. Nothing was executed (no tests, no server); runtime behavior is NOT VERIFIED. Verdict key: CONFIRMED / NOT CONFIRMED / PARTLY.

## 0. Result in one paragraph

All six findings are real at the source level. Two review statements need correction: (1) A-08 says `OrderCreationService::create` is the choke point for "outlet, sales-rep and AI-draft orders"; it has a fourth caller, WhatsApp, and that path already refuses inactive outlets at sender resolution, so "inactive outlets can still order" does **not** hold for WhatsApp (PARTLY); (2) C-01 says there is no B2B failed-delivery test; a test does exist and it deliberately locks the 409 for a failed-after-start delivery, so the dead end is test-asserted behavior, not an oversight in coverage (PARTLY). No claim was found wholly NOT CONFIRMED. Of the six, **R-SALES-01, R-SALES-03 (UI part) and the display/UI part of A-13 can be implemented without a new owner decision**; A-08 needs a short owner confirmation (BD-13) even though the guard is tiny; C-01 and C-02 and the default-credit part of A-13 need owner decisions (BD-15, BD-14).

## 1. A-08 - Deactivated outlets can still place B2B orders

### 1.1 Claim verification

| Claim | Verdict | Evidence |
|---|---|---|
| `OrderCreationService::create` never reads `outlets.is_active` (the only `is_active` check in the file is for promotions) | CONFIRMED | `api/app/Services/OrderCreationService.php:32` (signature), `:39` (outlet row lock, no active check), `:81` (credit check), `:301` (`$promotion->is_active`, the only occurrence). |
| It is the single choke point for outlet, sales-rep and AI-draft orders | PARTLY | Four callers: `OrderController.php:46`, `SalesOrderController.php:49`, `RecommendationActionService.php:318-333` (`Outlet::findOrFail($action->outlet_id)`, no active check), and `WhatsAppService.php:69`. The review omits WhatsApp. |
| `POST /sales/orders` and the outlet's own `POST /orders` accept an inactive outlet | CONFIRMED | `StoreSalesOrderRequest.php:50` validates only `exists:outlets,id` plus `NonTechnicalOutlet`; `OrderController.php:44` uses `$request->user()->outlet` with no activity check; `SalesOrderController.php:33-47` checks territory only. |
| `/sales/outlets` hides inactive outlets | CONFIRMED | `SalesOutletController.php:37-39` (`Outlet::active()->nonTechnical()->inTerritory(...)`). |
| WhatsApp-originated orders from an inactive outlet are accepted | NOT CONFIRMED | `api/app/Services/WhatsAppSenderResolver.php:19` filters `where('is_active', true)`, so the sender maps to no outlet and `WhatsAppService.php:57-62` rejects with 422 before `create()`. |
| Deactivating the outlet does not deactivate its login | CONFIRMED | `AdminOutletController.php:158-166` only updates the outlet and audits; `AuthController.php:112` checks `users.is_active` only. |
| No test asserts ordering behavior for an inactive outlet | CONFIRMED | Only `AdminOutletTest.php:711-731` (deactivation preserves history); no test creates an order for an inactive outlet. |
| (Additional, not in the review) An inactive outlet's own login is already refused finance metrics and reminders | CONFIRMED | `FinanceMetricsController.php:28`, `InvoiceReminderController.php:31` both require `$outlet->is_active` for outlet users. So "inactive" already has an unplanned partial effect on viewing money data; BD-13 must state the intended behavior explicitly. |
| POS is unaffected by a guard in `OrderCreationService` | CONFIRMED | POS checkout does not call `OrderCreationService` (no `Pos*` file in the caller list above). |

### 1.2 Business problem
The control a business uses against a closed or delinquent customer, "Nonaktifkan outlet", hides the outlet from lists but does not stop it from creating new orders, which consume stock and credit.

### 1.3 AS-IS workflow
Admin deactivates the outlet (`PATCH /admin/outlets/{id}`, audited `outlet.updated`). The outlet user still logs in, `POST /orders` succeeds, stock is deducted and credit consumed at creation; a sales rep or an approved AI draft can do the same. Only the per-order admin approval limits the damage. WhatsApp ordering is already refused.

### 1.4 Proposed TO-BE workflow
Inside `OrderCreationService::create`, after the idempotent-replay lookup and before any product lock, refuse an inactive outlet with a 422 `outlet` validation error. History, open invoices, payments and login-for-viewing stay unchanged. The same message surfaces on the outlet, sales and draft-order paths; the WhatsApp path is already consistent. A one-line UI sentence on the deactivation dialog states "no new orders".

### 1.5 Impact analysis
- **Affected users:** admin (deactivates), outlet users, sales reps, AI-action approvers.
- **Affected modules:** Outlet / Customer, Pesanan, Sales, AI actions, Dasbor (no change).
- **Data integrity:** none lost; prevents orders against a customer the business closed. Placing the guard after the replay lookup keeps idempotent replays of already-created orders working.
- **Financial:** removes unbounded new receivable from a delinquent customer; does not touch existing invoices.
- **Inventory:** prevents stock deducted for orders the business would reject.
- **Operational:** admin no longer needs to cancel fresh orders from a closed outlet.
- **Business benefit:** the deactivation control starts to work.

### 1.6 Complexity
**S.** Files: `api/app/Services/OrderCreationService.php` (one guard); tests in `api/tests/Feature/OrderTest.php`, `SalesOrderTest.php`, `ExecuteDraftOrderTest.php`, `AdminOutletTest.php`; optional sentence in `web/app/admin/outlets/page.tsx` (deactivate dialog near `:57`, `:181-188`).

### 1.7 Dependencies and decision
- Dependencies: none technical.
- Decision: **BD-13 (PROPOSED)**: does "inactive" mean no new orders only, or also no login, no payments, no reminders? Also decide whether the existing finance-metrics/reminder refusal for inactive outlet users (`FinanceMetricsController.php:28`, `InvoiceReminderController.php:31`) is intended.
- **Covered by an approved rule?** No. No approved decision or documented requirement says an inactive outlet cannot order (searched `docs/` outside this review; only the Phase 7 plan's list/filter and "orders are preserved" scenarios exist). Precedent exists in code (WhatsApp resolver, `/sales/outlets`) but is not a documented rule. **Needs a short owner confirmation of BD-13's narrow reading.** If the owner confirms, no further policy is required.

### 1.7a Decision-free partial work
None that changes behavior. A characterization test that asserts today's acceptance of inactive-outlet orders is not recommended because it would encode the gap as expected behavior. The guard and its tests wait for the BD-13 confirmation.

### 1.8 Acceptance criteria
1. Given an active outlet user whose outlet an admin has deactivated, When the user posts a valid `POST /orders`, Then the API returns 422 on the outlet field, no `orders`, `stock_movements` or `credit` consumption row is created, and stock is unchanged.
2. Given the same outlet, When a territory-bound sales rep posts `POST /sales/orders` for it, Then 422 with the same message.
3. Given an approved `draft_order` AI action for the inactive outlet, When it is executed, Then the action is marked failed with the same message and no order exists.
4. Given an order created before deactivation, When the outlet is deactivated, Then its status, invoice and payments remain unchanged and the payment can still be verified.
5. Given a replay of an already-created order identity after deactivation, When posted, Then the original order is returned (200), not a 422.
6. Given an active outlet, When it orders, Then behavior is unchanged (regression through the existing `OrderTest`, `SalesOrderTest`).

### 1.9 Release impact and classification
Small, additive behavior change; existing outlets with `is_active = true` are unaffected; deactivated outlets lose ordering (the intended effect). UAT scenario U-05 is marked blocking in doc 09.

**Classification: FIX BEFORE UAT.** Justification: one guard and tests, high control value, and U-05 would otherwise record a known gap on the core B2B flow. Prerequisite: the owner confirms BD-13 (narrow reading).

---

## 2. A-13 - Unlimited credit is the default; approval is made without exposure

### 2.1 Claim verification

| Claim | Verdict | Evidence |
|---|---|---|
| Absence of a `credit_limits` row means unlimited | CONFIRMED | `api/app/Services/CreditLimitService.php:18-22` (`if (!$limit) return;`, comment "preserves the existing T3 behavior (unlimited)"). `summary()` returns `credit_limit` and `available_credit` as `null` (`:44-60`). |
| Self-registration creates no limit row | CONFIRMED | `api/app/Http/Controllers/AuthController.php:28-50` creates only `User` and `Outlet`. |
| Admin outlet creation creates no limit row | CONFIRMED | `AdminOutletController.php:135-148` (no `CreditLimit` reference in the controller). |
| There is no admin UI for credit limits or terms | CONFIRMED | Routes exist (`api/routes/api.php:158-160, 320-323`), but `web/` calls `/credit-limit` only for the outlet's own read (`web/app/dashboard/api.ts:79`, `web/app/payments/api.ts:158`); `web/dummy/coverage.ts:64` states the editor does not exist; `web/app/admin/outlets/page.tsx` has no credit field. |
| Approval does not show or re-check exposure | CONFIRMED | `OrderController.php:244-262` and `:286-312` read neither `CreditLimitService` nor outlet credit; the approve button is in the list row (`web/app/admin/orders/page.tsx:96`) with no credit data. Re-check is not needed for correctness because `New` orders already count toward exposure at creation (`CreditLimitService.php:26`). |
| The exposure check itself is sound when a limit exists | CONFIRMED | outlet row lock `OrderCreationService.php:39`, check before any write `:81`, statuses New/Confirmed/Delivered/Partially Paid `CreditLimitService.php:26`; limit 0 rejects everything (tested `PaymentTest.php:212`). |
| "No limit = unlimited" is a documented contract | PARTLY | It is implemented and documented as such for the outlet dashboard: `docs/pocket/spec/2026-10-01-outlet-dashboard-insight/outlet-dashboard.md:27, 45, 219` treat `credit_limit: null` as a valid "no limit" state. It is therefore a documented behavior, not an approved policy; changing it alters a documented API contract. |

### 2.2 Business problem
A newly registered customer can accumulate unlimited receivable; the only brake is an admin who approves each order without seeing the customer's current exposure, and who has no screen to set a limit.

### 2.3 AS-IS workflow
Outlet registers (public) -> active outlet with no limit row -> orders succeed up to any value -> admin sees an order list with a "Setujui" button, no limit, no exposure -> invoice is created. A limit can only be set by calling `PUT /admin/outlets/{id}/credit-limit` directly (audited with previous value; `canManage('outlets')`).

### 2.4 Proposed TO-BE workflow
Three separable parts:
- **(a) Visibility (no policy):** the approval screen/response shows the outlet's limit (or "not set"), exposure and available credit, using the existing `CreditLimitService::summary`. Note that exposure already includes the order being approved.
- **(b) Admin limit UI (no policy):** an outlet edit field calling the existing endpoint; server rules unchanged.
- **(c) Policy (needs decision):** default for new outlets (none, fixed amount, approval-based), backfill of existing outlets without a row, credit hold on overdue.

### 2.5 Impact analysis
- **Affected users:** admin, owner (with `edit` on `outlets`), outlet users, finance (exposure readers).
- **Affected modules:** Outlet / Customer, Pesanan (approval), Dasbor, Pembayaran (indirect).
- **Data integrity:** (a)/(b) none; (c) needs a one-time data decision for existing outlets (null = unlimited today).
- **Financial:** unbounded receivable exposure per outlet today; (a)/(b) let a human bound it; (c) bounds it by default.
- **Inventory:** unlimited credit also means unlimited stock deduction at `New` by one outlet (C-03 context).
- **Operational:** approvals become informed; zero-default (c) would block new customers until an admin acts.
- **Business benefit:** credit becomes an actual control rather than an optional API setting.

### 2.6 Complexity
- (a) **S:** `api/app/Http/Controllers/OrderController.php` (approve/detail response, or web calls the existing `GET /admin/outlets/{id}/credit-limit`), `web/app/admin/orders/page.tsx`; tests in `api/tests/Feature/OrderTest.php` or a new `OrderApprovalCreditExposureTest`, `web/app/admin/orders/page.test.tsx`. Authorization note: the existing summary endpoint is `rbac:outlets:read`; an owner with `admin_orders` but not `outlets` read would see nothing, so the safer route is embedding the summary in the order detail response under existing `admin_orders` access.
- (b) **S-M:** `web/app/admin/outlets/page.tsx`, `web/app/admin/outlets/api.ts`, `web/dummy/mutations.ts` plus Dummy Mode parity tests.
- (c) **M:** `AuthController::registerOutlet`, `AdminOutletController::store`, migration or backfill, `CreditLimitService`, outlet dashboard spec.

### 2.7 Dependencies and decision
- Dependencies: (b) is better with A-19 input bounds (P3) but not blocked by it.
- Decision: **BD-14 (PROPOSED)** for (c): default credit, hold, term audit.
- **Covered by an approved rule?** (a) **Yes, decision-free:** read-only surfacing of existing data via existing authorization. (b) **Yes, decision-free in mechanics:** the endpoint, `canManage('outlets')` (BD-07, `14_AUTHORIZATION_MATRIX.md:26`) and audit already exist and are approved; the UI only calls them. Do not add input maxima (A-19) without a decision. (c) **No:** a zero default, a fixed default amount, backfill, or an overdue-hold rule is new policy and must wait for the owner.

### 2.8 Acceptance criteria
(a)
1. Given an outlet with a limit of 5,000,000 and outstanding 3,000,000, When an admin opens the approval view of its New order, Then limit, exposure and available credit are shown and equal `CreditLimitService::summary`.
2. Given an outlet with no limit row, When approval is shown, Then it reads "no limit set" and does not show a number as if a limit existed.
3. Given a platform owner with `admin_orders:edit` and no `outlets` read, When opening approval, Then the exposure is still shown (or the owner is told it is unavailable); no 403 page.
(b)
4. Given an admin or an owner with `outlets:edit`, When a limit is saved from the outlet screen, Then `credit_limit.updated` is audited with previous and new value; an owner with `outlets:read` only is refused (BD-07, regression via `PlatformOwnerWriteAuthorizationTest`).
5. Given a limit lowered below current exposure, When saved, Then it is accepted and new orders are blocked (existing behavior preserved).
(c) (only after BD-14 is approved) 6. Given a newly self-registered outlet, When it orders, Then the result matches the approved default; one test for self-registered and one for admin-created outlets.

### 2.9 Release impact and classification
(a) and (b) are additive UI/read changes with no migration. (c) changes behavior for new outlets and requires a conscious data decision for existing ones.

**Classification: FIX BEFORE UAT** for (a)/(b) (UAT scenarios U-04 and U-22 cannot be run meaningfully through the UI otherwise); **(c) must be settled before production** (doc 07 marks the default as release-blocking for production). Justification: the display and UI are small and policy-free; the default is the largest receivable control in the process and cannot be chosen by engineering.

---

## 3. C-01 - A failed B2B delivery freezes the order

### 3.1 Claim verification

| Claim | Verdict | Evidence |
|---|---|---|
| `deliveries.order_id` is unique and a second delivery is refused | CONFIRMED | `api/database/migrations/2026_09_08_000012_create_deliveries_table.php:28`; `DeliveryController.php:103-104`. |
| `failed` is terminal | CONFIRMED | `api/app/Models/Delivery.php:81-88` (`assigned` and `in_progress` have outgoing transitions; `failed` falls to `default => false`). |
| A failed B2B delivery does not change the order | CONFIRMED | `DeliveryController.php:155-213`: the only order-status write is on `DELIVERED` (`:207`); `PaymentService.php:278` is the reversal path only. So the order stays `Confirmed`. |
| `started_at` is set when the delivery starts, so a failure after start always has it | CONFIRMED | `Delivery.php:98-99` sets `started_at` on `in_progress`. |
| `InvoiceService::cancelOrder` refuses when `started_at` is set | CONFIRMED | `InvoiceService.php:141-152` (`:148`); 409 "return workflow". |
| Only a delivery that failed from `assigned` can still be cancelled | CONFIRMED | `:148-152`: `FAILED` with `started_at = null` is not "dispatched". The existing test `B2bOrderCancellationInventoryTest.php:232-245` covers the unstarted case. |
| Payment is impossible because it requires `Delivered` | CONFIRMED | `PaymentService.php:143-149` (`['Delivered', 'Partially Paid']`); the single forward path to `Delivered` is `DeliveryController.php:207`. |
| Stock stays deducted and credit consumed | CONFIRMED | No compensation path for `Confirmed` + started delivery (`InvoiceService.php:148`); `CreditLimitService.php:26` counts `Confirmed`. |
| Invoice stays unpaid and goes overdue / is dunned | CONFIRMED | Due date is set at approval (`InvoiceService.php:46`); `InvoiceReminderCandidateSelector.php:23-24` selects unpaid invoices with no order-status filter. |
| The review's "no B2B failed-delivery test" | PARTLY | There is a test, but it locks the dead end: `B2bOrderCancellationInventoryTest.php:212-229` asserts 409, unchanged stock, unchanged invoice for `FAILED` with `started_at` set. There is no test of the order, credit and overdue state after a B2B failure, and none for a recovery path. |
| Documentation presents terminal `failed` as intended | CONFIRMED | `../08_ROLE_AND_STATE_TRANSITION_AUDIT.md:38` ("a completed or failed delivery cannot be re-transitioned"), and BD-08 in `../12_BUSINESS_DECISION_REGISTER.md:81` ("a started or delivered order is refused (409) until that workflow is approved"). |
| Failure reason optional for B2B | CONFIRMED | `UpdateDeliveryStatusRequest.php:26` (`nullable`); the 5-character rule applies only to POS (`DeliveryController.php:176-178`). |
| No UI for the approved cancellation | CONFIRMED | no `/cancel` call anywhere in `web/` outside tests. |

### 3.2 Business problem
Any field failure (customer closed, refused, vehicle breakdown) leaves the order permanently `Confirmed`, the stock committed, the outlet's credit locked and an unpaid invoice that ages as if the goods had been delivered.

### 3.3 AS-IS workflow
Order `Confirmed` -> delivery assigned -> `in_progress` -> `failed`. No recovery: no re-dispatch (unique delivery), no cancel (409), no payment (needs `Delivered`). Only data edits resolve it.

### 3.4 Proposed TO-BE workflow (from doc 04 T1; PROPOSED)
After `failed`, an admin disposition: (i) allow one more delivery attempt, or (ii) cancel with an explicit "goods are back in the warehouse" confirmation that reuses BD-08 compensation (`StockLedgerService::compensateOrderDeductions`). A failure reason becomes mandatory (mirrors POS). Existing failed deliveries need a one-time review list. Returns of delivered goods stay out of scope (BD-21).

### 3.5 Impact analysis
- **Affected users:** driver, admin, owner (`orders:edit`), finance (overdue reports), outlet (credit).
- **Affected modules:** Pengiriman, Pesanan, Invoice/reminders, Credit, Persediaan.
- **Data integrity:** orders in an inconsistent business state (invoice for goods never received); a relaxed rule must keep one transaction and the unique `reverses_movement_id` guarantee.
- **Financial:** overdue receivable and dunning for undelivered goods; credit line locked.
- **Inventory:** stock deducted for goods physically in the warehouse; restoring requires a trustworthy "goods are back" confirmation (BD-08 deliberately refused dispatched goods without one).
- **Operational:** every failed delivery needs manual data repair; operational frequency, not a corner case.
- **Business benefit:** no frozen orders, correct receivable, credit released.

### 3.6 Complexity
**M.** Files: `api/app/Services/InvoiceService.php` (`releaseWarehouseGoods`), `api/app/Http/Controllers/DeliveryController.php` (`store`, `updateStatus`), `api/app/Models/Delivery.php`, possibly a migration (drop/relax the unique key or add a status-history marker), `api/app/Http/Requests/UpdateDeliveryStatusRequest.php`, `web/app/delivery/*`, `web/app/orders/*` (cancel UI), `web/dummy/*`; tests: `B2bOrderCancellationInventoryTest`, `B2bOrderCancellationConcurrencyTest` and `DeliveryConcurrencyTest` (PostgreSQL), `DeliveryTest`. The existing test at `B2bOrderCancellationInventoryTest.php:212-229` encodes the current 409 for `FAILED`; it would have to change with the owner's decision.

### 3.7 Dependencies and decision
- Dependencies: **BD-15 (extends BD-08)**; related C-08 (lock-order deadlock risk, `DeliveryController.php:182-196` locks delivery then order, cancel locks order then delivery) should get a PostgreSQL race test before the path is opened; K4 (cancel dialog UI).
- **Covered by an approved rule?** **No.** BD-08 explicitly refuses dispatched goods until a return workflow is approved, and doc 08 treats `failed` as terminal. Both re-dispatch (a new status path / relaxed unique key) and cancel-after-failure (a new restock trigger based on a human attestation) are new policy. Cannot be implemented without BD-15.
- **Decision-free adjacent work (does not solve C-01):** (1) require a failure reason of at least 5 characters for B2B, mirroring the POS rule at `DeliveryController.php:176-178` (doc 08 roadmap item 9; risk: existing B2B clients that omit it, so it is a small behavior change; confirm with the owner if strict); (2) a read-only admin list of orders whose only delivery is `failed`, so affected orders are visible before the decision; (3) a UI cancel dialog over the approved BD-08 endpoint (K4/TO-08), which helps only the unstarted case; (4) tests for the order/credit/overdue state after a B2B failure documenting the current behavior as a known gap.

### 3.8 Acceptance criteria
(after BD-15; one per approved branch)
1. Given a `Confirmed` B2B order whose only delivery failed after `in_progress`, When an admin selects the approved disposition, Then the order is in a documented actionable state (not silently `Confirmed`).
2. Branch "second attempt": Given that order, When an admin assigns a new delivery, Then a second delivery exists, the first stays `failed` in history, and stock, credit and invoice are unchanged until delivery.
3. Branch "cancel with warehouse confirmation": Given that order and the explicit confirmation with a reason, When cancelled, Then the order is `Cancelled`, the invoice is `cancelled` with balance 0, each `order_deduction` is reversed exactly once (`reverses_movement_id`), the outlet's available credit rises by the order total, and the ledger equals `stock_quantity`; Given no confirmation, Then 409 and nothing changes.
4. Given two simultaneous cancel requests on PostgreSQL, Then stock is restored once.
5. Given any outcome, When the reminder selector runs, Then no collectible invoice remains for undelivered goods.
6. Given a B2B failure, When the driver omits a reason, Then 422 (only if the reason rule is approved).

### 3.9 Release impact and classification
Behavior change in the order lifecycle and a possible migration; touches money (invoice) and stock (ledger). Needs the PostgreSQL concurrency suite before release. UAT scenario U-24 should run as a KNOWN GAP and record the business's expected handling.

**Classification: FIX BEFORE PRODUCTION.** Justification: it needs an owner decision and a medium change on a lifecycle edge, so it cannot honestly be made before UAT starts; it must not ship because every failed delivery freezes an order and ages an invoice. The decision (BD-15 a) should be taken before UAT so the scenario has an expected result. An interim manual procedure should be documented for UAT.

---

## 4. C-02 - B2B has no pickup path

### 4.1 Claim verification

| Claim | Verdict | Evidence |
|---|---|---|
| B2B orders carry no fulfillment method | CONFIRMED | `fulfillment_method` is written only by `PosCheckoutService.php:182`; `OrderCreationService` never references it (grep over `api/app`: only `DeliveryController.php:61`, `PosCheckoutController.php:62-64`, `PosCheckoutService.php:182,275`, `PosDeliveryService.php:94`, migration `2026_12_01_000001...:65`). The column is nullable. |
| `Delivered` is reachable only through a delivery row | CONFIRMED | the only forward write of `Delivered` is `DeliveryController.php:207`. |
| Payment requires `Delivered` or `Partially Paid` | CONFIRMED | `PaymentService.php:143-149` (`:146`). |
| A pickup customer needs a fictitious delivery (driver, recipient, proof URL) | CONFIRMED | `DeliveryController.php:106-110` requires an active driver; delivered needs `recipient_name` and `proof_of_delivery_url` (`UpdateDeliveryStatusRequest`). |
| POS pickup is correct and must stay | CONFIRMED | POS stores `fulfillment_method` and creates no delivery for pickup (`PosCheckoutService.php:182`, `DeliveryController.php:61-62` lists only POS orders with `fulfillment_method = 'delivery'`). |
| B2B pickup customers exist in the business | NOT VERIFIED | The review itself marks this as unknown; nothing in the repository, specs or plans documents B2B pickup. |

### 4.2 Business problem
If any B2B customer collects goods themselves, the system cannot record the hand-over and, therefore, cannot accept payment, except through a fabricated delivery that pollutes delivery and proof-of-delivery data.

### 4.3 AS-IS workflow
Order `Confirmed` -> (no hand-over event) -> workaround: admin assigns a driver, driver marks `in_progress` then `delivered` with an arbitrary recipient and proof URL -> order `Delivered` -> payment possible.

### 4.4 Proposed TO-BE workflow (doc 04 T1; PROPOSED, only if pickup is real)
Add a fulfillment method on B2B orders (default delivery) and a "handed over" transition that moves a `Confirmed` pickup order to a payable state without a `deliveries` row; the hand-over actor and proof are decided by the owner.

### 4.5 Impact analysis
- **Affected users:** admin, driver (metrics), finance, outlets that collect.
- **Affected modules:** Pesanan, Pengiriman, Pembayaran, Invoice.
- **Data integrity:** fictitious deliveries distort delivery counts and proof records.
- **Financial:** unpaid receivables if the workaround is avoided; none if the business has no pickup.
- **Inventory:** none (stock is already deducted at creation).
- **Operational:** an extra manual workaround per pickup.
- **Business benefit:** accurate delivery metrics; payable pickup orders.

### 4.6 Complexity
**M** (only if pickup exists). Files: migration (reuse `orders.fulfillment_method` or add a B2B hand-over marker), `OrderCreationService`, `StoreOrderRequest`/`StoreSalesOrderRequest`, a new transition in `OrderController` or `DeliveryController`, `PaymentService::validatePayableOrder` (`:146`), `web/app/orders/*`, `web/app/admin/orders/*`, dummy parity; tests per transition and POS-isolation regression (`PosB2bIsolationTest`).

### 4.7 Dependencies and decision
- Dependencies: BD-15 (b); the factual question "does B2B pickup exist" comes first. Interacts with C-09 (who may mark delivered).
- **Covered by an approved rule?** **No.** There is no approved or documented B2B pickup requirement. A new status path, a new proof rule and a new payment gate are policy. Nothing can be implemented without an owner decision. **No decision-free fix exists.** Decision-free adjacent work: document the current workaround in the UAT scope and ask the question through scenario U-25.

### 4.8 Acceptance criteria
(after the owner confirms pickup exists and approves BD-15 b)
1. Given a `Confirmed` B2B order marked as pickup, When an authorized actor confirms hand-over, Then the order reaches the payable state and `deliveries` has zero rows for it.
2. Given that order, When a payment is recorded and verified, Then the invoice becomes `paid` through the normal maker-checker path.
3. Given a delivery order, When no delivery exists, Then it cannot become payable (existing rule unchanged).
4. Given a POS pickup or delivery order, When any B2B endpoint is called, Then `PosOrderNotB2bException` still rejects it.

### 4.9 Release impact and classification
New column/transition and a payment-gate change; no impact if B2B pickup does not exist. Do not build speculatively.

**Classification: ACCEPT WITH DOCUMENTED RISK**, with a defined trigger: if the owner confirms B2B pickup is a real process, reclassify to FIX BEFORE PRODUCTION. Justification: the business need is unverified; the cost of building an unrequested transition on the payment gate is higher than documenting the workaround and the risk (fictitious delivery records) for UAT.

---

## 5. R-SALES-01 - Sales reps cannot be assigned to a territory

### 5.1 Claim verification

| Claim | Verdict | Evidence |
|---|---|---|
| `POST /sales/orders` requires a non-null `users.territory_id` equal to the outlet's | CONFIRMED | `api/app/Http/Controllers/SalesOrderController.php:33-47` (403 for null, 403 for mismatch); the same null gate on `SalesOutletController.php:30-35`. |
| Nothing in `apps/api` sets `users.territory_id` | CONFIRMED | grep over `api/app`, `routes`, `database/seeders`, `database/factories`: the column appears only in the migration (`2026_09_16_000002_add_territory_id_to_users_table.php`), `User` `$fillable` (`User.php:28`), and the two read gates. `UserRoleService.php:47` writes `role` only. Tests set it directly (`SalesOrderTest`, `SalesOutletsTest`). |
| Only outlet-to-territory assignment exists | CONFIRMED | `TerritoryController.php:75-91` (`assign` takes `outlet_id`, writes `outlets.territory_id`, audits `territory.outlet_assigned`); `AssignTerritoryRequest.php:16-18`. |
| Territory CRUD/assignment has no web caller | CONFIRMED | no call to `/admin/territories` in `web/` outside tests; there is no territory page (`web/app/admin/` has none). |
| The page tells the rep to ask an administrator | CONFIRMED | `web/app/sales/orders/page.tsx:160-162`. |
| Every rep gets 403 on order entry unless the database is edited | CONFIRMED (source-level; runtime NOT VERIFIED) | follows from the three facts above. |
| Existing documented requirement | CONFIRMED | Phase 7 plan (`docs/pocket/plans/2026-09-16-phase7-mvp-completion/execution-plan.md:945-955, 1040`) specifies sales orders bound by `user.territory_id === outlet.territory_id` and a `users.territory_id` column; it does not specify how the column is assigned. |

### 5.2 Business problem
The territory-bound sales-order workflow is specified, built and tested, but unreachable through the product because no function assigns a rep to a territory.

### 5.3 AS-IS workflow
Admin can tag an outlet with a territory (outlet edit form, or API assign endpoint). A rep opens `/sales/orders`, `/sales/outlets` returns 403 "must be assigned to a territory", the page says "contact the administrator", and the administrator has no screen or endpoint to do it.

### 5.4 Proposed TO-BE workflow
An admin (or an owner with `edit` on the governing key) assigns a rep to one territory (or clears it), with an audit event holding the previous and new territory. Surface: an action on the existing `/admin/users` screen (reachable from the Pengaturan hub, `web/lib/navigation.ts:40-52`), no new menu item, so the six-group / fifteen-menu structure is unchanged. After assignment the rep lists only that territory's active outlets and can order.

### 5.5 Impact analysis
- **Affected users:** admin, owner (conditional), sales reps.
- **Affected modules:** Sales, Settings hub (Kelola pengguna), Territory, Audit Log.
- **Data integrity:** a single nullable FK (existing); audit with previous value; guard that the target user has role `sales`.
- **Financial / inventory:** none directly; enables sales orders that then follow the normal credit and stock rules.
- **Operational:** the Sales menu works end to end; no manual DB edits.
- **Business benefit:** the documented sales order collection (F5) becomes usable.

### 5.6 Complexity
**M.** API: new endpoint (for example `PATCH /admin/users/{id}/territory` or `POST /admin/territories/{id}/sales-users`), a request class, and a controller method modeled on `TerritoryController::assign` (`:75-91`) and `AssignTerritoryRequest`; route under the same governance as territory writes (`api/routes/api.php:295-298`, `canManage('analytics')`, `14_AUTHORIZATION_MATRIX.md:24`); `AuditLogService::record('territory.sales_user_assigned', ...)`. Web: `web/app/admin/users/page.tsx` and `api.ts`, a territory picker (needs a territory list; `GET /admin/territories` exists), dummy parity. Tests: new `SalesTerritoryAssignmentTest` (feature), extend `PlatformOwnerWriteAuthorizationTest`, `SalesOrderTest`/`SalesOutletsTest` (unchanged), `web/app/admin/users/page.test.tsx`.

### 5.7 Dependencies and decision
- Dependencies: precedes R-SALES-03's outlet picker (the territory-scoped list needs an assigned territory).
- Decision: **BD-22 (PROPOSED)**: one territory per rep vs several; whether visits follow the territory (R-SALES-05).
- **Covered by an approved rule?** **Largely yes; a decision-free minimal fix exists.** Basis: the single-territory model is already the approved schema and documented requirement (Phase 7 plan; `users.territory_id` nullable FK); BD-07 and `14_AUTHORIZATION_MATRIX.md:24` already govern territory writes under `canManage('analytics')` with an audit event; there is a direct precedent (`territory.outlet_assigned`). The minimal fix therefore adds no new policy: single territory, role `sales` only (422 otherwise), `canManage('analytics')`, audit with previous and new ID, no change to the territory-binding rules in `SalesOrderController` or `SalesOutletController`. **Needs a decision (BD-22) only if** the owner wants several territories per rep, visit scoping, or a different governing key. Caveat for the reviewer: the exact governing key is inferred from the documented territory-write governance, not stated for user assignment; if there is doubt, the safest option is to confirm it with the owner before merge.

### 5.8 Acceptance criteria
1. Given an admin and a sales user with no territory, When the admin assigns territory T, Then `users.territory_id = T`, an audit row records `previous_territory_id = null` and `territory_id = T`, and the sales user's `GET /sales/outlets` returns only active, non-technical outlets of T.
2. Given that rep, When it posts `POST /sales/orders` for an outlet in T, Then 201 through `OrderCreationService`; for an outlet in another territory, 403 (existing rule unchanged).
3. Given a platform owner without `edit` on `analytics`, When it attempts the assignment, Then 403 (BD-07); with `edit`, success.
4. Given a target user whose role is not `sales`, When assignment is attempted, Then 422 and nothing changes.
5. Given an assigned rep, When the admin clears the territory, Then the rep is back to 403 on order entry and an audit row records the clearing.
6. Given the Pengaturan hub, Then no new menu entry exists (navigation tests unchanged).

### 5.9 Release impact and classification
Additive endpoint and screen; no migration; no data change. Without it, UAT scenario U-45 cannot pass.

**Classification: FIX BEFORE UAT**, conditional on the Sales menu being in UAT scope. If the owner puts Sales out of UAT scope, the item is still required before production if Sales ships (doc 07 BD-22). Justification: small, policy-free, high impact (the whole Sales order chain is dead without it).

---

## 6. R-SALES-03 - GPS check-in cannot work for visits created in the UI

### 6.1 Claim verification

| Claim | Verdict | Evidence |
|---|---|---|
| The visit form posts only free-text `target` and `visit_date` | CONFIRMED | `web/app/sales/page.tsx:16-19` (`scheduleVisit` payload type), `:67`, `:123-124`. The `Visit` type has no `outlet_id` (`web/app/sales/api.ts:12-24`). Dummy mutation likewise (`web/dummy/mutations.ts:803-815`). |
| `outlet_id` is optional on the API | CONFIRMED | `api/app/Http/Requests/StoreSalesVisitRequest.php:28` (`sometimes|nullable`), and a target alone is accepted (`:41-42`). |
| Check-in returns 422 when the visit has no outlet or the outlet has no coordinates | CONFIRMED | `SalesController.php:142-147` and `:198-203` (`withinOutletRadius` returns false); `SalesVisitCheckinTest.php:93` covers the no-coordinates case. |
| Therefore the visit-evidence control is dead on the default UI path | CONFIRMED (source-level) | `scheduleVisit` never sends `outlet_id`. |
| Visits cannot be joined to outlet reporting | CONFIRMED | `visit.outlet_id` is null for UI visits. |
| Existing documented requirement | CONFIRMED | Phase 8 task T6 (`docs/pocket/plans/2026-09-22-phase8-mobile-field-operations/execution-plan/tasks/T6-visit-checkin-checkout-endpoints.md:15-53`): radius validation against the outlet, reject when the outlet has no coordinates with a clear 422. T14 requires the check-in UI on `/sales`. Neither requires an outlet at scheduling. |
| (Additional) Even with `outlet_id`, check-in fails for outlets without coordinates | CONFIRMED | `SalesController.php:201`; `/sales/outlets` does not return coordinates (`SalesOutletController.php:40`). Outlet self-registration makes lat/lng optional (`RegisterOutletRequest.php:28`, `AuthController.php:47`). So the fix cannot guarantee a working check-in unless the outlet has coordinates. |
| (Additional) `/sales/outlets` is territory-scoped and 403 without a territory | CONFIRMED | `SalesOutletController.php:30-39`. A picker built on it depends on R-SALES-01 and silently applies the territory rule to visits, which the review lists as undecided (R-SALES-05). |

### 6.2 Business problem
Sales visit planning is meant to produce GPS evidence of a visit to a customer. A visit created through the UI is attached to no outlet, so the evidence control can never succeed and visit data is unusable for outlet reporting.

### 6.3 AS-IS workflow
Rep types "Nama outlet / kode outlet" into a free-text field and a date -> visit saved with `target` only -> "Check-in" -> 422 "You must be within N meters of the outlet" regardless of where the rep is.

### 6.4 Proposed TO-BE workflow
The scheduling form offers an outlet picker (names from the existing territory-scoped `/sales/outlets`) and posts `outlet_id` with the date. The free-text target remains optional. Check-in then validates against the outlet's coordinates exactly as today. Whether the server must require `outlet_id` for sales-created visits, and whether visits must follow the territory, are separate policy questions.

### 6.5 Impact analysis
- **Affected users:** sales reps, admin (visit oversight).
- **Affected modules:** Sales (visits), Outlet (coordinates), Operasi Lapangan (adjacent).
- **Data integrity:** visits gain a real outlet link; no schema change (`sales_visits.outlet_id` exists).
- **Financial / inventory:** none.
- **Operational:** visit evidence works for outlets with coordinates; outlets without coordinates still fail with the existing 422, so coordinate completeness becomes an operational dependency.
- **Business benefit:** the visit-evidence control becomes real; visits can be reported per outlet.

### 6.6 Complexity
**S.** Files: `web/app/sales/page.tsx` (outlet select, payload), `web/app/sales/api.ts` (`Visit` type gains `outlet_id`/outlet name), `web/app/sales/orders/api.ts` (reuse `fetchSalesOutlets`, `:131-137`), `web/dummy/mutations.ts` (`createDummyVisit`) and `web/dummy` types; tests `web/app/sales/page.test.tsx`, `web/app/sales/api.test.ts`, `web/app/sales/checkin.test.tsx`. API: none required for the UI fix. A server-side "require outlet" rule would touch `StoreSalesVisitRequest.php:28,41` and `SalesTest`/`SalesVisitCheckinTest` and is the policy part.

### 6.7 Dependencies and decision
- Dependencies: **R-SALES-01** (a rep without a territory cannot load the picker); outlet coordinates (data quality).
- Decision: **BD-22 (PROPOSED)** for the server-side mandatory outlet, territory scoping of visits (R-SALES-05), and `completed` only via check-out (R-SALES-04).
- **Covered by an approved rule?** **Partly.** The UI fix (send `outlet_id` that the API already accepts and that the documented T6 check-in assumes) is decision-free: it makes an already-required relation usable and changes no server rule or status path. Two limits: (i) using `/sales/outlets` de facto scopes the picker to the rep's territory, which BD-22/R-SALES-05 leaves undecided, so the reviewer should keep the server unrestricted and state in the PR that the picker, not the API, applies the scope; (ii) making `outlet_id` mandatory on the server, an override for outlets without coordinates, and territory enforcement are **new policy** and need BD-22.

### 6.8 Acceptance criteria
1. Given a rep with an assigned territory, When scheduling a visit in the UI, Then the form lists that territory's active outlets and the request body contains `outlet_id`.
2. Given a UI-created visit for an outlet with coordinates, When the rep checks in within the configured radius, Then 200 and `check_in_at` is set; Given coordinates outside the radius, Then 422 and nothing changes (regression of `SalesVisitCheckinTest`).
3. Given a visit for an outlet without coordinates, When checking in, Then the existing 422 with a clear message (unchanged), and the UI shows it.
4. Given a rep without a territory, When opening the form, Then the picker shows the existing "assigned territory required" message rather than a silent empty form.
5. Given Dummy Mode, When scheduling, Then the simulated visit carries an outlet and creates no network request.
6. Given API clients that omit `outlet_id`, When posting a visit, Then behavior is unchanged (until BD-22 is approved).

### 6.9 Release impact and classification
Frontend-only for the decision-free part; no migration, no API change. Without R-SALES-01 the picker is empty, so ship them together.

**Classification: FIX BEFORE UAT** (if Sales is in UAT scope, same condition as R-SALES-01). Justification: S-sized, decision-free for the UI part, and U-46 cannot pass otherwise. The server-side mandatory-outlet policy is deferred to BD-22 and does not block the UI fix.

---

## 7. Summary table

| Finding | Class | Needs new owner decision? | Decision-free fix possible? | Effort |
|---|---|---|---|---|
| A-08 inactive outlet can order | FIX BEFORE UAT | Short confirmation of BD-13 (narrow "no new orders" reading); no approved rule exists | No (strictly); the guard is trivial once BD-13 is confirmed | S |
| A-13 unlimited default credit | FIX BEFORE UAT (display + limit UI); default settled before production | Yes for default, backfill and hold (BD-14); No for display and limit UI | Yes for exposure display and admin limit UI (existing endpoint, BD-07 authorization, audit); No for default | S (display), S-M (UI), M (default) |
| C-01 failed B2B delivery | FIX BEFORE PRODUCTION | Yes (BD-15 a; extends BD-08; contradicts documented terminal-failed rule and a test) | No (only adjacent visibility, failure-reason rule and cancel UI) | M |
| C-02 no B2B pickup | ACCEPT WITH DOCUMENTED RISK (reclassify if pickup is real) | Yes, and first the factual question whether B2B pickup exists (BD-15 b) | No | M (if built) |
| R-SALES-01 no rep-to-territory assignment | FIX BEFORE UAT (if Sales in UAT scope) | No for a single-territory fix; BD-22 only for multi-territory, visit scoping or a different governing key | Yes (single territory, role sales, `canManage('analytics')`, audit; no new menu) | M |
| R-SALES-03 visit check-in cannot work | FIX BEFORE UAT (same condition) | UI part no; server-side mandatory outlet and territory scoping need BD-22 | Yes for the UI outlet picker sending `outlet_id`; depends on R-SALES-01 and outlet coordinates | S |

## 8. Recommended implementation order

1. **Owner questions first (no code):** confirm BD-13 narrow reading; answer "does B2B pickup exist" and the BD-15 failed-delivery branch; decide whether Sales is in UAT scope (BD-22); decide the BD-14 default (or accept unlimited as a known UAT gap).
2. **R-SALES-01** (single-territory assignment on the existing Kelola pengguna screen). Decision-free; unblocks everything in Sales.
3. **R-SALES-03** UI outlet picker (needs step 2); add a note in the UAT scope that outlets need coordinates.
4. **A-13 (a) and (b):** exposure on the approval view and the credit-limit field on the outlet screen. Decision-free; makes U-04 and U-22 meaningful.
5. **A-08** guard in `OrderCreationService` with the four tests, once BD-13 is confirmed; add the UI sentence.
6. **C-01:** after BD-15 (a), implement the chosen branch with PostgreSQL concurrency tests (including the C-08 lock-order pair); until then run U-24 as a KNOWN GAP and document the manual procedure. Decision-free helpers (failed-delivery review list, cancel dialog UI) can be added earlier.
7. **A-13 (c):** apply the BD-14 default and a backfill decision before production.
8. **C-02:** only if the owner confirms the process; otherwise keep the documented risk.

## 9. Limits of this disposition

Source-level read only; nothing was executed, so runtime behavior (for example the 422/403 responses and the PostgreSQL lock behavior) is NOT VERIFIED. Effort sizes are engineering estimates. Test names cited were read, not run. "Decision-free" means no new business policy is introduced beyond existing approved rules and documented requirements; it does not mean no review is needed. The governing RBAC key for assigning a rep to a territory (R-SALES-01) is inferred from the documented governance of territory writes and should be confirmed in review.
