# Digital Distribution Management Platform — System Design

> **Authority:** layered architecture and business reference. Source behavior is **AS-IS**; future intent is **TO-BE/PROPOSED**. This document does not approve unconfirmed assumptions or claim release validation.

## Document control

| Field | Value |
|---|---|
| Status | AS-IS baseline with explicitly separated TO-BE; business decisions open |
| Source baseline | `649288a` (2026-11-29 checkout); verify source before relying on volatile details |
| Scope | Laravel API, Next.js web app, PostgreSQL/Redis, documented operations and POS direction |
| Source authority | Code/migrations for current behavior; user-approved spec decisions for target constraints |
| Confidence boundary | Source inspection only; no application tests or production checks run |

**Classification key:** **AS-IS** implemented/evidenced in the baseline; **TO-BE** desired but incomplete; **GAP** difference or risk; **PROPOSED** unapproved design option; **IMPLEMENTED** specific source evidence, not a release verdict; **BLOCKED** gated or not available; **DEPRECATED** obsolete guidance only.

## Navigation

- Focused backend routes: [API design](docs/architecture/API_DESIGN.md)
- Entities and relationships: [Data model](docs/architecture/DATA_MODEL.md)
- [Operations and deployment](docs/DEPLOY_VPS.md), [technical documentation](docs/dokumentasi-teknis.md), [pilot runbooks](docs/pilot/)
- [POS approved spec and assumptions](docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md), [POS execution handoff](docs/pocket/plans/2026-11-29-kasir-pos-module/resume.md)
- [UI/UX discovery](docs/pocket/spec/2026-10-23-ui-ux-improvement-opportunities/), [development roadmap](development-roadmap.md), [checklist](checklist.md)

## 1. Executive architecture

**AS-IS:** DDP is a browser-facing Next.js application backed by a Laravel JSON API, PostgreSQL, Redis, and Nginx. The domain covers FMCG distributor, suppliers, sales representatives, retail outlets, ordering, delivery, invoices/payments, analytics and recommendation/forecast tooling. Internal Marketplace means a multi-supplier product catalog, not a sales channel. **GAP:** no standalone full-system audit/business-process-refactoring artifact was found; roadmap/checklist audits are nearest references and are stale. The existing UI/UX discovery folder is not a design system.

```mermaid
flowchart LR
  Web["Next.js web"] -->|"HTTPS JSON Bearer JWT"| Proxy["Nginx"]
  Proxy --> API["Laravel API"]
  API --> DB[("PostgreSQL")]
  API --> Cache[("Redis cache queue session")]
  Worker["Queue worker"] --> Cache
  Worker --> DB
  Scheduler["Scheduler"] --> DB
```

**AS-IS:** Compose declares `db`, `redis`, `api`, `queue-worker`, `scheduler`, `web`, and `nginx` (7 services). API container runs migrations and seed at startup via `RUN_MIGRATIONS=1` and `RUN_SEED=1`; queue worker uses Redis with retry limits. Named persistent volumes exist for database, Redis and API storage. **GAP:** deployment workflow on push to `main` has no test/lint/build gate; no repository automated backup or rollback script was found. Verify current deployment and operations before modifying.

## 2. Context and actors

**AS-IS actors:** platform owner, admin, outlet, supplier, sales, driver, finance. They are `users.role` values; permissions are DB-backed role × menu with none/read/edit. **AS-IS:** outlet registration/login and admin provisioning exist. Suppliers have linked user accounts in the data model. **TO-BE:** POS cashier is permissioned through menu keys, not a new role. External payment gateway, hardware bridge and partner marketplace are not implemented.

```mermaid
flowchart LR
  Owner["Platform owner"] --> DDP["DDP"]
  Admin["Admin finance"] --> DDP
  Sales["Sales representative"] --> DDP
  Outlet["Retail outlet"] --> DDP
  Supplier["Supplier"] --> DDP
  Driver["Driver"] --> DDP
```

## 3. Business capability map

| Capability | AS-IS evidence | Status / GAP |
|---|---|---|
| Identity and access | JWT, role and menu RBAC | IMPLEMENTED; frontend route middleware absent |
| Product catalog and supplier | Products, supplier associations, internal Marketplace | IMPLEMENTED; rename Marketplace only after business clarification |
| B2B ordering | Order/items, promotions, idempotent creation | IMPLEMENTED; see approval / invoice ordering below |
| Delivery | Manual assignment, status, GPS pings, proof | IMPLEMENTED; one delivery/order |
| Finance | Invoice, payment, credit limits, reminders | IMPLEMENTED; no gateway, allocation master, or refund path |
| Analytics / decision support | Dashboard, recommendations, forecasts, experiments | IMPLEMENTED in varying scope; deterministic AI only |
| POS / Kasir | Lookup and foundations only | GAP; no checkout or cashier UI |
| Worktree | Frontend worktree UI | AS-IS UI; backend/capability integration verify separately |
| Operasi Lapangan | `/admin/tracking`, sales visits | IMPLEMENTED in part; do not conflate with general supply-chain management |

```mermaid
flowchart TB
  Identity["Identity and RBAC"] --> Order["Order management"]
  Catalog["Catalog and suppliers"] --> Order
  Order --> Fulfil["Delivery fulfilment"]
  Order --> Finance["Invoice and payment"]
  Finance --> Analytics["Analytics"]
  Catalog --> Decision["Recommendation and forecast"]
  Order -.->|"POS source extension GAP"| POS["Kasir POS"]
```

## 4. Repository and runtime topology

**AS-IS:** `apps/api` Laravel 11/PHP 8.3, `apps/web` Next.js 16 App Router/React 18/TypeScript, `packages/shared` unused and stale. `docker-compose.yml` and `docker/` define runtime. `docs/` contains user, technical, pilot and Pocket artifacts. **GAP:** README claims Next 14 and references deleted CI; Serena `core`/`docker` memories claim five services/no migration step, contrary to current compose. See §40.

## 5. Layering and dependency rules

**AS-IS:** Route → middleware → thin controller → FormRequest → service → Eloquent/model → PostgreSQL. Web route/page → API module → browser fetch; Zustand and dummy data support local demo behavior. **TO-BE governance:** keep business logic in services; API contracts explicit; RBAC mirrored where required; integrations isolated behind replaceable adapters. Do not infer a new layer from target diagrams.

```mermaid
flowchart LR
  Route["Route"] --> MW["Auth RBAC middleware"] --> Req["FormRequest"] --> Controller["Controller"]
  Controller --> Service["Domain service"] --> Model["Eloquent model"] --> DB[("PostgreSQL")]
  Page["Web page"] --> Client["API client or dummy guard"] --> Route
```

## 6. Frontend application

**AS-IS:** Next App Router; pages include login, dashboard, orders, products, outlets, marketplace, invoices, payments, delivery, sales, worktree, analytics, operations and data-intelligence. Tokens/role live in `localStorage`; browser fetch adds Bearer token. No `middleware.ts` or `proxy.ts` route protection found. **AS-IS dummy mode:** frontend in-memory graph/seeded generator; `withDummyRead` guards reads and mutations use `dummy/mutations`; not a general live/dummy database abstraction. Backend `DUMMY_MODE` affects invoice detail and PDF behavior, not general API writes. **RESOLVED:** the former dead `/supply-chain` and `/ai-actions` sidebar links were removed (see §6.1).

```mermaid
flowchart LR
  Browser["Browser"] --> Login["Login API"] --> JWT["JWT localStorage"]
  Browser --> Guard["withDummyRead"]
  Guard -->|"demo mode"| Dummy["In-memory graph and mutations"]
  Guard -->|"live mode"| API["Bearer API fetch"]
  API --> Server["Laravel"]
```

## 6.1 Navigation contract (mandatory)

**IMPLEMENTED (apps/web, verified in running container):** the sidebar renders only from `apps/web/src/lib/navigation.ts` (`NAVIGATION_GROUPS`). Group order, item order, ids and labels below are an approved contract enforced by `src/lib/navigation.test.ts` and `src/components/Sidebar.test.tsx`. Visibility = RBAC menu key not `none`; `availability: 'unavailable'` is reserved for a registered-but-unimplemented module (admin/platform_owner only, page must state the blocker); **no item is currently unavailable.**

