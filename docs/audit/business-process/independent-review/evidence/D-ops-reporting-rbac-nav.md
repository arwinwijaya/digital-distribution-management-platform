# Review D: Operations, Reporting, RBAC/Audit, Navigation (read-only, source-validated)

Method: graphify orientation, then direct reads of `apps/api/routes/api.php`, controllers/services, `RbacMatrixSeeder`, `navigation.ts`, web pages, `src/dummy/*`, and `docs/audit/business-process/{12,13,14}` + `06`. Nothing was executed (no tests/artisan/npm). Runtime-dependent claims are marked NOT VERIFIED. Finding IDs use prefix `R-`. All proposals are labelled PROPOSED; no approved decision (POS D1-D8, BD-07, BD-08, navigation baseline) is overridden.

## 0. Executive summary

- Navigation baseline (6 groups, 15 items) is coherent and matches `SYSTEM_DESIGN.md` 6.1. Recommendation: KEEP structure. Measurable defects are inside menus, not in the grouping.
- Sales (OPERASIONAL) is a three-part module (visit planner, territory-bound order entry, own performance) whose operating chain is broken at its start: no code path assigns a sales user to a territory, and no UI exists for sales targets or territory CRUD (R-SALES-01/02). GPS check-in cannot work for visits created through the UI (R-SALES-03).
- Worktree is a static six-box process diagram with no data, no API, no KPIs (R-WT-01). Operasi Lapangan is a single-delivery live map restricted to admin/owner (R-FO-01). Neither overlaps Sales functionally; Operasi Lapangan overlaps Pengiriman.
- Dashboard KPIs are internally consistent for D8 (refunded POS removed from sales and payments in the original period) but "Total penjualan" mixes POS+B2B, includes unapproved `New` B2B orders, and has no POS/B2B/channel split; sales/driver/supplier roles see a Dasbor menu whose API returns 403 (R-DASH-01..04).
- RBAC is the strongest area (middleware matrix, `canManage` per BD-07, audited cell changes, stale-JWT rejection, fail-closed retry on `/auth/me`). Gaps: menu visibility not aligned with backend for several roles (R-RBAC-01), admin can rewrite the matrix with no second approver (R-RBAC-02), audit coverage misses sales/targets/finance-role/invoice-template (R-AUD-01).
- Dummy Mode is a real isolated context: central `fetch` guard returns local 503 for any API URL; per-module coverage registry (`dummy/coverage.ts`) classifies every menu. Residual: guard only wraps `fetch`; visibility of the mode is a small Topbar toggle (R-DUM-01).

---

## 1. Sales operations, Worktree, Operasi Lapangan

### 1.1 Sales (menu `sales`, route `/sales`)

(a) AS-IS
- Three sub-capabilities under one menu:
  1. Visit planner: `GET/POST /sales/visits`, `GET/PATCH /sales/visits/{id}`, `POST /sales/visits/{id}/check-in|check-out` (`SalesController`, routes api.php:201-207). Sales see only own visits (`SalesController::index` line 32-34); admin/owner see all; `store` is admin or sales only (`StoreSalesVisitRequest::authorize`).
  2. Territory-bound order entry: `GET /sales/outlets`, `POST /sales/orders` (`SalesOutletController`, `SalesOrderController::store` lines 33-45): requires `users.territory_id` non-null and equal to the outlet's territory; delegates to `OrderCreationService::create` (no parallel path), idempotent via `idempotency_key`.
  3. Performance and targets: `GET /sales/my-performance`, `GET /admin/sales/performance`, `/admin/sales-targets` CRUD (`SalesPerformanceController`, `SalesTargetController`). Achievement = SUM(`orders.total_amount`) where `sales_user_id` = rep, status in Confirmed/Delivered/Paid/Partially Paid, by `created_at` month (`SalesPerformanceService::calculatePerformance` lines 16-57).
- Territory master: `TerritoryController` (index/store/update/assign outlet) behind `analytics:read` + `canManage('analytics')`; audited (`territory.created/updated/outlet_assigned`). `assign` moves an OUTLET to a territory only.
- "Assignments": sales-to-territory assignment is `users.territory_id` (migration 2026_09_16_000002). I searched `apps/api/app`, `database`, `routes`: no controller, request, command or seeder sets it. Only `DriverProfile.service_territory_id` and `outlets.territory_id` are settable.
- Pipelines: no pipeline/opportunity entity exists (NOT FOUND). "Attribution" exists only as `orders.sales_user_id` (set by `SalesOrderController`) and `commission_percentage` on the order.

(b) Controls (what works): territory binding is server-side (403 for null/mismatched territory); technical POS outlet rejected by `NonTechnicalOutlet`; visit access scoped by owner; targets and performance restricted to admin/owner with matrix gate `admin_sales_performance`; order creation reuses the transactional service (idempotent).

(c) Exceptions
- Expired auth: `reject.stale_jwt` (api.php:72) rejects tokens whose `jwt_version` mismatches; 401 clears role/RBAC in `createRoleSynchronizer`.
- Dummy Mode: `/sales` is `derived` (visit scheduling and check-in simulated; `dummy/coverage.ts`); real writes blocked by the network guard.
- Unauthorized: non-sales on `/sales/outlets` or `/sales/my-performance` get 403.

