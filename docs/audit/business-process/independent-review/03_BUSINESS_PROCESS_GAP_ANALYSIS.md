# 03 - Business process gap analysis (independent review)

Severity scale: **P0** critical financial, inventory, security or data-integrity risk; **P1** critical business-workflow or operational-control gap; **P2** operational efficiency, usability or control improvement; **P3** maintainability or future enhancement. Severities were kept conservative on purpose: the review looked for the right processes, not for the largest defect count.

**Result: 0 P0, 6 P1, 24 P2 (including 2 deferred policy gaps) and 33 P3 table entries (some entries combine closely related reviewer IDs), after consolidating findings that more than one reviewer reported.** No finding contradicts an approved decision. Findings that need a business policy are marked "Decision"; no policy here is approved.

Provenance: findings were produced by four read-only reviewers (working papers in `evidence/`, finding prefixes `A-`, `B-`, `C-`, `R-`) and then consolidated. The consolidating reviewer personally re-checked the source for these: A-08, C-01, C-02, B-01, B-03, C-04 (dashboard counts `New`), R-SALES-01, R-SALES-03. A-13 was seen independently by two reviewers (A and C). Everything else is a reviewer's reading of source and test names; nothing was executed, and any runtime claim is NOT VERIFIED.

## 1. P1 findings

### A-08 - Deactivated outlets can still place B2B orders (Outlet / Customer, Pesanan)
- **Requirement:** a business must be able to stop a closed or delinquent customer from ordering.
- **AS-IS:** `outlets.is_active` drives lists and filters. `OrderCreationService::create` (the single choke point for outlet, sales-rep and AI-draft orders) never reads it; the only `is_active` check in that file is for promotions. `POST /sales/orders` with the outlet id still works although `/sales/outlets` hides inactive outlets. Deactivating the outlet does not deactivate its login (`users.is_active` is separate).
- **Expected:** a deactivated outlet cannot create new orders.
- **Root cause:** the flag was added for listing and never wired into the order guard.
- **Evidence:** `OrderCreationService`, `StoreSalesOrderRequest`, `AdminOutletController`, `AdminOutletTest` (tests assert deactivation preserves history, none asserts ordering is blocked).
- **Impact:** the natural control for a delinquent customer is ineffective; each order still needs admin approval, which limits the damage.
- **Remediation (PROPOSED):** refuse in `OrderCreationService::create` and add a test. Keep payments and history for inactive outlets.
- **Complexity:** low. **Dependencies:** none. **Decision:** BD-13 (what "inactive" means: no new orders only, or also no login).
- **Acceptance:** an inactive outlet's order attempt returns a clear 422 from the outlet, sales and draft-order paths; existing orders and payments are unaffected.

### A-13 - Unlimited credit is the default, and every new outlet starts there (Credit)
- **Requirement:** a new customer has no credit until a limit is deliberately assigned, or a documented default applies.
- **AS-IS:** `CreditLimitService::assertCanPlace` returns early when no `credit_limits` row exists. Registration and admin creation create no row. There is no admin UI for limits or terms. The approval step neither shows exposure nor re-checks credit.
- **Root cause:** credit policy was never decided; the mechanics were built first.
- **Evidence:** `CreditLimitService.php:20-27`, `AuthController::registerOutlet`, `OrderController::approve`; seen by reviewers A and C.
- **Impact:** unlimited receivable exposure per outlet. The only brake is the admin's per-order approval, made without an exposure figure.
- **Remediation (PROPOSED):** show limit, exposure and available credit on the approval screen and API now (no policy needed); decide the default for new outlets; add the limit UI.
- **Complexity:** low (display) to medium (default + UI). **Decision:** BD-14.
- **Acceptance:** approval shows exposure; a new outlet's behavior matches the approved default; tests cover self-registered outlets.