| Group | Menu (id) | Route | RBAC key | Status |
|---|---|---|---|---|
| OVERVIEW | Dasbor (`dashboard`) | `/dashboard` | `dashboard` | Existing, working |
| MASTER DATA | Produk (`products`) | `/products`; management at `/admin/products` | `products` | Existing CRUD; **IMPLEMENTED:** barcode field (exact string, leading zeros kept; loaded via admin-only `GET /admin/products/{id}` because `barcode` is hidden from general payloads), live Code 128 label preview and browser print. barcode is a list column with search (exact) and with/without filter via admin-only `GET /admin/products`. **GAP:** no label size presets/batch print; Code 128 output not yet decoded by an independent decoder; physical scanner compatibility unverified |
| MASTER DATA | Sales Channel (`sales_channel`) | `/sales-channels` (legacy `/marketplace` redirects) | `marketplace` (CRUD: `admin_products`) | **IMPLEMENTED:** `sales_channels` table + admin CRUD (referenced channel is deactivated, not deleted) above the existing catalogue; POS orders carry `sales_channel_id`; B2B orders are server-assigned (6.2) and the outlet form sets the default channel |
| MASTER DATA | Outlet / Customer (`customers`) | `/outlets`; `/admin/outlets` for admin/platform_owner | `outlets` | Existing outlet management |
| TRANSAKSI | Kasir / POS (`kasir`) | `/pos` | `kasir` | **IMPLEMENTED (cash only), gated by `POS_WRITES_ENABLED`:** barcode/SKU/name scan, cart, buyer + channel + fulfillment (handover/pickup), cash tender/change, receipt (A4/80/58 mm print), history. non-cash per D6 (method select, required reference, amount locked to the total, hidden unless the user holds `kasir_verify`). **GAP:** discounts (A2), hold. Delivery fulfilment, void and full refund (D7/D8) and a Dummy Mode simulation are implemented (6.4) |
| TRANSAKSI | Pesanan (`orders`) | `/orders` | `orders` | Existing B2B order flow |
| TRANSAKSI | Invoice (`invoices`) | `/invoices` | `invoices` | Existing |
| TRANSAKSI | Pembayaran (`payments`) | `/payments` | `payments`; actions `payments_verify`, `payments_reverse` | **IMPLEMENTED (6.2):** pending/verified/rejected/reversed lifecycle, maker-checker, immutable reversal, status and evidence columns, confirmation dialogs; payment-method master. **GAP:** dashboards bucket by submission date; no accounting-period checks (none exist) |
| DISTRIBUSI | Persediaan (`inventory`) | `/inventory` | `admin_products` | **IMPLEMENTED:** balances (`products.stock_quantity`) + append-only `stock_movements` ledger; manual stock in/out/adjustment (idempotent, no negative balance). **Decision deviation:** the existing order-time deduction is mirrored into the ledger once; no second deduction at delivery. **GAP:** no opening balance is invented; ledger starts at first recorded movement; cancelled-order restock not ledgered |
| DISTRIBUSI | Pengiriman (`delivery`) | `/delivery` | `delivery` | Existing |
| OPERASIONAL | Sales (`sales`) | `/sales` | `sales` | Existing |
| OPERASIONAL | Worktree (`worktree`) | `/worktree` | `worktree` | Existing |
| OPERASIONAL | Operasi Lapangan (`field_ops`) | `/admin/tracking` | `field_ops` | Existing |
| SYSTEM | Pengaturan (`settings`) | `/settings` | any of `SETTINGS_HUB_LINKS` keys or `kasir_settings` | **IMPLEMENTED:** hub of admin tools + persisted company/receipt settings (`app_settings`, whitelisted keys, drive the POS receipt header/footer/default paper) + payment-method master; panels need `kasir_settings` (admin/platform_owner). **GAP:** no printer/scanner server-side config (browser print, HID scanner) |
| SYSTEM | Audit Log (`audit_logs`) | `/audit-logs` | `rbac_matrix` | **IMPLEMENTED:** append-only `audit_logs` (product create/update/price, sales channel CRUD, stock movements, POS checkout), filterable list. outlet create/update, order approve/cancel, payment recorded, delivery status change, settings and payment-method changes. invoice creation, credit limit, promotion, driver roster, product deactivation and user role assignment. RBAC matrix cell changes (previous/new level), territory create/rename/outlet assignment, successful and failed logins (email stored only as a hash; no credentials). **GAP:** no central audit for WhatsApp/broadcast actions or recommendation actions (the latter keep their own `RecommendationActionEvent` trail). Outlet scoring and supplier performance have no mutation endpoints (read-only analytics), so there is nothing to audit there as of this review |

- Admin tools removed from the sidebar (users, RBAC, order approval, prices, promotions, sales performance, drivers, analytics, data intelligence, operations, AI experiments) are reachable from `/settings`. `/supply-chain` and `/ai-actions` were dropped because no page exists (previously dead links).
- Legacy routes: `/marketplace` → `/sales-channels` (`redirects()` in `next.config.js`, mirrored by `LEGACY_REDIRECTS`).
- UI: SVG line icons (`components/NavIcon.tsx`), collapsible sidebar (`ddp_sidebar_collapsed` in localStorage), mobile drawer.
- **GAP (not implemented):** payment verify/reverse workflow, barcode label preview, server-side PDF for POS receipts (browser print/Save-as-PDF only), audit hooks listed above, dummy-mode simulation for POS/Persediaan/Audit/Sales Channel (these pages do no network and block writes in Dummy Mode). See §39.
- **POS data model (additive migration `2026_12_01_000001`):** `orders.sales_channel_id`, `orders.pos_buyer_outlet_id`, `orders.fulfillment_method`; POS checkout writes Order(`source=pos`, `Paid`, technical seller outlet) + Invoice(`source=pos`, `paid`, number `POS-YYYYMMDD-<orderPk>`) + completed cash Payment in one transaction, with `pos:<user>:<key>` idempotency. New admin modules reuse existing RBAC keys (no catalog change). Dashboard totals include POS sales; outlet-level views (`outlet_performance`, `outlets_total`, segmentation, geographic analytics) exclude the technical seller (regression-tested). **GAP:** other outlet-based consumers (outlet scoring, recommendations, replenishment, supplier performance) were not audited for the technical seller.

## 6.2 Payments, POS non-cash, sales channel, security (approved 2026-12-02)

**IMPLEMENTED and tested unless marked.** Decisions P1–P6, POS-1, CH-1, SEC-1 were approved by the user on 2026-12-02; POS-2 (delivery) and DM-2 (Dummy simulation) were approved and implemented on 2026-12-03 (see 6.4).

### B2B payment lifecycle (P1–P6)
- **One effective state.** `payments.status = 'completed'` is the only financially effective state. Every consumer (invoice balance, order paid amount, credit, analytics, invoice metrics, backfill) already filters on it, so the new states are excluded everywhere with no per-consumer change. New code that sums payments must filter `status = 'completed'` and must settle through `PaymentService::settle()`.
- **States:** `pending_verification` (no financial effect), `completed` (verified, trusted cash, or legacy-applied), `rejected`, `reversed`. Invoice `overdue` stays derived, never stored.
- **Transitions:** pending → completed (verify), pending → rejected (reject), completed → reversed (reverse). Prohibited and enforced with 409: rejected → anything, reversed → anything, pending → reversed. A rejected payment is never reused; resubmit as a new record.
- **Who is applied immediately (P1):** only a `finance` user recording a `cash`-type method (`verification_source = trusted_cash`, no verifier claimed). Outlet and admin submissions, and Finance non-cash, are `pending_verification` until an independent reviewer verifies. `verification_source` is `reviewer`, `trusted_cash`, or NULL (applied before the lifecycle existed; nothing fabricated).
- **Verification:** `POST /payments/{id}/verify` (`payments_verify:edit`). Re-validates the outstanding balance, then applies the payment, issues the receipt reference and settles the order and invoice in one transaction. Idempotent for the same reviewer; any other reviewer gets 409.
- **Rejection:** `POST /payments/{id}/reject` (`payments_verify:edit`), reason 5–255 characters, record kept, balances untouched.
- **Reversal (P2/P4):** `POST /payments/{id}/reverse` (`payments_reverse:edit`), reason required, optional `idempotency_key`. Writes an immutable `payment_reversals` row (one per payment, database-unique) with the invoice balance before and after, marks the payment `reversed` (amount and identity never rewritten), then `settle()` recomputes from what remains effective. The order returns to `Partially Paid`, or `Delivered` when nothing effective remains (never to a pre-delivery state). Credit exposure follows automatically. A reversal is not a refund and does not cancel the order, restore stock or undo delivery. Refused with 409 on a cancelled order or invoice. No accounting-period, settlement or reconciliation subsystem exists in this system, so none is checked: **unsupported/unchecked.**
- **Maker-checker (P5):** the recorder cannot verify, reject or reverse their own payment; a reviewer who verified it cannot reverse it. Evaluated before state, so authorization (403) beats conflict (409). Denials are audited after the rollback (`payment.verify_denied` etc., result `failure`). Legacy payments have no recorder or verifier, so no one is blocked by an unknown identity; their reversal is audited with `origin: legacy`.
- **Permissions (P3):** new RBAC keys `payments_verify` and `payments_reverse` (catalog sort 31, 32), default `edit` for `platform_owner` and `admin` only; finance and other roles are not granted them and can be assigned through the matrix. Provisioned by migration `2026_12_02_000002` without overwriting customized matrices.
- **Locking:** outlet, order, invoice, payment, always in that order (the same order recording uses), with a test-only barrier before the locks.
- **Legacy data:** the lifecycle migration changes no existing row, so invoice balances, payment amounts, dates, order and credit history are unchanged by construction. Legacy rows read as "Diterapkan (data lama)".
- **Dashboard date:** resolved in 6.4 (FIN-1): collections bucket by the effective date `COALESCE(verified_at, created_at)`.
- **Refund vs reversal (P6):** B2B reversal is a bookkeeping correction. POS corrections follow D7 (void before payment, full refund after). The POS refund service is implemented (6.4); the POS void is the cart being discarded, because nothing is persisted before checkout.

### POS non-cash (POS-1, D6)
`POST /pos/checkout` accepts any active method. For a non-cash method the request must carry `verification_reference`, the actor must hold `kasir_verify:edit` (403 and `pos.noncash_verify_denied` otherwise) and `amount_received` must equal the server-computed total exactly (no change, no partial). Verification is the authorized actor's attestation inside the one checkout request; there is **no pending POS payment record** and no separate verification token to replay. Order, invoice, payment (`verification_source = pos_attested`, `verified_by` = the actor, `verification_reference`) and the stock movement are written atomically, or not at all. A reference may back one payment per method (application check plus a database unique index on `payments(payment_method, verification_reference)`). A changed cart or price cannot reuse an idempotency key (422) and a changed server total fails the exact-amount check. If checkout fails after the actor attested funds, `pos.noncash_checkout_failed` is audited with the reference and the reason after the rollback, as the reconciliation trail; nothing is described as refunded.

### B2B sales channel (CH-1)
The server assigns `orders.sales_channel_id` at order acceptance; the client value is ignored. Precedence: (1) the outlet's `default_sales_channel_id` if that channel is active; (2) `B2B-SALES` when a sales rep creates the order, else `B2B-OUTLET`, if active; (3) otherwise NULL: the order is still accepted (a queued order is never discarded), left unattributed, and `order.channel_unresolved` is audited. Resolution happens when the server accepts the order, not when it is queued offline, so a configuration change between queueing and sync applies at sync. A replay returns the stored order and channel unchanged, and later configuration changes never re-attribute history. Existing orders stay NULL. The only post-order change is `PATCH /admin/orders/{id}/sales-channel` (`admin_orders:edit`, reason required, B2B and not cancelled, audited with previous and new channel). `GET /orders?include_channel=1` opts in to a `sales_channel` object per row (one extra query); the default order JSON is unchanged. The admin outlet form can set the default channel. **GAP:** no admin UI for the order override or a channel column; no channel breakdown in sales reports.

