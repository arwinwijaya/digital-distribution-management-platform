import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { ADMIN_NAVIGATION, NAVIGATION_GROUPS } from './navigation';

describe('administrator navigation contract', () => {
  it('preserves the exact approved group, item, and ordering contract', () => {
    expect(NAVIGATION_GROUPS.map(({ label }) => label)).toEqual([
      'OVERVIEW', 'MASTER DATA', 'TRANSAKSI', 'DISTRIBUSI', 'OPERASIONAL', 'SYSTEM',
    ]);
    expect(NAVIGATION_GROUPS.map(({ items }) => items.map(({ label }) => label))).toEqual([
      ['Dasbor'],
      ['Produk', 'Sales Channel', 'Outlet / Customer'],
      ['Kasir / POS', 'Pesanan', 'Invoice', 'Pembayaran'],
      ['Persediaan', 'Pengiriman'],
      ['Sales', 'Worktree', 'Operasi Lapangan'],
      ['Pengaturan', 'Audit Log'],
    ]);
    expect(ADMIN_NAVIGATION).toHaveLength(15);
    expect(new Set(ADMIN_NAVIGATION.map(({ id }) => id)).size).toBe(15);
  });

  it('registers every canonical destination without claiming incomplete modules work', () => {
    for (const item of ADMIN_NAVIGATION) {
      expect(item.href).toMatch(/^\//);
      expect(existsSync(join(process.cwd(), `src/app${item.href}/page.tsx`))).toBe(true);
    }
    expect(ADMIN_NAVIGATION.filter(({ availability }) => availability === 'unavailable').map(({ label }) => label)).toEqual([
      'Sales Channel', 'Kasir / POS', 'Persediaan', 'Pengaturan', 'Audit Log',
    ]);
  });

  it('preserves Marketplace as a legacy route and does not label its page a sales channel', () => {
    const salesChannel = ADMIN_NAVIGATION.find(({ id }) => id === 'sales_channel');
    expect(salesChannel).toMatchObject({ href: '/sales-channels', availability: 'unavailable', legacyHref: '/marketplace' });
    expect(existsSync(join(process.cwd(), 'src/app/marketplace/page.tsx'))).toBe(true);
  });

  it('uses accessible SVG icon identifiers instead of decorative emoji', () => {
    for (const item of ADMIN_NAVIGATION) {
      expect(item.icon).toMatch(/^[a-z_]+$/);
    }
  });
});
