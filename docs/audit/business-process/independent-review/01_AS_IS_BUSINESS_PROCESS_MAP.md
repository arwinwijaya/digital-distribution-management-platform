# 01 - AS-IS business process map (implemented behavior, not documentation)

Reviewed source revision: executable content of `af59c52` (HEAD `fa051ed` differs only by documentation). Method: Graphify orientation, then direct reading of routes, controllers, services, models, migrations, FormRequests, frontend pages and test names. **Nothing was executed by the reviewers**; runtime behavior is covered separately by `docs/testing/TEST_EXECUTION_REPORT.md` (Phase 5). Detailed step tables with `file:line` evidence are in the working papers `evidence/A-..`, `B-..`, `C-..`, `D-..` in this folder. Everything below describes what the code does today. Proposed changes are in `04_TO_BE_BUSINESS_PROCESS_DESIGN.md`. Approved decisions (POS D1-D8, BD-07, BD-08) are respected throughout.

Notation: `Class::method`, `file:line` relative to `apps/api` unless prefixed `web:` (= `apps/web/src`).

## 1. The five timing questions, answered from code

| Question | Actual point | Evidence |
|---|---|---|
| When is a B2B order financially binding? | At **creation** (`New`): price is frozen and credit is consumed immediately. | `OrderCreationService::create` (credit check then stock then persist), `CreditLimitService::assertCanPlace` counts `New` orders |
| When is stock reserved or deducted? | There is **no separate reservation**. Stock is decremented at creation and mirrored as ledger `order_deduction`. Approval and delivery do not touch stock. | `OrderCreationService::reservePreparedProducts`, `persistOrder` |
| When is the invoice generated? | At **admin approval** (`New` -> `Confirmed`), same transaction. Never at delivery. | `OrderController::approveInTransaction`, `InvoiceService::createForApprovedOrder` |
| When is a receivable recognized? | **Three different moments by report**: credit exposure and dashboard "piutang" at creation; invoice metrics at approval; payment is accepted only after `Delivered`. | `CreditLimitService`, `AnalyticsService::outstandingOrderQuery`, `InvoiceMetricsService`, `PaymentService::validatePayableOrder` |
| When is a delivery created? | **Never automatically.** A person creates it for a `Confirmed` B2B order. `Delivered` is reachable only through a delivery row. | `DeliveryController::store`, `updateStatus` |
| When does revenue appear in reporting? | Dashboard "sales" counts every order not cancelled/rejected/invalid by creation date, **including unapproved `New` orders**; sales-target achievement counts only Confirmed and later; cash is counted at verification date. POS sales count at checkout. | `AnalyticsService::orderQuery`, `SalesPerformanceService::ACHIEVEMENT_STATUSES` |

POS is different by design (D1-D8): the sale, invoice, payment and stock movement are created atomically at checkout, the order is born `Paid`, and no receivable exists.

## 2. AS-IS process diagrams (current behavior)

Legend: rectangles are system actions, diamonds are decisions, `[[ ]]` marks a manual step. Proposed changes are NOT shown here.

### P1. Master data to transaction readiness
```mermaid
flowchart TD
  A["Admin: create product (sku, price, optional barcode)"] --> B["Ledger ADJUSTMENT if opening stock > 0"]
  A --> C{"Supplier assigned?"}
  C -- "no API exists: always supplier-less" --> D["Purchasable if active"]
  E["Admin: create sales channel"] --> F["Channel used only as an order attribute"]
  G["Outlet registers (public) or admin creates"] --> H["Outlet active, no credit limit row"]
  H --> I{"Credit limit row exists?"}
  I -- "no" --> J["Unlimited credit"]
  I -- "yes (API only, no UI)" --> K["Limit enforced at order creation"]
  D --> L["Ready to sell: POS or B2B"]
  J --> L
  K --> L
```

### P2. Walk-in POS cash sale
```mermaid
flowchart TD
  A["Cashier scans barcode or types SKU"] --> B["GET /pos/lookup: barcode, then SKU, then name"]
  B --> C["Cart in browser memory"]
  C --> D["POST /pos/checkout (idempotency key in memory)"]
  D --> E{"One DB transaction"}
  E --> F["Lock products ascending id, check stock"]
  F --> G["Order Paid + Invoice POS-... paid + Payment completed (trusted_cash) + stock_movement pos_sale + audit"]
  G --> H["Receipt returned; reprint via GET receipt (tender and change are not stored)"]
  F -- "insufficient stock" --> X["422, nothing written"]
```

