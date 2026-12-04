# 05 - Cross-module transaction matrix

Effect of each business event on each module. **Actual** columns are what the code does (from reading source; runtime proof is in `docs/testing/TEST_EXECUTION_REPORT.md`). "Expected" is the behavior a distribution business would normally require, stated only where the actual behavior differs; "-" means the actual behavior is already as expected. Expected statements are proposals, not approved policy. Finding IDs refer to `03_BUSINESS_PROCESS_GAP_ANALYSIS.md`.

Abbreviations: Rep = reporting, Aud = audit log, "dash" = Dasbor/AnalyticsService, "inv metrics" = `InvoiceMetricsService`.

## 1. B2B events

| Event | Order | Invoice | Payment | Credit | Inventory | Delivery | Reporting | Audit | Gap vs expectation |
|---|---|---|---|---|---|---|---|---|---|
| Order created | `New`, price frozen, idempotent | none | none | consumed (exposure counts `New`); unlimited if no limit row | stock decremented, ledger `order_deduction` | none | dash counts it as sales and as outstanding | none for creation (only `order.channel_unresolved` when no channel) | Inactive outlet can still order (A-08); unlimited default (A-13); creation is not audited (R-AUD-01) |
| Order approved | `Confirmed` | created `unpaid`, due = approval + term | none | unchanged (no re-check, no exposure shown) | unchanged | none | inv metrics start counting; achievement starts counting | `order.approved`, `invoice.created` | Due date runs before delivery (K3); approval is blind to exposure (A-13) |
| Delivery created (manual) | unchanged | unchanged | none | unchanged | unchanged | `assigned`; history row | none | none for B2B assignment | B2B assignment not audited (C-14); no pickup path (C-02) |
| Delivery `in_progress` | unchanged | unchanged | none | unchanged | unchanged | `started_at` set; cancel now refused | none | `delivery.status_changed` | - |
| Delivery `delivered` | `Delivered` | unchanged | payments now allowed | unchanged | unchanged | `delivered_at`, recipient, proof URL | none | `delivery.status_changed` | Assigning sales can also mark delivered (C-09); proof is a URL only |
| Delivery `failed` | unchanged (`Confirmed`) | unchanged, goes overdue | blocked (needs `Delivered`) | stays consumed | stays deducted | terminal; reason optional | invoice overdue count rises | `delivery.status_changed` | Dead end (C-01): expected a re-attempt or cancel-with-restock path |
| Payment recorded by outlet or admin, or non-cash | unchanged | unchanged | `pending_verification` | unchanged | unchanged | none | none | `payment.recorded` | - |
| Payment recorded by finance, cash | `Partially Paid` or `Paid` | `partially_paid` or `paid` | `completed` (trusted cash), receipt ref | restored | none | none | collections by verification date | `payment.recorded` | Trusted cash has no independent review (B-05, decision) |
| Payment verified | recomputed | recomputed | `completed`, receipt ref; reference optional | restored | none | none | collections by `verified_at` | `payment.verified` | Reference optional for transfers (B-06) |
| Payment rejected | unchanged | unchanged | `rejected`, terminal, reason | unchanged | none | none | excluded | `payment.rejected` | - |
| Payment reversed | back to `Delivered`/partial | back to `unpaid`/`partially_paid` | `reversed`, one reversal row | consumed again | none | none | reversal counted in its own period | `payment.reversed` | Not a refund; no credit note, overpayment or write-off exists (B-12) |
| Cancel before dispatch (BD-08) | `Cancelled` | `cancelled`, balance 0 | none allowed (any payment row blocks) | released (derived) | stock returned by `order_cancellation` rows, each reversing one deduction; unique `reverses_movement_id` | unstarted delivery closed `failed` | order leaves dash totals | `order.cancelled` (reason, restored units) | No UI (K4); outlet cannot self-cancel |
| Cancel after dispatch or delivered | unchanged | unchanged | unchanged | unchanged | unchanged | unchanged | unchanged | none | Refused 409 by approved design; the missing return workflow is BD-15, not a defect against BD-08 |
| Credit limit set or changed | none | none | none | new limit; previous value audited | none | none | none | `credit_limit.updated` with previous value | No UI; limit below exposure gives no warning (A-19) |
| Outlet deactivated | existing orders kept | kept | kept | unchanged | none | none | outlet leaves active lists | `outlet.updated` | Does not stop new orders (A-08); does not disable the login |
| Payment terms changed | none | future invoices only | none | none | none | none | none | **none** | Unaudited, no UI (A-10) |

