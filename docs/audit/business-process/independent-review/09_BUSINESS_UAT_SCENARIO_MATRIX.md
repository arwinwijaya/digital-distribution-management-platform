# 09 - Business UAT scenario matrix

Authoritative UAT scenario list for Checkpoint F (`docs/release/CHECKPOINT_F_RELEASE_CANDIDATE_UAT.md` refers here; it does not keep a separate copy). Scenarios are written for business users on an isolated UAT environment with fictional data, and are mapped to the AS-IS processes P1-P16 in `01_AS_IS_BUSINESS_PROCESS_MAP.md`.

**Result column:** all scenarios are `NOT RUN`. No business user has executed any scenario. Allowed values: PASS / FAIL / BLOCKED / NOT RUN.

**Expected outcome:** stated as the behavior of the *current* implementation unless the row is marked **KNOWN GAP**, which means the review found that the current behavior differs from what a distribution business would expect (finding ID given). A KNOWN GAP scenario is expected to expose the gap; its purpose is to give the business owner evidence for the related decision (BD-xx), not to be passed. UAT may not be signed off while a KNOWN GAP marked "blocking" is unresolved or its risk is not accepted in writing.

Role names: **Admin**, **Owner** (platform_owner), **Finance**, **Sales**, **Driver**, **Outlet** (customer user), **Cashier** (today an admin or owner holding the `kasir*` keys). Owner write actions require `edit` on the governing menu (BD-07).

## A. Master data (P1)

| ID | Process | Role | Scenario | Expected outcome | Exception / variation | Result |
|---|---|---|---|---|---|---|
| U-01 | P1 | Admin, Owner | Create a product with SKU, price, optional barcode and opening stock; edit its price; deactivate it. | Price history recorded; opening stock appears as a ledger adjustment; audit events exist; deactivated product cannot be ordered but old orders keep their lines. | Duplicate SKU or barcode is rejected. Sales or Outlet attempting the same is refused. | NOT RUN |
| U-02 | P1 | Admin | Create a sales channel; assign it as an outlet default; deactivate a channel that has orders. | Referenced channel is deactivated, not deleted; new orders use the outlet default. | Renaming or deactivating `B2B-OUTLET` leaves new orders unattributed (A-05): record what happens. | NOT RUN |
| U-03 | P1 | Admin | Create an outlet (admin path) and self-register an outlet (public path); compare. | Admin path audited; phone numbers unique. **KNOWN GAP (A-09):** self-registration is immediately active and unaudited; record the owner's expectation. | | NOT RUN |
| U-04 | P1 | Admin | Set, lower and view a credit limit through the API/tools available. | Change audited with previous value. **KNOWN GAP (A-13):** no admin screen for limits; a new outlet has no limit row and behaves as unlimited. Blocking for credit scenarios. | Limit set below current exposure: new orders blocked, no warning. | NOT RUN |
| U-05 | P1 | Admin | Deactivate an outlet, then place an order as that outlet user and via a sales rep. | **KNOWN GAP (A-08, blocking):** the order is currently accepted. Expected business behavior: refused. | History and payments of the outlet remain. | NOT RUN |

## B. POS (P2-P5, P12)

