import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import {
  ADMIN_NAVIGATION, LEGACY_REDIRECTS, NAVIGATION_GROUPS, SETTINGS_HUB_LINKS,
  isNavigationItemActive, isNavigationItemVisible, visibleNavigation,
} from './navigation';
import { getDummyMatrix } from '@/dummy/rbac';

const pageExists = (href: string) => existsSync(join(process.cwd(), `src/app${href}/page.tsx`));

describe('navigation contract (approved: 6 groups, 15 items)', () => {
  it('preserves the exact approved group, item, and ordering', () => {
    expect(NAVIGATION_GROUPS.map(({ id, label }) => [id, label])).toEqual([
      ['overview', 'OVERVIEW'], ['master_data', 'MASTER DATA'], ['transactions', 'TRANSAKSI'],
      ['distribution', 'DISTRIBUSI'], ['operations', 'OPERASIONAL'], ['system', 'SYSTEM'],
    ]);
    expect(NAVIGATION_GROUPS.map(({ items }) => items.map(({ id, label }) => [id, label]))).toEqual([
      [['dashboard', 'Dasbor']],
      [['products', 'Produk'], ['sales_channel', 'Sales Channel'], ['customers', 'Outlet / Customer']],
      [['kasir', 'Kasir / POS'], ['orders', 'Pesanan'], ['invoices', 'Invoice'], ['payments', 'Pembayaran']],
      [['inventory', 'Persediaan'], ['delivery', 'Pengiriman']],
      [['sales', 'Sales'], ['worktree', 'Worktree'], ['field_ops', 'Operasi Lapangan']],
      [['settings', 'Pengaturan'], ['audit_logs', 'Audit Log']],
    ]);
    expect(ADMIN_NAVIGATION).toHaveLength(15);
    expect(new Set(ADMIN_NAVIGATION.map(({ id }) => id)).size).toBe(15);
    expect(new Set(ADMIN_NAVIGATION.map(({ label }) => label)).size).toBe(15);
  });

  it('never shows Marketplace, plain Outlet or Cashier as separate entries', () => {
    const labels = ADMIN_NAVIGATION.map(({ label }) => label);
    expect(labels).not.toContain('Marketplace');
    expect(labels).not.toContain('Outlet');
    expect(labels).not.toContain('Cashier');
  });

  it('registers a page for every destination (canonical and admin)', () => {
    for (const entry of ADMIN_NAVIGATION) {
      expect(entry.href).toMatch(/^\//);
      expect(pageExists(entry.href)).toBe(true);
      if (entry.adminHref) expect(pageExists(entry.adminHref)).toBe(true);
    }
    for (const link of SETTINGS_HUB_LINKS) expect(pageExists(link.href)).toBe(true);
  });

  it('has no placeholder modules: every item is backed by a real, permission-gated page', () => {
    expect(ADMIN_NAVIGATION.filter(({ availability }) => availability === 'unavailable')).toEqual([]);
    for (const entry of ADMIN_NAVIGATION) expect(entry.permission).toBeTruthy();
  });

  it('keeps legacy routes as redirects mirrored in next.config.js', () => {
    const config = readFileSync(join(process.cwd(), 'next.config.js'), 'utf8');
    for (const { source, destination } of LEGACY_REDIRECTS) {
      expect(pageExists(destination)).toBe(true);
      expect(config).toContain(`source: '${source}', destination: '${destination}'`);
      expect(pageExists(source)).toBe(false);
    }
  });

  it('uses SVG icon identifiers, not emoji', () => {
    for (const entry of ADMIN_NAVIGATION) expect(entry.icon).toMatch(/^[a-z_]+$/);
  });

  it('shows all 6 groups / 15 items to admin and platform_owner', () => {
    for (const role of ['admin', 'platform_owner']) {
      const groups = visibleNavigation(getDummyMatrix(role), role);
      expect(groups.map(({ label }) => label)).toHaveLength(6);
      expect(groups.flatMap(({ items }) => items)).toHaveLength(15);
    }
  });

  it('does not grant restricted roles POS, inventory, audit or admin tools', () => {
    for (const role of ['outlet', 'sales', 'driver', 'finance', 'supplier']) {
      const ids = visibleNavigation(getDummyMatrix(role), role).flatMap(({ items }) => items.map(({ id }) => id));
      if (role !== 'finance') expect(ids).not.toContain('kasir'); // finance holds read on `kasir` (history)
      expect(ids).not.toContain('inventory');
      expect(ids).not.toContain('audit_logs');
    }
    const outlet = visibleNavigation(getDummyMatrix('outlet'), 'outlet').flatMap(({ items }) => items.map(({ id }) => id));
    expect(outlet).not.toContain('settings');
  });

  it('hides everything without access', () => {
    expect(visibleNavigation(null, null)).toEqual([]);
    const products = ADMIN_NAVIGATION.find(({ id }) => id === 'products')!;
    expect(isNavigationItemVisible(products, { products: 'none' }, 'admin')).toBe(false);
  });

  it('highlights the parent for nested and legacy paths', () => {
    const channel = ADMIN_NAVIGATION.find(({ id }) => id === 'sales_channel')!;
    const customers = ADMIN_NAVIGATION.find(({ id }) => id === 'customers')!;
    expect(isNavigationItemActive(channel, '/sales-channels/42')).toBe(true);
    expect(isNavigationItemActive(channel, '/marketplace')).toBe(true);
    expect(isNavigationItemActive(customers, '/admin/outlets/3')).toBe(true);
    expect(isNavigationItemActive(customers, '/orders')).toBe(false);
  });
});
