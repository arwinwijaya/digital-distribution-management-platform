export type NavigationItem = {
  id: string;
  label: string;
  href: string;
  legacyHref?: string;
  permission?: string;
  availability: 'available' | 'unavailable';
  icon: string;
};

export type NavigationGroup = {
  id: string;
  label: string;
  items: readonly NavigationItem[];
};

const item = (
  id: string,
  label: string,
  href: string,
  icon: string,
  permission?: string,
  options: Pick<NavigationItem, 'availability' | 'legacyHref'> = { availability: 'available' },
): NavigationItem => ({ id, label, href, icon, permission, ...options });

export const NAVIGATION_GROUPS: readonly NavigationGroup[] = [
  { id: 'overview', label: 'OVERVIEW', items: [
    item('dashboard', 'Dasbor', '/dashboard', 'layout_dashboard', 'dashboard'),
  ] },
  { id: 'master_data', label: 'MASTER DATA', items: [
    item('products', 'Produk', '/products', 'package', 'products'),
    item('sales_channel', 'Sales Channel', '/sales-channels', 'store', undefined, { availability: 'unavailable', legacyHref: '/marketplace' }),
    item('customers', 'Outlet / Customer', '/outlets', 'users', 'outlets'),
  ] },
  { id: 'transactions', label: 'TRANSAKSI', items: [
    item('kasir', 'Kasir / POS', '/pos', 'scan_barcode', undefined, { availability: 'unavailable' }),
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
    item('settings', 'Pengaturan', '/settings', 'settings', undefined, { availability: 'unavailable' }),
    item('audit_logs', 'Audit Log', '/audit-logs', 'history', undefined, { availability: 'unavailable' }),
  ] },
];

export const ADMIN_NAVIGATION = NAVIGATION_GROUPS.flatMap(({ items }) => items);

export const LEGACY_NAVIGATION = [
  { id: 'marketplace', href: '/marketplace', permission: 'marketplace' },
] as const;

export function isNavigationItemVisible(
  navigationItem: NavigationItem,
  access: Record<string, string> | null | undefined,
  role: string | null,
): boolean {
  if (navigationItem.availability === 'unavailable') {
    return role === 'admin' || role === 'platform_owner';
  }
  return Boolean(navigationItem.permission && access?.[navigationItem.permission] && access[navigationItem.permission] !== 'none');
}