| ID | Process | Role | Scenario | Expected outcome | Exception / variation | Result |
|---|---|---|---|---|---|---|
| U-10 | P2 | Cashier | Walk-in cash sale of two products, with change; reprint the receipt. | Stock decremented once; invoice `POS-...` paid; receipt correct. **KNOWN GAP (B-03):** reprint shows change 0.00 and tendered = total. | Double-click checkout: one sale. Reload mid-checkout: record whether a second sale can be created (B-09). | NOT RUN |
| U-11 | P2 | Cashier | Sale with optional walk-in name and phone; sale with neither. | Both succeed; receipt prints the name only; no customer record is created. | Invalid phone blocks payment; outlet buyer plus walk-in data is rejected. | NOT RUN |
| U-12 | P2 | Cashier | Scan an unknown barcode and one for an unavailable product. | Clear "not found" or "unavailable"; nothing added. | Hardware scanner: see HW-01. | NOT RUN |
| U-13 | P2 | Cashier | Sell more units than are in stock; two cashiers sell the last unit together. | Rejection with a clear message; exactly one sale succeeds. | | NOT RUN |
| U-14 | P3 | Cashier with `kasir_verify` | Non-cash sale with exact total and a bank reference; repeat with the same reference; with a wrong amount; without a reference. | First succeeds; others rejected; no record created for rejected attempts. **Observation (B-04):** the same person sold and attested; record whether the business accepts this. | Cashier without `kasir_verify` is refused and the denial is audited. | NOT RUN |
| U-15 | P4 | Cashier | Sale to an existing outlet buyer. | Order is `Paid`, no credit used, no B2B receivable; confirm the business accepts that it is absent from the outlet's B2B history. | Inactive buyer outlet: record behavior. | NOT RUN |
| U-16 | P5 | Cashier, Admin, Driver | Sale with delivery; assign a driver; fail the delivery; then refund. | Order `Paid` at checkout; failed delivery is terminal; refund (full, with fee) restocks only declared saleable units. **Observation (B-10):** no re-dispatch. | Pickup or handover creates no delivery row. | NOT RUN |
| U-17 | P12 | Refund-authorized user | Full refund of a paid sale with reason and reference; try a second refund. | One refund only; original records unchanged; reports restate the original period. **KNOWN GAP (B-02):** the invoice still shows `paid`. | Refund by the same person who sold: record acceptance (B-04). | NOT RUN |
| U-18 | P2 | Cashier | Void a cart before payment. | No order, payment or stock effect. | | NOT RUN |

## C. B2B order to cash (P6-P11, P13)

| ID | Process | Role | Scenario | Expected outcome | Exception / variation | Result |
|---|---|---|---|---|---|---|
| U-20 | P7 | Outlet | Place an order within the credit limit and one that exceeds it. | Within: accepted, stock and credit consumed. Over: refused before any change. | Retry with the same idempotency key creates one order. | NOT RUN |
| U-21 | P7 | Outlet | Order the last units while a second outlet does the same. | Exactly one succeeds. (No automated B2B race test exists; this is first evidence.) | | NOT RUN |
| U-22 | P8 | Admin, Owner | Approve a `New` order. | Admin succeeds; owner succeeds only with `edit` on `admin_orders`; one invoice created; second approval changes nothing. **KNOWN GAP (A-13):** approval shows no exposure. | Outlet, Finance, Driver refused. Concurrent approvals: one history row. | NOT RUN |
| U-23 | P8 | Admin, Driver | Create a delivery, progress it, mark delivered with recipient and proof. | Order becomes `Delivered`; payments are now accepted. | Assigning Sales marks delivered: record acceptance (C-09). | NOT RUN |
| U-24 | P13 | Admin, Driver | Fail a B2B delivery after it started. | **KNOWN GAP (C-01, blocking):** the order stays `Confirmed`, stock and credit stay committed, cancel is refused with 409, the invoice goes overdue. Record the business's expected handling for BD-15. | Fail before it started, then cancel: succeeds with stock restored. | NOT RUN |
| U-25 | P8 | Admin | A customer collects the goods in person (B2B pickup). | **KNOWN GAP (C-02):** no pickup path; the order can only become payable through a delivery record. Confirm whether this process exists (BD-15). | | NOT RUN |
| U-26 | P11 | Admin, Owner | Cancel an approved, undelivered order with a reason; retry; cancel one already dispatched. | Stock returns exactly once with linked ledger rows; credit and invoice released; retry changes nothing; dispatched order refused with a clear 409. **KNOWN GAP (K4):** no cancel screen; run via the API tool. | Order with any payment row cannot be cancelled. | NOT RUN |
| U-27 | P9 | Finance, Outlet | Record cash (Finance) and a transfer (Outlet); verify the transfer with another user. | Finance cash is effective at once; the transfer is `pending_verification` with no financial effect until verified by someone other than the recorder. **KNOWN GAP (B-06):** a transfer can be verified without a reference. | Verifier equals recorder: refused. | NOT RUN |
| U-28 | P10 | Admin, Finance | Reject a payment; reverse a verified payment. | Rejected stays terminal; reversal restores balance and credit, once per payment, by a user who is neither recorder nor verifier; not a refund. | Concurrent overpayment attempts: only one succeeds. | NOT RUN |
| U-29 | P9 | Finance | Review invoice due dates and reminders for an undelivered order. | **KNOWN GAP (C-05):** due date counts from approval; reminders can fire for undelivered goods. Record the intended term basis (BD-16). | | NOT RUN |
| U-30 | P9 | Finance | Print the invoice PDF for a B2B order and for a POS sale; upload a logo as PNG and as a script-bearing SVG. | B2B PDF correct; PNG accepted; active SVG rejected. **KNOWN GAP (B-01):** the POS invoice appears in the invoice list and prints "Nama Outlet" for the technical seller. | | NOT RUN |

