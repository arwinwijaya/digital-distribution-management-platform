# Review B: POS lifecycle, Invoice lifecycle, Payment and reconciliation

Scope: read-only review of source at HEAD 96362a6. Nothing was executed (no tests, artisan, docker). Test coverage statements come from reading test names and bodies, not from running them. Approved decisions D1-D8, BD-07, BD-08 are treated as fixed. Pending BD-01/02/03/05/06/09-12 are not decided here. Anything labelled PROPOSED is a suggestion, not policy. Hardware (barcode scanner, receipt printer) is NOT VERIFIED.

Paths below are relative to `apps/api` unless prefixed `web:` (= `apps/web/src`).

---

## 1. POS retail lifecycle

### (a) AS-IS steps

1. Product lookup (`GET /api/pos/lookup`, `rbac:kasir:edit`, throttle `api-lookup`): `PosLookupService::lookup` (app/Services/PosLookupService.php:30). Order is exact barcode, then exact SKU, then name search. Input is trimmed, case-sensitive, unpurchasable products return `unavailable` and are never addable. Barcode is DB-unique (migration 2026_11_29_000004).
2. Cart is client-only state: `web:app/pos/page.tsx:28` (`useState<Line[]>`). Barcode input is a text field submitted by Enter (`scan()` line 90). It is compatible with a keyboard-wedge scanner, but no scanner was tested (NOT VERIFIED).
3. Buyer: empty `buyer_outlet_id` means walk-in (optional name/phone, D3, table `pos_buyer_details`). Otherwise an existing non-technical outlet (`PosCheckoutService::resolveBuyer`, line 318). The technical seller outlet is rejected as buyer.
4. Void: `page.tsx:239` only runs `setCart([])`. There is no server call. No Order, Payment or stock effect exists before payment (D7 pre-payment void).
5. Checkout: `POST /api/pos/checkout` (`rbac:kasir:edit`, `pos.writes`, throttle `api-pos_checkout`) -> `PosCheckoutController::store` -> `PosCheckoutService::checkout` (line 48) -> `run()` inside `DB::transaction` (line 105). Steps inside `run()`:
   - Replay lookup by `orders.idempotency_key` = `pos:{cashierId}:{key}` with a sha256 payload fingerprint (lines 107-114).
   - Resolve technical seller, channel and buyer.
   - Lock products in ascending id order (`lockForUpdate`, line 125), then check purchasable and `stock_quantity >= qty` (lines 130-135). Price comes from the DB; client prices are ignored.
   - Delivery fee is server-side setting only (lines 145-148).
   - Non-cash: `amount_received` must equal the server total exactly (D6), and the `(method, reference)` duplicate check runs. Cash: tender must be >= total.
   - Write Order (`Paid`), PosBuyerDetail, PosDeliveryDetail, OrderItems, stock decrement plus `stock_movements` row (`pos_sale`), Invoice (`POS-YYYYMMDD-{orderPk}`, status `paid`, balance 0), Payment (`completed`, amount = total), OrderStatusHistory, audit `pos.checkout`.