### C-01 - A failed B2B delivery leaves the order stuck forever (Pengiriman, Pesanan, Credit, Invoice)
- **Requirement:** after a failed delivery there must be a defined path: re-dispatch, cancel with restock, or return inspection.
- **AS-IS:** `deliveries.order_id` is unique, so a second delivery is refused; `failed` is terminal. `InvoiceService::cancelOrder` refuses once `started_at` is set (line 148), and a delivery that fails after `in_progress` always has it. The order stays `Confirmed`; stock stays deducted; credit stays consumed; the invoice stays unpaid and goes overdue; payment is impossible because it requires `Delivered`. Only a delivery that failed before it started can still be cancelled.
- **Root cause:** BD-08 deliberately refused dispatched goods until a return workflow exists; the failed case was folded into that without a status path. Docs 07/08 present the terminal state as a feature and do not mention the stuck order.
- **Impact:** every field failure freezes an order, creates an overdue receivable for goods never received and locks the outlet's credit until someone edits data. This is operational frequency, not a corner case.
- **Remediation (PROPOSED, no policy invented):** either allow a second delivery attempt after `failed`, or allow admin cancellation of an order whose only delivery failed together with an explicit "goods are back in the warehouse" confirmation. Both need a business choice.
- **Complexity:** medium. **Dependencies:** BD-15 (extends BD-08). **Decision:** BD-15.
- **Acceptance:** a failed delivery leaves the order in a documented, actionable state; no collectible invoice remains for undelivered goods; ledger and balance reconcile; one test per branch.

### C-02 - B2B has no pickup path (Pesanan, Pengiriman, Pembayaran)
- **Requirement:** if B2B customers collect goods themselves, the order must be completable and payable without a delivery record.
- **AS-IS:** `Delivered` is reachable only through a delivery row, and payment requires `Delivered` or `Partially Paid` (`PaymentService.php:146`). B2B orders carry no fulfillment method. A pickup customer needs a fictitious delivery with driver, recipient and proof URL, or the invoice can never be paid in the system. POS pickup is correct and must stay.
- **Root cause:** the delivery module doubles as the "goods handed over" event.
- **Impact:** either fictitious delivery records (distorting delivery metrics and proof-of-delivery) or unpayable receivables. Whether B2B pickup customers exist at all is NOT VERIFIED.
- **Remediation (PROPOSED):** first decide whether B2B pickup is real. If yes, add an explicit fulfillment method and a hand-over transition that creates no delivery row.
- **Complexity:** medium. **Decision:** BD-15.
- **Acceptance:** a pickup order reaches the payable state with zero delivery rows.

### R-SALES-01 - Sales reps cannot be assigned to a territory (Sales)
- **Requirement:** the documented territory-bound sales-order workflow must be operable.
- **AS-IS:** `SalesOrderController::store` requires a non-null `users.territory_id` matching the outlet's territory. Nothing in `apps/api/app`, migrations, routes or seeders sets `users.territory_id`, and the web app has no territory page. The page tells the rep to ask an administrator, who has no way to do it.
- **Root cause:** the assignment feature was never built; only outlet-to-territory exists.
- **Impact:** every rep gets 403 on order entry unless the database is edited by hand.
- **Remediation (PROPOSED):** an assignment endpoint under `canManage('analytics')` with an audit event, plus a territory/assignment screen reachable from the Pengaturan hub.
- **Complexity:** medium. **Decision:** BD-22 (one territory per rep or several).
- **Acceptance:** admin assigns a rep; the rep lists only that territory's outlets; the audit row shows previous and new territory; an owner without `edit` is refused (BD-07).

### R-SALES-03 - GPS check-in cannot work for visits created in the UI (Sales)
- **AS-IS:** the visit form posts only free-text `target` and `visit_date`; `outlet_id` is optional. `SalesController::withinOutletRadius` returns false when the visit has no outlet or the outlet has no coordinates, so check-in returns 422.
- **Impact:** the visit-evidence control is dead on the default path, and visits cannot be joined to outlet reporting.
- **Remediation (PROPOSED):** require an outlet when scheduling (from the territory-scoped list) or document an override. **Decision:** BD-22.
- **Acceptance:** a UI-created visit carries `outlet_id`; check-in outside the radius returns 422 and inside succeeds.

## 2. P2 findings