## D. Inventory and reconciliation (P14)

| ID | Process | Role | Scenario | Expected outcome | Exception / variation | Result |
|---|---|---|---|---|---|---|
| U-35 | P14 | Admin | Record stock in, stock out and a count adjustment; edit stock from the product form. | Each creates a ledger row with actor and time; balance never negative. **KNOWN GAP (C-10):** no reason codes or approval; product-form edit is a second path. | Same idempotency key twice: one movement. | NOT RUN |
| U-36 | P14 | Admin, Finance | After a day of POS sales, B2B orders, a cancellation and a refund, compare each product's balance with the ledger. | Balances equal the ledger. **KNOWN GAP (C-11):** no report exists; use the reconciliation query supplied by engineering and record variances. | | NOT RUN |
| U-37 | P14 | Admin | Check the stock shown to other users while a `New` order is pending. | Stock already reduced. **KNOWN GAP (C-03):** reserved and available are not distinguishable. | | NOT RUN |

## E. Reporting and reconciliation (P15, P16)

| ID | Process | Role | Scenario | Expected outcome | Exception / variation | Result |
|---|---|---|---|---|---|---|
| U-40 | P16 | Owner, Finance | For one day with POS and B2B activity, compare Dasbor sales, payments, receivables, invoice metrics and the detail lists. | Totals reconcile under the approved POS/B2B split and D8. **KNOWN GAP (K1):** unapproved `New` orders count as sales; three receivable definitions; invoice metrics include POS. Record the business's definitions (BD-16). | Cancelled orders and refunded sales are handled as documented. | NOT RUN |
| U-41 | P15 | Finance | Close a day: cash count and non-cash totals by cashier. | **KNOWN GAP (B-08):** no close or reconciled state exists. Record the procedure finance uses today. | | NOT RUN |
| U-42 | P16 | Admin | Perform ten sensitive actions (price, credit limit, role change, setting, RBAC cell, visit, target, payment terms, template, pipeline trigger). | Each appears in the Audit Log with actor and previous value where applicable. **KNOWN GAP (R-AUD-01):** visits, targets, finance roles, template, pipeline trigger and payment terms are missing. | Attempt to edit or delete an audit record: impossible. | NOT RUN |

## F. Operations, sales and administration (menus 11-15)

