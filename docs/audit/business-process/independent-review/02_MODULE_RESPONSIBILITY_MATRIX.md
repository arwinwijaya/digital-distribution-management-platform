# 02 - Module responsibility matrix

Baseline: the approved six-group, fifteen-item sidebar (`apps/web/src/lib/navigation.ts`, SYSTEM_DESIGN section 6.1) is preserved. Roles use the default `RbacMatrixSeeder` matrix; operators can edit it, so production may differ (NOT VERIFIED). "Req. key" is the RBAC key that makes the item visible. KPIs are candidates (PROPOSED) unless stated. Findings are in `03_BUSINESS_PROCESS_GAP_ANALYSIS.md`; evidence in `evidence/`.

## 1. The fifteen menus

| # | Group / menu | Business purpose | Primary users | Boundary | Inputs | Outputs | Upstream | Downstream | Data owned | Transactional responsibility | Req. key | Candidate KPIs | Overlap | Label |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | OVERVIEW / Dasbor | Role-appropriate summary of sales, collections, receivables | admin, owner, finance, outlet | Read-only reporting | orders, payments, invoices | KPI cards, trend, top outlets | Kasir, Pesanan, Pembayaran, Invoice | decisions only | none (derived) | none | `dashboard` | POS vs B2B revenue, cash collected, receivable aging | Analitik hub page; Pembayaran totals | IMPROVE |
| 2 | MASTER DATA / Produk | Catalogue, price, barcode | admin (edit); outlet, supplier, sales (read) | Product master and price | sku, price, barcode, stock (opening) | product, price history | none | Kasir, Pesanan, Persediaan | product master | product and price CRUD, audited | `products` (edit via `admin_products`) | active products, price changes | Persediaan shares `admin_products` | KEEP |
| 3 | MASTER DATA / Sales Channel | Sales-source master plus the supplier/product marketplace view | admin; outlet, supplier read | Channel master, outlet default channel | code, name, type | channel on each order | outlet default channel | Pesanan, Kasir (`SalesChannelResolver`) | channel master | channel CRUD (deactivate when referenced) | `marketplace` | revenue by channel, unattributed orders | name collides with "Sales" and with marketplace catalogue | IMPROVE |
| 4 | MASTER DATA / Outlet / Customer | Customer master, credit limit, terms, territory | admin, owner; sales, finance read | Customer record, not orders | outlet data, coordinates, territory | outlet record, score, credit view | none | Pesanan, Invoice, Sales, Pengiriman | outlet master, credit limit | outlet CRUD, credit limit (audited, BD-07) | `outlets` | active outlets, credit utilization, overdue per outlet | Sales (territory), Sales Channel (default channel) | FIX |
| 5 | TRANSAKSI / Kasir / POS | Counter sale, full refund (D1-D8) | cashier (admin/owner today), finance read | Checkout, receipt, void, refund | barcode/SKU, tender, buyer, fulfillment | order, invoice, payment, stock movement, receipt | Produk, Persediaan, Pengaturan | Dasbor, Persediaan, Pengiriman | POS orders (technical seller outlet) | atomic checkout and refund (writes behind `POS_WRITES_ENABLED`) | `kasir`, `kasir_verify`, `kasir_refund` | POS revenue, refund rate, average ticket, cash variance | Pesanan (same `orders` table, `source=pos`) | KEEP (+IMPROVE) |
| 6 | TRANSAKSI / Pesanan | B2B order lifecycle | outlet, admin, sales, finance read | create, approve, cancel | cart, outlet, idempotency key | order, invoice, stock deduction | Produk, Outlet, credit | Pengiriman, Invoice, Pembayaran | B2B orders | create / approve / cancel with BD-08 compensation | `orders` (approve `admin_orders`) | orders by status, approval lead time, cancel rate | Worktree (guide), Sales (order entry) | IMPROVE |
| 7 | TRANSAKSI / Invoice | Billing document and balance | finance, admin, outlet | read, PDF, reminders; template via admin | order, payments | invoice, PDF, balance | Pesanan (approval), POS checkout | Pembayaran | invoices | creation is tied to approval/checkout | `invoices` | issued, overdue rate, DSO | Dasbor finance cards | IMPROVE |
| 8 | TRANSAKSI / Pembayaran | B2B payment record, verify, reverse | finance, admin, outlet | record, verify, reject, reverse (maker-checker); POS excluded | amount, proof, reference | payment status, reversal | Invoice, Pesanan | Dasbor collections, credit | payments | verification and reversal under own keys | `payments`, `payments_verify`, `payments_reverse` | verified vs pending value, reversal rate, verification lead time | POS payments sit in the POS ledger | KEEP (+IMPROVE) |
| 9 | DISTRIBUSI / Persediaan | Stock balance and ledger | admin, owner | balances, manual in/out/adjust | stock movements | balance, ledger | Produk | Kasir, Pesanan, refunds | stock balance and ledger | stock writes with idempotency and no negative balance | `admin_products` | stock value, low stock, ledger-vs-balance variance | key coupled to Produk price/channel CRUD | IMPROVE |
| 10 | DISTRIBUSI / Pengiriman | Delivery assignment and status | admin, driver, sales | assign, status, proof; POS return | order, driver | delivery status, proof, pings | Pesanan, POS delivery | Invoice and payments (via `Delivered`), Operasi Lapangan | deliveries | validated status transitions | `delivery` (writes via `canManage`) | on-time rate, failed rate, lead time | Operasi Lapangan (map) | IMPROVE |
| 11 | OPERASIONAL / Sales | Rep visits, territory-bound orders, own performance | sales; admin view | visits, orders, performance (targets via admin) | visit, territory outlets, orders | visit log, orders, achievement % | Outlet, Territory, Targets | Pesanan, Dasbor | sales activity | visit state; orders via the shared service | `sales` (targets `admin_sales_performance`) | visits per day, hit rate, revenue vs target | Outlet, Worktree, Operasi Lapangan (GPS) | FIX |
| 12 | OPERASIONAL / Worktree | Order-process guide | all roles | static diagram with links | none | role-highlighted stages | links only | links only | none | none | `worktree` | none (stage counts only if integrated) | Pesanan, Pengiriman, Pembayaran | SIMPLIFY |
| 13 | OPERASIONAL / Operasi Lapangan | Live location of one delivery | admin, owner (sales/driver see the menu but get 403) | read-only map | driver pings | last position, history | Pengiriman pings | none | none | none | `field_ops` | active drivers, ping staleness | Pengiriman; Sales visits | IMPROVE |
| 14 | SYSTEM / Pengaturan | Company, receipt, POS fee, payment methods; hub to admin tools | admin, owner | whitelisted settings and links | 7 settings keys, payment methods | receipt header/footer, POS fee | none | Kasir, Invoice identity (duplicated) | settings | settings update (audited with previous value) | any hub key or `kasir_settings` | settings changes per period | Invoice template identity | KEEP / SIMPLIFY |
| 15 | SYSTEM / Audit Log | Immutable record of sensitive actions | admin, owner | read-only, filter | audit events | event list | all audited modules | none | audit records | none | `rbac_matrix` (read) | privileged changes per week, denied attempts | RBAC admin (key coupling) | IMPROVE |

