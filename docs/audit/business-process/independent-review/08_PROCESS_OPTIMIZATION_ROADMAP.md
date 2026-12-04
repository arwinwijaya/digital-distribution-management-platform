# 08 - Process optimization roadmap

All items are **recommendations**; none is approved or implemented. Items marked "needs BD-xx" cannot start until the owner records that decision (`07_BUSINESS_DECISION_RECOMMENDATIONS.md`). Effort: S under 2 days, M under 2 weeks, L longer (engineering estimates, not measured). Application changes require explicit approval; this review made none.

## 1. Immediate corrective actions (before Business UAT; no new policy needed)

| # | Action | Finding | Effort | Why now |
|---|---|---|---|---|
| 1 | Scope invoice metrics to B2B (or split by source) and add the planned `PosReportingInvoiceMetricsTest`. | K2 (B-01, A-17) | S | D5 is already approved; the KPI is currently skewed. |
| 2 | Persist cash tendered and change; make receipt reprint and replay show the original. | B-03 | S | A receipt shown to a customer is wrong today. |
| 3 | Require a reference for non-cash B2B verification and map a duplicate-reference error to 422. | B-06, B-07 | S | Evidence trail and error handling. Confirm with finance. |
| 4 | Add audit events for sales visits, targets, finance-role changes, invoice template, pipeline trigger, payment terms, outlet creation paths, order creation; surface `role_assignment_audits`. | R-AUD-01, A-09, A-10 | S-M | Sensitive operations leave no trace today. |
| 5 | Show credit limit, exposure and available credit on the approval screen/API. | A-13 | S | Approval is made blind; display needs no policy. |
| 6 | Read-only ledger-versus-balance report and a held-by-unapproved-orders report. | K5, C-03 | S | Gives UAT a way to prove inventory consistency. |
| 7 | Fix first-screen 403s: role-appropriate Dasbor landing or hidden item; align seeded menu defaults with API rules. | R-DASH-01, R-RBAC-01 | S-M | UAT users must not meet an error on login. |
| 8 | Add the missing tests: B2B insufficient stock, two-outlet last-unit race, concurrent credit-limit orders, cancel-versus-delivered race on PostgreSQL, undelivered-order reminders, inactive-outlet ordering. | doc 03 section 4, C-08 | M | The behaviors are central and currently unproven. |
| 9 | Require a failure reason (at least 5 characters) for B2B failed deliveries and audit B2B delivery assignment. | C-14 | S | Mirrors POS and costs little. |
| 10 | Record the SQLite intermittent concurrency finding and decide whether SQLite is a supported runtime (see `docs/testing/TEST_EXECUTION_REPORT.md`). | regression | S | Keeps the quality gate honest. |

## 2. Settle with the owner before or during UAT (short decisions, then small changes)

| # | Action | Needs | Effort |
|---|---|---|---|
| 11 | Block new orders from inactive outlets. | BD-13 | S |
| 12 | Credit default for new outlets, credit hold on overdue, terms audited and visible. | BD-14 | S-M |
| 13 | Payment-term basis and reminder rule (term at delivery; no dunning before delivery). | BD-16 | S |
| 14 | POS separation: cashier preset, refund approval or threshold, daily refund and attestation report. | BD-19 | S-M |
| 15 | Decide the UAT scope for Sales (in or out) so UAT does not test an unusable flow. | BD-22 | - |

## 3. Pre-release improvements

| # | Action | Needs | Effort |
|---|---|---|---|
| 16 | Failed B2B delivery exit (second attempt or cancel with warehouse confirmation); B2B pickup if the process exists; admin cancel dialog and B2B driver reassignment. | BD-15 | M |
| 17 | One recognition rule and receivable definition across Dasbor, achievement and invoice metrics; POS/B2B subtotals; aging buckets. | BD-16 | M |
| 18 | Make Sales operable: rep-to-territory assignment, outlet required on visits, target form with audit, visit counts in performance. | BD-22 | M |
| 19 | Reason codes and threshold approval for manual stock changes; route product-form stock through the ledger; DB `CHECK (stock_quantity >= 0)` and append-only trigger on `stock_movements` after listing legacy negatives. | BD-18 | M |
| 20 | Approval control for SoD-critical RBAC cells; monitor `audit_log_write_failed`. | BD-23 | S-M |
| 21 | Persist the POS idempotency key until a response arrives. | none | S |
| 22 | Lock order consistency in `DeliveryController::updateStatus` (order first) or retry on deadlock. | none (after PostgreSQL race test) | S |

Also pre-release but outside business processes: the production gates from Checkpoint E (BD-09 backup operation, BD-12 CI gate, production-representative performance measurement, proxy and TLS verification).

## 4. Post-release enhancements

| # | Action | Effort |
|---|---|---|
| 23 | Separate the marketplace catalogue from the channel master; add channel and POS-versus-B2B reports; single company-identity source. | M |
| 24 | Worktree: correct the guide now; live pipeline counts only if approved. Operasi Lapangan: all-active-deliveries map and optional visit layer. | M |
| 25 | Pending-approval badge inside Pesanan (after measuring clicks-to-task). | S |
| 26 | Persistent "MODE SIMULASI" strip while Dummy Mode is on. | S |
| 27 | Supplier assignment for products; barcode hygiene rules; dedicated `audit_logs` permission key, date and actor filters, export. | M |
| 28 | Reservation visibility alert (aged `New` orders) and, if justified, reserve-then-deduct. | M-L |

## 5. Long-term scalability and control improvements

| # | Action | Needs |
|---|---|---|
| 29 | Accounts-receivable adjustments: credit note, overpayment, advance payment, write-off, B2B returns and damaged-goods semantics. | BD-21 |
| 30 | Reconciliation: daily POS close by cashier and method; matching of verified transfers to bank statements; "reconciled" state. | BD-02, BD-21 |
| 31 | Stocktake (count document, variance reasons, approval). | BD-18 |
| 32 | Laravel major upgrade; web CSP and HSTS; token storage review. | BD-10, BD-11 |
| 33 | Only if a genuine requirement appears: multi-location inventory. The review found none. | new BD |

## 6. What this roadmap deliberately does not do

It does not regroup the sidebar, add menus, replace the central inventory model, rewrite approved POS rules, or introduce enterprise structures (workflow engines, general ledger, event sourcing) that the current scale does not justify.