(d) Findings
- **R-SALES-01 (P1, decision-free fix possible)**: the territory-bound order workflow is unreachable through the product. Expected: admin can assign a sales rep to a territory (the page text says "Hubungi administrator untuk menetapkan wilayah kerja", `web/src/app/sales/orders/page.tsx:160-162`). Actual: no code sets `users.territory_id`; Territory CRUD has no web page (no caller of `/admin/territories` in `apps/web/src` outside tests). Root cause: assignment feature never built; only outlet-to-territory exists. Impact: sales order collection (F5) works only if DB is edited by hand; 403 for every rep otherwise. Remediation: PROPOSED sales-territory assignment endpoint under `canManage('analytics')` with audit event, plus a territory/assignment screen reachable from Settings hub. Decision needed: may one rep cover multiple territories? (currently single FK). Acceptance: admin assigns rep; rep lists only that territory's outlets; audit row records previous and new territory; owner without `edit` on governing key is refused (BD-07).
- **R-SALES-02 (P2)**: sales targets have no UI. `/admin/sales-targets` CRUD exists (`SalesTargetController`) but `apps/web/src` has no caller (admin/sales-performance page reads performance only; its `api.ts` shows target only as a displayed field). Target create/update/delete is also not audited (no `AuditLogService` call in `SalesTargetController`). Impact: achievement % is permanently 0.00 (`percentage` 0 when target is null/0) unless targets are inserted via API. Remediation: PROPOSED target-setting form + audit events `sales_target.created/updated/deleted` with previous amount. Acceptance: a set target appears in `/admin/sales/performance` percentage; every change has an actor and previous value in Audit Log.
- **R-SALES-03 (P1)**: GPS check-in cannot succeed for UI-created visits. Expected: a planned visit is tied to an outlet and checked in within `orders.visit_radius_m`. Actual: the UI posts only `{target (free text), visit_date}` (`web/src/app/sales/page.tsx:16-19,123`); `outlet_id` is optional (`StoreSalesVisitRequest` rules), and `SalesController::withOutletRadius` returns false when the visit has no outlet or the outlet has no coordinates (lines 198-203), so check-in returns 422. Impact: the visit-evidence control is dead for the default path; visits stay free-text and cannot be joined to outlet reporting. Remediation: select an outlet (territory-scoped list from `/sales/outlets`) when scheduling; require coordinates or a documented override. Decision: should a visit without outlet be allowed at all? Acceptance: UI-created visit has `outlet_id`; check-in outside radius returns 422; inside succeeds.
- **R-SALES-04 (P2)**: a visit can be marked `completed` or edited retroactively without check-in/out (`SalesController::update` lines 110-117) and no visit event is audited. Visit data does not feed performance (achievement is revenue only), so visits are unmeasured activity. Remediation PROPOSED: `completed` only via check-out unless admin; audit visit status changes; add visit counts to the performance view.
- **R-SALES-05 (P3)**: inconsistent scope: orders are territory-bound; visits are not (a rep can schedule a visit at any non-technical outlet). Decision needed: should visits follow the same territory rule?
- **R-SALES-06 (P2)**: revenue definition differs across surfaces. Sales achievement excludes `New` (confirmed-or-later only); the Dasbor `sales_total` includes `New` (`AnalyticsService::orderQuery` excludes only Cancelled/Canceled/Rejected/Invalid). Same rep order can be in one number and not the other. See D-REC decision R-DEC-1.

(e) Label: **FIX** (territory assignment, target UI, visit outlet selection); **IMPROVE** (visit-to-performance linkage).

(f) Maturity: **2** (backend primitives exist and are tested; end-to-end workflow not operable from UI).

### 1.2 Worktree (menu `worktree`, route `/worktree`)

(a) AS-IS: `WorktreePage` renders `WorktreeFlow` (`apps/web/src/components/WorktreeFlow.tsx`), a hardcoded array of six stages (Pemesanan, Persetujuan, Penugasan, Pengiriman, Pembayaran, Selesai) with deep links to /orders, /admin/orders, /delivery, /payments, plus terminals Dibatalkan/Gagal. No backend endpoint, no data query, no counts. The only API call is `/auth/me` to highlight stages by role. RBAC key `worktree` is `read` for all seven roles (seeder lines 67-70). Dummy coverage: `read-only` ("Derived from the seeded territories and outlets", which is inaccurate: the component reads neither).
(b) Controls: stage deep links are filtered by `accessRoles` (UI hint only; the destination pages enforce real RBAC).
(c) Exceptions: expired token shows the static diagram until a destination page 401s (page checks only `getStoredToken()`); Dummy Mode: unchanged (no API); RBAC retrieval failure: not relevant (role only used for highlight).
(d) Findings
- **R-WT-01 (P2, purpose gap)**: the ACTUAL purpose is an in-app process guide for the B2B order lifecycle. It is not a workflow engine, work queue or monitoring board. Stage statuses shown (`Assigned`, `Completed`) are not statuses used by `AnalyticsService`/`SalesPerformanceService` (those use New, Confirmed, Delivered, Paid, Partially Paid, Cancelled): NOT VERIFIED against `Order` constants but no use found. It omits the invoice step, POS flow, and shows payment after delivery though payments can precede delivery. Impact: guide can mislead new staff; no operational value measured. Overlaps Pesanan, Pengiriman, Pembayaran (links only), and `SYSTEM_DESIGN`. Remediation options (decision needed R-DEC-2): (i) KEEP as onboarding guide and correct stage/status text; (ii) INTEGRATE as a live "order pipeline with counts per stage" (would give it a distinct purpose: queue of orders waiting approval, assignment, delivery, payment, using existing order/delivery/invoice data); (iii) fold into Dasbor and remove the menu (violates the approved 15-item baseline, so DEFER unless approved).
- Label: **SIMPLIFY (correct content) now; INTEGRATE (counts) only if approved**. Maturity: **1** as an operational capability, content-only.

### 1.3 Operasi Lapangan (menu `field_ops`, route `/admin/tracking`)