| ID (cluster) | Module | Finding (AS-IS vs expected) | Root cause | Impact | Remediation (PROPOSED) | Effort | Decision | Acceptance |
|---|---|---|---|---|---|---|---|---|
| **K1** C-04, A-16, R-DASH-02, R-DASH-03, R-SALES-06 | Reporting, Credit | "Sales" and "receivable" have several definitions: the dashboard counts unapproved `New` orders as sales; sales-target achievement counts only Confirmed and later; invoice metrics start at approval; three "piutang" numbers exist (order window, invoice balance, point in time). No aging view, no POS/B2B/channel split on cards. | Recognition policy never decided. | The owner dashboard overstates accepted business; figures differ between screens for the same outlet; a cancelled order disappears from history. | Decide one recognition event and one receivable definition, share a status constant, label each card with its as-of rule, add POS/B2B subtotals and aging buckets. | M | BD-16 | One documented definition; a test asserting dashboard, achievement and invoice metrics agree on one dataset. |
| **K2** B-01, A-17, B-02, R-DASH-04 | Invoice, Reporting | The invoice list, PDF and `InvoiceMetricsService` do not filter by source, so POS invoices appear among B2B invoices, inflate `issued` and `paid`, and pull average collection time toward 0. The POS PDF prints the technical seller as "Nama Outlet". A refunded POS invoice still shows `paid`. | D5 isolation was applied to orders and payments, not invoices. | A skewed collection-time KPI and a padded finance list. Not a receivable error. | Scope invoice metrics (and, by decision, the list) to B2B, or add a source column; expose a refunded marker without altering the immutable rows. | S-M | BD-20 | Metrics equal B2B-only totals with a POS invoice seeded; refunded POS invoice is marked. |
| **K3** C-05, A-15 | Invoice, Credit | Invoice due date and dunning start at approval, while payment is accepted only after delivery. Reminders have no order-status filter. | Term basis undecided. | Customers dunned for undelivered goods; overdue rate inflated. | Decide the term basis; exclude non-delivered orders from reminders and overdue. | S | BD-16 | Reminder selector ignores undelivered orders, or due date is re-based per decision. |
| **K4** C-06, A-18, C-07 | Pesanan, Pengiriman | The approved cancellation (BD-08) has no UI; only API. A B2B driver cannot be reassigned (POS only). An outlet cannot cancel its own `New` order. | Backend built first. | Mistaken orders and stuck orders need an API call by an admin. | Admin cancel dialog with reason; B2B driver reassignment mirroring POS; decide outlet self-cancel. | M | BD-15 (self-cancel) | UI cancel shows restored units; reassignment leaves a history row. |
| **K5** C-11, R-INV-01 | Inventory | No runtime ledger-versus-balance report, no stocktake, no `CHECK (stock_quantity >= 0)`, no append-only protection on `stock_movements` (only `audit_logs` has it). | Reconciliation exists only as a test. | Drift (manual edit, legacy data) is undetectable by operators. | Read-only reconciliation report; add the CHECK and an append-only trigger after confirming legacy data. | S-M | none for the report; BD-18 for stocktake | Report names drifting products; the database refuses negative balance and ledger mutation. |
| A-01 | Master data | No API assigns a supplier to a product; admin-created products are always supplier-less and thus purchasable regardless of subscription. | Supplier master not built. | Supplier gating cannot be managed. Marketplace visibility NOT VERIFIED. | Add supplier assignment or document seed-only suppliers. | M | BD-24 | Admin sets a supplier and gating follows. |
| A-07 | Sales Channel | The "Sales Channel" menu shares a page and permission key with the supplier marketplace catalogue; no sales-by-channel report exists, so captured attribution is unused. | Terminology undecided (SYSTEM_DESIGN 39). | Users cannot tell the concepts apart; no decisions use channel data. | Separate labels/pages; add a channel breakdown. | M | BD-24 | Distinct pages; channel report reproduces order counts. |
| A-09 | Outlet | Public self-registration creates an immediately active outlet and user; `POST /outlets` lets any non-finance role create orphan active outlets, unaudited. | No approval state. | Master-data pollution and phone-number squatting. | Audit both paths; restrict or retire the legacy route; decide on an approval state. | S | BD-13 | Both paths audited; unauthorized roles refused. |
| A-10 | Outlet | No credit-eligibility flag; payment-term changes are unaudited and have no UI; one delivery address per outlet. | Customer lifecycle incomplete. | Terms change silently. | Audit term changes now; treat eligibility and multi-address as decisions. | S | BD-14 | Term change appears in the Audit Log with previous value. |
| A-14 | Credit | Overdue invoices have no effect on credit. | No hold policy. | A delinquent outlet keeps ordering up to its limit. | A credit-hold rule (days past due, exemptions). | M | BD-14 | Policy encoded and tested. |
| B-03 | POS | Cash tendered and change are not stored; a reprint or idempotent replay shows `amount_received` = total and change 0 (`PosCheckoutService::receipt`). | Tender derived, not persisted. | False change on reprints and disputes; no basis for drawer reconciliation. | Persist tender and change; mark reprints as copies if desired. | S | none | Overpay checkout followed by reprint and replay shows identical tender and change. |
| B-04 | POS / SoD | One actor can sell, self-attest a non-cash reference and refund the same sale; no cashier role (admin or owner is the cashier). | D6/D7 chose attestation as the control. | Insider refund or skimming relies on after-the-fact review. | Options: narrow cashier preset, refund approval/threshold, daily refund and self-attested report. **Does not override D6/D7.** | S-M | BD-19 | Chosen option encoded in the matrix and tested. |
| B-06 | Payment | B2B transfer verification does not require a reference; the receipt reference is generated, not evidence. | Optional field. | A transfer can be settled with no evidence trail. | Require a reference for non-cash methods, mirroring POS. | S | confirm with finance | Verify without reference returns 422 and changes nothing. |
| B-08 (DEFER) | Reconciliation | No drawer or shift close, no "reconciled" state, no bank matching; verified means settled. | Out of D1-D8; BD-02 covers one narrow case. | Shortfall and overage invisible. | Defer until finance defines policy; first step is a read-only daily POS summary by cashier and method. | M-L | BD-02 | Finance-approved close procedure then a report reproducing it. |
| B-12 (DEFER) | Invoice / AR | No B2B credit note, return adjustment, overpayment, advance payment or write-off. | Accounting policy undefined. | AR cannot be corrected through the system. | Finance defines policy; do not invent it. | L | BD-21 | Policy approved, then workflow. |
| C-03, C-12 | Pesanan, Inventory | Stock is deducted at creation with no expiry; unapproved orders can hold stock indefinitely; reserved and available stock are not distinguishable; no mandatory credit limit. | BD-08 left reservation open. | Availability shown to other outlets and POS is understated. | Keep deduct-at-creation and add visibility plus an aged-`New` alert, or move to reserve-then-deduct after a decision. | M | BD-17 | Report of stock held by unapproved orders; chosen policy documented and tested. |
| C-10 | Inventory | Two uncontrolled manual stock paths (movement endpoint up to 1,000,000 units; product edit form absolute value with a fixed reason). No reason codes, approval or variance record. | Controls not designed. | Shrinkage cannot be analysed; single-actor friction is low (ledger and audit do record who and when). | Reason-code enum, optional threshold approval, route product-form stock through the ledger endpoint. | M | BD-18 | Every manual movement has a reason code; product edit cannot change stock outside the ledger flow. |
| R-SALES-02 | Sales | Sales targets have no UI and are not audited; achievement is permanently 0 without targets. | Not built. | Performance view is empty. | Target form plus audit events with previous amount. | M | none | Target appears in performance; changes audited. |
| R-SALES-04 | Sales | A visit can be completed or edited without check-in/out; visit changes are not audited; visits do not feed performance. | Free-form state. | Unmeasured, editable activity. | `completed` only via check-out unless admin; audit; add visit counts. | S-M | BD-22 | Status path enforced and audited. |
| R-WT-01 | Worktree | A static six-box guide with no API or data; status names are not those the code uses; omits invoice and POS; shows payment after delivery. | Purpose never defined. | Can mislead new staff; no measured operational value. | Keep as a corrected onboarding guide, or integrate live counts per stage inside the existing item; do not remove the menu without approval. | S / M | BD-24 | Corrected content, or live counts reproduce order counts by stage. |
| R-FO-01 | Operasi Lapangan | A single-delivery tracker, admin/owner only; the label suggests broader field operations; sales and driver see the menu but get 403 (R-RBAC-01). | Narrow scope under a broad label. | A dispatcher cannot see all active drivers. | All-active-deliveries map; optional visit layer; align defaults. | M | BD-24 | Dispatcher sees all active drivers; no 403 for seeded roles. |
| R-DASH-01 | Dasbor | Sales, driver and supplier see a Dasbor that returns 403 (`isAdminOrOwner`); the first screen is an error. | Menu visibility is broader than the API. | Poor first impression for those roles. | A role-appropriate landing or hide the item. | S-M | landing content per role | No 403 on first load for any seeded role. |
| R-RBAC-02 | RBAC | Admin can rewrite SoD-critical cells (`payments_verify`, `payments_reverse`, `kasir_refund`, `kasir_verify`) with no second approver; changes are audited and the owner row is protected. | Matrix editing is controller-authorized. | A single admin can grant itself verification and reversal. | Owner approval or owner-only for those cells, plus a "who can verify" report. | S-M | BD-23 | Admin edit of those cells is refused or becomes a pending request; every attempt audited. |
| R-AUD-01 | Audit | No central audit event for sales visits, sales targets, finance-role changes (only `role_assignment_audits`), invoice template, promotion broadcast, pipeline trigger, outlet payment terms, order creation, WhatsApp. | Coverage grew module by module. | Sensitive operations leave no trace in the Audit Log. | Add the events and surface `role_assignment_audits` in the same view. | S-M | none | Each listed operation produces one event with actor and previous value. |

