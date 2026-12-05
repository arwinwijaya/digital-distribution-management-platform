# 12 — Business Decision Register

Status: **In Progress** (POS module complete; other modules not yet catalogued).

Source of record for all entries below: `docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md`, read in full this session (lines 1–507). D1–D8 are recorded there as **approved decisions**; A1–A6 are recorded there as **assumptions** and are kept labeled as such per the audit mandate — they are not promoted to approved requirements in this register or anywhere else in this audit.

## Approved decisions (D1–D8)

| ID | Decision | Approval Evidence |
|---|---|---|
| D1 | Central operation is the seller: deduct global `products.stock_quantity`; no per-outlet inventory in this release. | `kasir-pos-spec.md`, approved 2026-11-29 |
| D2 | Access through a new RBAC menu key `kasir` with granular sibling keys (`kasir_discount`, `kasir_verify`, `kasir_refund`, `kasir_settings`); no new role enum. | Same |
| D3 | Buyer is walk-in by default or an existing outlet; no new customer entity; optional walk-in name/phone carried in POS metadata. | Same |
| D4 | `orders.outlet_id` always points to one dedicated technical/seller POS outlet; the selected buyer outlet is recorded in separate POS metadata. | Same |
| D5 | POS sales count exactly once in Total Sales and Payments (not receivables/credit), with an explicit B2B/POS source split. | Same |
| D6 | A non-cash payment is not final until verified by an authorized checkout actor with a reference; no Order/Invoice/Payment or stock decrement occurs before verification; the verified amount must equal the server-computed total. | Same |
| D7 | Void is only possible before payment; a full refund is possible only after payment, requires reason + reference + a dedicated permission + an audit record; partial refund is out of scope. | Same |
| D8 | A full refund restates the original period's sales and payment reporting (removes the sale from the period it was made in, rather than posting a negative in the refund period); refund date/reason/reference remain permanently in audit history. | Same |

## Reconciliation outcome at this checkpoint (see `06_POS_REQUIREMENT_RECONCILIATION.md` for full detail and evidence paths)

| ID | Compliance status this session | Confidence basis |
|---|---|---|
| D1 | Implemented with historical verification evidence | `PosCheckoutService::run`, `StockLedgerService::mirror`; `PosCheckoutTest` (E3 — test read, not executed) |
| D2 | Implemented with historical verification evidence | RBAC migration + route middleware; `RbacPosCatalogTest` (E3) |
| D3 | **Partially implemented** | Walk-in/existing-outlet buyer resolution confirmed (`PosCheckoutService::resolveBuyer`); optional walk-in name/phone metadata field **not found** in `PosCheckoutRequest` validation rules read this session — see Gap in `09_GAP_ANALYSIS.md` |
| D4 | Implemented with historical verification evidence | Field is named `pos_buyer_outlet_id` rather than the spec's illustrative `customer_outlet_id`; functionally equivalent (naming variance, not a functional gap). `PosCheckoutTest` (E3) |
| D5 | Implemented with historical verification evidence | `AnalyticsService` source/seller exclusions; `PosCheckoutTest::test_pos_sales_count_in_dashboard_totals_but_never_as_a_customer_outlet` (E3). Receivables/credit non-entry is inferred from POS orders always being created with status `Paid` (E2, not directly test-confirmed in files read this session) |
| D6 | Implemented with historical verification evidence | Pre-write validation confirmed directly in `PosCheckoutService::run` (E2); `PosNonCashCheckoutTest` is the most thorough POS test file read (E3) |
| D7 | **Partially implemented / not independently verified** | Refund-after-payment confirmed (`PosRefundService`, `PosRefundTest`, E3). "Void before payment" has no dedicated backend endpoint found in this session's route/controller inventory — consistent with the spec's S3 (holds are not Orders, no backend persistence expected), but the frontend cart/hold implementation (`apps/web/src/app/pos/page.tsx`) has **not been read this session** to confirm void behavior exists and behaves as required |
| D8 | Implemented with historical verification evidence | `AnalyticsService` original-period exclusion logic + `FinancialReportingDatesTest` (same-day, cross-year, midnight-boundary cases) (E3) |

## Assumptions (A1–A6) — explicitly not approved requirements

The spec itself labels these as assumptions, not user-confirmed decisions. They are recorded here only to prevent them from being silently promoted elsewhere in the audit; they are not used as compliance criteria.