### P3. POS non-cash sale
```mermaid
flowchart TD
  A["Cashier selects non-cash method"] --> B{"Actor has kasir_verify:edit?"}
  B -- "no" --> X["403, denial audited"]
  B -- "yes" --> C["Enter amount = exact server total and a mandatory reference"]
  C --> D{"Reference already used?"}
  D -- "yes" --> Y["422, DB unique backstop"]
  D -- "no" --> E["Same atomic checkout as cash; Payment stored completed, verification_source pos_attested, verified_by = the cashier"]
  E --> F["No external reconciliation (BD-02 pending)"]
```

### P4. POS sale to an existing outlet
```mermaid
flowchart TD
  A["Cashier selects buyer outlet (non-technical, may be inactive)"] --> B["Checkout as P2 or P3"]
  B --> C["orders.outlet_id = technical seller; pos_buyer_outlet_id = buyer"]
  C --> D["Paid at birth: no credit used, no receivable"]
  D --> E["Sale not shown in the buyer outlet's B2B purchase history"]
```

### P5. POS sale with delivery
```mermaid
flowchart TD
  A["Checkout with fulfillment = delivery (recipient required, fee from settings)"] --> B["Order Paid, stock deducted at checkout"]
  B --> C["[[Admin assigns driver via delivery module]]"]
  C --> D{"Delivery result"}
  D -- "delivered" --> E["Done"]
  D -- "failed (reason >= 5 chars)" --> F["Terminal. Facts-only return record"]
  F --> G["[[Only exit: authorized full refund incl. fee, restock only confirmed saleable units]]"]
  A -- "pickup or handover" --> H["No delivery row"]
```

### P6. B2B order paid in cash
```mermaid
flowchart TD
  A["Outlet or sales rep creates order"] --> B["Credit check, stock deducted, status New"]
  B --> C["[[Admin approves]] -> Confirmed + invoice unpaid"]
  C --> D["[[Admin/sales creates delivery]] -> delivered"]
  D --> E{"Who records payment?"}
  E -- "finance + cash method" --> F["completed immediately (trusted cash)"]
  E -- "admin, outlet, non-cash" --> G["pending_verification, no financial effect"]
  F --> H["Order Paid"]
```

### P7. B2B credit order
```mermaid
flowchart TD
  A["POST /orders"] --> B{"Outlet row locked: exposure + new total <= limit?"}
  B -- "no limit row" --> C["Unlimited: accepted"]
  B -- "within limit" --> C
  B -- "over limit" --> X["422 credit_limit, nothing written"]
  C --> D["Order New: credit consumed, stock deducted"]
  D --> E["Approval does NOT re-check credit or show exposure"]
  E --> F["Due date = approval date + term (before delivery)"]
```

### P8. B2B approval and fulfillment
```mermaid
flowchart TD
  A["Order New"] --> B{"Admin, or owner with edit on admin_orders"}
  B -- "no" --> X["403"]
  B -- "yes" --> C["Approve: row lock, Confirmed, one invoice (idempotent)"]
  C --> D["[[Create delivery by hand]]"]
  D --> E["assigned -> in_progress -> delivered (recipient + proof URL)"]
  E --> F["Order Delivered: payments allowed"]
  D --> G{"No pickup path for B2B"}
```

### P9. Invoice to payment
```mermaid
flowchart TD
  A["Invoice unpaid at approval"] --> B["Reminders and overdue run from due date, even before delivery"]
  A --> C["Payment allowed only when order Delivered or Partially Paid"]
  C --> D["settle(): status derived from completed payments only"]
  D --> E["partially_paid or paid"]
```

### P10. Payment verification and reversal
```mermaid
flowchart TD
  A["Payment pending_verification"] --> B{"Reviewer independent of recorder, key payments_verify"}
  B -- "verify" --> C["completed: balance, credit, analytics updated; receipt ref generated; reference optional"]
  B -- "reject (reason)" --> D["rejected, terminal"]
  C --> E{"Reverse: key payments_reverse, not recorder and not verifier"}
  E --> F["reversed + one payment_reversals row; balances restored; not a refund"]
```

### P11. B2B cancellation and inventory compensation (BD-08)
```mermaid
flowchart TD
  A["Admin or owner with edit on orders: PUT cancel"] --> B{"Any payment row? delivery started or delivered?"}
  B -- "yes" --> X["409 refused; return workflow does not exist"]
  B -- "no" --> C["One transaction: status Cancelled, invoice cancelled, unstarted delivery closed"]
  C --> D["Compensation rows reverse each order_deduction (unique reverses_movement_id)"]
  D --> E["Credit freed (derived), audit with reason and restored units"]
  A --> F["No UI exists; API only"]
```