## 3. P3 findings (maintainability and future enhancement)

| ID | Module | Finding | Suggested response |
|---|---|---|---|
| A-02 | Product | No barcode format validation; SKU and barcode uniqueness is case-sensitive; no cross-column guard. | Optional normalization; decision on case sensitivity. |
| A-03 | Product | Stock editable from the product form without a reason. | Merged into C-10. |
| A-04 | Product | No unit of measure, pack size, cost, tax class or category master. | Confirm against the target business. |
| A-05 | Sales Channel | Code is editable and the resolver depends on two literal codes (`B2B-OUTLET`, `B2B-SALES`); renaming or deactivating one silently leaves new orders unattributed. | Lock the system channels or surface a health warning. |
| A-06 | Sales Channel | POS may be tagged with a non-POS channel; `orders.source` stays the reliable split. | Restrict by channel type after SYSTEM_DESIGN item 39.4. |
| A-11 | Outlet | Outlet score counts only status `Delivered`. | Include Paid and Partially Paid after deciding what the score measures. |
| A-12 | Outlet | Walk-in PII has no purge; consistent with D3. | Policy is BD-03. |
| A-19 | Credit | No upper bound on limit input; no warning when a limit is set below current exposure. | Add validation and a warning. |
| B-05 | Payment | Finance has no verify/reverse by default; all verification sits with admin and owner, who also run POS. | Designate reviewers (decision). |
| B-07 | Payment | A duplicate B2B verification reference probably surfaces as a database error instead of 422 (inferred, not reproduced). | Pre-check or map the exception. |
| B-09 | POS | The idempotency key lives only in memory; a reload during an unclear timeout can create a second cash sale. | Persist the key until a response arrives. |
| B-10 | POS | A failed POS delivery is terminal; refund is the only exit. | Decide whether to allow re-dispatch. |
| B-11 | POS | Refunded, unrestocked units leave no loss record. | Report sold-refunded-not-restocked units. |
| B-13 | Invoice | Numbering, tax line and immutability are convention only; no gapless sequence, tax line constant `0.00`. | Legal/tax requirement is a business question. |
| B-16 / R-AUD-02 | Audit | Audit failures are swallowed, including on money events. | Log at error level and alert, or fail-closed for a defined critical set (BD-23). |
| C-08 | Delivery | Cancel locks order then delivery; delivery completion locks delivery then order; PostgreSQL could deadlock (NOT VERIFIED; no test for the pair). | Lock the order first in `updateStatus` for B2B, or retry on 40P01; add a PostgreSQL race test. |
| C-09 | Delivery | A sales user can assign a delivery for any Confirmed order and also mark it delivered; proof is only a URL. | Decide whether `delivered` is driver-only. |
| C-13 | Inventory | Damaged or returned B2B goods have no ledger semantics. | Part of BD-15. |
| C-14 | Delivery | B2B delivery assignment is not audited and a failure reason is optional (required for POS). | Require a reason and audit assignment. |
| C-15 | Delivery | Partial delivery is not supported. | Record that all-or-nothing is intended, or add a requirement. |
| R-SALES-05 | Sales | Orders are territory-bound; visits are not. | Part of BD-22. |
| R-FO-02 | Navigation | "Operasi" (hub) and "Operasi Lapangan" (sidebar) share a word. | Relabel. |
| R-DASH-05 | Reporting | Missing metrics: sales by channel, POS versus B2B, inventory value and low stock, delivery on-time and failed rate, receivable aging, visits per rep. | Candidate KPI list in doc 02. |
| R-DASH-06 | Reporting | Dashboard uses app timezone, finance metrics hard-code `Asia/Jakarta`; sales by creation date versus cash by verification date. | Align and label. |
| R-SET-01 | Settings | The Pengaturan item shows if any of twelve keys is not none, but settings data needs `kasir_settings`. | Show panels per key. |
| R-SET-02 | Settings | Company identity is stored twice (`app_settings` and the invoice template). | One source (BD-24). |
| R-SET-03 | Settings | `/supply-chain` and `/ai-actions` exist without a menu entry. | Record as hidden surfaces. |
| R-RBAC-01 | RBAC | Default matrix grants menus whose API refuses the role (sales read to outlet and finance; `field_ops` to sales and driver). | Align seeded defaults or controller rules. |
| R-RBAC-03 | RBAC | Catalog labels diverge from sidebar labels; `admin_products` covers prices, inventory and channels (coupling). | Update labels; decision on splitting the key. |
| R-RBAC-04 | RBAC | Several mutations are gated at `read` plus a controller check, so a matrix `edit` cell does not mean what operators expect. | Documented in doc 14; improve clarity. |
| R-AUD-03 | Audit | Audit read is tied to `rbac_matrix`; no date or actor filter; no export. | Dedicated key and filters. |
| R-DUM-01 / R-DUM-02 | Dummy Mode | The guard wraps `fetch` only (no XHR use found today); the only indicator is a small toggle; two coverage notes are inaccurate. | Persistent simulation strip; assert no other network API. |
| R-NAV-01 | Navigation | Daily admin tasks (order approval) sit behind the Pengaturan hub. | Measure clicks-to-task, then add a pending badge inside Pesanan if justified. |

## 4. Automated-test coverage gaps (from reading test names)

No B2B feature test for insufficient stock; no two-outlet last-unit race; no concurrent credit-limit race; no B2B failed-delivery test (behavior absent); no cancel-versus-delivered race; no reminder-selection test for undelivered orders; no test that an inactive outlet cannot order; no `PosReportingInvoiceMetricsTest` although it was planned. The PostgreSQL concurrency suite does cover concurrent approvals (`InvoiceConcurrencyTest`), payments, POS checkout and refund, and B2B cancellation.

## 5. Findings that were checked and are NOT defects

- POS never creates B2B receivables (status `Paid` at birth, technical seller outlet, allow-lists, `PosOrderNotB2bException`). Protection is implicit in `CreditLimitService` (no explicit source filter); adequate today.
- An unverified B2B payment is never treated as settled; only `completed` counts.
- Walk-in metadata never creates a customer entity (D3).
- Idempotent approval and invoice creation; one invoice per order by unique key.
- The single central inventory model is sufficient; no multi-warehouse requirement exists in the repository.