| ID | Assumption (as recorded in spec) | Status in this audit |
|---|---|---|
| A1–A6 | Role defaults, pricing/discount/tax assumptions, hold behavior/TTL, invoice numbering, POS status/analytics isolation details (exact text not re-transcribed here to avoid drift from the source) | Not promoted. Not used as a basis for any compliance verdict in `06_POS_REQUIREMENT_RECONCILIATION.md`. Flagged in `09_GAP_ANALYSIS.md` as **Undefined Requirement** items needing explicit business confirmation before they are treated as binding. |

## Pending
- Non-POS approved decisions (B2B order/credit/delivery/payment rules, RBAC-general matrix defaults, pre-pilot compatibility rules) are not yet catalogued in this register.

## Pending business decisions raised by the 2026-12-03 remediation (NOT approved - nothing below may be treated as a requirement)

| ID | Decision needed | Owner | Why it is needed | Engineering default until decided |
|---|---|---|---|---|
| BD-01 | Approve (or reject) POS transaction discounts per spec S2/A2: nominal/percent, mandatory reason, `kasir_discount:edit`, half-up rounding, cap so the payable stays positive. | Business / finance owner | `kasir_discount` is provisioned but nothing enforces or uses it; discount pricing is currently an unapproved assumption. | No POS discount; `discount_amount` stays 0. |
| BD-02 | Approve the non-cash reconciliation procedure for 'verified externally but checkout failed' (G-POS-04): a reconciliation record keyed by verification reference + correlation id, statuses (open / matched-to-retry / refunded-externally / written-off), who may resolve, and a duplicate-payment guard on retry. | Finance owner + operations | Today the system only writes an audit record saying funds may have been received and to reconcile manually; no refund is issued and none is fabricated. | Existing safe failure + audit record only; no automatic refunds, no schema change. |
| BD-03 | Retention, access and anonymisation policy for walk-in name/phone (`pos_buyer_details`), including Indonesian personal-data-protection review with the legal owner. | Business + legal | D3 stores personal data; retention was not specified. | Data kept with the order (`restrictOnDelete`); visible only via the authorised POS receipt; excluded from history, audit and analytics. |

### Raised by Checkpoints C / C.1 (added 2026-12-04; NOT approved - engineering did not decide any of these)

| ID | Decision needed | Owner | Why it is needed | Engineering default until decided |
|---|---|---|---|---|
| BD-04 (C1-RBAC-01) | Should `platform_owner` be allowed to read invoices (the RBAC matrix already grants it `edit` on `invoices`), or should the Payments page load without invoices for that role? Also decide whether `FinanceMetricsController` and `InvoiceReminderController`, which still use `isAdmin()` only, should follow the matrix. | Platform owner / business + security | `GET /invoices` returns 403 for `platform_owner`, so the owner cannot reach the payment-reverse action in the UI; browser gate G4 cannot close until this is decided. Changing authorization semantics needs the owner's decision (AGENTS.md section 10). | No authorization change. The failing browser spec `g` stays failing and reported. |
| BD-05 (C1-RATE-02) | Keep the production `api` limiter at 60 req/min/user, or raise it, given several `/auth/me` and duplicate list fetches per page (e.g. `/delivery` issues `GET /deliveries` 4x)? | Platform owner / engineering lead | Once the app is fast the limiter yields 429s under normal multi-spec use; production-size measurements do not exist. | Default stays 60. `API_RATE_LIMIT_PER_MINUTE` exists but is set above 60 only for the throw-away E2E stack. |
| BD-06 (P95 budgets) | Approve, change or reject the proposed P95 budgets (ms): login 1500, auth/me 300, product search 300, barcode 200, product list 500, POS checkout 1000, order create 1000, payment verify 800, invoice detail 500, inventory 500, delivery assign 800, dashboard 1500. | Platform owner / engineering lead | Needed to turn performance measurement into a pass/fail gate. | Proposals only; no budget is enforced and no compliance statement is made against them. |

### Status of BD-04 / BD-05 / BD-06 after the 2026-12-04 execution