## 2. Capabilities that have no menu of their own

| Capability | Where it lives | Business responsibility | Observation |
|---|---|---|---|
| Credit and receivables | Outlet (limit), Pesanan (check), Pembayaran/Invoice (settlement), Dasbor (exposure) | Limit assignment, consumption at order creation, restoration on cancel/reversal | Strong mechanics; no admin UI for limits or terms, no aging report, no overdue effect on credit (A-13..A-16). |
| Stock ledger | Persediaan (`stock_movements`) | Append-only record of every balance change | Core is sound; no runtime reconciliation (C-11). |
| Territories | Pengaturan hub (API only) | Sales and outlet territory | No web page; nothing assigns a rep to a territory (R-SALES-01). |
| RBAC matrix | Pengaturan hub | Who may do what | Strong (BD-07); no approval for SoD-critical cells (R-RBAC-02). |
| Dummy Mode | Topbar toggle | Simulated context with zero network | Real isolation; indicator is small (R-DUM-01). |
| Hidden pages | `/supply-chain`, `/ai-actions` | Dropped from the sidebar | Reachable by URL, still permission-gated (R-SET-03). |

## 3. Overlap verdicts

| Pair | Verdict |
|---|---|
| Sales vs Outlet | No duplication. Sales consumes outlets; Outlet owns master, credit and terms. |
| Sales vs Sales Channel | Different concepts that share a word. Channel is an order attribute, not a rep attribute. Add helper text. |
| Sales vs Pesanan | Intentional single order-creation path (`OrderCreationService`). |
| Worktree vs Pesanan / Pengiriman / Pembayaran | Worktree holds no data; it only links. Purpose needs a decision (R-WT-01). |
| Operasi Lapangan vs Pengiriman | Boundary is clear (map versus lifecycle). A merge is not justified. |
| Marketplace catalogue vs Sales Channel | Same page and same permission key today (A-07). SYSTEM_DESIGN section 17 says the catalogue is not a sales channel; separating them is a labelling and page-structure change, not a navigation change. |
| Persediaan vs Produk | Separate responsibilities, but one permission key (`admin_products`) means inventory edit cannot be granted without price/channel edit. |

## 4. Responsibility conclusions

1. Every one of the fifteen menus has a distinct business purpose except Worktree, whose purpose today is documentation, not operation.
2. Data ownership is clear for master data, orders, payments, stock and audit. It is **not** clear for company identity (stored in `app_settings` and in the invoice template) or for "receivable" (three definitions).
3. The sidebar follows business workflows, not database tables. The only structural friction is that daily admin tasks (approving orders) sit two clicks away in the Pengaturan hub; the recommended response is a badge inside the existing item, not a new menu (R-NAV-01).
4. No regrouping is recommended. See `10_FINAL_BUSINESS_PROCESS_REVIEW.md`.
