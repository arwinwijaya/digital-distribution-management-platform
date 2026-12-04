# 04 - Proposed TO-BE business process design

**Everything in this document is a PROPOSAL. None of it is approved, none is implemented, and none overrides an approved decision (POS D1-D8, BD-07, BD-08, the six-group/fifteen-item navigation).** Each item names the business approval it needs (candidate decisions BD-13 to BD-24 are defined in `07_BUSINESS_DECISION_RECOMMENDATIONS.md`). The design is deliberately small: it fills the lifecycle gaps found in the AS-IS review and adds visibility and controls, without new modules, new menus or multi-warehouse structures.

## 1. Design principles applied

Single source of truth per KPI; one transaction per business event; idempotent writes; immutable history with compensating entries; least privilege and separation of duties; state-based workflow; traceable events. Not applied because the scale does not justify them: multi-warehouse, general-ledger integration, workflow engines, event sourcing.

## 2. Processes that are already correct and stay unchanged

POS checkout, void, full refund and D8 restatement; the walk-in metadata rule (D3); B2B order creation (outlet lock, ascending product locks, credit check before any write, idempotency); idempotent approval with one invoice; BD-08 ledger-driven compensation; the payment lifecycle with `completed` as the only effective state and maker-checker; per-request RBAC and `canManage` (BD-07); append-only audit; the Dummy Mode network guard; the navigation structure.

## 3. Improvements

Priority key: **I** immediate (before UAT, no new policy needed), **R** pre-release, **P** post-release, **L** long-term.

