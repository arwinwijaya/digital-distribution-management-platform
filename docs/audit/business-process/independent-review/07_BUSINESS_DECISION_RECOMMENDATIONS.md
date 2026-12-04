# 07 - Business decision review and recommendations

Nothing here is approved. Statuses of existing decisions are copied from `docs/audit/business-process/12_BUSINESS_DECISION_REGISTER.md` and are not changed by this review. New candidates (BD-13 to BD-24) are **proposals for the business owner**; each has a recommended decision, rationale, trade-offs and consequences, but no recommendation is treated as a decision until the owner records one.

"Blocks UAT" means the item must be settled before Business UAT can give a meaningful result; "Blocks production" means it must be settled (or the risk accepted in writing) before a production deployment decision. Classification: **R** release-blocking, **N** non-blocking with documented risk, **D** deferred enhancement.

## 1. Existing decisions

| ID | Decision | Current status | Still appropriate? | Blocks UAT | Blocks production | Class |
|---|---|---|---|---|---|---|
| D1-D8 | POS design (central stock, RBAC family, walk-in metadata, technical seller, POS separated from receivables, non-cash verification, void/refund, D8 restatement) | Approved and implemented (verified against code and tests) | Yes. The review found no conflict. Two interactions need owner awareness, not reversal: D6 self-attestation (B-04) and D7 refund by the same actor (B-04). | No | No | - |
| BD-01 | POS discount | **Deferred** (not implemented, rules unapproved) | Yes. | No (UAT must treat discount as out of scope) | No | D |
| BD-02 | Non-cash reconciliation ("verified externally but checkout failed") | **Pending** finance policy | Yes; the review shows a broader gap (no reconciled state, no drawer close, B-08). Recommend widening the question to a minimal daily close, still after finance input. | No | N (document the manual procedure used meanwhile) | N |
| BD-03 | Walk-in PII retention | **Pending** retention and legal policy | Yes. | No | **R if** walk-in phone numbers are collected in production before a policy exists. Recommendation: keep the fields optional and restrict access until approved. | R / N |
| BD-04 | Owner may read invoices by matrix and scope | **Approved direction, implemented** | Yes. | No | No | - |
| BD-05 | Rate limits (default 60 per minute unchanged; categories opt-in) | **Direction approved**; values pending measured workload | Yes. The local baseline needed a process-level override to avoid 429s from a single client. | No | R for values (needs a production-representative measurement) | R |
| BD-06 | P95 budgets | **Direction approved**; budgets are proposals | Yes. | No | R (production performance NOT VERIFIED) | R |
| BD-07 | Granular owner authority (approved with restrictions) | **Approved and implemented** | Yes. Operations still denied to the owner pending decision: payment recording, proof/location, WhatsApp, visits for others, AI admin scope. | No | No | - |
| BD-08 | State-based B2B cancellation compensation | **Approved and implemented** | Yes. Its boundary (dispatched or delivered goods refused, no return workflow) is the source of C-01 and C-13; see BD-15. | No | No | - |
| BD-09 | Backup RPO/RTO/retention/off-host | **Pending** | Yes. | No | **R** | R |
| BD-10 | Laravel 11 to 12/13 upgrade | **Pending** | Yes. | No | N with written risk acceptance, or R if the owner does not accept 27 advisories | N / R |
| BD-11 | Web CSP, HSTS, token storage | **Pending** | Yes. | No | N (documented risk) | N |
| BD-12 | Gate deployment on CI | **Pending** | Yes. Note: a push to `main` currently deploys. | No | **R** | R |

## 2. New decision candidates from this review

Each is stated as a question, followed by the recommended answer, rationale, trade-offs and consequences. "Findings" refer to doc 03.

### BD-13 - What does "inactive outlet" mean, and how is registration governed?
- **Findings:** A-08 (P1), A-09.
- **Recommended decision:** an inactive outlet **cannot place new orders**; its history, open invoices and payments remain visible and payable; its login stays usable for viewing. Self-registration stays open but new outlets are created `inactive until an admin activates`, or stay active with an audit event (owner chooses).
- **Rationale:** it is the narrowest rule that gives the control the UI already promises.
- **Trade-offs:** blocking login as well would stop customers from paying or viewing balances; an approval step slows onboarding.
- **Consequences:** one guard and tests; a UI sentence on deactivation. **Blocks UAT:** yes for the guard (it is the expected business behavior), no for the registration approval. **Blocks production:** R for the guard.

