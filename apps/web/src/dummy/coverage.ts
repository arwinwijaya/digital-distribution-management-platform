/**
 * Dummy Mode coverage registry (DM-2): an explicit classification of EVERY module in the navigation and the settings
 * hub. A test fails when a module is added without an entry, so coverage can never silently drift.
 *
 * - `simulated`: reads AND writes run against the shared in-memory simulation, with the live business rules.
 * - `derived`: reads derive from the shared simulation (they move when other modules change); writes, if any, are the
 *   older single-module mutators or are not offered.
 * - `read-only`: simulated reads only; writes are refused locally (`DUMMY_WRITE_BLOCKED_MESSAGE`).
 * - `blocked`: no simulation. The central network guard stops every request, so the page shows a notice and no
 *   operational data is ever read or written.
 */
export type CoverageStatus = 'simulated' | 'derived' | 'read-only' | 'blocked';
export type Op = 'yes' | 'no' | 'n/a';

export type CoverageEntry = {
  /** Navigation item id or settings-hub key. */
  key: string;
  label: string;
  route: string;
  status: CoverageStatus;
  read: Op; create: Op; update: Op; correction: Op;
  /** Modules whose state this one reads or writes in the shared simulation. */
  sync: readonly string[];
  note: string;
};

const E = (key: string, label: string, route: string, status: CoverageStatus, ops: [Op, Op, Op, Op], sync: readonly string[], note: string): CoverageEntry => ({
  key, label, route, status, read: ops[0], create: ops[1], update: ops[2], correction: ops[3], sync, note,
});