| ID | Direction given by the owner (2026-12-04, this execution) | Implementation | Verification (executed) | Remaining scope / limits |
|---|---|---|---|---|
| **BD-04** | **Approved direction:** platform owners may use Invoice functionality according to the explicitly assigned RBAC permissions and authorized data scope; the role identifier alone must not bypass authorization; no blanket admin access; no automatic financial-adjustment authority; outlet boundaries and operator-customised permissions preserved. | Commit `134b374`: `FinanceAuthorizationService::hasGlobalInvoiceScope` (admin, platform_owner, finance) used by `InvoiceController` (list, detail, PDF), `FinanceMetricsController`, `InvoiceReminderController`. The `rbac:invoices:read` route middleware still decides access. | `InvoiceOwnerAuthorizationTest` 10/10 (RED 4/10 before); broader invoice/payment/RBAC suites 248 passed, 13 skipped (SQLite), 0 failed; browser spec `g` passed on the clean baseline (run `82579b12`, 1/1) and again in run `7b65e415`, with persisted-state assertions (payment `reversed`, invoice `unpaid` with full balance, order `Delivered`). | Other `isAdmin()`-only role checks exist outside the invoice surface (e.g. `AnalyticsController`, `OrderController`, `CreditLimitController`, `PaymentService::authorizeOrder` for recording payments); they were **not** changed and are a Checkpoint D/E review item, not part of BD-04. A role with no defined invoice scope (e.g. sales) stays denied even if an operator grants it `invoices:read`: this is a deliberate fail-closed choice and is recorded here for confirmation. |
| **BD-05** | **Direction:** keep rate limiting secure, make it configurable and risk-based; the proposed baselines are validation targets, **not approved production policy**. | Commit `66ea27d`: opt-in per-category limiters (`api-lookup`, `api-report`, `api-pos_checkout`, `api-payment_verify`, `api-payment_reverse`), default = no extra limit, general 60/min unchanged; CORS exposes `Retry-After`/`X-RateLimit-*`. The login throttle (`LimitLoginAttempts`, 3 counters) was reviewed and left unchanged. | `ApiRateLimitCategoriesTest` 7/7 (RED 6/8 before); related suites 82 passed; live check on `php -S`: per-user budgets independent on one IP, forged `X-Forwarded-For` ignored, 429 with `Retry-After`. | **PENDING owner approval** of any production value: general 120, lookup 180, report 30, POS checkout 30, payment verification 20, refund/reversal 10 per minute. Not applied: login values were not changed; product-search (non-POS) and the remaining `/admin/analytics/*` routes are not yet in a category; production edge/proxy topology unverified. |
| **BD-06** | **Direction:** record the P95 table as proposed engineering targets (not industry requirements); define reference environment, dataset, concurrency, warm-up and method; claim nothing without measurement. | `docs/testing/PERFORMANCE_BUDGET_PROPOSAL.md` (commit `9643595`). | Local OPcache before/after measurement recorded there (framework-boot endpoints only). | **No budget is verified.** No production-size dataset, no php-fpm concurrency run, no authenticated-endpoint P95 exists. |
| BD-01 / BD-02 / BD-03 | Unchanged by this execution. | none | none | Still PENDING business approval (discount, non-cash reconciliation, walk-in PII retention). |

### Raised by Checkpoint D (added 2026-12-04; NOT approved - engineering did not decide either)

| ID | Decision needed | Owner | Why it is needed | Engineering default until decided |
|---|---|---|---|---|
| BD-07 (D-RBAC-02) | Should `platform_owner` hold the same **write** authority as admin on order approval, delivery status changes, territory CRUD, pipeline manual trigger, credit-limit setting, outlet CRUD, sales-visit creation for others, operational readiness, WhatsApp admin actions and finance-role management? Or a subset, and which? | Platform owner / security | AGENTS.md section 5 calls the owner a superset of admin, but these write paths use `role === admin`. Today the owner can cancel orders and assign deliveries yet cannot approve an order. Several touch financial or master-data state, so the answer must be explicit, per action. | No change. Read paths were aligned (commit `e637786`, D-RBAC-01); write paths stay admin-only. |
| BD-08 (D-INV-01) | When cancelling a B2B order (New, or an unpaid/partially-paid invoice with no payment rows), should the stock deducted at order creation be restored? If yes: at which statuses, with which ledger movement type, whether partially delivered quantities are excluded, and whether reservation replaces deduction-at-creation. | Operations + finance owner | Cancelled orders currently keep their stock deducted, so `stock_quantity` understates availability until a manual adjustment. SYSTEM_DESIGN says restoration timing is not an approved policy. | No change; cancellation leaves stock as is, and the gap is documented. |

### Status of BD-07 / BD-08 after the 2026-12-04 execution (owner decisions received)