### Audit events added in this round
`payment.recorded` (with classification), `payment.verified`, `payment.rejected`, `payment.reversed`, `payment.{verify,reject,reverse}_denied`, `pos.checkout` (method, reference), `pos.noncash_verify_denied`, `pos.noncash_checkout_failed`, `order.channel_unresolved`, `order.channel_overridden`, `auth.login_throttled`, plus those listed in 6.1. No credentials, tokens or card data are stored; only an email hash and IP for authentication events.

### Login rate limiting (SEC-1)
`POST /auth/login` is limited by `LimitLoginAttempts` (shared cache, Redis in production): account+IP 10/min, IP 30/min, account-only 60/15 min. The 429 is identical for known and unknown accounts. A success clears the account+IP counter. Failed-login audit rows are capped (5 per account+IP and 20 per IP per 5 minutes) and one `auth.login_throttled` event is written per lockout window. **Trust boundary (SEC-2, repository level, verified 2026-12-04):** `docker/nginx/default.conf` overwrites `X-Forwarded-For` with the direct peer (`fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr;`) unless the peer is an approved upstream proxy listed in `docker/nginx/trusted-proxies.conf` (empty by default), and `TRUSTED_PROXIES` is empty by default (`.env.example`, `docker-compose.yml`), so `$request->ip()` is a value the client cannot choose. Verified by `TrustedProxyTest` and, on 2026-12-04, live against `php -S` with the default config: rotating a forged `X-Forwarded-For` did not reset an IP-keyed budget. **GAP (deployment, unverified):** the actual staging/production edge (load balancer, CDN, nginx build, `TRUSTED_PROXIES` value) was not inspected; an earlier version of this section described `TRUSTED_PROXIES=*` and a pass-through header, which the repository no longer contains.

### API rate limiting (BD-05)
**AS-IS:** the `api` middleware group applies one `throttle:api` limiter, 60 requests/minute keyed by authenticated user id, falling back to the IP (`RouteServiceProvider`, `config/api.php`, `API_RATE_LIMIT_PER_MINUTE`; production default unchanged, raised only for the throw-away E2E stack). **Implemented 2026-12-04 (opt-in, no default change):** extra per-category limiters `api-lookup`, `api-report`, `api-pos_checkout`, `api-payment_verify`, `api-payment_reverse` (`config/api.php` `category_rate_limits`, env `API_RATE_LIMIT_<CATEGORY>_PER_MINUTE`), keyed per user (`user:<id>`) or IP, additional to and independent of the general budget; unset or invalid values add no limit. Applied to `/pos/lookup`, `/pos/checkout`, `/pos/transactions/{id}/refund`, `/payments/{id}/verify|reject|reverse`, `/analytics/dashboard|insight` and `/finance/metrics`. A 429 carries `Retry-After`; CORS exposes `Retry-After` and `X-RateLimit-*` so the SPA can honour it (the SPA retries only `/auth/me`, bounded to 4 attempts, honouring `Retry-After` capped at 15 s). Rate limiting is independent of idempotency and financial validation. **PROPOSED, not approved:** general 120, lookup 180, report 30, POS checkout 30, payment verification 20, refund/reversal 10 per minute; changing the production default needs owner approval.

### PostgreSQL concurrency strategy
The suite runs against an isolated PostgreSQL 16 (`postgres:16-alpine`, separate credentials, tmpfs data, database `ddp_test`) selected by environment variables with `phpunit.pgsql.xml` pinning the database name. Race tests (`tests/Feature/Concurrency`) send two real HTTP requests to two PHP servers sharing a scratch database; a gated barrier holds both inside their transactions before either locks. Covered: duplicate verify, same-reviewer retry, duplicate and retried reversal, verify versus reject, verify versus reverse on one invoice, concurrent overpay, maker-checker under race, rollback on a failed verification. Result at the time of writing: 20 concurrency tests, 113 assertions, three consecutive green runs.

### Barcode validation
The Code 128 labels rendered by the running application were decoded independently with ZXing-C++ 3.2.0.post1 (isolated virtual environment, not a project dependency): 16 values (leading zeros, 1 to 64 characters, odd and even length, all punctuation, character-set boundaries) as screen SVG, full label and print layout, 48 images, all decoded exactly. The first run failed 8 images for values of 20 characters or more: the label overflowed its modal and was clipped (a layout defect, not an encoder defect). Fixed by scaling to the container on screen and a fixed physical bar width (0.33 mm, capped to 190 mm) for print, with regression tests. The custom encoder was retained. **Not verified:** physical scanner compatibility (see the checklist in 6.3).

## 6.3 Earlier proposals (POS delivery and Dummy Mode are superseded by 6.4; the hardware checklist remains open)

### POS delivery (POS-2) — original recommendation (superseded by 6.4)
Recommend **pickup-first, delivery as a later, separately approved extension of the existing delivery module**. POS stays a paid-at-counter flow (D5/D6): the order is created and stock deducted only at checkout. A delivery POS order would therefore be a *paid, not yet delivered* order, which the current B2B state machine and guards reject by design (`PosOrderNotB2bException`). Proposed shape once approved: a `fulfillment_method = delivery` POS order creates a `Delivery` record through the existing assignment, status and proof-of-delivery flow; payment is verified before the order exists (D6), so no payment/delivery coupling is needed; stock is deducted at checkout (POS has no reservation phase) and a failed delivery returns to the cashier for a D7 full refund rather than restocking automatically; delivery fees are a separate line item decided by the business; cancellation after dispatch is blocked. Open decisions: fee model, whether failed delivery restocks, who may assign drivers for POS orders, and relaxing the B2B delivery guard for `source=pos`. No new order, payment, inventory or delivery state is introduced until these are approved.

### Dummy Mode full simulation (DM-1) — original proposal (POS slice implemented in 6.4)
Current behaviour is preserved: Dummy Mode performs no network reads and blocks writes in the modules that lack a simulation. Proposed: one in-memory simulation store (extending the existing dummy graph) exposed through a typed module API (`products`, `inventory`, `orders`, `payments`, `audit`, `salesChannels`, `settings`, `outlets`, `suppliers`) that mirrors each backend service's rules, so pages call one data interface and never branch on `isDummy` themselves. Deterministic seed data, a visible mode banner, a reset action, relational consistency enforced by the same invariants as the server (stock never negative, payment states, immutable audit), and a hard guard that dummy writes can never reach `fetch`. Isolation: the store is never persisted to server APIs, `localStorage` keys are namespaced, and switching modes discards simulated state. Estimated effort: large (multiple weeks across ~8 modules plus a parity test suite per module).

### Physical barcode scanner acceptance checklist (hardware pending)
USB HID keyboard-wedge scanner on Windows and one other OS: (1) scan a printed leading-zero label (e.g. 000705662) and confirm the POS cart receives exactly that string; (2) confirm the configured suffix (Enter) submits and a prefix or no suffix does not break lookup; (3) rapid consecutive scans of different products and of the same product (quantity increments once per scan); (4) scan with focus elsewhere (focus is restored after each scan); (5) unknown barcode shows a clear error and does not add a line; (6) scan at the shortest and the longest label in use; (7) scan labels printed on the actual thermal (58 and 80 mm) and A4 printers at the chosen size, from normal distance, and a slightly curved/low-contrast label; (8) confirm no double-submit from a scanner that sends Enter twice. Record scanner model, firmware, and the result per item. Software decoding does not substitute for this.

## 6.4 Trusted proxy, POS refund, reporting dates, channel admin, Dummy POS (2026-12-03)

**IMPLEMENTED and tested unless marked. Nothing in this section is hardware-verified.**

### Trusted proxy and client IP (SEC-2)
nginx is the only component that resolves the client address. PHP trusts no proxy header: `TRUSTED_PROXIES` is empty by default, so a forged `X-Forwarded-For` or `X-Real-IP` cannot change `request->ip()` and cannot dodge the login limiter or the audit trail. When the stack sits behind a load balancer, list its addresses/CIDRs in `docker/nginx/trusted-proxies.conf` (`set_real_ip_from`); nginx then peels `X-Forwarded-For` (`real_ip_recursive on`) and hands PHP a single, nginx-computed value through `fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr` and `fastcgi_param HTTPS`. An empty trusted list means the direct peer is the client. Verified live (forged headers ignored, trusted-upstream path honoured) and in `tests/Unit/TrustedProxyTest.php`. Keep the trusted list as narrow as the real load-balancer addresses.

### PostgreSQL legacy test errors (QA-2)
Six tests that errored only on PostgreSQL were fixed in the tests or in the one place the product was wrong (case-insensitive product search now uses `LOWER(col) LIKE`, so SQLite and PostgreSQL agree). Foreign keys were preserved: orphan fixtures use a transaction-local `session_replication_role = 'replica'`, and constraint-violation assertions run inside a savepoint because PostgreSQL aborts the transaction on a constraint error.

### POS void and full refund (POS-3, D7/D8)
- **Void (before payment):** the unpaid cart is discarded on the cashier's screen after a confirmation. Nothing was persisted, so there is no transaction, payment, refund or stock effect. Held carts (A3) remain unconfirmed and unimplemented.
- **Refund (after payment):** `POST /pos/transactions/{id}/refund` (`kasir_refund:edit`, `POS_WRITES_ENABLED`), body `reason` (>= 5 characters), `reference` (required, also for cash), `idempotency_key`, optional `items[{order_item_id, quantity_restocked}]`. Full refund only (the amount is always the original payment), once per transaction (`pos_refunds.order_id` unique; a second attempt with another key is 409, the same key and payload replays 200, the same key with a different payload is 422).
- **The original order, invoice and payment are never modified.** The refund is an immutable `pos_refunds` row plus `pos_refund_items`.
- **Stock:** only units the actor states were physically returned and are saleable are restocked, through the stock ledger (`pos_refund` movement). The default is 0 units: damaged, consumed or missing goods do not re-enter stock. Quantity cannot exceed the quantity sold.
- **Money:** the system records the refund; it does not move money and creates no payment-provider reference. `reference` is the cashier's own text. The receipt says the funds were returned outside the system.
- **Audit:** `pos.refund` (amount, method, reason, reference, units restocked). Lock order: order, then products by ascending id. A PostgreSQL race test proves two simultaneous refunds produce one refund and one restock.
- **UI:** `/pos` history shows Refund (hidden without `kasir_refund`, disabled while POS writes are off), a refunded badge and the refund on the receipt.