### BD-14 - Default credit, credit hold and payment-term policy
- **Findings:** A-13 (P1), A-14, A-10, A-19.
- **Recommended decision:** a new outlet gets **no credit (limit 0) until an admin sets one**; the approval screen shows limit, exposure and availability; a **credit hold** blocks new orders while any invoice is more than N days past due (N and exemptions set by finance); payment-term changes are audited.
- **Rationale:** unlimited default is the highest receivable exposure the process allows; the other choices are conservative and reversible.
- **Trade-offs:** a zero default may block legitimate new customers until an admin acts; the hold may need exemptions.
- **Consequences:** data decision for existing outlets without a row (keep unlimited until reviewed, or backfill). **Blocks UAT:** the exposure display, no; the default, yes if UAT includes credit scenarios. **Blocks production:** R.

### BD-15 - B2B fulfillment completion: failed delivery, pickup, returns, outlet self-cancel
- **Findings:** C-01 (P1), C-02 (P1), C-13, C-15, C-09, C-07. Extends BD-08.
- **Recommended decision:** (a) after a failed delivery an admin may either allow **one more attempt** or **cancel with an explicit "goods are back in the warehouse" confirmation**, which reuses BD-08 compensation; (b) record whether B2B **pickup** is a real process; if yes add a hand-over transition without a delivery row; (c) a full B2B return workflow (damaged goods, partial returns, credit note) is **deferred** until finance defines BD-21; (d) an outlet may cancel its own `New` order before approval; (e) `delivered` must be recorded by the assigned driver or an admin.
- **Rationale:** (a) and (b) remove frozen orders with small changes; (c) avoids inventing accounting policy.
- **Trade-offs:** without (c), disputed delivered goods remain a manual, out-of-system matter.
- **Consequences:** status path and tests. **Blocks UAT:** yes for (a), because UAT will otherwise create frozen orders; run UAT with the gap documented if the decision is not ready. **Blocks production:** R for (a).

### BD-16 - Recognition and term basis
- **Findings:** K1 (C-04, A-16, R-DASH-02/03, R-SALES-06), K3 (C-05, A-15).
- **Recommended decision:** report **sales at approval** for B2B (the order is accepted by the supplier) and at checkout for POS; show unapproved `New` orders as a separate "awaiting approval" figure; define **receivable as the unpaid invoice balance** with one as-of date and add aging; start the **payment term at delivery**; exclude undelivered orders from reminders and overdue.
- **Rationale:** each rule matches the moment the business actually commits; none requires a ledger.
- **Trade-offs:** moving the recognition point changes historical dashboard numbers; term at delivery lengthens collection time.
- **Consequences:** shared status constant and label changes. **Blocks UAT:** no (UAT should compare figures and record differences). **Blocks production:** N if labelled, R if the owner relies on the dashboard for decisions.

### BD-17 - Reservation versus deduction, and expiry of unapproved orders
- **Findings:** C-03, C-12.
- **Recommended decision:** **keep deduct-at-creation** (it is consistent and tested), add visibility of stock held by `New` orders and an alert for orders unapproved after N days; revisit reservation only if the business reports stock-outs caused by pending orders.
- **Trade-offs:** reserve-then-deduct is more accurate but a larger change touching approval, cancellation and reporting.
- **Consequences:** report only. **Blocks UAT:** no. **Blocks production:** N.

### BD-18 - Manual stock adjustment controls and stocktake
- **Findings:** C-10, C-11, A-03.
- **Recommended decision:** a **reason-code list** (receipt, damage, count correction, other) on every manual movement; an optional **threshold** above which a second person approves; product-form stock changes go through the ledger endpoint; a read-only **ledger-versus-balance report** now; a stocktake workflow later.
- **Trade-offs:** friction for the warehouse versus traceable shrinkage.
- **Consequences:** thresholds and approvers are business inputs. **Blocks UAT:** no. **Blocks production:** N (R for the DB CHECK and report if legacy data is trusted).