| ID | Process | Role | Scenario | Expected outcome | Exception / variation | Result |
|---|---|---|---|---|---|---|
| U-45 | Sales | Sales, Admin | Assign a rep to a territory and place a territory order. | **KNOWN GAP (R-SALES-01, blocking if Sales is in scope):** no assignment feature exists. | Rep with no territory gets 403. | NOT RUN |
| U-46 | Sales | Sales | Schedule a visit and check in at the outlet. | **KNOWN GAP (R-SALES-03):** UI visits have no outlet, so check-in returns 422. | | NOT RUN |
| U-47 | Sales | Admin | Set a sales target and view achievement. | **KNOWN GAP (R-SALES-02):** no target screen; achievement stays 0. | | NOT RUN |
| U-48 | Worktree | All | Open Worktree. | A static order-process guide with links; confirm whether it is useful or misleading (R-WT-01). | | NOT RUN |
| U-49 | Operasi Lapangan | Admin, Driver, Sales | Track an in-progress delivery; open the menu as Sales and Driver. | Admin sees location and pings. **KNOWN GAP (R-RBAC-01):** Sales and Driver see the menu and receive 403. | | NOT RUN |
| U-50 | Pengaturan | Admin, Owner | Change company name and POS delivery fee mode; send unknown keys; try as other roles. | Whitelisted keys only; previous value audited; others refused. | Fee mode `unconfigured` refuses POS delivery. | NOT RUN |
| U-51 | RBAC | Admin | Reduce the Owner's level on one menu; Owner retries immediately. | Access change applies on the next request. | An admin edits `payments_verify` for another role (R-RBAC-02): record whether that is acceptable. | NOT RUN |
| U-52 | Navigation | All | Log in as each role and review the sidebar. | Exactly six groups and fifteen items for a full-access role; hidden items match the matrix. **KNOWN GAP (R-DASH-01):** Sales, Driver, Supplier see a Dasbor that returns 403. | | NOT RUN |
| U-53 | Dummy Mode | Admin | Turn Dummy Mode on, run a POS sale, turn it off. | No API call is made while on; simulated data is local; real data is unaffected. Record whether the small toggle is a sufficient indicator (R-DUM-01). | | NOT RUN |

## G. Exception and resilience scenarios

| ID | Role | Scenario | Expected outcome | Result |
|---|---|---|---|---|
| U-60 | Any | Let the session expire during a long form; log in again. | Redirect to login; no data corruption. | NOT RUN |
| U-61 | Any | Simulate a slow or failed `/auth/me`. | The app shows a retry state, not "no access", and the sidebar is not emptied. | NOT RUN |
| U-62 | Cashier | Interrupt the network at checkout and retry. | Either one sale or one clear failure; no double sale. | NOT RUN |
| U-63 | Admin | Approve an order twice in two tabs. | One invoice, one history row. | NOT RUN |

## H. Hardware (physical equipment required)

| ID | Scenario | Acceptance criterion | Result |
|---|---|---|---|
| HW-01 | USB HID barcode scanner adds the scanned product in POS; unknown barcode shows the error. | Correct product within one scan; no duplicate add. | **BLOCKED** (no scanner available) |
| HW-02 | Camera barcode scanning on a mobile browser. | Detects a printed barcode in normal light. | **BLOCKED** (no device available) |
| HW-03 | Receipt on the physical receipt printer at the configured paper width (58 mm, 80 mm). | Layout fits; totals and walk-in name correct; feed and cut acceptable. | **BLOCKED** (no printer available) |
| HW-04 | Reprint of a past receipt. | Same content (with the original tender and change once B-03 is fixed). | **BLOCKED** (no printer available) |

Software-only checks (receipt content, barcode lookup, print CSS) are covered by automated tests and do not replace HW-01 to HW-04. None of the hardware scenarios may be reported as passed without real equipment.

## I. UAT data and environment (summary)

An isolated UAT stack built from the release candidate; at least 200 outlets, 1,000 products, three months of B2B orders in every state, POS sales including walk-in, non-cash, delivery and refunded, payments in every status, deliveries including failed ones; one user per role with credentials issued out of band; `POS_WRITES_ENABLED` on in UAT only; a backup taken before UAT and a reset procedure that restores into a new database. Details: `docs/release/CHECKPOINT_F_RELEASE_CANDIDATE_UAT.md`.

## J. Sign-off conditions

1. Every non-KNOWN-GAP scenario: PASS, or FAIL with an accepted risk.
2. Every KNOWN GAP scenario has a recorded business answer (the matching BD-xx) and either a fix verified by re-running the scenario or a written risk acceptance.
3. Finance confirms the reconciliation in U-36 and U-40.
4. Hardware scenarios are either passed on real equipment or formally accepted as out of scope.