### Reporting dates (FIN-1)
Dashboard collections use the effective date `COALESCE(verified_at, created_at)` in the application calendar day (`APP_TIMEZONE`, Asia/Jakarta). A payment verified days after submission counts on its verification day. A B2B reversal is posted in its own period (net collections fall on the reversal day); a POS refund restates the original sale period (D8). Refunded POS orders are excluded from sales order counts. Invoice metrics use the same effective date.

### Sales channel administration (CH-2)
`GET /admin/orders` accepts `sales_channel_id` (positive integer, 422 otherwise) alongside the opt-in `include_channel=1`; the default order JSON contract is unchanged. The admin orders page shows a Channel column, a server-side channel filter and the channel in the detail card. The override (`PATCH /admin/orders/{id}/sales-channel`, `admin_orders:edit`, admin or owner) needs a new channel, a reason of at least 5 characters and an explicit confirmation, refreshes the list on success, is hidden from roles that cannot edit, is blocked in Dummy Mode and is audited (`order.channel_overridden` with previous and new channel and the reason). POS orders and cancelled orders are refused by the server.

### POS delivery (POS-2) - IMPLEMENTED (approved 2026-12-03)
Approved decisions: POS-2A fixed fee with explicit free option, POS-2B restock only after confirmed return, POS-2C admin/owner dispatch, POS-2D the delivery guard now has explicit POS eligibility, POS-2E payment and fulfilment stay separate. Delivery is prepaid: there is no cash on delivery and no pending POS payment.
- **Fulfilment values:** `handover`, `pickup`, `delivery` (`orders.fulfillment_method`). Pickup/handover are unchanged and never pay a fee.
- **Fee (server-side only):** settings `pos_delivery_fee_mode` (`unconfigured` default, `free`, `fixed`) and `pos_delivery_fee_amount`. `unconfigured` refuses delivery checkout (422); it is never treated as free. A client `delivery_fee` is rejected (422). The fee is added to the server total, so cash must cover it and non-cash D6 verification must equal the full payable total. The applied fee and mode are frozen in `pos_delivery_details`; later setting changes never alter an existing order. A fixed fee must be > 0 and negatives are refused; setting changes are audited (`settings.updated`). Order, invoice and payment amounts include the fee (a full refund therefore returns it too).
- **Data:** `pos_delivery_details` (recipient, phone, address, notes, schedule, frozen fee), `pos_delivery_returns` and `pos_delivery_return_items` (facts about goods returned after a failed delivery; no stock effect). No customer record is created; the technical POS seller is not a customer.
- **POS buyer metadata (D3, migration `2026_12_03_000002`):** optional walk-in name/phone live in `pos_buyer_details` (one nullable row per POS order, written only when supplied; `restrictOnDelete`). It is order metadata, not a customer entity, and is kept off `orders`, history rows, analytics and audit payloads; only the authorized POS receipt returns it, and the printed receipt shows the name only. Walk-in fields are invalid together with an outlet buyer. Dummy Mode mirrors the same rules. **Retention/access policy for this personal data is not yet decided** (see audit `12_BUSINESS_DECISION_REGISTER.md`).
- **State separation:** the POS order stays `Paid` (invoice paid, payment completed) from checkout to the end. Fulfilment state is the delivery row (`assigned`, `in_progress`, `delivered`, `failed`), exposed as `awaiting_driver` before assignment. Delivery completion no longer touches the order for POS (it still sets `Delivered` for B2B, unchanged).
- **Guard (POS-2D):** `POST /deliveries` and `PATCH /deliveries/{id}/status` accept a POS order only when it is a POS delivery order (details row), paid, not refunded and without an existing delivery; any other POS order still returns the stable 409 `b2b_order_required`. Other non-B2B sources are still rejected. Assignment of a POS order requires admin/owner (the cashier role is not enough); drivers act only on their own delivery. B2B behavior is unchanged.
- **Reassignment (POS-2C):** `PATCH /deliveries/{id}/driver` (admin/owner, reason >= 5) only while `assigned`; the status history records previous and new driver and the reason; audited (`delivery.driver_reassigned`). Assignment is audited (`pos.delivery_assigned`). Dispatcher queue: `GET /deliveries/pos-pending` (admin/owner).
- **Failure and returned goods (POS-2B):** a POS delivery fails only with a reason (>= 5 characters). Failure never refunds and never restocks. `POST /deliveries/{id}/return` (admin/owner) records returned and saleable quantities per line (returned <= sold, saleable <= returned) once, only for a failed delivery and before any refund; audited. The POS refund then caps restock per line at the confirmed saleable quantity (0 when nothing was confirmed) and is blocked while the delivery is `in_progress`. A refunded order cannot be assigned, started or completed (it may still be failed/closed). There is a single stock path: the refund (no duplicate restock).
- **Locking:** POS delivery writes lock the order first, then the delivery (the refund locks the order too), so a refund and a status change serialize; PostgreSQL race tests cover refund vs start and duplicate completion.
- **UI:** POS page (fulfilment selector, recipient form, fee breakdown, receipt, history status), Settings (fee panel), Delivery page (Pengiriman POS panel: queue, assign, reassign, start, complete, fail, record returned goods). Refund dialog prefills the confirmed saleable quantities.
- **Reporting:** a POS delivery sale counts in sales and collections at its total including the fee, like any POS sale.

### Dummy Mode simulation (DM-1/DM-2/DM-3)
Architecture: live transport (`adminGet`/`adminWrite`, raw `fetch`) vs one simulation layer over the shared in-memory dummy graph. In Dummy Mode (1) `adminGet`/`adminWrite` are answered by `dummy/transport.ts` or refused locally; (2) a global `fetch` guard (`dummy/network-guard.ts`, installed by `DummyBootstrap`) refuses every request to the API base URL with a local 503 and records it, so even a module without simulation cannot read or write operational data; (3) the offline order queue never enqueues or flushes. Shared state: `sim-store.ts` (stock ledger, audit, aggregate rebuild), `pos.ts` (POS, delivery, refund), `finance.ts` (B2B payment lifecycle), `transport.ts` (inventory, audit log, sales channels, settings, payment methods). A POS sale posts an order, a completed payment and a paid invoice into the graph, moves stock and writes audit events, and aggregates are rebuilt so dashboards move; the simulated technical outlet `[Simulasi] POS Pusat` is appended on the first sale. Simulated identities per role are fictional; maker-checker is enforced on them. Reset Simulation = `dummyStore.regenerate()` (deterministic seed). `dummy/coverage.ts` classifies every navigation and settings-hub module (simulated, derived, read-only, blocked) and a test fails when a module is missing.

| Module | Read | Create | Update | Correction | Cross-module sync | Status |
|---|---|---|---|---|---|---|
| POS (checkout, receipt, history, void, refund, delivery) | yes | yes | yes | yes | stock, invoices, payments, delivery, audit, dashboard | simulated |
| Payments (record, verify, reject, reverse) | yes | yes | yes | yes | invoices, credit, audit, dashboard | simulated |
| Inventory + movements | yes | yes | n/a | yes (adjustment) | POS, audit | simulated |
| Audit Log | yes | n/a | n/a | n/a | all simulated actions | simulated |
| Sales channels | yes | yes | yes | yes | POS | simulated |
| Settings, payment methods, delivery fee | yes | yes | yes | n/a | POS | simulated |
| Delivery (B2B dummy + POS board) | yes | yes | yes | yes | POS, audit | simulated |
| Orders (outlet), Outlets, Products admin, Promotions, Users, Sales visits | yes | yes | yes | partly | dashboard | simulated (earlier single-module mutators) |
| Approval Pesanan (+ channel override) | yes | n/a | yes | n/a | orders, sales_channel, audit_logs, dashboard | simulated (DM-3): approval queue over the shared orders (New -> Confirmed, history, audit), channel column/filter and the audited channel override; Live Mode has no reject action on this page, so none is simulated; credit/stock checks are not re-run because dummy B2B orders do not track them |
| Produk catalogue | yes | n/a | n/a | n/a | admin_products, kasir, inventory | derived (DM-3): public catalogue derived from the shared products — real stock, deactivated products hidden, no barcode field (like the live public API) |
| Kelola Akses (RBAC matrix) | yes | n/a | yes | n/a | none | simulated (DM-3): in-memory matrix edits, local to the simulation and lost on reload; never persisted, never touches real permissions or tokens; no simulated audit event for matrix edits yet |
| Roster Driver | yes | yes | yes | yes | delivery, kasir | simulated (DM-3): roster CRUD over driverProfiles; the POS delivery board assigns from this same roster (available drivers only) |
| Dashboard, Analytics, Invoices, Operations, Sales performance, Data Intelligence | yes | n/a | n/a | n/a | rebuilt from simulated rows | derived |
| Worktree, AI experiments | yes | no | no | no | none | read-only |
| AI Actions, Invoice template, Supply chain | no | no | no | no | none | blocked (notice, no request) |

Limitations (explicit): modules marked read-only or blocked have no write simulation; there is no simulated B2B credit-limit editor, supplier management, territory editor or outlet-scoring workflow beyond the seeded data; the older single-module mutators (orders, outlets, promotions) post into the same graph but have no maker-checker or ledger of their own. DM-3 closes the catalogue, order-approval, RBAC-matrix and driver-roster gaps left by DM-2. It is therefore **substantially but not fully complete**: it is complete for POS, payments, inventory, audit, channels, settings, delivery, products, order approval, the RBAC matrix and the driver roster; AI Actions, Invoice template and Supply chain remain the explicit open gap (no simulation; recommendation actions and the template editor use raw fetch and a rich model, and the credit-limit API has no admin UI in Live Mode to simulate).