### BD-19 - POS separation of duties (does not reopen D6/D7)
- **Finding:** B-04.
- **Recommended decision:** provision a **narrow cashier preset** (`kasir:edit` only) so cashiers need not be admins; refunds and non-cash attestation by a supervisor or above a threshold require a second approver; a daily report of refunds and self-attested payments by actor.
- **Rationale:** D6/D7 approved the permissions as controls; this adds people-level separation without a new role enum.
- **Trade-offs:** supervisors become a bottleneck at small sites; the owner may choose report-only.
- **Consequences:** matrix preset plus report. **Blocks UAT:** no. **Blocks production:** N with written acceptance of the current exposure.

### BD-20 - POS invoices on the invoice surface
- **Finding:** K2 (B-01, B-02, A-17).
- **Recommended decision:** the B2B invoice list and metrics show **B2B only**; the POS receipt remains the POS document; a refunded marker is exposed read-only.
- **Trade-offs:** finance loses POS rows in that list (they remain in POS history).
- **Consequences:** query scoping. **Blocks UAT:** no (the metric fix is decision-free). **Blocks production:** N.

### BD-21 - Accounts-receivable adjustments
- **Findings:** B-12, B-08, C-13.
- **Recommended decision:** **defer** until finance defines credit note, write-off, overpayment and advance-payment policy and the reconciliation/close procedure; document the manual handling meanwhile.
- **Consequences:** disputed delivered invoices stay open. **Blocks UAT:** no. **Blocks production:** N with a documented manual procedure.

### BD-22 - Sales-to-territory model and visits
- **Findings:** R-SALES-01 (P1), R-SALES-03 (P1), R-SALES-04, R-SALES-05.
- **Recommended decision:** one territory per rep (as in the schema); visits **must reference an outlet** from the rep's territory; `completed` only through check-out unless an admin overrides.
- **Trade-offs:** a rep covering several territories would need a join table.
- **Consequences:** endpoint, screens, audit events. **Blocks UAT:** yes if the Sales menu is in UAT scope; otherwise mark the menu out of scope. **Blocks production:** R if Sales ships.

### BD-23 - Approval for SoD-critical RBAC changes and critical-audit failure handling
- **Findings:** R-RBAC-02, R-AUD-02.
- **Recommended decision:** changes to `payments_verify`, `payments_reverse`, `kasir_verify`, `kasir_refund`, `rbac_matrix` are **owner-only** (or need owner approval); `audit_log_write_failed` is monitored and alerted, with fail-closed behavior only for a short critical set chosen by finance.
- **Trade-offs:** owner dependency versus a single admin granting itself verification.
- **Blocks UAT:** no. **Blocks production:** N.

### BD-24 - Naming and purpose decisions
- **Findings:** A-01, A-07, R-WT-01, R-FO-01, R-SET-02.
- **Recommended decision:** rename the page that mixes channel and marketplace into two labelled sections; keep Worktree as a corrected guide and decide on live counts later; broaden Operasi Lapangan to all active deliveries; one source for company identity; decide whether suppliers are managed master data.
- **Consequences:** labels and small frontend changes; no new menu, no regrouping. **Blocks UAT:** no. **Blocks production:** N.

## 3. Summary of what blocks what

- **Release-blocking for production:** BD-09, BD-12, BD-05/BD-06 values (measurement), BD-13 (guard), BD-14 (default), BD-15 (failed delivery), BD-22 (if Sales ships), BD-03 (only if walk-in data is collected), and written acceptance of BD-10 if the owner keeps Laravel 11.
- **Settle before UAT (so the UAT result is meaningful):** BD-13 guard, BD-14 exposure display, BD-15 (a), and the scope decision for Sales (BD-22).
- **Non-blocking with documented risk:** BD-02, BD-11, BD-16, BD-17, BD-18, BD-19, BD-20, BD-21, BD-23, BD-24.
- **Deferred:** BD-01, the B2B return workflow, AR adjustments, reservation redesign, ESLint adoption.