export const DUMMY_COVERAGE: readonly CoverageEntry[] = [
  // Navigation
  E('dashboard', 'Dasbor', '/dashboard', 'derived', ['yes', 'n/a', 'n/a', 'n/a'], ['kasir', 'payments', 'orders', 'delivery', 'invoices'], 'Aggregates are rebuilt from the simulated rows after every POS, payment and delivery change.'),
  E('products', 'Produk', '/products', 'derived', ['yes', 'n/a', 'n/a', 'n/a'], ['admin_products', 'kasir', 'inventory'], 'Public catalogue derived from the shared products: real stock, deactivated products hidden, no barcode field (like the live public API).'),
  E('sales_channel', 'Sales Channel', '/sales-channels', 'simulated', ['yes', 'yes', 'yes', 'yes'], ['kasir'], 'CRUD over simulated channels; a channel used by a simulated sale is deactivated instead of deleted.'),
  E('customers', 'Outlet / Customer', '/outlets', 'simulated', ['yes', 'yes', 'yes', 'n/a'], ['orders', 'dashboard'], 'Existing dummy outlet create/update (admin/outlets). Territories and credit limits are part of the outlet record.'),
  E('kasir', 'Kasir / POS', '/pos', 'simulated', ['yes', 'yes', 'yes', 'yes'], ['inventory', 'invoices', 'payments', 'delivery', 'audit_logs', 'dashboard'], 'Checkout (cash/non-cash, delivery fee), receipt, history, void, full refund with returned-goods caps.'),
  E('orders', 'Pesanan', '/orders', 'simulated', ['yes', 'yes', 'n/a', 'n/a'], ['invoices', 'payments', 'delivery', 'dashboard'], 'Outlet order creation posts order, invoice and delivery. Offline queue is never used in Dummy Mode.'),
  E('invoices', 'Invoice', '/invoices', 'derived', ['yes', 'n/a', 'n/a', 'n/a'], ['kasir', 'payments', 'orders'], 'Balances follow simulated payments (verify/reverse) and POS sales.'),
  E('payments', 'Pembayaran', '/payments', 'simulated', ['yes', 'yes', 'yes', 'yes'], ['invoices', 'audit_logs', 'dashboard'], 'Record, verify, reject, reverse with maker-checker, trusted cash by finance, invoice recomputation.'),
  E('inventory', 'Persediaan', '/inventory', 'simulated', ['yes', 'yes', 'n/a', 'yes'], ['kasir', 'audit_logs'], 'Balances and movements over the shared stock; stock in/out/adjustment; POS sales and refunds appear as movements.'),
  E('delivery', 'Pengiriman', '/delivery', 'simulated', ['yes', 'yes', 'yes', 'yes'], ['kasir', 'orders', 'audit_logs'], 'B2B dummy deliveries plus the POS dispatcher board (assign, reassign, start, fail, record returned goods).'),
  E('sales', 'Sales', '/sales', 'derived', ['yes', 'yes', 'n/a', 'n/a'], ['orders', 'dashboard'], 'Existing dummy visit scheduling and check-in/out; orders feed the dashboard.'),
  E('worktree', 'Worktree', '/worktree', 'read-only', ['yes', 'no', 'no', 'no'], [], 'Derived from the seeded territories and outlets.'),
  E('field_ops', 'Operasi Lapangan', '/admin/tracking', 'read-only', ['yes', 'no', 'no', 'no'], ['delivery'], 'Seeded field-ops data; writes refused.'),
  E('settings', 'Pengaturan', '/settings', 'simulated', ['yes', 'n/a', 'yes', 'n/a'], ['kasir', 'audit_logs'], 'Company/receipt settings, POS delivery fee and payment methods drive the POS simulation.'),
  E('audit_logs', 'Audit Log', '/audit-logs', 'simulated', ['yes', 'n/a', 'n/a', 'n/a'], ['kasir', 'payments', 'inventory', 'delivery', 'sales_channel', 'settings'], 'Shows the audit events produced by simulated actions (never real events).'),
  // Settings hub
  E('admin_users', 'Kelola pengguna', '/admin/users', 'simulated', ['yes', 'n/a', 'yes', 'n/a'], ['rbac_matrix'], 'Existing dummy role assignment.'),
  E('rbac_matrix', 'Kelola Akses', '/admin/rbac', 'simulated', ['yes', 'n/a', 'yes', 'n/a'], [], 'In-memory matrix edits (local to the simulation, lost on reload); never persisted, never touches real permissions or tokens. No simulated audit event for matrix edits yet.'),
  E('admin_orders', 'Approval Pesanan', '/admin/orders', 'simulated', ['yes', 'n/a', 'yes', 'n/a'], ['orders', 'sales_channel', 'audit_logs', 'dashboard'], 'Approval queue over the shared orders (New -> Confirmed, history, audit), channel column/filter and the audited channel override. Live Mode has no reject action on this page, so none is simulated; credit/stock checks are not re-run because dummy B2B orders do not track them.'),
  E('admin_products', 'Harga Produk', '/admin/products', 'simulated', ['yes', 'yes', 'yes', 'yes'], ['kasir', 'inventory'], 'Existing dummy product create/edit/price/deactivate feed the POS catalogue and inventory.'),
  E('admin_promotions', 'Kelola promosi', '/admin/promotions', 'simulated', ['yes', 'yes', 'yes', 'yes'], [], 'Existing dummy promotion CRUD and broadcast (no real message is sent).'),
  E('admin_sales_performance', 'Performa sales', '/admin/sales-performance', 'derived', ['yes', 'n/a', 'n/a', 'n/a'], ['orders'], 'Derived aggregates.'),
  E('driver_roster', 'Roster Driver', '/admin/drivers', 'simulated', ['yes', 'yes', 'yes', 'yes'], ['delivery', 'kasir'], 'Roster CRUD over driverProfiles; the POS delivery board assigns from this same roster (available drivers only).'),
  E('analytics', 'Analitik', '/analytics', 'derived', ['yes', 'n/a', 'n/a', 'n/a'], ['kasir', 'payments', 'orders'], 'Derived aggregates.'),
  E('data_intelligence', 'Data Intelligence', '/data-intelligence', 'derived', ['yes', 'yes', 'n/a', 'n/a'], [], 'Derived aggregates; funnel events are recorded in memory.'),
  E('operations', 'Operasi', '/operations', 'derived', ['yes', 'n/a', 'n/a', 'n/a'], ['orders', 'delivery'], 'Derived operational metrics.'),
  E('ai_experiments', 'Eksperimen AI', '/admin/ai-experiments', 'read-only', ['yes', 'no', 'no', 'no'], [], 'Seeded data only.'),
  E('kasir_settings', 'Pengaturan Kasir', '/settings', 'simulated', ['yes', 'n/a', 'yes', 'n/a'], ['kasir'], 'Same panel as settings.'),
  // Registered pages outside the navigation and the hub
  E('admin_ai_actions', 'AI Actions', '/admin/ai-actions', 'blocked', ['no', 'no', 'no', 'no'], [], 'NOT SIMULATED (open DM-3 item): recommendation actions list/approve/reject/execute use raw fetch and a rich model; blocked with a notice and no request. No AI call is ever made in Dummy Mode.'),
  E('admin_invoice_template', 'Template Invoice', '/admin/invoice-template', 'blocked', ['no', 'no', 'no', 'no'], [], 'NOT SIMULATED (open DM-3 item): template editor and preview are blocked with a notice; real template settings are never touched.'),
  E('admin_supply_chain', 'Supply Chain', '/admin/supply-chain', 'blocked', ['no', 'no', 'no', 'no'], [], 'NOT SIMULATED (open DM-3 item): replenishment plans (generate/approve/execute) are blocked with a notice. Supplier performance remains derived under Analitik. The credit-limit API has no admin UI in Live Mode, so there is no editor to simulate; limits shown elsewhere derive from shared invoices.'),
];

export const coverageFor = (key: string): CoverageEntry | undefined => DUMMY_COVERAGE.find((entry) => entry.key === key);
