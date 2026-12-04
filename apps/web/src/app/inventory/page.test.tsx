import React from 'react';
import '@testing-library/jest-dom';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { installDummy } from '@/dummy/install';
import { simAudit } from '@/dummy/sim-store';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import InventoryPage from './page';
import AuditLogsPage from '../audit-logs/page';

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;

const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;
const META = { page: 1, limit: 25, total: 1, has_more: false };

function mockApi() {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/admin/inventory')) return ok({ data: [{ id: 3, name: 'Gula', sku: 'GL-1', barcode: null, stock_quantity: 4, is_active: true }], meta: META });
    if (target.includes('/admin/stock-movements') && init?.method === 'POST') return ok({ data: { id: 1, type: 'stock_in', balance_after: 14, product_id: 3, quantity_change: 10, reference_type: null, reference_id: null, reason: 'x', created_at: '2026-12-01T00:00:00Z' } }, 201);
    if (target.includes('/admin/stock-movements')) return ok({ data: [{ id: 1, product_id: 3, type: 'order_deduction', quantity_change: -2, balance_after: 4, reference_type: 'order', reference_id: 9, reason: 'Pesanan ORD-9', created_at: '2026-12-01T00:00:00Z', product: { id: 3, name: 'Gula', sku: 'GL-1' }, user: null }], meta: META });
    if (target.includes('/admin/audit-logs')) return ok({ data: [{ id: 1, action: 'product.created', entity_type: 'product', entity_id: '3', result: 'success', summary: { sku: 'GL-1' }, created_at: '2026-12-01T00:00:00Z', user: { id: 1, name: 'Ratna', role: 'admin' } }], meta: META });
    return ok({}, 404);
  });
}

beforeEach(() => {
  localStorage.clear();
  localStorage.setItem('ddp_token', 't');
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
  useRbacStore.getState().hydrateFromMe(getDummyMatrix('admin'), 'admin');
});
afterEach(() => {
  cleanup();
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
});

describe('Persediaan page', () => {
  it('shows balances and the ledger, and records a stock-in with an idempotency key', async () => {
    mockApi();
    render(<InventoryPage />);
    await screen.findAllByText('Gula');
    expect(await screen.findByText('Pesanan (pengurangan)')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Catat pergerakan' }));
    fireEvent.change(screen.getByLabelText('Jumlah'), { target: { value: '10' } });
    fireEvent.change(screen.getByLabelText('Alasan / referensi'), { target: { value: 'Pembelian supplier' } });
    fireEvent.click(screen.getByRole('button', { name: 'Simpan' }));

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Saldo Gula: 14'));
    const post = calls.find((c) => c.method === 'POST');
    expect(post?.body).toMatchObject({ product_id: 3, type: 'stock_in', quantity: 10, reason: 'Pembelian supplier' });
    expect(typeof post?.body?.idempotency_key).toBe('string');
  });

  it('offers no write controls with read-only access, and is simulated (no live API call) in Dummy Mode', async () => {
    useRbacStore.getState().hydrateFromMe({ ...getDummyMatrix('admin'), admin_products: 'read' }, 'admin');
    mockApi();
    render(<InventoryPage />);
    await screen.findAllByText('Gula');
    expect(screen.queryByRole('button', { name: 'Catat pergerakan' })).not.toBeInTheDocument();
    cleanup();

    calls = [];
    useDummyStore.getState().toggle();
    render(<InventoryPage />);
    expect(await screen.findByRole('heading', { name: /Persediaan/ })).toBeInTheDocument();
    expect(screen.queryByText(/Mode Dummy aktif/)).not.toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it('denies roles without access', async () => {
    useRbacStore.getState().hydrateFromMe(getDummyMatrix('outlet'), 'outlet');
    mockApi();
    render(<InventoryPage />);
    expect(await screen.findByRole('status')).toHaveTextContent('tidak memiliki akses');
    expect(calls).toHaveLength(0);
  });
});

describe('Audit Log page', () => {
  it('lists events with user, entity and a safe summary', async () => {
    mockApi();
    render(<AuditLogsPage />);
    expect(await screen.findByText('product.created')).toBeInTheDocument();
    expect(screen.getByText('Ratna (admin)')).toBeInTheDocument();
    expect(screen.getByText('product #3')).toBeInTheDocument();
    expect(screen.getByText('sku: GL-1')).toBeInTheDocument();
  });

  it('denies roles without access', async () => {
    useRbacStore.getState().hydrateFromMe(getDummyMatrix('finance'), 'finance');
    mockApi();
    render(<AuditLogsPage />);
    expect(await screen.findByRole('status')).toHaveTextContent('tidak memiliki akses');
    expect(calls).toHaveLength(0);
  });
});

describe('Reset Simulation refreshes the open page (regression: stale simulated rows stayed on screen)', () => {
  it('Audit Log drops simulated events once the simulation is reset, with no live API call', async () => {
    installDummy();
    useDummyStore.getState().toggle();
    simAudit('pos.checkout', 'order', 'DUMMY-1', { total: '10.00' });
    mockApi();
    render(<AuditLogsPage />);
    expect(await screen.findByText('pos.checkout')).toBeInTheDocument();

    act(() => useDummyStore.getState().regenerate());
    await waitFor(() => expect(screen.queryByText('pos.checkout')).not.toBeInTheDocument());
    expect(calls).toHaveLength(0);
  });

  it('Persediaan shows a simulated sale movement and drops it once the simulation is reset', async () => {
    installDummy();
    useDummyStore.getState().toggle();
    const before = useDummyStore.getState().dummyEntities;
    const { dummyPosCheckout } = await import('@/dummy/pos');
    dummyPosCheckout({ items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', idempotency_key: 'reset-1' } as never);
    expect(useDummyStore.getState().dummyEntities).not.toBe(before);
    mockApi();
    render(<InventoryPage />);
    expect((await screen.findAllByText('Penjualan POS')).length).toBeGreaterThan(0);

    act(() => useDummyStore.getState().regenerate());
    await waitFor(() => expect(screen.queryByText('Penjualan POS')).not.toBeInTheDocument());
    expect(calls).toHaveLength(0);
  });
});