### P12. POS refund and inventory restoration (D7, D8)
```mermaid
flowchart TD
  A["Actor with kasir_refund:edit"] --> B{"Completed payment, no earlier refund?"}
  B -- "no" --> X["Refused (DB unique per order)"]
  B -- "yes" --> C["Full refund record: amount = original payment, reason, reference"]
  C --> D["Restock only quantities the actor declares returned and saleable (default 0)"]
  C --> E["Original order, invoice and payment untouched; analytics restate the original period"]
  C --> F["Money is returned outside the system"]
```

### P13. Failed delivery and return handling
```mermaid
flowchart TD
  A["B2B delivery failed (reason optional)"] --> B["Terminal; unique order_id blocks a second delivery"]
  B --> C{"Delivery had started?"}
  C -- "no (failed from assigned)" --> D["Admin can still cancel and restock"]
  C -- "yes" --> E["Cancel refused 409: order stays Confirmed, stock, credit and invoice stay committed"]
  E --> F["Invoice goes overdue; payment impossible (needs Delivered)"]
```

### P14. Inventory reconciliation
```mermaid
flowchart TD
  A["Every balance change is ledgered under a product row lock"] --> B["Reconciliation exists only as an automated test"]
  B --> C["No runtime report, no stocktake, no CHECK stock >= 0, no append-only protection on stock_movements"]
  C --> D["Drift would be invisible to operators"]
```

### P15. Financial reconciliation
```mermaid
flowchart TD
  A["Payment states: pending, completed, rejected, reversed"] --> B["completed means verified = effective = settled"]
  B --> C["No reconciled state, no bank or drawer matching, no shift close"]
  C --> D["BD-02 covers only verified-externally-but-checkout-failed"]
```

### P16. Management reporting and audit
```mermaid
flowchart TD
  A["Orders, payments, invoices"] --> B["AnalyticsService: sales, payments, receivables (3 definitions)"]
  A --> C["InvoiceMetricsService: invoice-based, includes POS invoices"]
  B --> D["Dasbor"]
  C --> D
  E["Sensitive actions"] --> F["AuditLogService::record (failures swallowed)"]
  F --> G["audit_logs: append-only by DB triggers"]
  G --> H["Audit Log screen (read-only)"]
```

## 3. Per-process state facts worth remembering

- B2B order statuses in code: `New`, `Confirmed`, `Delivered`, `Partially Paid`, `Paid`, `Cancelled`. There is no `Rejected`, `Dispatched`, `Returned` or `Closed`; rejection is an admin cancel and closure is `Paid`.
- A refunded POS sale stays `Paid` on its order, invoice and payment rows by design (D7); only the receipt, POS history and analytics show the refund.
- Cancellation, approval, payment and delivery paths reject POS orders (`PosOrderNotB2bException`); invoices are the one surface that does not (finding B-01).
- Walk-in name and phone are stored only in `pos_buyer_details`; nothing creates an outlet or user from them (D3 confirmed by code and tests).

## 4. Documentation versus implementation

| Documented claim | Verdict |
|---|---|
| POS D5-D8 behavior (docs 06, 07) | Confirmed against code. |
| BD-08 compensation (docs 07, 09, 12) | Confirmed by reading; runtime proof is in TEST_EXECUTION_REPORT. |
| Delivery `failed` is terminal (doc 08) | True, but the consequence for B2B (a permanently stuck order, finding C-01) is not flagged anywhere in the docs. |
| Pickup has no delivery row (doc 09) | True for POS. The absence of any B2B pickup path (C-02) is undocumented. |
| Owner/admin segregation (doc 14) | Confirmed. |
| Invoice and orders are source-split (D5) | True for orders and payments; **not** for invoices (B-01, undocumented). |
| Credit check is concurrency-safe | Confirmed. Default "no limit row means unlimited" is true but its business consequence (A-13) is not flagged. |

## 5. What could not be verified without running or hardware

Scanner and thermal-printer behavior, browser print layouts, PDF rendering, the first screen for each role in a real browser, the HTTP status when the database fails inside the RBAC middleware, the PostgreSQL deadlock hypothesis in finding C-08, and any production data. These are marked NOT VERIFIED wherever they matter.