| ID | What should change | Why the current process is insufficient | Benefit | Modules | Technical impact | Migration | Business approval | Priority | Acceptance |
|---|---|---|---|---|---|---|---|---|---|
| TO-01 | Refuse new orders from an inactive outlet (and show a clear message). | A-08: deactivation does not stop ordering. | Working control over delinquent or closed customers. | Pesanan, Outlet | One guard in `OrderCreationService::create`, one test. | none | BD-13 | I | Inactive outlet gets 422 from outlet, sales and draft-order paths; payments and history unaffected. |
| TO-02 | Show limit, exposure and available credit on the approval screen/API; define a default for new outlets; add the limit and terms UI; audit terms. | A-13/A-10: unlimited default, approval made blind, no UI. | Credit becomes an actual control. | Outlet, Pesanan, Dasbor | Read-only data first; a default limit is a configuration choice; UI work. | Existing outlets keep their current state unless the owner chooses a backfill. | BD-14 | I (display, audit) / R (default, UI) | Approval shows exposure; new outlets behave per the approved default. |
| TO-03 | Give a failed B2B delivery a defined exit (second attempt, or admin cancel with an explicit "goods returned to warehouse" confirmation) and require a failure reason. | C-01: dead end. | No frozen orders, no overdue invoices for undelivered goods, credit released. | Pengiriman, Pesanan, Invoice, Inventory | Relax the unique delivery rule or add a cancel path; reuse BD-08 compensation; new status history. | Existing failed deliveries need a one-time review list. | BD-15 | R | One test per branch; ledger and balance reconcile. |
| TO-04 | If B2B pickup exists, add a fulfillment method and a hand-over transition that creates no delivery row. | C-02. | Pickup customers are payable without fictitious deliveries. | Pesanan, Pengiriman, Pembayaran | New column and transition; payment gate accepts hand-over. | Default existing orders to delivery. | BD-15 | R (if the process exists) | Pickup order payable with zero delivery rows. |
| TO-05 | One recognition rule and one receivable definition; shared status constant; POS/B2B subtotals and aging buckets on the Dasbor. | K1: several definitions of sales and receivable. | Numbers agree across screens. | Dasbor, Analitik, Invoice metrics, Sales performance | Refactor of query status lists, label changes, one new aging view. | none (reporting only) | BD-16 | R | A test asserts dashboard, achievement and invoice metrics agree on one dataset. |
| TO-06 | Scope invoice metrics to B2B (or split by source); add a refunded marker for POS invoices; fix the POS PDF seller label. | K2: POS invoices skew finance KPIs. | Accurate collection-time and issued counts. | Invoice, Dasbor | Query filter plus a marker; no change to immutable rows. | none | BD-20 | I (metrics) / R (list) | Metrics equal B2B-only totals with a POS invoice seeded. |
| TO-07 | Decide the payment-term basis; exclude undelivered orders from reminders and overdue. | K3. | No dunning for goods not delivered. | Invoice, reminders | Selector filter or due-date re-base. | Existing invoices unchanged unless re-based by decision. | BD-16 | R | Reminder selector ignores undelivered orders. |
| TO-08 | Admin cancel dialog (with reason), B2B driver reassignment, decide outlet self-cancel of `New` orders. | K4: BD-08 is unreachable from the UI. | Operators can use the approved cancellation. | Pesanan, Pengiriman | UI plus reuse of existing endpoints. | none | BD-15 (self-cancel) | R | UI cancel shows restored units. |
| TO-09 | Store cash tendered and change; make a reprint show the original; mark reprints as copies if desired. | B-03. | Correct receipts and a basis for drawer reconciliation. | Kasir | Additive columns on the POS payment/detail row. | Existing rows keep null (shown as total). | none | I | Overpay checkout, reprint and replay show identical tender and change. |
| TO-10 | Require a reference for non-cash B2B verification; map duplicate-reference errors to 422. | B-06/B-07. | Evidence trail for transfers. | Pembayaran | Validation rule and exception mapping. | none | finance confirmation | I | Verify without reference returns 422. |
| TO-11 | POS separation options: a narrow cashier preset, refund approval or threshold, daily refund and self-attested-payment report by actor. | B-04. Does not change D6/D7. | Reduces insider risk without a new role enum. | Kasir, RBAC | Matrix preset and report; optional approval step. | none | BD-19 | R | Chosen option encoded in the matrix and tested. |
| TO-12 | Manual stock controls: reason-code enum, optional threshold approval, route product-form stock through the ledger endpoint; runtime ledger-versus-balance report; `CHECK (stock_quantity >= 0)` and an append-only trigger on `stock_movements`. | C-10/C-11. | Shrinkage becomes analysable and drift detectable. | Persediaan, Produk | Report and DB constraints (verify legacy negatives first). | Legacy negative balances must be listed before the CHECK is applied. | BD-18 (approval, stocktake) | I (report) / R (constraints, reasons) | Report names drifting products; the database refuses negative stock and ledger mutation. |
| TO-13 | Reservation visibility: stock held by unapproved orders, aged-`New` alert; later, decide reserve-then-deduct and expiry. | C-03. | Availability is understood. | Pesanan, Persediaan, Dasbor | Report first; policy change only after approval. | Policy change would need a data migration plan. | BD-17 | R (report) / P (policy) | Report reproduces held stock. |
| TO-14 | Make Sales operable: assign reps to territories, require an outlet on visits, target form, audit events, visit counts in performance. | R-SALES-01..04. | The Sales menu works end to end. | Sales, Settings hub | Endpoint, screens, audit events. | Existing visits keep free-text targets. | BD-22 | R | A rep assigned to a territory can order, schedule an outlet visit and check in. |
| TO-15 | Audit coverage for visits, targets, finance roles, invoice template, pipeline trigger, payment terms, order creation; show `role_assignment_audits` in the same view; date and actor filters. | R-AUD-01/03. | Complete trace of sensitive operations. | Audit Log, many controllers | `AuditLogService::record` calls. | none | none | I | Each listed operation produces one event. |
| TO-16 | Approval control for changing SoD-critical RBAC cells; critical audit failures monitored or fail-closed. | R-RBAC-02, R-AUD-02. | One admin cannot silently grant itself verification and reversal. | RBAC, Audit | Controller rule or pending-request state. | none | BD-23 | R | Admin edit of those cells is refused or becomes pending. |
| TO-17 | Role-appropriate Dasbor landing (or hide it); align seeded menu defaults with API rules; Pengaturan panels per key. | R-DASH-01, R-RBAC-01, R-SET-01. | No 403 on first screen. | Dasbor, RBAC seed | Frontend branches and seeder data. | Seeder change only affects fresh installs; existing matrices are operator-owned. | landing content per role | I | No visible nav item or first load returns 403 for a seeded role. |
| TO-18 | Worktree: correct the guide first; integrate live counts per stage inside the same menu only if approved. Operasi Lapangan: all-active-deliveries map. Separate marketplace catalogue from channel master; single company-identity source. | R-WT-01, R-FO-01, A-07, R-SET-02. | Each menu has a distinct, useful purpose. | Worktree, Operasi Lapangan, Sales Channel, Settings | Frontend and light API. | none | BD-24 | P | Per item in doc 03. |
| TO-19 | AR adjustments: credit note, overpayment, advance payment, write-off, B2B returns and reconciled state; drawer/shift close. | B-12, B-08, C-13. | AR and cash can be corrected and closed. | Invoice, Pembayaran, Kasir | Significant design; needs finance policy first. | Significant. | BD-02, BD-21 | L | Finance-approved procedure, then a report reproducing it. |