(a) AS-IS: page "Live Tracking": pick one `assigned`/`in_progress` delivery, poll `GET /admin/deliveries/{id}/track` every 15 s (`POLL_INTERVAL_MS`), show last ping on a map and last 20 pings. Backend `DeliveryController::track` (line 371) calls `assertAdminOrOwner` and returns last position and pings; `route` likewise. Data originates from driver pings `POST /deliveries/{id}/location` (gated `delivery:edit`, assigned driver or admin). Driver roster (`driver_roster`, `/admin/drivers`) is a Settings-hub tool, not under this menu. Sales visit check-in (GPS) lives under Sales, not here.
(b) Controls: admin/owner-only server check independent of the matrix (`field_ops` read is granted to sales/driver in seeder lines 98-101, but the controller refuses them).
(c) Exceptions: no pings gives an empty-state; Dummy Mode `read-only` (seeded data, writes refused); API error shown inline; unauthorized roles get 403.
(d) Findings
- **R-FO-01 (P2)**: purpose is narrower than the label. "Operasi Lapangan" suggests field operations (sales visits, drivers, deliveries) but is a one-delivery tracker; a dispatcher cannot see all active drivers at once (list needs picking one delivery). It overlaps Pengiriman (delivery list/status) and is adjacent to Sales visits (also field GPS). Also visible but unusable for sales and driver: seeded `field_ops:read` gives them the menu while `track` returns 403 (R-RBAC-01). Remediation PROPOSED: all-active-deliveries map; add active-visit layer from Sales check-ins; align matrix defaults. Measure: dispatcher open-to-locate time; number of 403s from field_ops for sales/driver.
- **R-FO-02 (P3)**: the separate menu "Operasi" (`operations` key, `/operations`, readiness and operational issues, `pre_pilot` gated) reuses the word "Operasi" and sits only in the Settings hub; label confusion with "Operasi Lapangan".
- Label: **IMPROVE**; Maturity: **2**.

### 1.4 Overlap map (Sales / Worktree / Operasi Lapangan / Outlet / Sales Channel)

| Pair | Overlap | Verdict |
|---|---|---|
| Sales vs Outlet | Sales reads outlets via `/sales/outlets` (territory-scoped); outlet master/credit/terms belong to Outlet/Customer (`outlets`, `AdminOutletController`) | No functional duplication; Sales consumes, Outlet owns |
| Sales vs Sales Channel | "Sales" (people/visits) vs "Sales Channel" (`sales_channels` master; `orders.sales_channel_id` via `SalesChannelResolver`) | Names collide; different concepts. Channel is not a sales-rep attribute |
| Sales vs Pesanan | Sales order creation uses the same `OrderCreationService`; list/approve stays in Pesanan/Approval | Intentional single path |
| Worktree vs Pesanan/Pengiriman/Pembayaran | Worktree only links to them | Navigation aid, no data |
| Operasi Lapangan vs Pengiriman | Both show deliveries; tracking is read-only map, Pengiriman owns lifecycle | Boundary clear; merge not justified |
| Operasi Lapangan vs Sales | Both GPS-based (driver pings vs visit check-in) | No shared view |

Recommendation: KEEP all three menus (baseline); fix content/boundaries as above.

---

## 2. Dashboard and reporting

### 2.1 KPI source authority (AS-IS)

| KPI | Surface | Authoritative source (code) | Notes |
|---|---|---|---|
| Total penjualan (sales_total) | Dasbor admin/owner, Analitik | `SUM(orders.total_amount)` via `AnalyticsService::orderQuery` (lines 384-391): all sources (POS+B2B), excludes Cancelled/Canceled/Rejected/Invalid and POS orders with a `pos_refund` | By `orders.created_at`; includes `New` B2B |
| Total pesanan | same | `COUNT(*)` of same query | |
| Pembayaran selesai (payments_total) | same | `netCollections` = verified/reversed payments by `COALESCE(verified_at, created_at)` minus `payment_reversals` in their own period (lines 408-435); refunded POS excluded | Includes POS payments; the Pembayaran page excludes POS (`PaymentController` lines 81-83) |
| Piutang (outstanding_total) | Dasbor | orders created in window, status New/Confirmed/Delivered/Partially Paid, `total - paid_amount` (`outstandingOrderQuery`) | Windowed by creation date |
| Piutang point-in-time | Needs attention | all open orders regardless of date (`pointInTimeOutstandingByOutlet`) | Different definition from the card |
| Saldo piutang, overdue rate, collection time, status count, reminders | Dasbor finance | `InvoiceMetricsService` over `invoices` (no POS/B2B filter) | Invoice-based, not order-based |
| Outlet performance (top 10) | Dasbor | orders joined to outlets, `is_pos_seller=false` | Sum of ranked rows does not equal total (POS excluded from ranking only) |
| Sales performance | Sales menu, admin view | `SalesPerformanceService` (Confirmed/Delivered/Paid/Partially Paid; month of `created_at`) | Excludes `New` |
| Inventory | Persediaan | `products.stock_quantity` (balance of record) + append-only `stock_movements` | Not on Dasbor |
| Delivery | Pengiriman | `deliveries`; no KPI on Dasbor | |
| Sales channel performance | none | `orders.sales_channel_id` exists but no report aggregates it | Missing metric |
| Revenue by source (POS vs B2B) | none | `orders.source` exists | Missing metric |

### 2.2 Controls and correct behaviors (preserve)

- D8: refunded POS sale removed from original period in both sales and payments (`orderQuery` `whereDoesntHave('posRefund')`, `paymentQuery` `whereNotExists pos_refunds`); never negative later. Tests cited in `06`: `FinancialReportingDatesTest`. Confirmed in source.
- B2B payment reversal posts in its own period (`reversalQuery`), original collection stays in its period.
- Pending/rejected payments are never collections; money in cents (`decimalToCents`) to avoid float error; date range capped at 366 days (`MAX_DATE_RANGE_DAYS`); throttle `api-report`.
- POS paid orders are not receivables (status `Paid` not in `OUTSTANDING_ORDER_STATUSES`).
- Technical POS seller outlet excluded from ranking and active-outlet count (`nonTechnical()`).