### Environment safety (ENV-1)
- **Boundaries:** compose `APP_ENV` is now `${APP_ENV:-production}` and `RUN_SEED` `${RUN_SEED:-1}` (defaults unchanged, so the existing stack's effective configuration is identical; a development or staging stack sets them in its own `.env`). Use separate `.env` files, project names (`docker compose -p`) and volumes per environment; never share the database volume.
- **Destructive commands:** `DB::prohibitDestructiveCommands(isProduction())` makes `migrate:fresh`, `migrate:reset` and `db:wipe` refuse wherever `APP_ENV=production`, including the production-labelled stack used for development.
- **Test safety:** `tests/Support/TestDatabaseGuard` runs before the application touches a database and refuses unless `APP_ENV=testing` and the database is `:memory:`, `ddp_test` or a `ddp_payment_race_<16 hex>` race database (unit-tested). The PostgreSQL phpunit configuration also pins `ddp_test`.
- **Notifications:** set `WHATSAPP_ENABLED=false` (or a sandbox number) in non-production stacks; Dummy Mode never sends anything.
- **Recommended per-environment values:** Local development `APP_ENV=local`, own DB; Testing: the isolated PostgreSQL container on a random port and tmpfs; Staging/UAT: `APP_ENV=staging`, `APP_DEBUG=false`, own database/credentials/volume, `RUN_SEED=0` after first provisioning, `WHATSAPP_ENABLED=false`, `POS_WRITES_ENABLED=true`; Production: `APP_ENV=production`, `APP_DEBUG=false`, `RUN_SEED=0`.
- **Trusted proxy (staging/production):** keep `TRUSTED_PROXIES` empty; list the real load-balancer addresses in `docker/nginx/trusted-proxies.conf` only once the topology is known. No addresses were invented. **External staging validation is pending the real topology.**
- **Retained smoke-test data:** the four `E2E*` products and their orders/ledger rows in the existing stack are kept (immutable history); future mutation smoke tests use isolated databases.

### Reporting definitions (FIN-2)
Gross sales (`sales_total`) are original order totals in the order's period (a POS delivery sale includes its fee). Refunds: a POS refund restates the original sale period (the sale and its collection leave that period; the refund month never shows a negative sale) and the refund event keeps its own timestamp in `pos_refunds`. Collections (`payments_total`) are effective payments by `COALESCE(verified_at, created_at)` in the Asia/Jakarta calendar day; pending and rejected payments are excluded; a B2B reversal is an adjustment in its own period. Outstanding receivables and credit exposure are current positions (effective payments against invoices), not period activity. These are intentionally different policies (B2B bookkeeping correction vs POS counter-sale restatement); the unresolved accounting-policy question, whether POS refunds should instead be reported as negative sales in the refund period, is left to the business and not changed here. Reconciliation is covered by `FinancialReportingDatesTest` (same-day, month, year, local-midnight, multiple payments, reconciliation with raw effective payments).

### Automated verification (2026-12-03, executed)
| Suite | Command | Result |
|---|---|---|
| PHP, SQLite | `php artisan test` | 979 passed, 20 skipped (PostgreSQL-only concurrency tests skip on SQLite), 0 failed |
| PHP, PostgreSQL Unit+Feature | `phpunit -c phpunit.pgsql.xml --testsuite Unit,Feature` | 972 tests, 0 failures |
| PHP, PostgreSQL Concurrency | `phpunit -c phpunit.pgsql.xml --testsuite Concurrency` | 24 tests, 0 failures (refund vs delivery start, duplicate completion included) |
| Web | `npx jest` | 118 suites, 949 tests passed (plus 1 suite / 1 test added afterwards for the reset control) |
| Type check | `npm run lint` (`tsc --noEmit`) | clean |
| Pint | `vendor/bin/pint <changed PHP files>` | applied |
| Docker | `docker compose build api queue-worker scheduler web` (production `next build` inside the image), recreate, restart nginx | built; health 200; migrations `2026_12_02_000005` and `2026_12_03_000001` applied at startup; operational row counts unchanged |
Not executed: a browser E2E run (no Playwright suite exists in the repository); the end-to-end workflows were executed as API-level feature tests on isolated databases (`EndToEndWorkflowTest`) and the UI flows as component tests. Physical hardware: not executed.

### UAT package
`docs/UAT.md` (test cases per module and role, preconditions, exit criteria). All cases are Not Executed; business sign-off is separate.

### Hardware status
Physical barcode scanners and label printers were not available. Every hardware item (HW-1 scanner, HW-2 label printer) is **Pending Hardware Acceptance Test - Hardware Not Available / Not Executed**. Software evidence only: the custom Code 128 encoder decodes under independent ZXing-C++ (6.2), the labels render at the stated dimensions, and the POS accepts the string a keyboard-wedge scanner would type. That is not evidence of scanner or printer compatibility. The acceptance checklist is in 6.3.

### Known data and environment restrictions
The compose stack runs with `APP_ENV=production`, so the development database could not be positively identified as disposable. Four `E2E*` products created by earlier smoke tests are retained: three have order lines and all have stock ledger entries, which are immutable history.

## 7. Backend application

**AS-IS:** Laravel API, FormRequest validation, services, Eloquent, named auth/RBAC/stale-token/pre-pilot middleware, common responses with `status: success` and `data` or `status: error` and `message`/`code`. Health endpoint exists. **TO-BE:** preserve thin controllers, stable lock ordering and backward compatibility. API route inventory and middleware boundaries: [API design](docs/architecture/API_DESIGN.md).

```mermaid
flowchart TB
  Client["Web client"] --> API["API routes"]
  API --> Auth["JWT auth"] --> Stale["Stale JWT check"] --> RBAC["Menu RBAC"] --> Controller["Controller"] --> Service["Service"] --> DB[("Database")]
```

## 8. Identity, authentication and authorization

**AS-IS:** JWT `api` guard, TTL 1440 minutes, refresh window 20160 minutes, blacklist enabled, `jwt_version` checked by stale-JWT middleware. Roles: `platform_owner`, `admin`, `outlet`, `supplier`, `sales`, `driver`, `finance`. DB menu permission levels none/read/edit; `kasir` is menu permission, not role. Rate limiter is 60/min per authenticated user or IP. **GAP:** browser token storage is localStorage; no frontend route protection middleware. Backend authorization remains required regardless of hidden UI.

```mermaid
flowchart LR
  User["User"] --> Login["JWT login"] --> Token["Signed token jwt_version"]
  Token --> Auth["api guard"] --> Version["Reject stale version"] --> Menu["Role menu level"] --> Action["Authorized API action"]
```

## 9. RBAC matrix

**AS-IS:** roles × menu keys are editable DB data, not one hard-coded universal matrix. Matrix below gives verified capabilities and must not substitute for `role_menu_access` data. Cashier levels vary by seeded role/menu. **TO-BE:** read `/admin/rbac/matrix` and assess least privilege before deployment.

| Role | Common scope | Cashier (`kasir`) | Sensitive controls |
|---|---|---|---|
| platform_owner | Platform administration | edit on POS keys per seed | role / RBAC administration |
| admin | Operational administration | edit on POS keys per seed | approval, configuration |
| finance | Finance and invoices/payments | read on base `kasir` only per seed | finance data; no granular POS grants from this migration |
| outlet | Own catalog/orders/payments | no POS grant from this migration | own outlet scope |
| supplier | Supplier catalog/orders | no POS grant from this migration | own supplier scope |
| sales | Assigned outlets, visits, orders | no POS grant from this migration | assigned territory |
| driver | Assigned delivery | no POS grant from this migration | delivery execution |

**AS-IS menu keys** include `kasir`, `kasir_discount`, `kasir_verify`, `kasir_refund`, `kasir_settings`. The POS RBAC migration grants `platform_owner` and `admin` edit for these keys and `finance` read only on base `kasir`; it does not grant the other roles POS permissions. Existing DB overrides may differ. Presence of permission keys does not mean associated write endpoints/UI exist. POS assumptions A1–A6 remain unconfirmed; do not infer final matrix from proposed roles.

```mermaid
flowchart TB
  User["Role"] --> Access["role_menu_access"]
  Menu["menu_definitions"] --> Access
  Access --> Level["none read edit"]
  Level --> Gate["rbac middleware"]
```

## 10. Core domain boundaries

**AS-IS:** catalog/suppliers; outlet/customer; order; delivery; invoice/payment/credit; sales visits/targets; recommendations/replenishment/forecast/analytics; messaging/operations. **TO-BE:** POS is a channel extension reusing core order/invoice/payment only after channel-specific lifecycle and analytics isolation are implemented. No separate financial ledger is approved.

## 11. Business process: B2B order to cash

**AS-IS:** order creation validates stock and decrements `products.stock_quantity`; order starts `New`. Admin approval transitions to `Confirmed` and creates invoice in the same transaction. Delivery can then be manually created for Confirmed order. Payment entry is accepted only for `Delivered` or `Partially Paid`; successful full payment yields `Paid`. **GAP:** this contradicts proposed payment-before-delivery POS and order target flows; do not flatten the separate process.

```mermaid
stateDiagram-v2
  [*] --> New
  New --> Confirmed: "Admin approval and invoice"
  New --> Cancelled: "Cancel before invoice"
  Confirmed --> Delivered: "Delivery completed"
  Delivered --> PartiallyPaid: "Partial payment"
  Delivered --> Paid: "Full payment"
  PartiallyPaid --> Paid: "Balance paid"
```

## 12. B2B order state

**AS-IS statuses evidenced:** `New`, `Confirmed`, `Delivered`, `Partially Paid`, `Paid`, `Cancelled`. Do not add `Processing` based on older documents. **Approved BD-08 (2026-12-04), implemented:** `InvoiceService::cancelOrder` applies the invoice/payment guards and then compensates inventory from the actual ledger history: one `order_cancellation` movement per un-reversed `order_deduction` row of the order (linked by the unique `stock_movements.reverses_movement_id`), in the same transaction as the status/invoice change. An order with no deduction rows restores nothing; a started, delivered or `Delivered`-status order is refused (409, the return workflow applies); a delivery that has not started is closed as `failed`; a repeated cancellation is refused and cannot restore twice. POS orders are not B2B and are untouched. **GAP:** status history is present, but no POS-specific lifecycle is implemented.

```mermaid
flowchart LR
  Draft["Order request"] -->|"accepted"| New["New"] -->|"admin approves"| Confirmed["Confirmed"] -->|"delivery completes"| Delivered["Delivered"]
  Delivered -->|"partial payment"| Partial["Partially Paid"] -->|"balance"| Paid["Paid"]
  Delivered -->|"full payment"| Paid
  New -->|"eligible cancel"| Cancelled["Cancelled"]
```

## 13. Inventory and stock handling

**AS-IS:** `products.stock_quantity` is an integer current quantity, locked/decremented during order creation; a valid B2B cancellation now restores it through the append-only `stock_movements` ledger (BD-08, see the order lifecycle section); no lot/location accounting table exists. A stock planning service derives recommendations from current quantity. Stock is still deducted at order creation (that deduction is the reservation). Reservation-vs-deduction timing beyond that, damaged/non-saleable returns and a B2B return workflow for dispatched goods remain **undefined** and are not implemented.

```mermaid
flowchart LR
  Product["products.stock_quantity"] -->|"locked read"| Validate["Check requested quantity"] -->|"order accepted"| Decrement["Subtract at order creation"]
  Ledger["Stock movement ledger"] -.->|"GAP not present"| Product
```

## 14. Invoice and payment

**AS-IS:** invoice generated at admin approval, `INV-YYYYMMDD-{order.id}`; invoice/payment balances are decimal database fields with money calculations converted to integer cents in services. Payments record method as field/string; payment state is `completed`; no payment method master, payment-allocation table, gateway or refund path found. **GAP:** no POS payment verification state machine or paid-at-checkout order flow exists.

```mermaid
sequenceDiagram
  participant Admin
  participant API
  participant Order
  participant Invoice
  Admin->>API: "Approve New order"
  API->>Order: "Lock and transition Confirmed"
  API->>Invoice: "Create invoice in transaction"
  API-->>Admin: "Confirmed with invoice"
```

## 15. Delivery and fulfilment

**AS-IS:** `POST /deliveries` manually assigns a delivery to a Confirmed order; duplicate assignment rejected; status sequence `assigned` → `in_progress` → `delivered` or `failed`; tracking pings and proof fields exist. Delivery completion transitions order to Delivered. **GAP:** no automated carrier integration or fulfillment policy engine evidenced. Preserve the B2B delivery lifecycle; the fulfillment diagram below is a target policy, not a runtime dispatcher.

```mermaid
stateDiagram-v2
  [*] --> Assigned: "Manual assignment"
  Assigned --> InProgress: "Driver starts"
  Assigned --> Failed: "Failure"
  InProgress --> Delivered: Complete delivery
  InProgress --> Failed: "Failure"
```

**PROPOSED fulfillment decision — A5 pending:**

```mermaid
flowchart LR
  Source{"Order source"} -->|"B2B"| Delivery["Keep normal delivery assignment"]
  Source -->|"POS"| Review{"A5 confirmed"}
  Review -->|"yes"| Checkout["Finalize without dispatch"]
  Review -->|"no"| Blocked["Do not enable POS checkout"]
```

## 16. Pricing, promotions, commissions and credit

**AS-IS:** products have price; order items snapshot product name, quantity, unit price and subtotal; promotions and outlet credit limits exist. Orders include commission percentage. **GAP:** detailed precedence/eligibility rules should be read from relevant service/spec before changes; no POS price override is approved. Do not repurpose customer outlet credit or commission semantics for POS.

```mermaid
flowchart LR
  Product["Product price"] --> Promotion["Promotion rules"] --> Order["Order item snapshots and totals"]
  Order --> Credit["Outlet credit evaluation B2B"]
  Order --> Commission["Sales commission field"]
```

## 17. Suppliers and Marketplace

**AS-IS:** supplier entities own products; `/marketplace` and `/marketplace/*` expose an internal supplier/product catalog. This is not evidence of buyer/seller matching, third-party sales channel or external marketplace integration. **PROPOSED:** rename customer-facing term to clarify purpose only after business owner decision; do not rename routes/data as part of documentation.

```mermaid
flowchart LR
  Supplier["Supplier"] --> Products["Supplier products"] --> Catalog["Internal Marketplace catalog"] --> Outlet["Outlet catalog view"]
  External["External marketplace integration"] -.->|"GAP"| Catalog
```

## 18. Sales visits and worktree

**AS-IS:** sales visits support check-in/check-out; sales orders and targets/performance are separate capabilities. Worktree route exists in frontend. **GAP:** further meaning, ownership, authoritative requirements and backend coverage need business confirmation; this document does not invent a worktree process.

```mermaid
flowchart LR
  Sales["Sales representative"] --> Visit["Visit and check-in/out"] --> Outlet["Outlet"]
  Sales --> Order["Sales order"] --> Admin["Approval"]
  Worktree["Worktree UI"] -.->|"Scope to confirm"| Visit
```

## 19. Analytics and reporting

**AS-IS:** dashboard/insight, sales trends, outlet performance, outstanding, forecast, segmentation and recommendation routes/services. Analytics filters exclude cancelled/rejected/invalid statuses for order/payment aggregates. POS source filtering is not proven end-to-end. **GAP:** validate source attribution, total sales vs collections, refunds and double counting before POS is enabled. Do not treat POS as counted correctly because source columns exist.

```mermaid
flowchart LR
  Orders["orders and source"] --> Aggregate["Analytics service"]
  Payments["completed payments"] --> Aggregate
  Aggregate --> Dashboard["Dashboard and trends"]
  Aggregate -->|"separate POS/B2B verification GAP"| Report["Channel reports"]
```

## 20. Recommendation, forecast and AI

**AS-IS:** deterministic recommendation, stock-planning, forecast, segmentation, measurement and experiment code exists. No live LLM integration found. **GAP:** do not characterize deterministic decision support as generative AI or autonomous action. Approved operational actions have explicit endpoints and RBAC; validate effects before extension.

```mermaid
flowchart LR
  Data["Orders products outlets"] --> Features["Deterministic calculations"] --> Insight["Recommendations and forecasts"]
  Insight --> Review["User review and RBAC"] --> Action["Approved action endpoint"]
  LLM["Live LLM"] -.->|"not implemented"| Insight
```

## 21. WhatsApp and communications

**AS-IS:** WhatsApp webhook, catalog/message notification and retry endpoints/services exist. **GAP:** integrations are not evidence of complete external delivery guarantees; confirm provider configuration, webhook security, idempotency and production setup before reliance. No credentials are documented here.

```mermaid
sequenceDiagram
  participant Provider
  participant API
  participant DB
  Provider->>API: "Webhook event"
  API->>DB: "Record operational message"
  API-->>Provider: "Webhook response"
  API->>Provider: "Outbound notification or retry"
```

## 22. API conventions and surface

**AS-IS:** `apps/api/routes/api.php` defines public auth/webhook/health endpoints and JWT-protected routes. Paths in the API reference are relative to `/api`. JSON contract and endpoint inventory are in [API design](docs/architecture/API_DESIGN.md). API versioning, pagination, filters and error semantics must be verified per route; no blanket behavior is promised here. **GAP:** no POS checkout, hold, refund or receipt endpoint exists; `/pos/lookup` is read-only.

```mermaid
flowchart LR
  Public["Auth webhook health"] --> Router["Laravel API routes"]
  JWT["JWT protected routes"] --> Router --> RBAC["Route RBAC"] --> Domain["Domain services"]
```

## 23. Data architecture

**AS-IS:** PostgreSQL relational schema, migrations, Eloquent. Important entities and verified relationships are documented in [Data model](docs/architecture/DATA_MODEL.md). Money columns are decimal, with integer-cent service arithmetic. No generic audit log, payment allocation, stock ledger, payment-method master, POS hold/refund entity, or payment gateway tables were found. Audit-like tables: order status history, delivery status history, role assignment audits, operational events.

```mermaid
erDiagram
  USERS o|--o{ OUTLETS : associated
  OUTLETS ||--o{ ORDERS : places
  ORDERS ||--|{ ORDER_ITEMS : contains
  PRODUCTS ||--o{ ORDER_ITEMS : referenced
  ORDERS ||--o| INVOICES : billed
  ORDERS ||--o{ PAYMENTS : paid_by
  ORDERS ||--o| DELIVERIES : fulfilled_by
  SUPPLIERS o|--o{ PRODUCTS : supplies
```

## 24. Integration architecture

**AS-IS:** browser to own API; service code for WhatsApp; PostgreSQL/Redis; no payment gateway, carrier, POS printer hardware integration, external Marketplace, or live LLM verified. **PROPOSED:** isolate future integrations behind adapters and explicit timeout/retry/idempotency, privacy, reconciliation and failure policies; vendor choices are open.

```mermaid
flowchart LR
  Web["Web"] --> API["DDP API"]
  API --> DB[("PostgreSQL")]
  API --> Redis[("Redis")]
  API --> WhatsApp["WhatsApp integration"]
  Gateway["Payment gateway PROPOSED outside POS scope"] -.-> API
  Carrier["Carrier PROPOSED"] -.-> API
  Printer["Direct printer bridge PROPOSED outside POS scope"] -.-> Web
```

**PROPOSED hardware boundary — approved browser path vs future bridge:** scanner/manual/camera input should converge at the same lookup; printer failure must not reverse a completed sale. No device compatibility has been tested here.

```mermaid
flowchart LR
  HID["USB HID or manual"] --> Lookup["Shared product lookup"]
  Camera["Optional browser camera"] --> Lookup
  Paid["Completed sale"] --> Print["Browser print or PDF"]
  Bridge["Direct hardware bridge not in scope"] -.-> Print
```

## 25. Security and privacy

**AS-IS:** JWT, stale-token revocation version, menu RBAC, throttle, form validation, protected routes, correlation ID. **GAP / risk:** localStorage token exposure if browser XSS; UI hiding is not authorization; production compose sets `RUN_SEED=1`, but whether current production seeder provisions demo identities requires deployment-specific verification. Do not reproduce credential values. Review seed policy and secrets handling. No security audit is claimed.

```mermaid
flowchart LR
  Request["Request"] --> Throttle["Rate limit"] --> JWT["JWT auth"] --> Version["Token version"] --> RBAC["Role menu gate"] --> Validate["Validation"] --> Service["Service"]
```

## 26. Reliability and idempotency

**AS-IS:** order creation uses idempotency key and payload hash; transactional writes lock aggregate/product rows. Queue worker and scheduler services are declared in compose. **GAP:** no CI test gate; backup/restore, rollback, SLO and disaster recovery procedures are not evidenced in repository. Verify actual runtime health and runbooks before production claims.

```mermaid
flowchart LR
  Client["Write request key"] --> Check["Find existing identity"] -->|"same payload"| Replay["Return existing result"]
  Check -->|"new"| Tx["DB transaction and locks"] --> Commit["Commit result"]
```

## 27. Deployment and environments

**AS-IS:** Docker Compose, Nginx, PHP-FPM, Next web, PostgreSQL 16, Redis 7, queue worker, scheduler. `deploy-vps.yml` is manual (`workflow_dispatch`) in the working tree and deploys a named, CI-verified SHA; on GitHub `main` it is still the old push-triggered version until the change is pushed. API container owns migrations/seeding. **GAP:** no quality gate before deploy; no automated backup/rollback script found. Operational instructions: [DEPLOY_VPS](docs/DEPLOY_VPS.md), [setup guide](docs/panduan-setup.md). No secret values here.

```mermaid
flowchart LR
  Main["Push main"] --> Workflow["deploy-vps workflow"] --> VPS["VPS compose"]
  VPS --> Nginx["Nginx"] --> Web["Web"]
  Nginx --> API["API"] --> DB[("PostgreSQL")]
  API -->|"startup migration and seed"| DB
```

## 28. Observability and audit

**AS-IS:** correlation ID middleware, operational events, order/delivery histories, role assignment audits, health and analytics/readiness routes. API rate limit is 60/min per user ID or IP (opt-in per-category budgets exist, see Login rate limiting / API rate limiting). **GAP:** no generic audit-log table or unified observability/SLO specification found. Histories are domain-specific and do not automatically audit POS refunds/holds. **TO-BE:** define event retention, privacy, alert ownership and audit coverage before new financial flows.

```mermaid
flowchart LR
  Request["API request"] --> Correlation["Correlation ID"] --> Event["Operational event where used"]
  Order["Order transition"] --> History["Order status history"]
  Delivery["Delivery transition"] --> DeliveryHistory["Delivery status history"]
```

## 29. Non-functional requirements

**AS-IS:** no confirmed project-wide SLO, RTO/RPO, measured throughput target or security certification was found. Load test artifact exists at `docs/performance/T9-load-test.md`; its results are not asserted here. **TO-BE:** business owners to set availability, recovery, performance, accessibility, retention and browser targets before acceptance. No fabricated metrics.

```mermaid
flowchart LR
  NFR["NFR decisions needed"] --> Availability["Availability target"]
  NFR --> Recovery["RTO RPO"]
  NFR --> Performance["Latency throughput"]
  NFR --> Privacy["Retention and access"]
```

## 30. Test and quality strategy

**AS-IS:** PHPUnit/Pint in API; Jest/TypeScript and Playwright specs in web. `npm run lint` runs TypeScript checking; `npm run test:e2e` runs the Jest order-flow test, not the Playwright specs. Workflow folder contains deploy only; CI test workflows were deleted. **GAP:** CI does not run tests/lint/build on `main`. No tests were executed for this documentation task; this is not a validation result for application behavior.

```mermaid
flowchart LR
  Change["Code change"] --> Local["Local tests and lint"]
  Local -.->|"no CI gate"| Main["main deployment"]
  Main --> Deploy["VPS deployment"]
```

## 31. Module audit matrix

| Module | AS-IS evidence | Status | GAP / next verification |
|---|---|---|---|
| Auth/RBAC | JWT, DB role-menu | IMPLEMENTED | Route-specific least privilege |
| Catalog/suppliers | Product, supplier, internal Marketplace | IMPLEMENTED | Clarify Marketplace term |
| Orders | Idempotent order and status history | IMPLEMENTED | Status labels consistent |
| Invoice/payment | Invoice service, payment service | IMPLEMENTED | No gateway/refund/allocation |
| Delivery | Assignment/status/location/proof | IMPLEMENTED | Carrier integration absent |
| Inventory | Product quantity, order decrement | IMPLEMENTED | No ledger; timing policy |
| Worktree | Frontend route/UI | AS-IS partial | Backend/meaning ownership |
| Operasi Lapangan | Admin tracking, sales visits | AS-IS partial | Scope and route-level review |
| Kasir/POS | Lookup, barcode/source/seller/RBAC foundations | IMPLEMENTED partial | No checkout, hold, refund, receipt or `/kasir` UI; write gate not attached |
| Analytics | Dashboard/insights/forecast | IMPLEMENTED partial | End-to-end POS attribution unproven |
| Dummy mode | FE memory store; API dummy invoice detail/PDF | IMPLEMENTED partial | Not universal store isolation |
| Deployment | Compose; manual CI-verified SHA deploy (local, unpushed) | PARTIAL | GitHub branch protection/environment approval not applied; no scheduled backup |

```mermaid
flowchart TB
  Audit["Module audit"] --> Done["Implemented evidence"]
  Audit --> Partial["Partial foundations"]
  Audit --> Gap["Unimplemented requirements"]
  Partial --> Verify["Verify before release"]
```

## 32. Current POS implementation boundary

**IMPLEMENTED:** read-only `GET /pos/lookup`; `products.barcode`; `orders.source` and invoice source foundation; `outlets.is_pos_seller` and registry/protection; RBAC `kasir` family; B2B guard; T4 technical seller protection source is present at baseline. T4 test/release status is not asserted. **UPDATE 2026-12-01:** `POST /pos/checkout` (cash only) now exists behind `rbac:kasir:edit` + `RequirePosWrites` (alias `pos.writes`); see §6.1. The next sentence describes the earlier baseline. **BLOCKED (baseline):** no POS write routes exist. `POS_WRITES_ENABLED` defaults false; the unattached `RequirePosWrites` middleware would return 503 if invoked while disabled. **TO-BE:** checkout, holds, void/refund, receipts, `/kasir` UI, source-filtered analytics and end-to-end tests.

**Spec decision versus assumption:** POS spec D1–D8 are approved constraints as of 2026-11-29; A1–A6 remain unconfirmed. Confirm each before relying on it: A1 role defaults, A2 pricing and discounts, A3 hold persistence/expiry, A4 invoice/receipt numbering, A5 paid-state and B2B exclusions, A6 live/dummy isolation. Preserve the existing dummy/live boundary regardless.

```mermaid
flowchart LR
  Lookup["Read-only POS lookup"] --> Product["Products"]
  Writes["POS write routes"] --> Missing["No routes declared"]
  Gate["RequirePosWrites middleware"] --> Detached["Not attached to a route"]
  Gate -.->|"If invoked while disabled"| Response["Would return 503"]
```

## 33. POS target architecture

**TO-BE — approved POS direction:** Cashier checkout reuses Order → Invoice → Payment with server-authoritative prices, stock locks, source attribution and idempotency. D6 requires non-cash verification before records or stock changes. D7 allows full refunds only, with reason, reference, permission and audit. **GAP:** checkout-specific data, API and UI are absent; confirm relevant assumptions before implementation.

**PROPOSED sequence — checkout:**

```mermaid
sequenceDiagram
  participant Cashier
  participant Web
  participant API
  participant DB
  Cashier->>Web: "Scan and build basket"
  Web->>API: "Lookup products read-only"
  Cashier->>Web: "Request checkout"
  Web->>API: "PROPOSED idempotent checkout"
  API->>DB: "PROPOSED validate price verify tender lock stock"
  API-->>Web: "PROPOSED order invoice receipt"
```

## 34. POS buyer and seller model

**Approved D1/D3/D4:** central organization is seller; stock is global; buyer is walk-in or existing outlet; technical seller outlet supplies required `orders.outlet_id`; buyer outlet belongs in separate POS metadata. **AS-IS foundation:** technical seller and registry exist, but checkout metadata does not. **TO-BE:** validate that reporting, ownership, invoice, cancellation and data access all distinguish buyer from technical seller. No customer entity approved.

**PROPOSED ERD — conceptual POS buyer/seller relationships:**

```mermaid
erDiagram
  OUTLETS ||--o{ ORDERS : technical_seller
  ORDERS ||--o{ ORDER_ITEMS : contains
  ORDERS ||--o| POS_METADATA : records_buyer
  OUTLETS o|--o{ POS_METADATA : optional_customer_outlet
  PRODUCTS ||--o{ ORDER_ITEMS : priced_item
  ORDERS ||--o| INVOICES : generates
```

## 35. POS payment, refund and receipt

**Approved D6–D8:** no gateway or false confirmation; non-cash verification is required; post-payment correction is a full, audited refund revising the original sale/payment period. **GAP:** no verification or refund path; the B2B payment gate still requires delivery. **TO-BE:** keyboard-HID/manual input first; optional browser camera; browser print/PDF for 58/80 mm and A4. Direct printer drivers and offline sync are out of scope. The proposed state diagram is conceptual; an unverified non-cash attempt writes no financial records, deducts no stock, and does not create a hold.

```mermaid
stateDiagram-v2
  [*] --> Draft: "PROPOSED basket"
  Draft --> Hold: "PROPOSED hold"
  Draft --> AwaitVerification: "Non-cash unverified"
  AwaitVerification --> Paid: "Verified amount matches server total"
  Draft --> Paid: "Cash accepted"
  Hold --> Draft: "Resume"
  Paid --> Refunded: "Full audited refund"
```

## 36. Target data and API changes

**PROPOSED only:** add explicitly designed POS draft/hold metadata, sale channel/source constraints, payment verification/refund audit and stable idempotent checkout contract. The spec lists allowable areas, not authorization to migrate. No endpoint, column/table, schema contract or API payload here is presented as implemented. **TO-BE acceptance:** Postgres and SQLite migration compatibility; product lock order; server price; rollback and accounting tests; no duplicate analytics.

```mermaid
flowchart LR
  Client["POS client"] -->|"PROPOSED POST checkout idempotency key"| API["POS service"]
  API -->|"lock and validate"| Product["Product stock"]
  API --> Order["Order source POS"] --> Invoice["Invoice"] --> Payment["Payment verified"]
  Refund["Full refund audit PROPOSED"] -.-> Payment
```

## 37. ADR register

| ADR | Decision / status | Consequence |
|---|---|---|
| ADR-001 | **AS-IS** JWT bearer auth, not Sanctum cookie auth | Preserve middleware separation |
| ADR-002 | **AS-IS** role × menu DB RBAC | Don't introduce role for Kasir without approval |
| ADR-003 | **AS-IS** B2B approval creates invoice before delivery | POS must not silently reuse incompatible lifecycle |
| ADR-004 | **Approved spec D1–D8** POS reuses core records; central seller and global stock | Implementation remains incomplete; assumptions A1–A6 open |
| ADR-005 | **PROPOSED** clarify/rename “Marketplace” if internal catalog terminology misleads | Business decision required before UX/API rename |
| ADR-006 | **PROPOSED** restore CI quality gates before push-main deploy. Repository-level controls are implemented locally (manual `workflow_dispatch` deploy, CI-success preflight, environment approval, health-verified deploy with code rollback; `docs/operations/RELEASE_GOVERNANCE.md`); GitHub branch protection and environment reviewers are NOT applied/verified; BD-12 stays PENDING | Owner must approve and apply the GitHub settings; first CI run on a pull request still needed |
| ADR-007 | **APPROVED (direction)** PostgreSQL is the supported staging/production database; SQLite is for development and applicable automated tests only; PostgreSQL is authoritative for concurrency verification (`docs/architecture/DATABASE_RUNTIME_POLICY.md`) | Intermittent SQLite locking finding stays in the known-risk register |

```mermaid
flowchart LR
  Evidence["Repository evidence"] --> ADR["ADR register"] --> Decision["Explicit owner decision"]
  Proposal["PROPOSED option"] -.-> Decision
  Decision --> Change["Scoped implementation"]
```

## 38. Gap and roadmap matrix

| Priority | GAP | Evidence / dependency | Exit condition |
|---|---|---|---|
| P0 | Deploy without test/lint/build gate | only deploy workflow | CI gates and branch/deploy policy approved |
| P0 | Demo seed enabled in production compose | `RUN_SEED=1` | production-safe seed policy reviewed |
| P1 | POS checkout/holds/refunds/UI absent | source/routes; POS spec | confirm A1–A6; implement + independent audit |
| P1 | Analytics source partition unproven | source fields exist | tests prove totals, outstanding, refund periods |
| P1 | Payment-before-delivery mismatch | B2B payment gate | explicitly separate POS lifecycle approved |
| P1 (closed for cancellation, 2026-12-04) | ~~No stock ledger or cancellation restock~~ | ledger exists; BD-08 compensation implemented. Open: B2B return workflow for dispatched goods, damaged-goods handling | return workflow policy agreed |
| P2 | Marketplace term ambiguous | internal supplier catalog | business terminology/target decided |
| P2 | Backup/rollback absent from repo | repository search | operational owner and tested runbook |
| P2 | Documentation drift | README, memories, handoff | owners reconcile source and docs |
| P2 | NFR/SLO/RTO/RPO unspecified | no approved values found | owners approve measurable targets |

```mermaid
flowchart LR
  Gate["P0 quality and seed controls"] --> POS["P1 POS flow and analytics"] --> Ops["P2 operations and terminology"]
  Inventory["Inventory policy decision"] --> POS
  Payment["Payment policy decision"] --> POS
```

## 39. Business decisions required

1. What does “Marketplace” mean for users: internal catalog or sales channel?
2. Confirm whether the target B2B process changes the delivery-before-payment rule. POS non-cash verification before finalization is already approved; A5’s delivery bypass remains an assumption.
3. Define the B2B return workflow for dispatched goods and the handling of damaged/non-saleable returns (cancellation of undispatched orders is decided by BD-08 and implemented).
4. Confirm whether POS needs a first-class channel entity beyond source fields.
5. Confirm POS assumptions A1–A6; do not promote implicitly.
6. Restore CI test/lint/build gates and define deployment protection?
7. Confirm worktree and Operasi Lapangan scope/ownership.
8. Approve production seeding, backup, rollback and recovery policies.
9. Set measurable NFR targets (availability, performance, recovery, retention).
10. **Payment verification/rejection/reversal for B2B (APPROVED and implemented 2026-12-02: see 6.2; original open question kept for history).** Today every payment is created `completed` and applies at once; there is no pending/verified/rejected/reversed state, no `recorded_by`, and no reversal permission key. Decide: scope (B2B outlet-submitted only vs all), reversal model (separate immutable reversal record recommended over a negative payment row, because `completedPositive` ignores amounts <= 0), whether an order may regress from `Paid`, permission keys (`payments_verify`, `payments_reverse` are not in the RBAC catalog), maker-checker, and refund-vs-reversal wording. POS is governed separately by D6-D8.
11. **B2B sales channel ownership (APPROVED and implemented 2026-12-02: see 6.2).** Recommended: server-assigned (outlet default channel or authenticated order source), never client-supplied; admin override audited; historical orders keep their channel.
12. **POS non-cash (implemented per D6, see 6.2); POS delivery (OPEN, proposal in 6.3).** D6 is approved in principle (non-cash is verified before any Order/Invoice/Payment/stock change; the verified amount must equal the server total); the evidence format, permitted methods and who may verify (`kasir_verify`) need confirmation. POS delivery needs a decision on how it relates to B2B delivery guards, stock timing (item 3) and delivery fees.
13. **Dummy Mode full simulation (architecture approved in principle; implementation deferred, proposal in 6.3).**

```mermaid
flowchart TB
  Owner["Business and technical owners"] --> Marketplace["Marketplace definition"]
  Owner --> Payment["Payment policy"]
  Owner --> Stock["Stock timing"]
  Owner --> POS["POS assumptions and channel"]
  Owner --> CI["CI and deployment gates"]
```

## 40. Known documentation drift and evidence limits

| Item | Existing claim/artifact | Current evidence / handling |
|---|---|---|
| Full System Audit | expected audit reference | **GAP:** no such document found; roadmap/checklist nearest, stale |
| README | Next 14; CI instructions | **DEPRECATED:** source is Next 16.3.4; test CI workflows deleted |
| Serena `core`/`docker` | 5 services, no startup migrations | **DEPRECATED:** 7 services; API startup migration/seed enabled |
| POS resume/log | T4 WAITING | **GAP:** baseline `649288a` has T4 protection code; docs are stale; test status unknown |
| Graphify | assumed complete code graph | **GAP:** AST refresh recovered backend and web coverage; it does not prove semantic documentation freshness or current behavior |
| `packages/shared` | shared package | **AS-IS:** unused by web and stale role types |
| roadmap/checklist | audit/date references | **GAP:** dates/status require owner refresh |
| UI/UX reference | design authority | **GAP:** discovery docs exist, no confirmed design-system authority |

```mermaid
flowchart LR
  Source["Current source"] --> Verify["Reconcile drift"]
  Docs["Legacy docs and memories"] --> Verify
  Verify --> Design["SYSTEM_DESIGN baseline"]
  Graph["Graphify source graph"] -.->|"not proof of correctness"| Verify
```

## 41. Security and operational risks register

| Risk | Evidence | Mitigation / owner decision |
|---|---|---|
| Unreviewed changes deploy | old workflow deployed on push to main; replaced locally by manual, CI-verified deploy | apply branch protection and environment reviewers (RELEASE_GOVERNANCE.md), then push |
| Production seed enabled | compose sets `RUN_SEED=1`; seeded identities depend on deployed seeder/configuration | verify production seed contents and secure seed policy; do not copy credential values |
| No automated backup/rollback script found | repository search | define, test and document operations |
| LocalStorage token exposure | frontend auth implementation | threat-model XSS and storage strategy |
| Cashier data leakage/accounting error | source attribution incomplete | enforce seller/buyer scope and reconciliation tests |
| Legacy documentation misleads | drift table | use source and this document; reconcile owners |
| Unknown real production posture | repo evidence only | verify deployment config out-of-band without exposing secrets |

```mermaid
flowchart TB
  Risk["Risk review"] --> Deploy["Deployment gates"]
  Risk --> Seed["Seed account policy"]
  Risk --> Recovery["Backup and rollback"]
  Risk --> POS["Financial reconciliation"]
```

## 42. Change governance and knowledge synchronization

`AGENTS.md` is mandatory repository governance. Read this document before implementation, then only relevant linked detail. **No implementation before reviewing system design and governance.** Treat AS-IS labels as baseline evidence, TO-BE as target not implemented, and GAP as an explicit unresolved difference. Update this document only for confirmed material architecture changes; supporting API/data docs must remain consistent. Source changes require applicable tests and review; docs-only work does not imply application tests passed. Graphify and Serena sync are independent claims and must only be reported with actual evidence.

**Diagram register:** §1 deployment; §2 context; §3 capability; §5 layering; §6 frontend/dummy; §7 backend; §8 auth; §9 RBAC; §10 domain; §11 B2B lifecycle; §12 state flow; §13 stock; §14 invoice; §15 delivery; §16 commercial rules; §17 Marketplace; §18 sales/worktree; §19 analytics; §20 deterministic decision support; §21 communications; §22 API; §23 ERD; §24 integrations; §25 security; §26 idempotency; §27 deployment; §28 audit; §29 NFR; §30 CI; §31 audit outcomes; §32 POS gate; §33 checkout sequence; §34 POS ERD; §35 POS payment; §36 target API; §37 ADR; §38 roadmap; §39 decisions; §40 evidence drift; §41 risks; §42 governance. **Note:** 42 Mermaid figures are supplied here, including 2 ERDs, a separate fulfillment decision in §15, and separate integration/hardware views in §24. Future flows are labeled TO-BE or PROPOSED. Structural verification only; Mermaid renderer not run.

```mermaid
flowchart LR
  Governance["AGENTS governance"] --> Design["This system design"] --> Implementation["Scoped change"] --> Verify["Evidence and tests"]
  Verify --> Sync["Graphify and Serena report"]
```
