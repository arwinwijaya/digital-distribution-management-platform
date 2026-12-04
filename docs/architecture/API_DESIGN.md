# API design and route inventory

**AS-IS baseline:** [Route definitions](../../apps/api/routes/api.php) at `649288a`. All paths below are relative to `/api`. This is a capability inventory, not an OpenAPI spec; route middleware and controllers can add authorization and validation not shown here. See the [system design](../../SYSTEM_DESIGN.md) for business invariants and proposals.

## Conventions and boundaries

- Common responses: `{status: "success", data: ...}` and `{status: "error", message|code: ...}`; exceptions may use framework validation/error responses.
- JWT `auth:api` protects most application routes; `reject.stale_jwt` runs inside the protected group. There are public auth register/login, signed webhook handling (controller verifies HMAC), and public health route.
- `rbac:<menu>:<read|edit>` appears on most routes; some controllers enforce their own authorization and intentionally lack a menu middleware. Do not infer access solely from this summary.
- Auth token is a bearer token. Middleware aliases/policy details: root `AGENTS.md` and `SYSTEM_DESIGN.md`.
- Route contracts, pagination, filters and response schemas vary by endpoint. For example, the order list supports cursor metadata; invoice PDF is not a JSON success payload.

## Route groups (AS-IS)

| Domain | Methods and paths | Gate / notes |
|---|---|---|
| Auth | `POST /auth/register`, `POST /auth/login`, `GET /auth/me`, `PATCH /auth/me`, `POST /auth/logout`, `POST /auth/refresh` | Login/register public; profile routes JWT |
| Health / provider | `GET /health`, `POST /whatsapp/webhook` | Health public; webhook verifies HMAC in controller |
| POS read | `GET /pos/lookup` | JWT + `rbac:kasir:edit`; lookup only, no write route |
| POS | `GET /pos/options`, `GET /pos/transactions`, `GET /pos/transactions/{id}/receipt`, `POST /pos/checkout` | JWT + `rbac:kasir` (options/checkout `edit`, history/receipt `read`); checkout also `pos.writes` (503 `pos_writes_disabled` when off). Cash only; body `items[]`, `payment_method=cash`, `amount_received`, `fulfillment` (`handover`/`pickup`), optional `buyer_outlet_id`/`sales_channel_id`, required `idempotency_key`. 201 new / 200 replay |
| Product (admin) | `GET /admin/products/{id}` | JWT + `rbac:admin_products:read`; full product incl. `barcode` (hidden from `GET /products`) |
| Sales channels | `GET/POST /admin/sales-channels`, `PATCH/DELETE /admin/sales-channels/{id}` | JWT + `rbac:admin_products` (read/edit); DELETE deactivates when referenced by orders |
| Inventory | `GET /admin/inventory`, `GET/POST /admin/stock-movements` | JWT + `rbac:admin_products`; POST body `product_id`, `type` (`stock_in`/`stock_out`/`adjustment`), `quantity`, `reason`, `idempotency_key`; 422 if balance would go negative; the list also returns system movements `order_deduction`, `order_cancellation` (with `reverses_movement_id`), `pos_sale`, `pos_refund` |
| Settings | `GET/PATCH /admin/settings` | JWT + `rbac:kasir_settings` (read/edit); whitelisted keys `company_name`, `company_address`, `company_phone`, `receipt_footer`, `receipt_default_paper` (`a4`/`80`/`58`); also returned in `GET /pos/options` as `settings` |
| Payment methods | `GET/POST /admin/payment-methods`, `PATCH /admin/payment-methods/{id}` | JWT + `rbac:kasir_settings`; code is immutable; `POST /payments` and `POST /pos/checkout` reject a deactivated `payment_method` with 422 |
| Payment lifecycle | `POST /payments/{id}/verify`, `POST /payments/{id}/reject`, `POST /payments/{id}/reverse` | verify/reject: `rbac:payments_verify:edit`, reject needs `reason`; reverse: `rbac:payments_reverse:edit`, needs `reason`, optional `idempotency_key`. 403 maker-checker, 409 invalid state or duplicate, 422 validation. `GET /payments` rows add `recorded_by`, `verification_source`, `verified_by/at`, `verification_reference`, `rejected_by/at`, `rejection_reason`, `reversal` |
| POS non-cash | `POST /pos/checkout` | adds `verification_reference` (required for non-cash), requires `kasir_verify:edit` for non-cash, `amount_received` must equal the server total; `GET /pos/options` adds `payment_methods`, `can_verify_noncash` |
| Order channel | `PATCH /admin/orders/{id}/sales-channel`, `GET /orders?include_channel=1` | override: `rbac:admin_orders:edit`, `sales_channel_id` + `reason`; the channel is server-assigned at order creation, a client value is ignored; the default order JSON is unchanged |
| POS refund | `POST /pos/transactions/{id}/refund` | `rbac:kasir_refund:edit` + `pos.writes`; body `reason` (>=5), `reference` (required, also cash), `idempotency_key` (<=64), optional `items[{order_item_id, quantity_restocked}]`. Full refund only, once per sale: 201 created, 200 replay (same key + payload), 409 already refunded / no completed payment, 422 key reuse with a different body or invalid quantities, 403 unauthorized, 404 unknown or non-POS. Original order/invoice/payment unchanged; restock via stock ledger only for units stated returned; no money movement. `GET /pos/transactions` rows add `refunded`; receipt adds `refund`; `GET /pos/options` adds `can_refund` |
| Order list channel filter | `GET /admin/orders?sales_channel_id=N` | additive; positive integer else 422; combines with `include_channel=1`, status, outlet and date filters |
| POS delivery checkout | `POST /pos/checkout` | `fulfillment=delivery` adds required `delivery{recipient_name, phone, address, notes?, scheduled_for?}`; `delivery_fee` is prohibited (422); the server adds the configured fee (settings `pos_delivery_fee_mode`/`pos_delivery_fee_amount`); 422 on `fulfillment` while the fee is `unconfigured`. Receipt/response add `subtotal`, `delivery_fee`, `delivery{status, driver, return, refunded, ...}`; `GET /pos/options` adds `delivery{mode, fee}`; history rows add `delivery_status` |
| POS walk-in buyer (D3) | `POST /pos/checkout` | Optional `walk_in_name` (<=120, no control chars or `<>`) and `walk_in_phone` (6-40 chars of digits, space, `+ ( ) - .`); both are 422 when `buyer_outlet_id` is set. Blank = absent. Stored in `pos_buyer_details` (no customer entity); part of the idempotency fingerprint only when supplied. Receipt `buyer` becomes `{name, phone, type:'walk_in'}` or `{id, name, type:'outlet'}`; history rows and the audit payload never carry the name/phone (audit has `buyer_type`, `walk_in_identity_captured`). Verified by `PosWalkInBuyerTest` (E4, SQLite). |
| POS delivery dispatch | `GET /deliveries/pos-pending`, `POST /deliveries`, `PATCH /deliveries/{id}/driver`, `PATCH /deliveries/{id}/status`, `POST /deliveries/{id}/return` | `rbac:delivery`; assignment, reassignment, queue and return are admin/owner only (403 otherwise). A POS order is eligible only if it is a paid, un-refunded POS delivery order with no delivery; other POS orders keep 409 `b2b_order_required`. Reassign needs `reason` (>=5) and status `assigned`. Failing needs `failure_reason` (>=5). Return body `items[{order_item_id, quantity_returned, quantity_saleable}]`, once, failed delivery only, before refund. POS order status stays `Paid` throughout. Delivery payload `order` adds `source`, `pos_delivery` and `items[].order_item_id` (additive) |
| Settings (POS delivery fee) | `GET/PATCH /admin/settings` | `rbac:kasir_settings`; additive keys `pos_delivery_fee_mode` (`unconfigured` default; settable to `free` or `fixed`) and `pos_delivery_fee_amount` (required for `fixed`, > 0, max 99,999,999.99, negatives 422); audited |
| Audit | `GET /admin/audit-logs` | JWT + `rbac:rbac_matrix:read`; filters `action`, `entity_type`, `entity_id`, `user_id` |
| Catalog | `GET /products`, `GET /marketplace/suppliers`, `GET /marketplace/products`, admin product CRUD/prices | Product / marketplace / admin product menu gates |
| Outlets | `POST /outlets`; admin outlet list, create, update, order history, summary and payment terms | scoped/controller and outlet RBAC; no outlet delete route declared |
| Sales | `/sales/outlets`, `/sales/orders`, `/sales/my-performance`, `/sales/visits` and visit check-in/out; admin targets/performance | sales and admin menu gates |
| Users / roles | `/admin/users`, role / finance role changes, `/admin/rbac/matrix` | Some mutations enforced at controller; matrix not `rbac:` guarded in routes |
| Promotions | `/admin/promotions` CRUD and broadcast | `admin_promotions` read/edit |
| Orders | `POST /orders`, `GET /orders`, `GET /orders/{id}`, admin aliases, `PUT /orders/{id}/approve`, `PUT /orders/{id}/cancel` (optional `reason` <= 255; returns the cancelled invoice; compensates stock from the ledger, 409 when the goods left the warehouse or a payment row exists); `POST /sales/orders` | order/admin-order RBAC; approve/cancel for `platform_owner` require `edit` on `admin_orders` / `orders` (BD-07); service owns business rules |
| Invoices | `GET /invoices`, `GET /invoices/{id}`, `GET /invoices/{id}/pdf`; admin invoice template | `rbac:invoices:read` decides access (operator-customisable matrix); data scope is then global for admin, `platform_owner` and finance (`FinanceAuthorizationService::hasGlobalInvoiceScope`) or own outlet for outlet users; any other role is denied even if granted `invoices:read` (BD-04). `/finance/metrics` and `/finance/reminders` share the same scope. Invoice read access grants no payment verify/reverse/refund authority (`payments_verify`, `payments_reverse`). |
| Delivery | `GET /deliveries`, `POST /deliveries`, `GET /deliveries/{id}`, `PATCH /deliveries/{id}/status`, `POST /deliveries/{id}/status`, `PUT /deliveries/{id}`; location, proof and admin tracking routes | delivery and field-ops gates |
| Payments / finance | `POST /payments`, `GET /payments`, `GET /finance/access`, finance metrics/reminders and credit limit routes | payment/invoice/outlet menu gates; finance diagnostics enforce role in controller; optional per-category rate limits on verify/reject/reverse and finance metrics (`throttle:api-*`, see SYSTEM_DESIGN API rate limiting) |
| Analytics / AI | dashboard, insight, recommendations, discovery/events, forecast, segmentation; geographic, supplier, stock planning, measurement analytics | Menu/controller gates; deterministic decision support |
| Recommendation actions | admin action list/create/approve/reject/execute; replenishment plan approve/execute | AI action/supply-chain gates |
| Messaging | WhatsApp catalog, order notification, retry | `orders:edit`; webhook public with signature check |
| Operations | readiness, issues, issue detail | `pre_pilot` + operations read |
| Territory | admin territory list/create/update/assign | RBAC plus controller authorization |

## POS boundary

**IMPLEMENTED:** `GET /pos/lookup` is the only POS-specific API route found. It requires authenticated `kasir:edit`, although the operation is read-only. Product barcode and source foundations exist. `RequirePosWrites` middleware checks `config('pos.writes_enabled')`; `POS_WRITES_ENABLED` defaults false, and the middleware is not attached to an API route. **GAP:** no checkout, hold, void, refund, receipt or cash-verification endpoint. These remain TO-BE; no target payload here is an API contract.

## API change checklist

1. Read route, controller, FormRequest, service, policy/middleware and tests.
2. Preserve established response and authorization scope; document any new contract explicitly.
3. Financial/stock changes require transaction, consistent lock order, idempotency and concurrency tests.
4. POS writes remain unavailable unless explicitly approved and gated; do not infer permission from menu-key presence.
5. Update route inventory only from source evidence; do not copy secrets/config values.