### 2.3 Exceptions

- Expired auth on `/analytics/dashboard`: 401 via `auth:api`/`reject.stale_jwt`; frontend surfaces `data.error`.
- Temporary RBAC retrieval failure: frontend store distinguishes `error` from "no access" (`useRbacStore`, `role-sync.ts`: 4 bounded attempts, backoff, never wipes a ready map). Backend `Rbac` middleware has no try/catch around its `RoleMenuAccess` query (Rbac.php lines 54-57); a DB outage returns the framework error (likely 500), which the client treats as retryable. NOT VERIFIED at runtime.
- Dummy Mode: Dasbor is `derived` (aggregates rebuilt from simulated rows, `dummy/aggregates.ts`); no request reaches `/analytics/dashboard`.
- Unauthorized: `AnalyticsController::dashboard` requires `isAdminOrOwner` (line 19) in addition to `rbac:analytics:read`.

### 2.4 Findings

- **R-DASH-01 (P2)**: Dasbor is visible to roles it cannot serve. Seeder gives `dashboard: edit` to outlet, supplier, sales, driver, finance-read (lines 31-34). Page logic has branches only for `finance` and `outlet`; every other role falls to the admin loader (`dashboard/api.ts` line 194-199) calling `/analytics/dashboard`, which returns 403 for sales/driver/supplier (`isAdminOrOwner`, `rbac analytics` is none). Expected: a role-appropriate home or a hidden menu. Impact: first screen of sales and driver users is an error. Remediation: PROPOSED role-specific home (sales: own performance and today's visits; driver: assigned deliveries) or hide the item for roles without a dashboard. Decision: which landing content per role. Acceptance: no 403 on first load for any seeded role. NOT VERIFIED in browser.
- **R-DASH-02 (P2)**: "Total penjualan" blends sources and statuses. It includes POS and B2B, includes B2B `New` (not yet approved, no credit/stock decision) and is labelled sales; payments card counts POS cash too while the Pembayaran menu excludes POS. No double counting of the same sale (order is counted once, payment is a separate measure), but a reader cannot reconcile card totals to menu pages. Remediation PROPOSED: show POS and B2B subtotals and a "belum disetujui" (New) split; keep the total. Decision R-DEC-1 (revenue recognition).
- **R-DASH-03 (P2)**: two receivable definitions. Executive Piutang = orders created in the window with open balance; finance "Saldo piutang" = current invoice `balance_amount` for ACTIVE statuses regardless of date; needs-attention outstanding = point-in-time orders. Three numbers for "piutang". Remediation: one labelled definition per card (as-of date) and aging buckets (not present). Acceptance: the same as-of date gives equal order-based and invoice-based totals, or the difference is explained on screen.
- **R-DASH-04 (P3)**: finance card "Status pembayaran" displays `statusTotal` (sum of all invoice status counts, `dashboard/page.tsx` line 195/204), i.e. total invoices, not a payment-status breakdown; invoice metrics also include POS invoices and refunded POS invoices (refund does not touch the invoice, `PosRefundService` header comment lines 19-20), inflating "issued"/"paid". D8 is satisfied for sales/payments but not for invoice counts. NOT VERIFIED whether POS invoices appear in `invoices` list for finance by design.
- **R-DASH-05 (P3)**: missing metrics: sales by channel (channel master exists but unreported); POS vs B2B revenue; inventory value, low stock and stock-vs-ledger variance; delivery on-time/failed rate; receivable aging; visit counts per rep. Candidate KPI definitions are in the menu table (section 5).
- **R-INV-01 (P2, partly decision)**: inventory report vs ledger reconciliation is not computed. `InventoryController::balances` returns `products.stock_quantity` only; the ledger records `balance_after` per movement but no endpoint compares SUM(ledger) to the balance, and `StockLedgerService` states opening stock is never invented (so legacy balances legitimately have no ledger history). Impact: drift between balance and ledger cannot be detected from the product. Remediation PROPOSED: reconciliation report per product (opening snapshot + ledger sum vs balance); decision on opening-balance policy. BD-08 compensation already restores B2B cancel stock (approved; do not change).
- **R-DASH-06 (P3)**: window and timezone consistency. Dasbor uses app timezone `now()`; Finance metrics hard-codes `Asia/Jakarta`; "Total pesanan" counts orders created in the window while payments count by verification date, so same-period totals can include sales whose cash lands later (expected, but not explained in the UI).
- Payment verification vs revenue recognition (summary): sales are recognized at order creation (even before approval); cash is recognized at verification (`verified_at`); reversals at reversal date; POS at checkout. No policy states which is "revenue". Decision R-DEC-1.

Labels: Dasbor **IMPROVE**; Analitik/Insight **KEEP**; Finance metrics **FIX** (card label, POS scope) ; Inventory report **IMPROVE**. Maturity (Reporting): **3** (accurate arithmetic and D8 evidence; consolidated definitions and breakdowns missing).

---

## 3. Settings, RBAC and Audit Log

### 3.1 Settings (menu `settings`, `/settings`)

(a) AS-IS: two things: (i) a hub of 11 admin/analytics links (`SETTINGS_HUB_LINKS` in navigation.ts lines 40-52) each filtered by its own RBAC key; (ii) persisted settings: `SettingsService::DEFAULTS` = company name/address/phone, receipt footer, receipt paper, POS delivery fee mode/amount (7 whitelisted keys) plus payment-method master (`/admin/settings`, `/admin/payment-methods`, key `kasir_settings`; admin and owner `edit`). Updates audited with previous values (`SettingsController::update` -> `settings.updated`). `pos_delivery_fee_mode = unconfigured` refuses POS delivery (no silent free delivery).
(b) Controls: whitelist keys, FormRequest validation, matrix gate per read/write, audit with previous value.
(c) Exceptions: Dummy Mode `simulated` (settings drive the POS simulation); unauthorized roles get 403 from `rbac:kasir_settings:*`.
(d) Findings
- **R-SET-01 (P3)**: Pengaturan nav item is visible if ANY of 12 keys is not none (navigation.ts line 54, 90) but settings data requires `kasir_settings`. A role with only, say, `analytics` sees the page shell and hub links but a failing settings panel. Remediation: show panels per key (as hub does) and hide the settings panel without `kasir_settings`. NOT VERIFIED in browser.
- **R-SET-02 (P3)**: company identity is stored twice: `app_settings.company_name/address/phone` (receipts) and `InvoiceTemplate.company_name` (invoices, `invoice_template` key, admin edit, finance read). Two owners can diverge. Decision R-DEC-3: single source of company identity.
- **R-SET-03 (P3)**: `/supply-chain` and `/ai-actions` exist as pages/APIs but have no sidebar or hub link (SYSTEM_DESIGN 6.1 says dropped); reachable only by URL. Hidden surface, still permission-gated.
Label: **KEEP** (hub model), **SIMPLIFY** (identity duplication).

### 3.2 RBAC model

(a) AS-IS
- Model: `role_menu_access(role, menu_key, level none|read|edit)`; catalog of 32 menu keys (`MenuDefinition::CATALOG`, sort up to 32; several code comments still say 24); seven roles (`RbacMatrixService::ROLES`). Missing row = none. Route gate `rbac:<key>:<level>` (`Rbac` middleware) queries the matrix on every request, so revocation is immediate.
- BD-07 (approved): `FinanceAuthorizationService::canManage($user, $menuKey)`: admin allowed; platform_owner only with current `edit` on the governing key; others denied (lines 70-85). Applied to approve/cancel orders, delivery, territory, pipeline, credit limit, outlet CRUD, finance role. Sales targets use route `admin_sales_performance:edit` + `assertAdminOrOwner` (matrix still decides for the owner via middleware).
- Data scoping: outlet own-outlet scope; finance global invoice scope (read only; no verify/reverse); sales own visits; driver own deliveries; sales territory binding.
- Approval authority and segregation: payment verify/reverse have their own keys (`payments_verify`, `payments_reverse`, default admin/owner only) plus maker-checker in `PaymentService`; finance defaults to read-only on invoices/orders and edit on payments recording; refunds `kasir_refund`; role assignment platform_owner-only (`UserRoleController`); finance-role assignment refuses admin/owner targets.
- RBAC matrix edits: `RbacMatrixController` authorizes at controller level (`assertAdminOrOwner`, decision K-A) rather than via the matrix. Rules: admin cannot edit the platform_owner row; actor cannot remove own `rbac_matrix` access; atomic transaction; one `rbac.cell_changed` audit per changed cell with previous/new level (`RbacMatrixService::applyCells`).
- Frontend visibility: sidebar from `visibleNavigation(access, role)`; unavailable items only for admin/owner. Frontend visibility is a convenience; the backend `Rbac` middleware and controller checks are the enforcement.

(b) Controls verified in source: fail-closed on unknown level (Rbac.php lines 45-52); fresh DB read per request; stale JWT rejection; frontend never treats a network/5xx error as "no access" (`RbacStatus` `error` vs `ready`).

(c) Exceptions
- Expired auth: 401; `createRoleSynchronizer` clears role and permissions (`unauthenticated`).
- Temporary RBAC retrieval failure (`/auth/me` 429/5xx/network): bounded retries (`MAX_ME_ATTEMPTS = 4`), status `error`, previous ready map retained for the same session.
- Business transaction in Dummy Mode: central guard (below).
- Unauthorized access: 403 with `Forbidden: requires <level> on <key>` message (reveals matrix key names; acceptable, P3 at most).

(d) Findings
- **R-RBAC-01 (P3)**: nav-versus-API mismatch for default roles. `sales:read` is granted to outlet and finance (seeder lines 59-62) yet `SalesController::index` allows only admin/owner/sales (line 27) and `/sales/outlets` only sales; `field_ops:read` to sales/driver yet tracking is admin/owner only; `worktree:read` to everyone (harmless). Result: menus that open to a 403. Remediation: align seeded defaults or controller rules (decision-free for the cosmetic part). Acceptance: no visible nav item returns 403 for a seeded role with default matrix.
- **R-RBAC-02 (P2, decision)**: the matrix is changeable by admin with no second approver. An admin can grant any non-owner role (including itself) `payments_verify`/`payments_reverse`/`kasir_refund`, which are the segregation-of-duties anchors. Audited, and owner row protected, but no maker-checker, no alert, no "who can verify" report. Decision R-DEC-4: should changes to the SoD-critical keys (`payments_verify`, `payments_reverse`, `kasir_refund`, `kasir_verify`, `rbac_matrix`) need owner approval or be owner-only? Acceptance (if approved): admin attempt on those cells returns 403 or creates a pending request; every attempt audited.
- **R-RBAC-03 (P3)**: menu labels in the RBAC catalog and the approved navigation diverge ("Marketplace" vs "Sales Channel", "Outlet" vs "Outlet / Customer", "Harga Produk" for the Persediaan key `admin_products`). Operators editing the matrix see names that do not match the sidebar. Remediation: update catalog labels/groups (data change, no navigation change). Note `Persediaan`, `Sales Channel` admin CRUD and product prices all share `admin_products`: you cannot grant inventory without product-price edit (coupling, decision R-DEC-5).
- **R-RBAC-04 (P3)**: several mutations are gated at `read` plus a controller check (territories `analytics:read`, pipeline `data_intelligence:read`, finance-role/role assignment `admin_users:read`, K-B/K-C notes in api.php). Enforcement is correct (documented in `14`), but the matrix cell `edit` does not mean what an operator expects for these keys. Label: documented design; IMPROVE clarity only.
Label: **KEEP** model; **IMPROVE** alignment. Maturity (RBAC): **4**.

### 3.3 Audit Log (menu `audit_logs`, `/audit-logs`)

(a) AS-IS: `AuditLogService::record` appends (action, entity, actor, result, scalar summary, sanitized: keys matching pass/token/secret/authorization/api key dropped, values capped at 255 chars) in a nested transaction and swallows failures (logs `audit_log_write_failed`). Immutability: DB triggers block UPDATE/DELETE (`2026_12_05_000002_protect_audit_logs_from_update_and_delete.php`, PostgreSQL and SQLite). Read: `GET /admin/audit-logs` gated `rbac_matrix:read` (admin and owner read), filters action/entity/entity_id/user_id, page size max 100. UI filters only by free-text action and entity (`audit-logs/page.tsx` lines 51-52).
Covered events (from `record(` calls): auth.login/failed/throttled, user.role_assigned, rbac.cell_changed, settings/payment_method, product/price, sales_channel, stock, outlet, credit_limit, territory.*, promotion.*, driver_roster.*, order.approved/cancelled/channel_*, invoice.created, payment.recorded/verified/rejected/reversed/*_denied, delivery.*, pos.checkout/refund/delivery_*/noncash_*; plus separate stores: `role_assignment_audits`, recommendation-action audit, replenishment audit.
(b) Controls: append-only at DB level; actor from auth, not request; secret key filter; previous values for settings, credit limit, RBAC.
(c) Exceptions: audit write failure never blocks the business write (design; failures only in application log); Dummy Mode shows simulated events only ("never real events", coverage entry) and the RBAC matrix edit in Dummy Mode emits no simulated audit event (coverage note).
(d) Findings
- **R-AUD-01 (P2)**: coverage gaps for sensitive operations. No central audit event for: sales visit create/update/check-in/out (`SalesController`), sales target create/update/delete (`SalesTargetController`), finance-role assign/remove (written only to `role_assignment_audits`, not visible in Audit Log), invoice template update, promotion broadcast, data-pipeline manual trigger, outlet payment-terms update, order creation (B2B/sales), WhatsApp operations. Evidence: no `AuditLogService` use in those files (grep). Remediation: add events (PROPOSED names above) and surface `role_assignment_audits` in the same view. Acceptance: each listed operation produces exactly one event with actor and previous value where applicable.
- **R-AUD-02 (P3)**: audit write failure is silent to the user and the business transaction. For financial events (payment verify/reverse, refund) a missing audit row is an undetected control failure. Decision R-DEC-6: fail the transaction for a defined critical set, or add monitoring on `audit_log_write_failed`. Triggers do not stop TRUNCATE or superuser edits (NOT VERIFIED beyond the migration text); no hash chain.
- **R-AUD-03 (P3)**: audit access is coupled to `rbac_matrix` (no `audit_logs` key), so an auditor role cannot be granted log read without a key whose name implies RBAC admin; the UI lacks date-range, actor filter and export. Decision/impl: dedicated key and date/actor filters.
Label: **KEEP** (immutability), **IMPROVE** (coverage, filters). Maturity (Audit): **3**.

### 3.4 Dummy Mode as a separate simulated context

- AS-IS: `useDummyStore` persists only the flag (`dummy:isDummy`), entities are in memory; `installDummyNetworkGuard` wraps `fetch` once and, while ON, returns a local 503 (`DUMMY_NETWORK_BLOCKED_MESSAGE`) for any URL starting with `API_URL` and records it (`network-guard.ts` lines 30-45). Every menu and hub tool is classified `simulated | derived | read-only | blocked` in `dummy/coverage.ts` (test fails if a module is missing). Role in Dummy Mode comes from `localStorage('ddp_role')`, matrix from `dummy/rbac.ts` (parity-tested with the seeder). Write guard for unsimulated mutations: `assertRealWriteAllowed` throws `DUMMY_WRITE_BLOCKED_MESSAGE`. Toggle is shown for any logged-in user in the Topbar.
- Exception behavior: a business transaction attempted in Dummy Mode is either simulated locally with the live rules (POS, payments, orders, inventory, delivery, settings) or refused locally; nothing reaches the live API; real data and real RBAC are untouched.
- **R-DUM-01 (P3)**: the guard covers `fetch` only; there is no `XMLHttpRequest`/`sendBeacon`/`EventSource` use in `apps/web/src` (grep), so today the gap is theoretical; `window.location.href` navigation is used only for logout. Risk: a future library using XHR bypasses the guard. Also the only Dummy indicator is a small amber toggle; there is no persistent banner on transaction pages (banner text exists only in Settings panels and some tests). A user could mistake simulated POS receipts for real. Remediation: PROPOSED persistent "MODE SIMULASI" strip on all pages while ON; add a unit assertion that no code path uses non-`fetch` network APIs. Label: **IMPROVE**.
- **R-DUM-02 (P3)**: `worktree`/`field_ops` Dummy entries say "derived from seeded territories/outlets" but Worktree reads no data; documentation drift only.

---

## 4. Navigation (approved baseline preserved)

- Structure verified in `navigation.ts` lines 65-93: OVERVIEW 1, MASTER DATA 3, TRANSAKSI 4, DISTRIBUSI 2, OPERASIONAL 3, SYSTEM 2 = 15 items; matches `SYSTEM_DESIGN.md` 6.1; legacy `/marketplace` redirects. Verdict: **KEEP**. No regrouping is justified by measurable evidence.
- Daily-workflow support (per role, default matrix):
  - Cashier/admin: Kasir > Pesanan/Invoice/Pembayaran > Persediaan > Pengiriman: supported; POS history and refund are inside Kasir.
  - Finance: Dasbor (finance metrics), Invoice, Pembayaran: supported; also sees Sales (read key) and Kasir read.
  - Sales rep: Sales (visits, orders, performance) supported in design, but blocked by R-SALES-01/03; Dasbor broken (R-DASH-01).
  - Driver: Pengiriman works; Dasbor and Operasi Lapangan open to 403/err (R-DASH-01, R-RBAC-01).
  - Owner: admin tools via Pengaturan hub: 11 links in one page; no counts or work queues, e.g. "Approval Pesanan" (pending approvals) lives two clicks away in the hub although approving orders is a daily task.
- **R-NAV-01 (P3, measurable)**: daily admin tasks hidden behind the hub: Approval Pesanan (`/admin/orders`), Roster Driver, Performa sales. Proposed measurement before any change: clicks-to-task and usage frequency from access logs; if approval is a daily task, surface a pending-approval badge on Pesanan (INTEGRATE inside existing item, no new menu). DEFER structural change.
- Sales vs "Sales Channel" naming collision: label-only risk; keep, add helper text (PROPOSED).

---

## 5. The 15 menus

Roles use default matrix (seeder). "Req. key" = `navigation.ts` permission. KPI = candidate metrics (PROPOSED unless already implemented).

| # | Menu (route) | Business purpose | Primary users | Functional boundary | Inputs | Outputs | Upstream / Downstream | Data owner | Transactional responsibility | Req. key | Candidate KPIs | Overlaps | Label |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | Dasbor `/dashboard` | Role-appropriate summary of sales, collections, receivables | admin, owner, finance, outlet | Read-only reporting; no edits | orders, payments, invoices (`AnalyticsService`, `InvoiceMetricsService`) | KPI cards, trend, top outlets | Up: Kasir, Pesanan, Pembayaran, Invoice; Down: decisions only | Reporting (derived, owns nothing) | None | `dashboard` | sales by source, collected cash, receivable aging, outlet decline | Analitik hub page; Pembayaran totals | IMPROVE (R-DASH-01..04) |
| 2 | Produk `/products` | Catalogue and prices | outlet, supplier, sales (read); admin (edit via /admin/products) | Product master and price | SKU, price, barcode | Catalogue, price history | Down: Kasir, Pesanan, Persediaan | Master data | Product/price CRUD (audited) | `products` (CRUD `admin_products`) | active products, price changes | Persediaan shares `admin_products` | KEEP |
| 3 | Sales Channel `/sales-channels` | Sales source master and supplier/product marketplace view | admin; outlet, supplier read | Channel master; default channel per outlet | channel code/name | channel for each order | Up: Outlet default channel; Down: Kasir/Pesanan (`SalesChannelResolver`) | Master data | Channel CRUD (deactivate when used) | `marketplace` (CRUD `admin_products`) | revenue by channel, unattributed orders (`order.channel_unresolved`) | name collision with Sales | IMPROVE (add channel report, R-DASH-05) |
| 4 | Outlet / Customer `/outlets` (`/admin/outlets`) | Customer master, credit limit, payment terms, territory | admin, owner; sales/finance read | Customer record; not orders | outlet data, coordinates, territory | outlet record, credit and scoring | Down: Pesanan, Invoice, Sales, Pengiriman | Master data | Outlet CRUD, credit limit (audited) | `outlets` | active outlets, credit utilization, overdue per outlet | Sales (territory), Sales Channel (default channel) | KEEP |
| 5 | Kasir / POS `/pos` | Walk-in counter sale, refund | cashier (admin/owner), finance read | POS checkout, receipt, full refund (D1-D8) | barcode/SKU, tender, channel, delivery | order, payment, invoice, stock movement, receipt | Up: Produk, Persediaan, Pengaturan (fee, receipt); Down: Dasbor, Persediaan, Pengiriman (POS delivery) | POS orders (technical seller outlet) | Checkout/refund atomic (writes gated `POS_WRITES_ENABLED`) | `kasir` (+`kasir_refund`, `kasir_verify`) | POS revenue, refund rate, avg ticket, cash variance | Pesanan (same `orders` table, `source=pos`) | KEEP |
| 6 | Pesanan `/orders` | B2B order lifecycle | outlet, admin, sales, finance read | Create, approve (admin), cancel | cart, outlet, idempotency key | order, invoice, stock deduction | Up: Produk, Outlet, credit; Down: Pengiriman, Invoice, Pembayaran | B2B orders | Create/approve/cancel with BD-08 compensation | `orders` (approve `admin_orders`) | orders by status, approval lead time, cancel rate | Worktree (guide), Sales (order entry) | KEEP (add pending badge, R-NAV-01) |
| 7 | Invoice `/invoices` | Billing document and balance | finance, admin, outlet | Read, PDF, reminders; template via admin | order, payments | invoice, PDF, balance | Up: Pesanan/POS; Down: Pembayaran | Finance | Invoice creation tied to order | `invoices` | issued, overdue rate, DSO | Dasbor finance cards | KEEP |
| 8 | Pembayaran `/payments` | B2B payment record and verification | finance, admin, outlet | Record, verify, reject, reverse (maker-checker); POS excluded | amount, proof, reference | payment status, reversal | Up: Invoice/Pesanan; Down: Dasbor collections | Finance | Verification and reversal (own keys) | `payments` (+`payments_verify`/`_reverse`) | verified vs pending value, reversal rate, verification lead time | POS payments live in POS ledger | KEEP |
| 9 | Persediaan `/inventory` | Stock balance and ledger | admin, owner | Balances, manual in/out/adjust | stock movements | balance, ledger | Up: Produk; Down: Kasir, Pesanan, refunds | Operations | Stock write with idempotency, no negative | `admin_products` | stock value, low stock, ledger-vs-balance variance | Produk key coupling | IMPROVE (R-INV-01, R-RBAC-03) |
| 10 | Pengiriman `/delivery` | Delivery assignment and status | admin, driver, sales | Assign, status, return, proof | order, driver | delivery status, proof, pings | Up: Pesanan, POS delivery; Down: Invoice/payments (status), Operasi Lapangan | Operations | Status transitions validated (`Delivery::canTransition`) | `delivery` | on-time rate, failed rate, delivery lead time | Operasi Lapangan (map) | KEEP |
| 11 | Sales `/sales` | Rep field work: visits, territory orders, own performance | sales; admin view | Visits, orders, performance; targets via admin | visit, territory outlets, orders | visit log, orders, achievement % | Up: Outlet, Territory, Targets; Down: Pesanan, Dasbor | Sales operations | Visit state, order creation via service | `sales` (targets `admin_sales_performance`) | visits per day, hit rate, revenue vs target, conversion | Outlet, Worktree, Operasi Lapangan (GPS) | FIX (R-SALES-01..04) |
| 12 | Worktree `/worktree` | Process guide of order lifecycle | all roles | Static diagram, links only | none | role-highlighted stages | links to orders/delivery/payments | none | None | `worktree` | stage counts (only if INTEGRATED) | Pesanan, Pengiriman, Pembayaran | SIMPLIFY (R-WT-01) |
| 13 | Operasi Lapangan `/admin/tracking` | Live driver location per delivery | admin, owner (sales/driver menu visible but 403) | Read-only map | delivery pings | last position, history | Up: Pengiriman pings; Down: none | Operations | None | `field_ops` | active drivers, ping staleness, ETA | Pengiriman; Sales visits | IMPROVE (R-FO-01, R-RBAC-01) |
| 14 | Pengaturan `/settings` | Company, receipt, POS fee, payment methods; hub to admin tools | admin, owner | Whitelisted settings and links | 7 settings, payment methods | receipt header/footer, POS fee | Down: Kasir, Invoice identity (dup) | Platform admin | Settings update (audited w/ previous) | any hub key or `kasir_settings` | settings changes per period | Invoice template identity | KEEP / SIMPLIFY (R-SET-01..03) |
| 15 | Audit Log `/audit-logs` | Immutable record of sensitive actions | admin, owner | Read-only, filter | audit events | event list | Up: all audited modules | Governance | None (read-only) | `rbac_matrix` (read) | privileged changes per week, denied attempts | RBAC admin (key coupling) | IMPROVE (R-AUD-01..03) |

---

## 6. Correct behaviors that must stay unchanged

1. Navigation structure and labels; `navigation.test.ts` contract; `/marketplace` redirect.
2. D8 restatement in `orderQuery`/`paymentQuery`; cents arithmetic; reversal in own period; technical POS outlet exclusion from ranking.
3. BD-07 `canManage` semantics (owner needs `edit` on governing key); matrix read on every request; fail-closed unknown level; stale-JWT rejection.
4. Audit append-only DB triggers; secret-key sanitizer; previous-value capture for settings, credit limit, RBAC cells; owner row protection and own-access guard in `applyCells`.
5. Frontend RBAC retrieval semantics (`error` is not "no access"; bounded retry; previous ready map retained).
6. Territory binding on `/sales/orders` and single order creation path.
7. Dummy Mode central network guard and per-module coverage registry (test-enforced).
8. `pos_delivery_fee_mode = unconfigured` refusing delivery; BD-08 cancellation compensation.

## 7. Decision candidates (PROPOSED; none approved; do not clash with BD-xx)

- R-DEC-1: revenue and receivable recognition definitions for the Dasbor (include `New` B2B or not; POS/B2B split; one receivable definition). Owner: finance + business.
- R-DEC-2: purpose of Worktree (guide only, live pipeline, or retire later).
- R-DEC-3: single source for company identity (settings vs invoice template).
- R-DEC-4: approval authority for changing SoD-critical RBAC cells.
- R-DEC-5: split `admin_products` into product pricing, inventory and channel keys.
- R-DEC-6: critical audit events fail-closed or monitored.
- R-DEC-7: sales-to-territory model (single vs multiple territories; territory-bound visits).

## 8. Severity index

P1: R-SALES-01, R-SALES-03. P2: R-SALES-02, R-SALES-04, R-SALES-06, R-WT-01, R-FO-01, R-DASH-01, R-DASH-02, R-DASH-03, R-INV-01, R-RBAC-02, R-AUD-01. P3: R-SALES-05, R-FO-02, R-DASH-04, R-DASH-05, R-DASH-06, R-SET-01..03, R-RBAC-01, R-RBAC-03, R-RBAC-04, R-AUD-02, R-AUD-03, R-DUM-01, R-DUM-02, R-NAV-01. No P0.

## 9. Maturity summary

| Area | Level (1-5) | Evidence |
|---|---|---|
| Sales | 2 | Primitives and tests exist; assignment, targets UI and GPS-linked visits not operable |
| Worktree | 1 | Static content, no data (`WorktreeFlow.tsx`) |
| Operasi Lapangan | 2 | Working single-delivery tracker, admin only |
| Reporting | 3 | Correct arithmetic, D8, cents; definitions and breakdowns inconsistent |
| RBAC | 4 | Per-request matrix, BD-07, audited changes, fail-closed client; SoD approval and default alignment gaps |
| Audit | 3 | Immutable and broad, but fragmented stores and missing sensitive events |

## 10. Not verified (no execution allowed)

Browser rendering of each role's first screen; actual HTTP status on DB failure inside `Rbac` middleware; whether the `Order` model defines `Assigned`/`Completed`; whether POS invoices are intentionally in finance metrics; `paid_amount` semantics for pending payments in outstanding queries; production RBAC matrix contents (seeder defaults assumed; operators can edit).
