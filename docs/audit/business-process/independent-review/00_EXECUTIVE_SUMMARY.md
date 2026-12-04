# 00 - Executive summary: independent business process review

Reviewed revision: executable content of `af59c52` (HEAD `fa051ed` differs only by documentation). Date: 2026-12-04. Method and limits: see `10_FINAL_BUSINESS_PROCESS_REVIEW.md` section 8. Everything labelled PROPOSED is a recommendation, not an approved decision, and no application behavior was changed by this review.

## Overall assessment

The platform implements the **right business architecture** for a central distributor: two clearly separated sales channels (POS and B2B) over one order service, one stock ledger and one payment lifecycle in which only verified money counts. Its transactional integrity is strong and largely proven by automated tests. Its weaknesses are in the **business layer around that engine**: some processes end badly, some built controls are not connected, several policies were never decided, and one menu (Sales) cannot be operated end to end.

Findings: **0 P0, 6 P1, 24 P2, 33 P3 entries** (`03_BUSINESS_PROCESS_GAP_ANALYSIS.md`). No finding contradicts an approved decision (POS D1-D8, BD-07, BD-08, the six-group/fifteen-item navigation).

## Key strengths (keep unchanged)

- POS checkout, void, full refund and D8 restatement: atomic, idempotent, concurrency-tested.
- B2B order creation: outlet lock, ascending product locks, credit check before any write, idempotency.
- B2B payment lifecycle: `completed` is the only effective state; maker-checker; one reversal per payment.
- Inventory: every balance change ledgered under a product lock; BD-08 compensation is ledger-driven and double-restore-proof.
- Authorization: per-request matrix and `canManage` (BD-07); append-only audit at the database level.
- POS versus B2B separation at order, payment, delivery and credit layers.
- A navigation structure that follows workflows.

## Critical weaknesses (P1)

| ID | Weakness |
|---|---|
| C-01 | A failed B2B delivery after dispatch freezes the order: stock, credit and invoice stay committed, cancel is refused, the invoice goes overdue. |
| C-02 | No B2B pickup path; an order is payable only after a delivery record exists. |
| A-08 | `outlets.is_active` is not enforced when placing orders. |
| A-13 | Unlimited credit is the default for every new outlet; approval shows no exposure. |
| R-SALES-01 | Nothing assigns a sales rep to a territory, so territory orders return 403. |
| R-SALES-03 | Visits created in the UI have no outlet, so GPS check-in always fails. |

## Major operational and reporting risks (P2 highlights)

- "Sales" and "receivable" have several definitions; the dashboard counts unapproved `New` orders (K1).
- POS invoices appear on B2B invoice lists and metrics, skewing collection time (K2).
- The payment term starts at approval, before delivery; reminders can fire for undelivered goods (K3).
- The approved cancellation has no UI (K4); no runtime ledger-versus-balance report (K5).
- POS: cash change not stored; one actor can sell, attest and refund; no shift close.
- Audit lacks events for visits, targets, finance roles, invoice template and payment terms.

## Recommended priorities

1. **Immediate, no new policy:** metrics scope, tender storage, transfer reference, audit events, exposure display at approval, ledger-versus-balance report, first-screen 403 fixes, missing tests.
2. **Owner decisions, then small changes:** BD-13 (inactive outlet), BD-14 (default credit, hold), BD-15 (failed delivery, pickup), BD-16 (recognition and term basis), BD-19 (POS separation).
3. **Pre-release features:** failed-delivery exit, cancel UI, one recognition rule, Sales operability, stock controls.
4. **Later:** channel reports, Worktree and field-ops improvements, AR adjustments and reconciliation, framework upgrade.

Roadmap: `08_PROCESS_OPTIMIZATION_ROADMAP.md`. Decisions: `07_BUSINESS_DECISION_RECOMMENDATIONS.md` (candidates BD-13 to BD-24; none approved).

## Readiness recommendation

**CONDITIONAL GO FOR UAT** on an isolated UAT environment, with the conditions in `10_FINAL_BUSINESS_PROCESS_REVIEW.md` section 6 (the owner decides or accepts BD-13/14/15 and the Sales scope; immediate actions done or run as KNOWN GAP scenarios; regression status accepted; hardware stays BLOCKED).

**This is not production deployment approval.** Production additionally depends on a monitored off-host backup (BD-09), a CI gate before deployment (BD-12; a push to `main` currently deploys), production-representative performance data, proxy and TLS verification, business UAT results and the decisions above.

## Deliverables in this folder

| File | Content |
|---|---|
| `01_AS_IS_BUSINESS_PROCESS_MAP.md` | Implemented flows, timing answers, 16 AS-IS diagrams |
| `02_MODULE_RESPONSIBILITY_MATRIX.md` | Fifteen menus plus unmenued capabilities, overlaps |
| `03_BUSINESS_PROCESS_GAP_ANALYSIS.md` | Prioritized findings with evidence and acceptance criteria |
| `04_TO_BE_BUSINESS_PROCESS_DESIGN.md` | Proposed improvements and TO-BE diagrams |
| `05_CROSS_MODULE_TRANSACTION_MATRIX.md` | Effect of each event on Order, Invoice, Payment, Credit, Inventory, Delivery, Reporting, Audit |
| `06_BUSINESS_PROCESS_MATURITY_ASSESSMENT.md` | Maturity levels with evidence |
| `07_BUSINESS_DECISION_RECOMMENDATIONS.md` | Status of BD-01 to BD-12; candidates BD-13 to BD-24 |
| `08_PROCESS_OPTIMIZATION_ROADMAP.md` | Immediate, pre-release, post-release and long-term actions |
| `09_BUSINESS_UAT_SCENARIO_MATRIX.md` | Business UAT scenarios, KNOWN GAP markers, hardware BLOCKED |
| `10_FINAL_BUSINESS_PROCESS_REVIEW.md` | Final assessment, recommendation matrix, fifteen executive answers |
| `evidence/` | The four reviewers' working papers with `file:line` evidence |