6. Cash vs non-cash: cash is `verification_source=trusted_cash` (cashier's own count, `verified_by` null). Non-cash requires `kasir_verify:edit` (`assertCanVerify`, line 386; denial is audited) plus a mandatory free-text `verification_reference` (PosCheckoutRequest::withValidator). The Payment is stored as `completed` with `verification_source=pos_attested` and `verified_by = the cashier` (lines 236-237). There is no `pending` POS payment, so the sale is atomic.
7. Fulfillment: `handover`, `pickup` or `delivery`. Delivery requires recipient details. The order is `Paid` and stock is deducted at checkout regardless of fulfillment. Dispatch happens later via the B2B delivery module (`PosDeliveryService::assertAssignable`). A failed delivery never refunds or restocks by itself (`PosDeliveryService` header comment; `recordReturn` records facts only).
8. Receipt: returned by the checkout response (201 new, 200 replay) and rebuilt on demand by `GET /api/pos/transactions/{id}/receipt` (`rbac:kasir:read`, `PosCheckoutService::receiptFor`). Rendering and printing are in the browser: `ReceiptView` (page.tsx:275) calls `window.print()` with paper 80, 58 or A4 CSS.
9. Refund (D7/D8): `POST /api/pos/transactions/{id}/refund` (`kasir_refund:edit`, `pos.writes`, throttle) -> `PosRefundService::refund`/`run` (line 67):
   - Locks the order, requires a `completed` payment, and allows at most one refund per order (DB unique `pos_refunds.order_id`).
   - The amount always equals the original payment (full only).
   - Restock only for the item quantities the actor states were returned and are saleable (default 0), capped by `PosDeliveryService::restockCap`.
   - Writes `pos_refunds`, `pos_refund_items`, a `pos_refund` ledger movement and audit `pos.refund`.
   - The original Order, Invoice and Payment are not modified.
   - The system does not move money (`funds_returned_outside_system`).
10. Reporting: `AnalyticsService::orderQuery()` and `paymentQuery()` exclude refunded POS orders from their original period (AnalyticsService.php:389, 414). This is D8 restatement and is correct as approved.

### (b) Recognition points

| Event | Where it happens |
|---|---|
| Money recognized (sale and payment) | PosCheckoutService.php:167-183 (Order `Paid`, `paid_amount`=total) and :226 (Payment `completed`). Recognized at checkout even for delivery fulfillment. |
| Receivable created | None for POS, by design (D5). The Invoice is created already `paid`, balance 0, and `Paid` is outside the `outstandingOrderQuery` status list. |
| Invoice created | PosCheckoutService.php:213-224, same transaction as the sale. |
| Stock moved | :207-209, same transaction. Refund restock only at PosRefundService.php:136, only for declared saleable returns. |
| Refund recognized | `pos_refunds` row. The sale disappears from reporting (D8). Nothing is posted to the original Order, Invoice or Payment. |

### (c) Controls present

- Server-authoritative pricing and fee.
- Idempotency key bound to the cashier id plus a payload hash. A different payload under the same key returns 422.
- DB uniqueness: `orders.idempotency_key`, `payments.idempotency_key`, `payments_method_reference_unique`, `pos_refunds.order_id`, `pos_refunds.idempotency_key`.
- Stable product lock ordering. Single transaction for Order, Invoice, Payment and stock.
- Kill switch `POS_WRITES_ENABLED`. Dedicated permissions `kasir`, `kasir_verify`, `kasir_refund`.
- Immutable audit log (model-level only).
- POS rows are isolated from B2B approval, payment and cancel paths (`PosOrderNotB2bException`).

### (d) Exception scenarios

| Scenario | Expected | Actual (code) | Test coverage |
|---|---|---|---|
| Invalid barcode | Clear "not found", nothing added | `not_found`/`unavailable` status; UI shows an error and clears the field (page.tsx:99) | PosBarcodeLookupTest (12 tests: exact, trimmed, case-sensitive, unavailable vs not_found). Scanner hardware NOT VERIFIED |
| Duplicate checkout (double click, retry) | One sale | Same key returns the original receipt (200); a different payload returns 422; `attemptKey` is a `useRef` (page.tsx:50) | PosCheckoutTest::test_retry_with_same_key..., PosCheckoutConcurrencyTest (same-key concurrent creates one sale) |
| Insufficient stock | Reject, nothing written | 422 `Stok ... tidak mencukupi`, rolled back | PosCheckoutTest::test_rejections_leave_no_partial_records |
| Simultaneous purchase of limited stock | Only available units sell | Row locks in ascending id order, stock re-checked after the lock | PosCheckoutConcurrencyTest::test_two_checkouts_for_the_last_units..., ::test_a_stock_adjustment_racing_a_checkout_never_oversells |
| Failed/unverified non-cash | No sale and no record | Rejected before any write (mismatch or missing reference). A failure after external verification writes audit `pos.noncash_checkout_failed` ("reconcile manually", no refund) | PosNonCashCheckoutTest (missing/wrong input, failed-after-verify record). Reconciliation workflow = BD-02 pending |
| Duplicate payment | Reference cannot back two payments | App check plus DB unique `(payment_method, verification_reference)` | PosNonCashCheckoutTest::test_a_reference_can_back_only_one_payment..., concurrency test |
| Payment reversal on POS | Not possible; only a full refund | `PosOrderNotB2bException` on the B2B reverse path | PosB2bIsolationTest |
| Invoice generation failure | Whole sale rolls back | Same transaction, so there is no "paid but no invoice" state | Implied by atomic rollback tests (no dedicated forced-failure test seen) |
| Duplicate invoice | Impossible | `invoices.order_id` unique and `invoice_number` unique | Schema-level; PosCheckoutTest asserts exactly 1 |
| Receipt printing failure after checkout | Sale stays committed; the receipt can be reprinted | Printing is client `window.print()` only. The modal stays open and history has a "Struk" button | Hardware/print NOT VERIFIED. No automated print test |
| Network interruption during checkout | The retry creates no second sale | Retry with the same in-memory key replays. A page reload creates a new key (see B-09) | Replay covered. Reload scenario not covered |

### (e) Findings (POS)

**B-03 (P2) Cash tendered and change are not persisted; reprint and replay show change 0.**
- Expected: a reprinted or replayed receipt shows the same tendered amount and change as the original.
- Actual: `receipt()` uses `$received ?? total` (PosCheckoutService.php:264). Only the first response carries the real `amount_received`. `Payment.amount` = total and no tender column exists. `GET .../receipt` (the "Struk" reprint) and the idempotent 200 replay show `amount_received`=total and `change`=0.00. The UI prints "Kembali" from this value (page.tsx:316).
- Root cause: the tender is not stored; it is derived.
- Impact: cash reprints and disputes show a false change figure, and no drawer reconciliation basis exists.
- Remediation (PROPOSED): store `amount_tendered` (and derived change) on the POS payment or order detail row, and use it in `receipt()`.
- Decision: none for storage. Whether a reprint is marked "COPY" is a business choice.
- Acceptance: a cash overpay checkout followed by a reprint and a replay shows identical tender and change.

**B-04 (P2) POS has no separation of duties between sale, attestation and refund.**
- Expected: whoever attests a non-cash payment or refunds a sale is not necessarily the person who rang it up, or the exposure is explicitly accepted.
- Actual: one actor with `kasir:edit` + `kasir_verify:edit` + `kasir_refund:edit` can sell, self-attest the non-cash reference as `verified_by`, and refund the sale. There is no maker-checker on refund (PosRefundService has none; B2B has one in `PaymentService::assertIndependent`). The default matrix (RbacMatrixSeeder POS_MATRIX lines 123-135) grants all of this only to `admin` and `platform_owner`. `finance` is read-only. There is no dedicated cashier role, so a cashier must be an `admin`, which carries wide admin power.
- Root cause: D6 and D7 approved attestation and the refund permission as the control, with no second person.
- Impact: insider refund fraud or cash skimming relies on audit and after-the-fact review only. Non-cash "verification" is only as good as the actor's text.
- Remediation: do NOT override D6/D7. PROPOSED options for owner decision: (i) provision a narrow cashier role or matrix preset with `kasir:edit` only, with attest and refund held by a supervisor; (ii) optional second-approver or amount threshold for refunds; (iii) a daily report of refunds and self-attested non-cash by actor.
- Decision: new BD needed (not D6/D7 reinterpretation).
- Acceptance: the chosen option is encoded in the matrix and tested.

**B-08 (P2, DEFER) No cash-drawer/shift close, no "reconciled" state, no non-cash settlement matching.**
- Expected: a retail process normally has a daily close that compares cash count and non-cash totals against expected values.
- Actual: no shift, closing, drawer or settlement concept anywhere in app or migrations (grep). POS history has no per-cashier or per-method totals. The payment states are only `pending_verification`, `completed` (= verified = effective = settled), `rejected`, `reversed` (Payment.php:16-25). Nothing matches a verified transfer to a bank statement.
- Root cause: out of scope of D1-D8. BD-02 only covers "verified externally, checkout failed".
- Impact: shortfall and overage are invisible, and non-cash "settled" means "attested".
- Remediation (PROPOSED): DEFER until finance defines the policy. A minimal first step is a read-only daily POS summary by cashier and payment method.
- Acceptance: a finance-approved close procedure, then a report that reproduces it.

**B-09 (P3) The idempotency key survives only in memory.**
- Expected: a retry after a reload or crash cannot double-charge.
- Actual: `attemptKey = useRef(newIdempotencyKey())` (page.tsx:50) and the cart is also in memory. After a reload the cashier must rebuild the cart and gets a new key. If the first request had committed, a second sale can be created for cash. Non-cash is protected by the unique reference.
- Impact: low, because the cashier rebuilds the cart, but real after a timeout with an unclear outcome.
- Remediation (PROPOSED): persist the key and payload hash in sessionStorage until a response is received, and show a "check history first" hint on timeout.
- Acceptance: a timeout followed by a reload and re-submit replays rather than duplicates.

**B-10 (P3, decision) A failed POS delivery is terminal, with no redelivery.**
- Actual: `Delivery::FAILED` has no outgoing transition and `assertAssignable` refuses a second delivery (PosDeliveryService.php:92). The only way out is a full refund, including the delivery fee (D7: no partial refund).
- Impact: a customer who still wants the goods must be refunded and re-rung.
- Decision: whether to allow re-dispatch of a failed POS delivery. DEFER.

**B-11 (P3) Refunded goods that are not restocked leave no write-off record.**
- Actual: `quantity_restocked` defaults to 0 (PosRefundRequest). Unreturned units stay deducted with no shrinkage or loss movement. This follows the D7 rule that only physically returned, saleable goods are restocked.
- Impact: unexplained variance in stock reconciliation.
- Remediation (PROPOSED): report units sold-and-refunded-not-restocked per period.

**B-16 (P3) POS financial writes can commit without an audit row.**
- `AuditLogService::record` swallows failures by design (AuditLogService.php:36). This is a documented limit (doc 14). It is listed here because POS refund and sale are money events.
- Remediation: log at error level and alert. Not a policy change.

### (f) Recommendation: IMPROVE (checkout, refund, void: KEEP core; add B-03, B-09; SoD/close = DEFER pending decisions)
### (g) Maturity: 4/5 for checkout and refund (atomic, idempotent, concurrency-tested on PostgreSQL per test names). 2/5 for operational close and controls (B-04, B-08). Print and scanner: NOT VERIFIED.

### (h) Already correct, keep unchanged

- Server-side pricing and delivery fee, and the `delivery_fee` prohibition.
- Single-transaction sale with ascending-id product locks.
- Idempotency fingerprint, including the walk-in identity only when it is supplied.
- Non-cash exact-total rule, DB-backed unique reference, and the audit of failures with the "no refund issued" note.
- Refund immutability of the original records, one refund per order, restock capped by delivery return facts.
- D8 restatement in AnalyticsService.
- POS-vs-B2B isolation of payment, approval and cancel paths.
- Audit payload excluding walk-in PII.

---

## 2. Invoice lifecycle (B2B and POS receipts)

### (a) AS-IS

- B2B: the invoice is created when an admin approves the order (`OrderController::approveInTransaction`, OrderController.php:~290-306 -> `InvoiceService::createForApprovedOrder`, InvoiceService.php:23). Number `INV-YYYYMMDD-{orderPk}`, `due_date = issue + outlet payment term` (default 7 days), status `unpaid`, audit `invoice.created`. It is idempotent: the existing invoice is reused under lock. The backfill command (`InvoiceBackfillService`) reuses the same method and skips POS.
- POS: the invoice is created inside checkout, `POS-YYYYMMDD-{orderPk}`, `paid`.
- Status changes (B2B): `PaymentService::settle` (PaymentService.php:263) derives `paid_amount`, `balance_amount` and status (`unpaid`/`partially_paid`/`paid`) from `completed` payments only. It runs on record (trusted cash), verify and reverse.
- Cancel (B2B): `InvoiceService::cancelOrder` (BD-08). Blocked if any payment row exists, and blocked once goods are dispatched or delivered. Compensating stock is written from ledger history.
- Read and print: `GET /api/invoices`, `/invoices/{id}`, `/invoices/{id}/pdf` (Dompdf, one corporate template). POS receipt: `GET /api/pos/transactions/{id}/receipt` and browser print. POS reprint is the same endpoint, unlimited, not audited and not marked as a copy.

### (b) Recognition

| Item | Where |
|---|---|
| B2B receivable | Created at approval (invoice `unpaid`, balance = total), InvoiceService.php:41-51. Payments are only allowed on `Delivered`/`Partially Paid` orders (PaymentService.php:146). |
| POS | No receivable. Invoice born `paid` (PosCheckoutService.php:213). |
| Duplicate financial record POS vs B2B | None. A POS sale produces one Order, one Invoice and one Payment, and none of them is also an AR record. The B2B flows reject POS orders (`PosOrderNotB2bException`). Order, payment and analytics lists scope POS out. Invoices are NOT scoped (B-01). |

### (c) Controls

- `invoices.order_id` unique and `invoice_number` unique (migration 2026_09_10_000020).
- Row lock plus replay on creation.
- Status is derived only from effective payments.
- The cancel path is guarded.
- Authorization: outlets see only their own invoices, and global scope is admin/platform_owner/finance behind `invoices:read`.
- Immutability is by convention only: nothing blocks `Invoice::update` outside the services, and no DB trigger or model guard exists (contrast `AuditLog` model guards).

### (d) Exceptions

| Scenario | Expected | Actual | Coverage |
|---|---|---|---|
| Invoice generation failure (B2B) | Approval does not leave an order approved without an invoice | The status change and invoice are in one transaction. A retry on `Confirmed` creates the invoice | InvoiceConcurrencyTest, InvoiceTest, InvoiceBackfillTest |
| Duplicate invoice | Impossible | Unique `order_id` plus lock | InvoiceConcurrencyTest |
| POS invoice failure | N/A | Atomic with the sale | see section 1 |
| Cancellation | Only an unpaid invoice with no payments and undelivered goods | As implemented; after delivery there is no credit note or return path (B-12) | B2bOrderCancellationConcurrencyTest, InvoiceTest |

### (e) Findings (Invoice)

**B-01 (P2) POS invoices are mixed into the B2B invoice list, PDF and finance metrics.**
- Expected: a source split like the one the audit documents for orders and payments (D5).
- Actual: `InvoiceController::index` (`Invoice::query()` with no source filter), `show`, `pdf` and `InvoiceMetricsService::invoiceQuery` (InvoiceMetricsService.php:108) never filter `source`. `PosB2bIsolationTest::test_pos_generic_lists_exclude_pos...` covers orders and payments only. The invoice endpoints do not check `kasir:read` either, unlike `/orders/{id}`.
- Impact:
  - Finance's invoice list is padded with POS rows.
  - `metrics.issued`, `status_counts.paid` and `collection.fully_collected_count` count POS invoices. POS collects at 0 days, which pulls `collection.average_days` towards 0.
  - The POS invoice PDF prints the technical seller as "Nama Outlet" (pdf.blade.php:258) with an A4 B2B template.
  - The download filename is `INV-{date}-{invoiceId}.pdf` even for `POS-...` numbers.
- Root cause: source isolation was applied to orders and payments but not to invoices.
- Remediation (PROPOSED): decide whether POS invoices belong in the B2B invoice surface. If not, scope by `source='b2b'` before pagination and counts, and keep the POS receipt as the POS document. If yes, show a source column and exclude POS from the collection-time KPI.
- Decision: owner or finance chooses.
- Acceptance: metrics and list totals equal the B2B-only totals while a POS-side receipt stays reachable via the kasir path. A test seeds one POS invoice and asserts the totals.

**B-02 (P2) A refunded POS sale still shows the invoice as `paid`.**
- Expected: finance can see on the invoice surface that the money was returned.
- Actual: D7 deliberately leaves the Order, Invoice and Payment untouched. Only the receipt (`refundSummary`) and `/pos/transactions` (`refunded`) carry the refund. `/invoices` and the PDF show `paid`/LUNAS with no refund marker. The metrics count it as collected. Only AnalyticsService excludes it.
- Root cause: D8 restatement was implemented in analytics only.
- Remediation (PROPOSED, no change to the immutable rows): expose `refunded` in the invoice list and detail by `exists pos_refunds`, and exclude refunded POS invoices from invoice metrics, or resolve via B-01 (scoping them out).
- Acceptance: after a refund, `/invoices` and the PDF show a refunded marker and metrics ignore it.

**B-12 (P2, DEFER) B2B has no credit note, return, or adjustment after delivery.**
- Actual: `cancelOrder` refuses delivered goods ("Use the return workflow instead"), but only the POS return workflow exists (`/deliveries/{id}/return` is POS-only). A wrong or disputed delivered B2B invoice can only be left open or have its payments reversed (and a reversal is explicitly not a refund). Overpayment is refused (`amount > outstanding`, PaymentService.php:123), so excess funds, customer credit and advance payments before delivery cannot be recorded. No write-off exists.
- Impact: AR cannot be corrected through the system. This is an accounting policy gap, not a bug.
- Decision: finance defines credit note, write-off and unapplied-cash policy. Do not invent it. DEFER.

**B-13 (P3) Invoice numbering and immutability are convention-level.**
- The number is `INV-{date}-{orderPk}`, not a gapless sequence, and the tax line is a constant `0.00` (PaymentController receipt block). The PDF filename uses the invoice id, not the number. The rules are enforced in services, not the database.
- Decision: whether legal numbering or tax invoicing (PPN) is required is a business and legal question. Not decided here.

### (f) Recommendation: IMPROVE (B-01/B-02 first), KEEP creation, numbering uniqueness and status derivation
### (g) Maturity: 3/5 (creation and status derivation are strong; POS/B2B surface separation and AR adjustments are weak)
### (h) Keep unchanged

- Idempotent invoice creation under lock.
- Status derived from effective payments only.
- The BD-08 cancellation rules.
- Invoice ownership authorization for outlets.
- POS and B2B number prefixes, which cannot collide.
- Immutability of the original POS invoice at refund.

---

## 3. Payment and reconciliation

### (a) AS-IS (B2B)

- Record (`POST /api/payments`, `rbac:payments:edit`, `PaymentService::record`, line 34): allowed for admin, finance, or the order's own outlet user. Order must be `Delivered` or `Partially Paid`. The invoice must not be paid or cancelled. `amount <= outstanding`, partial amounts allowed. Locks run outlet then order then invoice. Idempotency key unique in the DB.
  - Trusted cash: only `finance` + method type cash becomes `completed` immediately (`isTrustedCashRecording`, line 201), with `verification_source=trusted_cash`.
  - Everything else is stored as `pending_verification`, which has no financial effect on balance, credit or analytics.
- Verify (`POST /payments/{id}/verify`, `payments_verify:edit`): independent reviewer; recorder blocked by maker-checker (`assertIndependent`, line 501); revalidates the balance; sets `completed`, `verified_by`, `verified_at`, the reference and a generated `RCT-...` receipt reference; `settle()` recomputes the order and invoice.
- Reject: reason mandatory; terminal; balances untouched.
- Reverse (`payments_reverse:edit`): recorder and verifier both blocked; writes an immutable `payment_reversals` row (one per payment, DB unique); status `reversed`; `settle()` returns the order to `Delivered` and the invoice to `unpaid`/`partially_paid`. It does not refund money, cancel the order or touch stock.
- Allocation: one invoice per order, so allocation is the order's total vs the sum of `completed` payments. Multi-invoice or unapplied-cash allocation is absent (B-12).
- POS payments: separate path (section 1); excluded from `/payments`.

### (b) Recognition points

| State | Where | Financial effect |
|---|---|---|
| Recorded (B2B, not finance cash) | `pending_verification` | None |
| Verified/effective = "settled" | `completed` (Payment.php:21) | Order `paid_amount`, invoice paid/balance, credit, analytics |
| Rejected | `rejected` | None |
| Reversed | `reversed` + `payment_reversals` | Balance restored, counted in the reversal's own period (B2B) |
| Refunded | B2B: no state; POS: `pos_refunds`, outside the Payment row | POS restated into the original period (D8) |
| Reconciled to bank | **no such state** | n/a (B-08) |

An unverified B2B payment is NOT treated as settled: `validCompletedPaymentCents` and `settle` count only `completed`. This is correct and tested (PaymentLifecycleTest::test_outlet_submission_is_pending_and_has_no_financial_effect and ::test_dashboard_totals_exclude_pending_rejected_and_reversed_payments). The POS non-cash path is different: a self-attested reference is stored as `completed` immediately (B-04).

### (c) Separation of duties (as configured)

| Actor | Can |
|---|---|
| outlet user | Record own-order payment (pending) |
| finance | Record; cash is trusted and immediately effective; non-cash pending. Cannot verify, reject or reverse by default; `payments_verify`/`payments_reverse` are seeded only to admin and platform_owner (RbacMatrixSeeder:140-145) |
| admin | Record (pending, even cash: `test_admin_cash_is_not_trusted`), verify others' payments, reverse; run POS (sell, attest, refund) |
| platform_owner | Verify and reverse via the matrix; cannot record payments (doc 14). Also holds POS write permissions |
| maker-checker | The recorder cannot verify, reject or reverse their own payment, and the verifier cannot reverse their own verification. Enforced in the service even for racing direct API calls. |

### (d) Exceptions

| Scenario | Expected | Actual | Coverage |
|---|---|---|---|
| Failed/unverified payment | No financial effect | Pending or rejected is excluded everywhere | PaymentLifecycleTest (pending, rejection terminal) |
| Duplicate payment (same key) | Replay | `findPaymentForUpdate` plus validation of order, amount and method | PaymentTest, PaymentConcurrencyTest |
| Duplicate payment (same bank reference) | Blocked | DB unique `(method, reference)`. No app check on the B2B verify path (B-07) | POS side covered; B2B verify duplicate reference: no test found |
| Overpayment (concurrent) | Blocked | Locked recompute | PaymentLifecycleConcurrencyTest::test_concurrent_cash_payments_cannot_overpay_one_invoice |
| Payment reversal | One only, with a reason, independent actor | Enforced | PaymentLifecycleTest (6 reversal tests), concurrency tests |
| Partial payments | Supported | `partially_paid` | PaymentTest, PaymentLifecycleTest |

### (e) Findings (Payment)

**B-06 (P2) B2B verification evidence is optional even for transfers.**
- Expected: a non-cash verify requires an evidence reference, as POS does.
- Actual: `VerifyPaymentRequest` has `verification_reference` nullable. The UI label says "(opsional)" (web:app/payments/page.tsx:155). A bank-transfer payment can be verified, and therefore settled, with no reference. The `receipt_reference` is a random `RCT-...` generated by `ReceiptService::generate`, not evidence.
- Impact: an independent reviewer is the only control, with no audit trail of what was checked.
- Remediation (PROPOSED): require the reference when the method type is not `cash`, mirroring POS.
- Acceptance: verify on a transfer without a reference returns 422 and nothing changes.

**B-07 (P3, by code reading only) A duplicate B2B verification reference surfaces as a database error.**
- `runVerify` sets `verification_reference` with no pre-check and no `QueryException` handling (PaymentService.php:323-330). The unique index `payments_method_reference_unique` then throws and the transaction rolls back (no corruption), but the client likely gets a 500 instead of a 422. I did not run it, so treat it as a code-reading finding.
- Remediation: pre-check or map the exception to 422. Acceptance: a duplicate reference returns 422 with the message used in POS.

**B-05 (P3, decision) Finance cannot verify or reverse payments by default.**
- Finance may record trusted cash that is effective immediately but is not a reviewer. All verification sits with admin/platform_owner, who also run POS. The matrix is editable, and doc 14 states this is deliberate "until the organisation designates reviewers".
- Decision: who is the designated payment reviewer, and should finance-recorded trusted cash get a periodic independent review? Do not change the defaults without an owner decision.

**B-08 (see section 1)** also covers "reconciled": no bank or cash matching, and a verified transfer is "settled" by reviewer attestation only.

### (f) Recommendation: KEEP lifecycle, IMPROVE (B-06, B-07), DEFER reconciliation and credit/refund policy (B-08, B-12), NOT VERIFIED for real bank or provider integration (none exists)
### (g) Maturity: 4/5 for B2B lifecycle and maker-checker (tests on states, races, replay). 2/5 for reconciliation.
### (h) Keep unchanged

- `completed` as the single effective state, so pending, rejected and reversed are excluded everywhere.
- Maker-checker including verifier-reversal independence.
- One reversal per payment (DB unique).
- Lock order outlet, order, invoice, payment.
- Reversal explicitly not a refund (UI text, page.tsx:144).
- B2B reversal posted in the reversal's period vs POS restatement (two separate policies).
- Unique reference index shared by POS and B2B.

---

## Findings summary

| ID | Sev | Topic | One line |
|---|---|---|---|
| B-01 | P2 | Invoice | POS invoices appear in B2B invoice list/PDF/metrics (collection KPI skewed) |
| B-02 | P2 | Invoice | Refunded POS invoice still `paid` outside the receipt |
| B-03 | P2 | POS | Cash tendered/change not stored; reprint and replay show change 0 |
| B-04 | P2 | POS/SoD | Same actor can sell, self-attest non-cash and refund; no cashier role; admin = cashier |
| B-06 | P2 | Payment | B2B transfer verification needs no reference |
| B-08 | P2 | Reconciliation | No drawer or shift close, no reconciled state, verified = settled |
| B-12 | P2 | Invoice/AR | No credit note, adjustment, overpayment, advance or write-off for B2B |
| B-05 | P3 | Payment | Finance holds no verify/reverse by default (decision) |
| B-07 | P3 | Payment | Duplicate B2B reference likely a DB error rather than 422 (unverified) |
| B-09 | P3 | POS | Idempotency key lives only in memory; reload loses it |
| B-10 | P3 | POS | Failed POS delivery is terminal; refund only |
| B-11 | P3 | POS | Unrestocked refunded units have no loss record |
| B-13 | P3 | Invoice | Numbering/tax/immutability by convention; legal needs undecided |
| B-16 | P3 | Audit | Audit failure swallowed on money events (documented) |

No P0 or P1 found. Reasoning: money-affecting integrity paths (atomicity, idempotency, locking, maker-checker, unverified-not-settled for B2B) are implemented and tested. The gaps are reporting separation, process controls and policy.

## Not verified / blocked

- Barcode scanner behavior, receipt printer (thermal 58/80 mm), browser print layout, and the actual PDF output were not exercised.
- No test was run. Coverage statements are based on reading test names and bodies.
- The B-07 behavior is inferred from code, not reproduced.
- Production data, real PostgreSQL concurrency results and real payment-provider behavior are out of scope. None exists in code.
- The audit docs' claims (D6, D7, D8, D5) were checked against code and hold. The gaps B-01, B-02, B-03, B-06 are not listed in docs 06/07/09.
