# Authorization (BD-07), B2B cancellation ledger (BD-08), audit immutability

## Authorization
- `rbac:<menu>:<level>` middleware reads `role_menu_access` per request (revocation is immediate). Seeder defaults: `RbacMatrixSeeder`.
- `FinanceAuthorizationService::canManage/assertCanManage(User, menuKey)`: admin => true; platform_owner => only if its `role_menu_access` level for that menu is >= `edit`; every other role => false. No hardcoded owner bypass.
- Reads use `isAdminOrOwner`/`assertAdminOrOwner` (the matrix still gates). A read grant never implies write.
- Governing menu keys per write: orders approve `admin_orders`, cancel `orders`, delivery `delivery`, territory `analytics`, pipeline `data_intelligence`, credit limit and outlets `outlets`, finance roles `admin_users`, settings `kasir_settings`, products `admin_products`. Full table: `docs/audit/business-process/14_AUTHORIZATION_MATRIX.md`.
- `FinanceRoleService::assign` refuses to assign admin/platform_owner (422). Do not widen owner authority to payment recording, proof/location, WhatsApp, visits for others or AI admin scope without an owner decision.
- Frontend parity: pages must not hide owner-allowed actions; the six-group/fifteen-item sidebar is a contract.

## B2B cancellation inventory (BD-08)
- `stock_movements` is append-only. Compensation = new `order_cancellation` rows with `reverses_movement_id` pointing at each original `order_deduction`; unique index => at most one compensation per original row, even under races (idempotent).
- `StockLedgerService::compensateOrderDeductions(orderId, userId, reason)`; called from `InvoiceService::cancelOrder` inside the single cancellation transaction. Quantity restored comes from the ledger history, never from order items.
- Goods already dispatched/delivered are refused with 409 (no B2B return workflow exists; do not invent one). Deduction at order creation is the reservation. POS refund path is separate and untouched.
- Lock order contract: products are locked in ascending id in BOTH order creation (`reservePreparedProducts` usort) and compensation, to prevent deadlocks.
- Proven on PostgreSQL by `tests/Feature/Concurrency/B2bOrderCancellationConcurrencyTest`.

## Audit log
- Append-only: no HTTP write surface; model `booted()` throws on update/delete; DB triggers (PostgreSQL plpgsql, SQLite) refuse UPDATE/DELETE except the FK ON DELETE SET NULL of a user removal. In PG tests wrap refused statements in `DB::transaction` (savepoint) so the test transaction is not aborted.
- `AuditLogService::record` swallows insert failures by design.
