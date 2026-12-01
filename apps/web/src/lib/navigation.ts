/**
 * Authoritative sidebar navigation contract (see SYSTEM_DESIGN.md → "Navigation contract").
 *
 * The Sidebar renders ONLY from this file. Group order, item order and labels are
 * approved and enforced by `navigation.test.ts`. Do not add a second menu source.
 */
export type NavigationAvailability = 'available' | 'unavailable';

export type NavigationItem = {
  id: string;
  label: string;
  /** Canonical route. */
  href: string;
  /** Route used instead of `href` for admin/platform_owner (e.g. admin outlet management). */
  adminHref?: string;
  /** Previous route kept alive through a redirect in next.config.js. */
  legacyHref?: string;
  /** RBAC menu key(s); visible when ANY listed key is not `none`. */
  permission?: string | readonly string[];
  /**
   * `unavailable` = the module is registered and routable but its capability is not
   * implemented; only admin/platform_owner see it and its page states the blocker.
   */
  availability: NavigationAvailability;
  icon: NavigationIconName;
};

export type NavigationGroup = {
  id: string;
  label: string;
  items: readonly NavigationItem[];
};

export type NavigationIconName =
  | 'layout_dashboard' | 'package' | 'store' | 'users' | 'scan_barcode' | 'shopping_cart'
  | 'receipt' | 'wallet' | 'warehouse' | 'truck' | 'chart' | 'network' | 'map_pin'
  | 'settings' | 'history';

/** Existing admin/analytics tools that no longer have a sidebar entry; reachable from /settings. */
export const SETTINGS_HUB_LINKS = [
  { key: 'admin_users', href: '/admin/users', label: 'Kelola pengguna' },
  { key: 'rbac_matrix', href: '/admin/rbac', label: 'Kelola Akses' },
  { key: 'admin_orders', href: '/admin/orders', label: 'Approval Pesanan' },
  { key: 'admin_products', href: '/admin/products', label: 'Harga Produk' },
  { key: 'admin_promotions', href: '/admin/promotions', label: 'Kelola promosi' },
  { key: 'admin_sales_performance', href: '/admin/sales-performance', label: 'Performa sales' },
  { key: 'driver_roster', href: '/admin/drivers', label: 'Roster Driver' },
  { key: 'analytics', href: '/analytics', label: 'Analitik' },
  { key: 'data_intelligence', href: '/data-intelligence', label: 'Data Intelligence' },
  { key: 'operations', href: '/operations', label: 'Operasi' },
  { key: 'ai_experiments', href: '/admin/ai-experiments', label: 'Eksperimen AI' },
] as const;

const SETTINGS_KEYS = SETTINGS_HUB_LINKS.map(({ key }) => key);

const item = (
  id: string,
  label: string,
  href: string,
  icon: NavigationIconName,
  permission?: string | readonly string[],
  options: Partial<Pick<NavigationItem, 'availability' | 'legacyHref' | 'adminHref'>> = {},
): NavigationItem => ({ id, label, href, icon, permission, availability: 'available', ...options });

export const NAVIGATION_GROUPS: readonly NavigationGroup[] = [
  { id: 'overview', label: 'OVERVIEW', items: [
    item('dashboard', 'Dasbor', '/dashboard', 'layout_dashboard', 'dashboard'),
  ] },
  { id: 'master_data', label: 'MASTER DATA', items: [
    item('products', 'Produk', '/products', 'package', 'products'),
    item('sales_channel', 'Sales Channel', '/sales-channels', 'store', 'marketplace', { legacyHref: '/marketplace' }),
    item('customers', 'Outlet / Customer', '/outlets', 'users', 'outlets', { adminHref: '/admin/outlets' }),
  ] },
  { id: 'transactions', label: 'TRANSAKSI', items: [
    item('kasir', 'Kasir / POS', '/pos', 'scan_barcode', 'kasir', { availability: 'unavailable' }),
    item('orders', 'Pesanan', '/orders', 'shopping_cart', 'orders'),
    item('invoices', 'Invoice', '/invoices', 'receipt', 'invoices'),
    item('payments', 'Pembayaran', '/payments', 'wallet', 'payments'),
  ] },
  { id: 'distribution', label: 'DISTRIBUSI', items: [
    item('inventory', 'Persediaan', '/inventory', 'warehouse', undefined, { availability: 'unavailable' }),
    item('delivery', 'Pengiriman', '/delivery', 'truck', 'delivery'),
  ] },
  { id: 'operations', label: 'OPERASIONAL', items: [
    item('sales', 'Sales', '/sales', 'chart', 'sales'),
    item('worktree', 'Worktree', '/worktree', 'network', 'worktree'),
    item('field_ops', 'Operasi Lapangan', '/admin/tracking', 'map_pin', 'field_ops'),
  ] },
  { id: 'system', label: 'SYSTEM', items: [
    item('settings', 'Pengaturan', '/settings', 'settings', SETTINGS_KEYS),
    item('audit_logs', 'Audit Log', '/audit-logs', 'history', undefined, { availability: 'unavailable' }),
  ] },
];

export const ADMIN_NAVIGATION = NAVIGATION_GROUPS.flatMap(({ items }) => items);

/** Legacy path -> canonical path. Mirrored by `redirects()` in next.config.js (asserted by test). */
export const LEGACY_REDIRECTS = [
  { source: '/marketplace', destination: '/sales-channels' },
] as const;

const FULL_ACCESS_ROLES = ['admin', 'platform_owner'];

function permissionList(permission: NavigationItem['permission']): readonly string[] {
  if (!permission) return [];
  return typeof permission === 'string' ? [permission] : permission;
}

export function isNavigationItemVisible(
  navigationItem: NavigationItem,
  access: Record<string, string> | null | undefined,
  role: string | null,
): boolean {
  if (navigationItem.availability === 'unavailable') {
    return role !== null && FULL_ACCESS_ROLES.includes(role);
  }
  return permissionList(navigationItem.permission).some((key) => {
    const level = access?.[key];
    return Boolean(level) && level !== 'none';
  });
}

export function resolveNavigationHref(navigationItem: NavigationItem, role: string | null): string {
  return navigationItem.adminHref && role !== null && FULL_ACCESS_ROLES.includes(role) ? navigationItem.adminHref : navigationItem.href;
}

/** True when `pathname` is the item's route (canonical, admin or legacy) or a nested detail page. */
export function isNavigationItemActive(navigationItem: NavigationItem, pathname: string): boolean {
  return [navigationItem.href, navigationItem.adminHref, navigationItem.legacyHref]
    .filter((href): href is string => Boolean(href))
    .some((href) => pathname === href || pathname.startsWith(`${href}/`));
}

/** Groups with only the items the caller may see; empty groups are dropped. */
export function visibleNavigation(
  access: Record<string, string> | null | undefined,
  role: string | null,
): NavigationGroup[] {
  return NAVIGATION_GROUPS
    .map((group) => ({ ...group, items: group.items.filter((entry) => isNavigationItemVisible(entry, access, role)) }))
    .filter((group) => group.items.length > 0);
}
