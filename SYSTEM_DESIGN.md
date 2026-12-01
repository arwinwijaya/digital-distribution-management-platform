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
| MASTER DATA | Sales Channel (`sales_channel`) | `/sales-channels` (legacy `/marketplace` redirects) | `marketplace` (CRUD: `admin_products`) | **IMPLEMENTED:** `sales_channels` table + admin CRUD (referenced channel is deactivated, not deleted) above the existing catalogue; POS orders carry `sales_channel_id`. **GAP:** not yet selectable on B2B orders |
| MASTER DATA | Outlet / Customer (`customers`) | `/outlets`; `/admin/outlets` for admin/platform_owner | `outlets` | Existing outlet management |
| TRANSAKSI | Kasir / POS (`kasir`) | `/pos` | `kasir` | **IMPLEMENTED (cash only), gated by `POS_WRITES_ENABLED`:** barcode/SKU/name scan, cart, buyer + channel + fulfillment (handover/pickup), cash tender/change, receipt (A4/80/58 mm print), history. **GAP:** non-cash (D6), delivery fulfillment, discounts (A2), refunds, hold; dummy-mode simulation |
| TRANSAKSI | Pesanan (`orders`) | `/orders` | `orders` | Existing B2B order flow |
| TRANSAKSI | Invoice (`invoices`) | `/invoices` | `invoices` | Existing |
| TRANSAKSI | Pembayaran (`payments`) | `/payments` | `payments` | Existing payments; **IMPLEMENTED:** payment-method master (Pengaturan; deactivated methods are refused by payments API and POS). **GAP:** no verify/reject/reverse workflow |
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

**AS-IS statuses evidenced:** `New`, `Confirmed`, `Delivered`, `Partially Paid`, `Paid`, `Cancelled`. Do not add `Processing` based on older documents. **AS-IS:** `InvoiceService::cancelOrder` applies invoice/payment guards and does not restore stock. That is current behavior, not an approved inventory policy. **GAP:** status history is present, but no POS-specific lifecycle is implemented.

```mermaid
flowchart LR
  Draft["Order request"] -->|"accepted"| New["New"] -->|"admin approves"| Confirmed["Confirmed"] -->|"delivery completes"| Delivered["Delivered"]
  Delivered -->|"partial payment"| Partial["Partially Paid"] -->|"balance"| Paid["Paid"]
  Delivered -->|"full payment"| Paid
  New -->|"eligible cancel"| Cancelled["Cancelled"]
```

## 13. Inventory and stock handling

**AS-IS:** `products.stock_quantity` is an integer current quantity, locked/decremented during order creation; cancellation currently does not restore it. No stock movement ledger or lot/location accounting table was found. A stock planning service derives recommendations from current quantity. **GAP:** stock is deducted before approval or delivery; cancellation does not restore it in `InvoiceService::cancelOrder`. Confirm B2B restoration policy separately from POS checkout and refund handling.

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

**AS-IS:** Docker Compose, Nginx, PHP-FPM, Next web, PostgreSQL 16, Redis 7, queue worker, scheduler. `deploy-vps.yml` pushes deployment on `main`. API container owns migrations/seeding. **GAP:** no quality gate before deploy; no automated backup/rollback script found. Operational instructions: [DEPLOY_VPS](docs/DEPLOY_VPS.md), [setup guide](docs/panduan-setup.md). No secret values here.

```mermaid
flowchart LR
  Main["Push main"] --> Workflow["deploy-vps workflow"] --> VPS["VPS compose"]
  VPS --> Nginx["Nginx"] --> Web["Web"]
  Nginx --> API["API"] --> DB[("PostgreSQL")]
  API -->|"startup migration and seed"| DB
```

## 28. Observability and audit

**AS-IS:** correlation ID middleware, operational events, order/delivery histories, role assignment audits, health and analytics/readiness routes. API rate limit is 60/min per user ID or IP. **GAP:** no generic audit-log table or unified observability/SLO specification found. Histories are domain-specific and do not automatically audit POS refunds/holds. **TO-BE:** define event retention, privacy, alert ownership and audit coverage before new financial flows.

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
| Deployment | Compose and push-main deploy | IMPLEMENTED | No CI gate or repo backup/rollback |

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
| ADR-006 | **PROPOSED** restore CI quality gates before push-main deploy | Owner/runner/security/build steps to confirm |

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
| P1 | No stock ledger or cancellation restock | quantity only; decrement at order creation | inventory and cancellation policy agreed |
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
3. Define stock deduction, cancellation, reservation and restoration timing.
4. Confirm whether POS needs a first-class channel entity beyond source fields.
5. Confirm POS assumptions A1–A6; do not promote implicitly.
6. Restore CI test/lint/build gates and define deployment protection?
7. Confirm worktree and Operasi Lapangan scope/ownership.
8. Approve production seeding, backup, rollback and recovery policies.
9. Set measurable NFR targets (availability, performance, recovery, retention).
10. **Payment verification/rejection/reversal for B2B (OPEN, 2026-12-01).** Today every payment is created `completed` and applies at once; there is no pending/verified/rejected/reversed state, no `recorded_by`, and no reversal permission key. Decide: scope (B2B outlet-submitted only vs all), reversal model (separate immutable reversal record recommended over a negative payment row, because `completedPositive` ignores amounts <= 0), whether an order may regress from `Paid`, permission keys (`payments_verify`, `payments_reverse` are not in the RBAC catalog), maker-checker, and refund-vs-reversal wording. POS is governed separately by D6-D8.
11. **B2B sales channel ownership (OPEN).** Recommended: server-assigned (outlet default channel or authenticated order source), never client-supplied; admin override audited; historical orders keep their channel.
12. **POS delivery and non-cash mechanics (OPEN).** D6 is approved in principle (non-cash is verified before any Order/Invoice/Payment/stock change; the verified amount must equal the server total); the evidence format, permitted methods and who may verify (`kasir_verify`) need confirmation. POS delivery needs a decision on how it relates to B2B delivery guards, stock timing (item 3) and delivery fees.
13. **Dummy Mode full simulation (OPEN).** Architecture and scope need approval before work starts.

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
| Unreviewed changes deploy | push to main deploy, no CI quality gate | add approved gates before deployment |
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
