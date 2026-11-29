# Data model and relationships

**AS-IS baseline:** [Laravel migrations](../../apps/api/database/migrations/) and Eloquent models at `649288a`. This is a domain-level inventory, not a complete generated schema. Inspect migrations and deployed schema before data changes. See the [system design](../../SYSTEM_DESIGN.md) for business lifecycles and assumptions.

## Core entity inventory (AS-IS)

| Entity/table | Important attributes / relations | Meaning / status |
|---|---|---|
| `users` | `role`, identity; outlet/supplier/driver profiles | Roles include platform_owner, admin, outlet, supplier, sales, driver, finance |
| `outlets` | `user_id`, `territory_id`, `is_active`, payment terms; optional `credit_limits` | Customer outlet and POS technical seller share entity; `is_pos_seller` foundation |
| `suppliers` | `user_id`, subscription fields, lead time | Supplier catalog owner |
| `products` | `supplier_id`, SKU, barcode, price, `stock_quantity`, active | One current quantity, no movement ledger |
| `orders` | `outlet_id`, `sales_user_id`, status, decimal totals, idempotency key/hash, promotion, `source` | B2B order lifecycle; source column also foundation for POS |
| `order_items` | order/product IDs, name snapshot, quantity, price/subtotal | Item snapshots |
| `order_status_history` | order and transition history | Domain audit trail |
| `invoices` | unique order, outlet, number/date, decimal amounts, status, source | One invoice per order in observed schema |
| `payments` | order, outlet, amount, method string, status, idempotency, receipt reference | No payment-method master or allocation table found |
| `deliveries` | unique order, driver, assigned-by, timestamps, status, proof fields | At most one delivery per order |
| `delivery_status_histories` | delivery status events | Domain audit trail |
| `delivery_location_pings` | delivery location/time | Driver location telemetry |
| `credit_limits` | unique outlet, limit amount | Outlet credit control |
| `promotions` | campaign/eligibility fields | Order promotion |
| `sales_visits`, `sales_targets` | visit/check-in/out, performance targets | Field sales |
| `role_menu_access`, `menu_definitions` | role, menu key, permission level | Database-backed menu RBAC |
| `role_assignment_audits` | role changes | Authorization audit |
| `operational_events` | operational event records | Not a generic audit log |
| `pos_seller_outlets` | singleton technical seller registry | POS foundation; does not create checkout buyer metadata |
| `data_snapshots`, `forecast_*`, `recommendation_*`, replenishment tables | analytical outputs/action workflow | Decision-support domain |
| `whatsapp_messages` | communication status/metadata | External messaging integration |

## Core ERD (AS-IS)

```mermaid
erDiagram
  USERS o|--o{ OUTLETS : associated
  USERS o|--o| SUPPLIERS : associated
  OUTLETS ||--o{ ORDERS : places
  USERS o|--o{ ORDERS : sales_owner
  ORDERS ||--|{ ORDER_ITEMS : contains
  PRODUCTS ||--o{ ORDER_ITEMS : referenced
  ORDERS ||--o| INVOICES : billed
  OUTLETS ||--o{ INVOICES : billed_to
  ORDERS ||--o{ PAYMENTS : paid_by
  OUTLETS ||--o{ PAYMENTS : payer
  ORDERS ||--o| DELIVERIES : fulfilled_by
  USERS ||--o{ DELIVERIES : driver
  SUPPLIERS o|--o{ PRODUCTS : supplies
  OUTLETS ||--o| CREDIT_LIMITS : has
```

## POS extensions

**IMPLEMENTED foundation:** `products.barcode`, order/invoice `source`, `outlets.is_pos_seller`, unique seller registry and RBAC keys. T4 protection code exists at source baseline; test/release status not asserted.

**TO-BE / PROPOSED:** POS metadata buyer outlet, holds/drafts, verification records, refund audit and receipt structures are not present as entities in this inventory. Exact schema must follow confirmed A1–A6 decisions, reconciliation and retention rules. The following is illustrative only, not a proposed migration contract:

```mermaid
erDiagram
  OUTLETS ||--o{ ORDERS : technical_seller
  ORDERS ||--o| POS_METADATA : optional_context
  OUTLETS o|--o{ POS_METADATA : buyer_outlet
  ORDERS ||--o{ ORDER_ITEMS : contains
  ORDERS ||--o| INVOICES : billed
  ORDERS ||--o{ PAYMENTS : paid_by
  ORDERS ||--o| REFUND_AUDIT : proposed_full_refund
  USERS ||--o{ REFUND_AUDIT : proposed_actor
```

## Data integrity and accounting boundaries

- Orders/invoices/payments use decimal monetary storage; service arithmetic uses integer cents and returns decimal strings.
- Order idempotency uses `idempotency_key` plus payload hash.
- Invoice unique per order; delivery unique per order; seller registry enforces one technical seller.
- No inventory movement ledger, payment allocation, payment method master, generic audit log, POS hold/refund records or payment gateway entities were found.
- Existing history/audit-like tables: `order_status_history`, `delivery_status_histories`, `role_assignment_audits`, `operational_events`; each is scoped, not a universal audit stream.
- Do not infer that source fields alone prevent analytics double counting. Verify all query filters, refund accounting period and aggregation semantics.

## Schema change checklist

1. Check deployed migration state and source migrations; never modify an applied migration.
2. Confirm behavior and data ownership with business owners before new financial/inventory fields.
3. Use additive migrations compatible with PostgreSQL and SQLite test configuration.
4. Use foreign keys/indexes/uniqueness only where invariant is confirmed; plan rollback and data migration.
5. Exercise transaction, concurrency, idempotency, analytics and authorization boundaries before release.
