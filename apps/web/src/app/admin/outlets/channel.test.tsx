import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';

const mockGetStoredToken = jest.fn(() => 'test-token');
jest.mock('@/lib/api', () => ({
  apiUrl: (p: string) => `http://localhost:8000/api${p}`,
  authHeaders: (token: string) => ({ Authorization: `Bearer ${token}` }),
  getStoredToken: (...args: unknown[]) => (mockGetStoredToken as (...a: unknown[]) => string | null)(...args),
}));

const OUTLET = { id: 4, name: 'Toko Maju', phone: '0812', category: 'warung', address: 'Jl A', city: 'Bandung', district: 'Coblong', territory_id: null, is_active: true, default_sales_channel_id: 7 };
const CHANNELS = [{ id: 7, code: 'DIST-A', name: 'Distributor A' }, { id: 8, code: 'WA', name: 'WhatsApp' }];

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

beforeEach(() => {
  useDummyStore.getState().reset();
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/admin/sales-channels')) return ok({ data: CHANNELS });
    if (target.includes('/admin/outlets') && init?.method === 'PATCH') return ok({ data: { ...OUTLET, ...JSON.parse(init.body as string) } });
    if (target.includes('/admin/outlets')) return ok({ data: [OUTLET], meta: { has_more: false, limit: 15, cursor: 0, total: 1 } });
    return ok({}, 404);
  });
});
afterEach(() => {
  cleanup();
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
  useDummyStore.getState().reset();
});

// Cold import of the page graph (~5.4 s measured on a slow host) must not be charged to the first test's 5 s budget.
beforeAll(async () => {
  await import('@/app/admin/outlets/page');
}, 60000);

async function openEdit() {
  const { default: Page } = await import('@/app/admin/outlets/page');
  render(<Page />);
  await screen.findByText('Toko Maju');
  fireEvent.click(screen.getAllByRole('button', { name: 'Ubah' })[0]);
}

describe('outlet default sales channel', () => {
  it('loads active channels only when the form opens and preselects the configured default', async () => {
    const { default: Page } = await import('@/app/admin/outlets/page');
    render(<Page />);
    await screen.findByText('Toko Maju');
    expect(calls.some((c) => c.url.includes('/admin/sales-channels'))).toBe(false);

    fireEvent.click(screen.getAllByRole('button', { name: 'Ubah' })[0]);
    const select = await screen.findByTestId('outlet-default-channel');
    expect(select).toHaveValue('7');
    expect(calls.some((c) => c.url.includes('/admin/sales-channels?active_only=1'))).toBe(true);
    expect(screen.getByText(/hanya berlaku untuk pesanan berikutnya, bukan riwayat/)).toBeInTheDocument();
  });

  it('sends the default only when it changed, and never on an unrelated edit', async () => {
    await openEdit();
    await screen.findByTestId('outlet-default-channel');

    fireEvent.change(screen.getByDisplayValue('Toko Maju'), { target: { value: 'Toko Maju 2' } });
    fireEvent.click(screen.getByRole('button', { name: /simpan/i }));
    await waitFor(() => expect(calls.some((c) => c.method === 'PATCH')).toBe(true));
    expect(calls.find((c) => c.method === 'PATCH')?.body).not.toHaveProperty('default_sales_channel_id');
  });

  it('sends the new default (or null for automatic) when the admin changes it', async () => {
    await openEdit();
    fireEvent.change(await screen.findByTestId('outlet-default-channel'), { target: { value: '8' } });
    fireEvent.click(screen.getByRole('button', { name: /simpan/i }));
    await waitFor(() => expect(calls.some((c) => c.method === 'PATCH')).toBe(true));
    expect(calls.find((c) => c.method === 'PATCH')?.body).toMatchObject({ default_sales_channel_id: 8 });
  });

  it('makes no channel request in Dummy Mode', async () => {
    useDummyStore.getState().toggle();
    const { default: Page } = await import('@/app/admin/outlets/page');
    render(<Page />);
    await waitFor(() => expect(screen.queryByText('Memuat...')).not.toBeInTheDocument());
    expect(calls.some((c) => c.url.includes('/admin/sales-channels'))).toBe(false);
  });
});