| ID | Decision (owner, 2026-12-04) | Implementation | Verification | Remaining scope / limits |
|---|---|---|---|---|
| **BD-07** | **APPROVED WITH RESTRICTIONS:** granular, permission-based authorization for `platform_owner`; no unrestricted bypass; owner and admin are not interchangeable; backend-enforced; separation of duties, state-transition validation and data scoping preserved; no privilege escalation. | Commit `efd451a`: `FinanceAuthorizationService::canManage($user, $menuKey)` (admin unchanged; owner only with `edit` on the governing menu in the live matrix). Applied to order approve/cancel, delivery assign/status, territory CRUD, pipeline trigger, credit-limit set (audit now carries the previous value), outlet CRUD, finance-role assign/remove. New guard: the finance-role endpoint can no longer demote an admin or platform owner. Full matrix: `14_AUTHORIZATION_MATRIX.md`. | `PlatformOwnerWriteAuthorizationTest` 19/19 (RED 6 before), `AdminGovernanceAuthorizationTest` 9/9, read parity 5/5; PostgreSQL parity 1055 passed; full E2E 43/43. | **Not granted (kept denied):** recording a payment, proof/location capture, WhatsApp messaging, sales visits for others, AI admin scope. They need an explicit owner decision to be opened. Correction of an earlier note: before BD-07 the owner could **not** cancel orders (`CancelOrderRequest` required `admin`) and could reassign but not create deliveries. |
| **BD-08** | **APPROVED:** state-based B2B inventory compensation on valid cancellation, driven by the actual ledger history. | Commit `f5277e0`: `StockLedgerService::compensateOrderDeductions`; additive migration `stock_movements.reverses_movement_id` (nullable, FK, unique); `InvoiceService::cancelOrder` does status, invoice, delivery closure and compensation in one transaction. Rules in `SYSTEM_DESIGN.md` (order lifecycle). | `B2bOrderCancellationInventoryTest` 13/13 (RED 10 before); PostgreSQL races: two simultaneous cancels restore once, cancel racing stock-in loses nothing (`B2bOrderCancellationConcurrencyTest` 2/2). | Reservation-vs-deduction timing beyond "deduct at creation", damaged/non-saleable returns and a B2B return workflow for dispatched goods are **not defined and not implemented**: a started or delivered order is refused (409) until that workflow is approved. Pre-ledger orders (no deduction row) restore nothing. |
| BD-01 / BD-02 / BD-03 | Unchanged (BD-01 deferred; BD-02 pending final finance policy; BD-03 pending approved retention policy). | none | none | PENDING. |
| BD-05 / BD-06 | Unchanged (production rate-limit values and P95 budgets await measured workload validation). | opt-in categories only | see Checkpoint E | PENDING. |

### Decision candidates opened by Checkpoint E (2026-12-04) - **none approved; no approval is implied**

| ID | Decision needed from the owner | Why it cannot be decided by engineering | Recommendation | Status |
|---|---|---|---|---|
| **BD-09** | Backup policy: RPO, RTO, retention (7 daily / 4 weekly / 6 monthly proposed), off-host destination, encryption-key custody, whether WAL archiving (PITR) is required. | Cost, regulatory and retention consequences (interacts with BD-03 PII retention). | Adopt nightly encrypted off-host dumps plus a quarterly restore drill now; add WAL archiving only if an RPO below 24 h is required. See `docs/operations/BACKUP_DR_RUNBOOK.md`. | PENDING |
| **BD-10** | Upgrade `laravel/framework` 11.56.1 to a supported major (12.x/13.x) to clear 27 remaining advisories. | A compatibility and regression project with scheduling impact; not a patch. | Plan as its own checkpoint with the existing PostgreSQL parity and concurrency suites as the safety net. **Update 2026-12-04:** impact analysis and a scratch-clone trial (Laravel 12.75.0 resolves with the current constraints; `composer audit` clean; test evidence in `docs/security/SECURITY_ADVISORY_REMEDIATION.md`). No change was made to the repository's framework version; the decision (upgrade now, or accept the residual availability risk in writing) is the owner's. | PENDING |
| **BD-11** | Web CSP (report-only first, then enforce) and HSTS after TLS termination is confirmed; whether to move the JWT from browser storage to an httpOnly cookie. | Changes the browser contract and the CSRF model; HSTS is hard to undo. | Report-only CSP first; HSTS only after the final TLS topology is verified. | PENDING |
| **BD-12** | Make deployment depend on the CI quality gate (`deploy-vps.yml` currently has no gate; ADR-006 PROPOSED). | Changes the release process. | Require the `ci.yml` jobs before `deploy-vps.yml` runs, after the first successful CI run on GitHub. **Update 2026-12-04 (Checkpoint E.1):** repository-level controls are implemented locally and unpushed (manual `workflow_dispatch` deploy of a named SHA, CI-success preflight, environment approval hook, health-verified deploy with code rollback; `docs/operations/RELEASE_GOVERNANCE.md`). GitHub branch protection on `main` and reviewers on the `production` environment are NOT applied and NOT verified (read-only check: `main` unprotected, no rulesets, `production` environment without protection rules). Owner approval and application of those settings are still required. | PENDING |