## 4. TO-BE diagrams (proposed, not implemented)

### T1. B2B fulfillment with failed-delivery exit and optional pickup (TO-03, TO-04)
```mermaid
flowchart TD
  A["Order Confirmed + invoice"] --> B{"Fulfillment method (NEW, only if B2B pickup exists)"}
  B -- "delivery" --> C["Create delivery"]
  B -- "pickup" --> P["Hand-over confirmed: no delivery row"]
  C --> D{"Delivery result"}
  D -- "delivered" --> E["Order Delivered"]
  D -- "failed (reason required)" --> F{"Admin disposition (NEW, needs BD-15)"}
  F -- "second attempt" --> C
  F -- "cancel with warehouse confirmation" --> G["BD-08 compensation: stock back, credit and invoice released"]
  P --> E
  E --> H["Payment allowed"]
```

### T2. Credit-aware ordering and approval (TO-01, TO-02)
```mermaid
flowchart TD
  A["Order request"] --> B{"Outlet active? (NEW)"}
  B -- "no" --> X["Refused"]
  B -- "yes" --> C{"Credit limit present or default applied (NEW)"}
  C --> D{"Within limit and no credit hold (NEW, needs BD-14)"}
  D -- "no" --> Y["422"]
  D -- "yes" --> E["Order New: stock deducted, credit consumed"]
  E --> F["Approval screen shows limit, exposure, available (NEW)"]
  F --> G["Admin approves"]
```

### T3. Inventory control loop (TO-12, TO-13)
```mermaid
flowchart TD
  A["Movement with reason code (NEW)"] --> B{"Over threshold? (NEW, BD-18)"}
  B -- "yes" --> C["Second approver"]
  B -- "no" --> D["Ledger row + balance under product lock"]
  C --> D
  D --> E["Daily reconciliation report: ledger vs balance, held-by-New orders (NEW)"]
  E --> F["Variance reviewed by a person"]
```

### T4. POS separation options (TO-11, needs BD-19)
```mermaid
flowchart TD
  A["Cashier sells (kasir:edit)"] --> B["Non-cash attestation by supervisor or self-attest (D6 stays)"]
  A --> C["Refund request"]
  C --> D{"Policy option chosen by owner"}
  D -- "supervisor only" --> E["Supervisor with kasir_refund executes"]
  D -- "threshold approval" --> F["Second approver above threshold"]
  E --> G["Daily report: refunds and self-attested payments by actor (NEW)"]
  F --> G
```

## 5. Sequencing

1. **Immediate (decision-free or already-approved scope):** TO-06 (metrics), TO-09, TO-10, TO-12 (report), TO-15, TO-17, plus the test gaps listed in doc 03 section 4 and the PostgreSQL race test for C-08.
2. **Needs a short owner decision first, then small changes:** TO-01, TO-02, TO-07, TO-11.
3. **Pre-release features:** TO-03, TO-04 (if the process exists), TO-05, TO-08, TO-13 (report), TO-14, TO-16.
4. **Post-release:** TO-18 and the reservation policy.
5. **Long-term:** TO-19 (AR adjustments, reconciliation) after finance defines the policy.

Details and grouping by time horizon are in `08_PROCESS_OPTIMIZATION_ROADMAP.md`.
