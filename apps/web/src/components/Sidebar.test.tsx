/**
 * Sidebar.test.tsx — rendering of the approved navigation contract
 * (src/lib/navigation.ts) with matrix-driven visibility.
 *
 * Visibility comes from `useRbacStore` (hydrated from `GET /auth/me` `data.rbac`
 * or the dummy matrix). The group/item contract itself lives in navigation.test.ts.
 */
import React from 'react';
import '@testing-library/jest-dom';
import { render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';

jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard' }));
jest.mock('next/link', () => {
  const React = require('react');
  return React.forwardRef(function Link(
    { children, href, ...rest }: { children: React.ReactNode; href: string } & Record<string, unknown>,
    ref: React.Ref<HTMLAnchorElement>,
  ) {
    return <a href={href} ref={ref} {...rest}>{children}</a>;
  });
});

let originalFetch: typeof fetch | undefined;

/** Mock `/auth/me` to return BOTH the role and the full rbac map. */
function mockRole(role: string | null): void {
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async () =>
    role === null
      ? ({ ok: false, status: 401, json: async () => ({}) } as Response)
      : ({ ok: true, status: 200, json: async () => ({ data: { role, rbac: getDummyMatrix(role) } }) } as Response),
  );
}

beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
  localStorage.clear();
  localStorage.setItem('ddp_token', 't-token');
});

afterEach(() => {
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
  else delete (globalThis as unknown as { fetch?: unknown }).fetch;
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
});

async function renderSidebar(): Promise<void> {
  const { default: Sidebar } = await import('@/components/Sidebar');
  render(<Sidebar />);
}

const GROUPS = ['OVERVIEW', 'MASTER DATA', 'TRANSAKSI', 'DISTRIBUSI', 'OPERASIONAL', 'SYSTEM'];
const ITEMS = [
  'Dasbor', 'Produk', 'Sales Channel', 'Outlet / Customer', 'Kasir / POS', 'Pesanan', 'Invoice',
  'Pembayaran', 'Persediaan', 'Pengiriman', 'Sales', 'Worktree', 'Operasi Lapangan', 'Pengaturan', 'Audit Log',
];
const hrefFor = (label: string) => screen.getByText(label).closest('a')?.getAttribute('href');
const texts = (selector: string) =>
  Array.from(document.querySelectorAll(selector)).map((node) => node.textContent?.replace('Belum aktif', '').trim());
// Emoji / pictograph ranges (arrows..misc symbols, and surrogate pairs of emoji planes).
const PICTOGRAPH = /[←-⯿]|[\uD83C-\uD83E]/;

describe('Sidebar approved hierarchy', () => {
  it.each(['admin', 'platform_owner'])('renders exactly 6 groups and 15 ordered items for %s', async (role) => {
    mockRole(role);
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Audit Log')).toBeInTheDocument());

    expect(texts('[data-menu-group] h2')).toEqual(GROUPS);
    expect(texts('nav a')).toEqual(ITEMS);
    expect(screen.queryByText('Marketplace')).not.toBeInTheDocument();
    expect(document.querySelectorAll('nav svg[data-icon]')).toHaveLength(15);
    expect(document.querySelector('nav')?.textContent).not.toMatch(PICTOGRAPH);
  });

  it('routes items to canonical pages; admin manages outlets on /admin/outlets', async () => {
    mockRole('admin');
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Sales Channel')).toBeInTheDocument());
    expect(hrefFor('Sales Channel')).toBe('/sales-channels');
    expect(hrefFor('Outlet / Customer')).toBe('/admin/outlets');
    expect(hrefFor('Kasir / POS')).toBe('/pos');
    expect(hrefFor('Persediaan')).toBe('/inventory');
    expect(hrefFor('Pengaturan')).toBe('/settings');
    expect(hrefFor('Audit Log')).toBe('/audit-logs');
    expect(hrefFor('Operasi Lapangan')).toBe('/admin/tracking');
  });

  it('marks the current page and flags unimplemented modules', async () => {
    mockRole('admin');
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Dasbor')).toBeInTheDocument());
    expect(screen.getByText('Dasbor').closest('a')).toHaveAttribute('aria-current', 'page');
    expect(screen.getByText('Kasir / POS').closest('a')).toHaveTextContent('Belum aktif');
    expect(screen.getByText('Pesanan').closest('a')).not.toHaveTextContent('Belum aktif');
  });

  it('keeps the public /outlets route for non-admin roles', async () => {
    mockRole('outlet');
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Outlet / Customer')).toBeInTheDocument());
    expect(hrefFor('Outlet / Customer')).toBe('/outlets');
  });

  it.each(['outlet', 'sales', 'driver', 'finance', 'supplier'])('hides blocked modules and admin tools from %s', async (role) => {
    mockRole(role);
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Worktree')).toBeInTheDocument());
    for (const label of ['Kasir / POS', 'Persediaan', 'Audit Log', 'Marketplace']) {
      expect(screen.queryByText(label)).not.toBeInTheDocument();
    }
  });

  it('shows finance exactly the items the default matrix grants', async () => {
    mockRole('finance');
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Pembayaran')).toBeInTheDocument());
    for (const label of ['Dasbor', 'Invoice', 'Pesanan', 'Produk', 'Outlet / Customer', 'Sales Channel', 'Pengiriman', 'Sales', 'Worktree']) {
      expect(screen.getByText(label)).toBeInTheDocument();
    }
  });

  it.each(['sales', 'driver'])('shows Operasi Lapangan to %s', async (role) => {
    mockRole(role);
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Operasi Lapangan')).toBeInTheDocument());
  });

  it('hides Operasi Lapangan from outlet', async () => {
    mockRole('outlet');
    await renderSidebar();
    await waitFor(() => expect(screen.getByText('Pesanan')).toBeInTheDocument());
    expect(screen.queryByText('Operasi Lapangan')).not.toBeInTheDocument();
  });

  it('collapses to icons with accessible labels and no text', async () => {
    mockRole('admin');
    const { default: Sidebar } = await import('@/components/Sidebar');
    render(<Sidebar collapsed onToggleCollapse={() => undefined} />);
    await waitFor(() => expect(document.querySelectorAll('nav a')).toHaveLength(15));
    expect(screen.getByLabelText('Pesanan')).toHaveAttribute('title', 'Pesanan');
    expect(screen.queryByText('Pesanan')).not.toBeInTheDocument();
    expect(screen.getByLabelText('Perluas sidebar')).toBeInTheDocument();
  });
});

describe('Sidebar dummy parity', () => {
  it('resolves menus from the dummy matrix with zero network', async () => {
    useDummyStore.getState().toggle();
    localStorage.setItem('ddp_role', 'outlet');
    const fetchSpy = jest.fn();
    (globalThis as unknown as { fetch: unknown }).fetch = fetchSpy;

    await renderSidebar();

    await waitFor(() => expect(screen.getByText('Produk')).toBeInTheDocument());
    expect(fetchSpy).not.toHaveBeenCalled();
  });
});