## Candidates from the independent business-process review (2026-12-04) - PROPOSED, NOT APPROVED

Source: `independent-review/07_BUSINESS_DECISION_RECOMMENDATIONS.md` (full rationale, trade-offs and consequences). Each recommendation is a proposal for the business owner; none is a decision until the owner records one. Existing statuses (BD-01 deferred; BD-02/03/05/06 and BD-09..BD-12 pending) are unchanged.

| ID | Question for the owner | Proposed answer | Findings | Blocks UAT / production | Status |
|---|---|---|---|---|---|
| **BD-13** | Meaning of "inactive outlet" and outlet registration governance. | Inactive outlets cannot place new orders; history and open invoices stay visible and payable; registration approval is an owner choice. | A-08 (P1), A-09 | Guard: yes / R | PROPOSED |
| **BD-14** | Default credit, credit hold, payment-term audit. | New outlet gets no credit until set; approval shows exposure; hold when invoices are N days overdue. | A-13 (P1), A-14, A-10, A-19 | Display: no, default: yes if credit is in UAT / R | PROPOSED |
| **BD-15** | B2B fulfillment completion: failed delivery, pickup, returns, outlet self-cancel. | One more attempt or cancel with warehouse confirmation (reuses BD-08); pickup if it is a real process; returns deferred (BD-21). | C-01 (P1), C-02 (P1), C-13, C-15, C-09, C-07 | Yes for failed delivery / R | PROPOSED |
| **BD-16** | Sales/receivable recognition and payment-term basis. | Sales at approval (B2B) and checkout (POS); receivable = unpaid invoice balance; term starts at delivery. | K1, K3 | No / N, R if the dashboard drives decisions | PROPOSED |
| **BD-17** | Reservation versus deduction; expiry of unapproved orders. | Keep deduct-at-creation; add visibility and an aged-order alert. | C-03, C-12 | No / N | PROPOSED |
| **BD-18** | Manual stock adjustment controls and stocktake. | Reason codes, threshold approval, ledger-only changes, reconciliation report now, stocktake later. | C-10, C-11, A-03 | No / N | PROPOSED |
| **BD-19** | POS separation of duties (does not reopen D6/D7). | Cashier preset, supervisor approval for refunds/attestation above a threshold, daily report. | B-04 | No / N with written acceptance | PROPOSED |
| **BD-20** | POS invoices on the B2B invoice surface. | B2B invoice list and metrics show B2B only. | K2 (B-01, B-02, A-17) | No / N | PROPOSED |
| **BD-21** | Accounts-receivable adjustments and reconciliation. | Defer until finance defines credit note, write-off, overpayment, advance payment and close procedure. | B-12, B-08, C-13 | No / N | PROPOSED (deferral) |
| **BD-22** | Sales-to-territory model and visits. | One territory per rep; visits must reference an outlet; completion via check-out. | R-SALES-01 (P1), R-SALES-03 (P1), R-SALES-04/05 | Yes if Sales is in UAT scope / R if Sales ships | PROPOSED |
| **BD-23** | Approval for SoD-critical RBAC cells; critical audit-write failure handling. | Owner-only or owner-approved changes to verification/refund/matrix permissions; monitor `audit_log_write_failed`. | R-RBAC-02, R-AUD-02 | No / N | PROPOSED |
| **BD-24** | Naming and purpose (channel vs marketplace, Worktree, Operasi Lapangan, company identity, suppliers). | Labels and small frontend changes; no new menu, no regrouping. | A-01, A-07, R-WT-01, R-FO-01, R-SET-02 | No / N | PROPOSED |

## Related records (2026-12-04)

- Approved technical direction (not a business decision card): PostgreSQL is the supported staging/production database; SQLite is for development and automated tests only; PostgreSQL is authoritative for concurrency verification (`docs/architecture/DATABASE_RUNTIME_POLICY.md`, ADR-007).
- Business decision workshop package in Bahasa Indonesia (decision cards for every unresolved decision, none approved): `independent-review/BUSINESS_DECISION_WORKSHOP.md`. Statuses in this register change only when the authorized owner approves.
- Disposition of the six P1 review findings: `independent-review/P1_FINDINGS_DISPOSITION.md`.
