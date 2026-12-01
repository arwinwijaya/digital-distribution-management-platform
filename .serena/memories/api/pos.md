# POS (cashier) domain invariants

- Orders `source=pos` are a separate ledger from B2B (`PosOrderNotB2bException`, stable 409 `b2b_order_required`). Order is `Paid` from checkout; nothing financial changes afterwards except an immutable `pos_refunds` row.
- Checkout (`PosCheckoutService`): server prices/totals in integer cents; one idempotent sale per `pos:{user}:{key}`; stock via `StockLedgerService`; non-cash (D6) needs `kasir_verify`, a reference and amount == full server total.
- Delivery (POS-2): `fulfillment=delivery` + `delivery{...}`; fee comes ONLY from settings (`pos_delivery_fee_mode` unconfigured|free|fixed); `unconfigured` refuses delivery (never free); client fee prohibited; fee frozen in `pos_delivery_details`. Delivery rides the shared `deliveries` table; `PosDeliveryService` owns POS eligibility, restock cap and returned-goods facts. Completion never changes the POS order status.
- Lock order for POS delivery/refund: order first, then delivery/products (products by ascending id). Tests: `PosDeliveryConcurrencyTest`, `PosRefundConcurrencyTest` (PostgreSQL).
- Refund (`PosRefundService`): full only, once per order; restock only units stated returned (default 0), capped by confirmed saleable quantities after a failed delivery; blocked while the delivery is in progress; returned-goods record never moves stock (single stock path = the refund).
- Reporting: sale and collection restate the original period on refund (D8); B2B reversal posts in its own period.
