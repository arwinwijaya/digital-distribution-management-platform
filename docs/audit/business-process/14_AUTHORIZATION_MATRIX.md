# 14 — Authorization Matrix (BD-07, approved with restrictions, 2026-12-04)

Status: **IMPLEMENTED and verified (SQLite and PostgreSQL feature suites).** Evidence: `PlatformOwnerWriteAuthorizationTest` (19), `PlatformOwnerReadParityTest` (5), `AdminGovernanceAuthorizationTest` (9), `B2bOrderCancellationInventoryTest` (13).

## Rule

1. The route's `rbac:<menu>:<level>` middleware reads the operator-customisable matrix (`role_menu_access`) on every request; a revocation applies on the next request.
2. A controller or form request that still needs a role decision uses `FinanceAuthorizationService::canManage($user, $menuKey)`:
   - `admin` — allowed (unchanged; the route middleware already decided).
   - `platform_owner` — allowed **only if** the matrix currently grants it `edit` on the governing menu `$menuKey`.
   - every other role — denied.
3. `platform_owner` and `admin` are not interchangeable: no blanket `isAdminOrOwner()` was added to write paths. Reads use `isAdminOrOwner()` (a data scope) behind the matrix.
4. Anything the decision did not list stays denied for the owner until it is authorized (see "Not granted").

## Operations in the BD-07 list

| Operation | Route(s) | Route gate | Controller / request gate | Governing key for the owner | Data scope | Audit | Tests |
|---|---|---|---|---|---|---|---|
| Order approve | `PUT /orders/{id}/approve` | `admin_orders:edit` | `canManage('admin_orders')` | `admin_orders` | all B2B orders (POS rejected) | `order.approved` + actor | PlatformOwnerWriteAuthorizationTest |
| Order cancel | `PUT /orders/{id}/cancel` | `orders:edit` | `CancelOrderRequest` → `canManage('orders')` | `orders` | all B2B orders | `order.cancelled` (actor, reason, restored units) | write 1, 2, 4; B2bOrderCancellationInventoryTest |
| Delivery assign | `POST /deliveries` | `delivery:edit` | `StoreDeliveryRequest` (admin, sales, or `canManage('delivery')`) | `delivery` | order must be `Confirmed` (or admin/owner POS) | assignment history | PlatformOwnerWriteAuthorizationTest |
| Delivery status | `PATCH/POST/PUT /deliveries/{id}[/status]` | `delivery:edit` | `UpdateDeliveryStatusRequest` + `canMutate` (`canManage('delivery')`, assigned driver, assigning sales) | `delivery` | transitions validated by `Delivery::canTransition` | `delivery.status_changed` | PlatformOwnerWriteAuthorizationTest |
| Delivery reassign / POS return / pending | `PATCH /deliveries/{id}/driver`, `POST …/return`, `GET …/pos-pending` | `delivery:edit/read` | `assertAdminOrOwner` (pre-existing) | `delivery` | — | `delivery.driver_reassigned` | existing |
| Territory CRUD + assign | `POST/PATCH /admin/territories…` | `analytics:read` | requests + controller → `canManage('analytics')` | `analytics` | non-technical outlets only | `territory.*` | PlatformOwnerWriteAuthorizationTest |
| Pipeline manual trigger | `POST /admin/pipeline/manual-trigger` | `data_intelligence:read` | `canManage('data_intelligence')` | `data_intelligence` | one active run at a time (409) | pipeline run record | PlatformOwnerWriteAuthorizationTest |
| Credit-limit set | `PUT/POST /admin/outlets/{id}/credit-limit` | `outlets:edit` | `SetCreditLimitRequest` → `canManage('outlets')` | `outlets` | non-technical outlets | `credit_limit.updated` with previous and new value, actor | PlatformOwnerWriteAuthorizationTest |
| Outlet create / update | `POST/PATCH /admin/outlets…` | `outlets:edit` | `canManage('outlets')` | `outlets` | non-technical outlets | `outlet.*` | PlatformOwnerWriteAuthorizationTest |
| Outlet orders / summary / payment-terms read | `GET /admin/outlets/{id}/{orders,summary,payment-terms}` | `outlets:read` | `assertAdminOrOwner` | `outlets` | non-technical outlets | — | PlatformOwnerWriteAuthorizationTest |
| Payment terms update | `PUT/POST /admin/outlets/{id}/payment-terms` | `outlets:edit` | `assertAdminOrOwner` (pre-existing) | `outlets` | — | — | existing |
| Finance role assign / remove | `POST/DELETE /admin/users/{id}/finance-role` | `admin_users:read` | `SetFinanceRoleRequest`/controller → `canManage('admin_users')`; service refuses admin / platform_owner targets (**new**, privilege-escalation guard) | `admin_users` | active users only | `role_assignment_audits` | PlatformOwnerWriteAuthorizationTest |
| Role assignment | `PATCH /admin/users/{id}/role` | `admin_users:read` | `UserPolicy` — platform_owner only (pre-existing, unchanged) | — | — | `user.role_assigned`, `role_assignment_audits`, JWT version bump | existing + PlatformOwnerWriteAuthorizationTest |
| Product CRUD | `/admin/products…` | `admin_products:edit` | none beyond the route | `admin_products` | — | `product.*` | governance test |
| Sales channel CRUD | `/admin/sales-channels…` | `admin_products:edit` | none beyond the route | `admin_products` | — | `sales_channel.*` | governance test |
| Settings read / write | `/admin/settings`, `/admin/payment-methods` | `kasir_settings:read/edit` | whitelisted keys only | `kasir_settings` | — | `settings.updated` with previous values | governance test |
| Payment verify / reject / reverse | `POST /payments/{id}/{verify,reject,reverse}` | `payments_verify:edit`, `payments_reverse:edit` | service rules (reason, reference, idempotency) | `payments_verify`, `payments_reverse` | — | payment + reversal records | `PaymentLifecycle*`, `InvoiceOwnerAuthorizationTest` |
| Audit log read | `GET /admin/audit-logs` | `rbac_matrix:read` | read-only controller; no write routes; model refuses update/delete | `rbac_matrix` | all (admin surface) | — | governance test |
| Stock movement write | `POST /admin/stock-movements` | `admin_products:edit` | ledger rules (no negative balance, idempotency) | `admin_products` | — | `stock.movement` | existing + BD-08 concurrency |

## Not granted to `platform_owner` (kept denied until an owner decision authorizes them)

- Recording a payment on an order (`PaymentService::authorizeOrder`: admin, finance, or the order's outlet).
- Proof-of-delivery upload and GPS location pings (assigned driver or admin).
- WhatsApp catalog on behalf of an outlet, order notifications and message retry (admin).
- Creating a sales visit for another sales user, AI-assistant admin scope, measurement-event ingestion.

These are listed by the tests (`test_recording_a_payment…`, `test_an_owner_cannot_capture_proof_or_location…`, `test_whatsapp_order_notifications…`).

## Separation of duties

Finance keeps read access to invoices and has no approval, cancellation, credit-limit, delivery or payment verification/reversal authority by default. Payment verification and reversal need their own matrix keys; no role gets them through invoice access. Audit records are append-only for the application; actor identification comes from the authenticated user, never from the request.

## Known limits

- `AuditLogService::record` swallows insert failures by design (a failed audit must not break the business write). For financial transactions the audit row is written after the transaction commits; a lost audit row is logged (`audit_log_write_failed`) but not retried. Hardening candidate for Checkpoint E.
- `AuditLog::query()->delete()` (set-based) bypasses model events; a database-level guard is a Checkpoint E.2 item.