## 2. POS events

| Event | Order | Invoice | Payment | Credit | Inventory | Delivery | Reporting | Audit | Gap vs expectation |
|---|---|---|---|---|---|---|---|---|---|
| Cash sale | `Paid` at birth, technical seller outlet | `POS-...` `paid`, balance 0 | `completed`, `trusted_cash` | none | `pos_sale` (locked, ascending id) | none | dash counts at checkout | `pos.checkout` | Tender and change not stored (B-03); POS invoice appears in B2B invoice surfaces (K2) |
| Non-cash sale | same | same | `completed`, `pos_attested`, `verified_by` = cashier, unique reference | none | same | none | same | `pos.checkout` | Self-attestation and no reconciliation (B-04, B-08; D6 and BD-02) |
| Sale to existing outlet | `pos_buyer_outlet_id` set | same | same | none, seller outlet cannot hold a limit | same | none | not in buyer's B2B history | same | A conscious choice under D4/D5; confirm in UAT |
| Walk-in with metadata | name and phone in `pos_buyer_details` only | none | none | none | none | none | none | audit holds a flag only | No purge (BD-03 pending) |
| Sale with delivery | `Paid`, fee from settings | same | same | none | deducted at checkout | later created by admin; `failed` is terminal | same | `pos.delivery_assigned` | Failed delivery exit is only refund (B-10) |
| Pickup or handover | `Paid` | same | same | none | deducted | none | same | same | - (correct) |
| Pre-payment void | none | none | none | none | none | none | none | none | - (client-only, D7) |
| Duplicate request (same key) | one order | one | one | none | one deduction | none | once | once | Key survives only in memory (B-09) |
| Full refund | unchanged | unchanged | unchanged | none | `pos_refund` restock only for declared saleable units | untouched | original period restated (D8) | `pos.refund` | Invoice still shows `paid` (K2); no loss record for unrestocked units (B-11) |

## 3. Master-data, inventory and administration events

| Event | Order | Invoice | Payment | Credit | Inventory | Delivery | Reporting | Audit | Gap vs expectation |
|---|---|---|---|---|---|---|---|---|---|
| Product price change | none (snapshots) | none | none | none | none | none | future sales only | `product.price_changed`, history row | - |
| Product deactivated | open orders keep snapshots | none | none | none | none | none | none | `product.deactivated` | - |
| Manual stock movement | none | none | none | none | ledger row + balance under lock, idempotent | none | none | `stock.<type>` | No reason codes or approval; up to 1,000,000 units (C-10) |
| Stock edited from product form | none | none | none | none | `adjustment` with fixed reason | none | none | `product.updated` | Second weaker path (C-10) |
| Settings changed | none | none | none | none | none | none | POS fee and receipt text | `settings.updated` with previous value | Company identity stored twice (R-SET-02) |
| RBAC cell changed | none | none | none | none | none | none | none | `rbac.cell_changed` per cell, previous and new level | No second approver for SoD-critical cells (R-RBAC-02) |
| Sales visit or target changed | none | none | none | none | none | none | targets feed achievement | **none** | Not audited (R-AUD-01) |
| Dummy Mode on | none | none | none | none | none | none | simulated only | simulated only | Real isolation; indicator is small (R-DUM-01) |

## 4. Reading across the matrix

1. **Where modules are well integrated:** every stock change is ledgered inside the same transaction as its business event; credit exposure is derived from live order state so cancel and reversal need no extra bookkeeping; invoice status is derived only from effective payments; POS and B2B are separated at the order, payment and delivery layers.
2. **Where integration is weak:** reporting definitions (K1), the invoice surface (K2), the payment term clock (K3), the lifecycle ends (failed delivery, pickup, returns), and audit coverage outside money and master data (R-AUD-01).
3. **Consistency of financial and inventory lifecycle:** consistent in mechanics (atomic, idempotent, compensating entries) but not in policy: the point at which sales, receivable, stock and term start is different for each module (see doc 01 section 1).
