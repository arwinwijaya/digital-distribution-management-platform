import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

jest.mock('@/lib/api', () => ({
  apiUrl: (p: string) => `http://localhost:8000/api${p}`,
  authHeaders: (token: string) => ({ Authorization: `Bearer ${token}` }),
  getStoredToken: () => 'test-token',
}));
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import Page from './page';

const CHANNELS = [
  { id: 1, code: 'B2B-OUTLET', name: 'B2B Outlet' },
  { id: 2, code: 'B2B-SALES', name: 'B2B Sales' },
];
const ROW = { id: 5, order_id: 'ORD-005', status: 'New', total_amount: '1000.00', items: [], created_at: '2026-09-10T10:00:00Z', updated_at: '2026-09-10T10:00:00Z', sales_channel: CHANNELS[0] };

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi(patch: Response | null = null) {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.endsWith('/sales-channel')) return patch ?? ok({ status: 'success', data: { id: 5, sales_channel_id: 2, changed: true } });
    if (target.includes('/admin/sales-channels')) return ok({ data: CHANNELS });
    if (target.includes('/admin/orders/5')) return ok({ data: { ...ROW, sales_channel: undefined, status_history: [] } });
    if (target.includes('/admin/orders?')) return ok({ data: [ROW], meta: { has_more: false, limit: 100, cursor: 0, total: 1 } });
    return ok({}, 404);
  });
}

function as(role: string) {
  useRbacStore.getState().hydrateFromMe(getDummyMatrix(role as never), role);
}

beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
  as('admin');
});
afterEach(() => {
  cleanup();
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
});

async function openDetail() {
  fireEvent.click(await screen.findByTestId('admin-order-detail-5'));
  await screen.findByTestId('admin-order-detail-channel');
}

describe('Admin orders sales channel (CH-2)', () => {
  it('requests the channel with the list, shows it per row and in the detail', async () => {
    mockApi();
    render(<Page />);
    expect(await screen.findByTestId('admin-order-channel-5')).toHaveTextContent('B2B Outlet');
    expect(calls.find((c) => c.url.includes('/admin/orders?'))?.url).toContain('include_channel=1');
    await openDetail();
    expect(screen.getByTestId('admin-order-detail-channel')).toHaveTextContent('B2B Outlet');
  });

  it('filters the list by the selected channel on the server', async () => {
    mockApi();
    render(<Page />);
    await screen.findByTestId('admin-order-channel-5');
    await screen.findByRole('option', { name: 'B2B Sales' });
    fireEvent.change(screen.getByTestId('admin-orders-channel-filter'), { target: { value: '2' } });
    await waitFor(() => expect(calls.filter((c) => c.url.includes('/admin/orders?')).pop()?.url).toContain('sales_channel_id=2'));
  });

  it('needs a channel, a reason of at least 5 characters and an explicit confirmation before overriding', async () => {
    mockApi();
    render(<Page />);
    await openDetail();
    fireEvent.click(screen.getByTestId('admin-order-channel-override'));

    const confirm = await screen.findByTestId('channel-override-confirm');
    expect(confirm).toBeDisabled();
    fireEvent.change(screen.getByTestId('channel-override-select'), { target: { value: '2' } });
    fireEvent.change(screen.getByTestId('channel-override-reason'), { target: { value: 'abc' } });
    fireEvent.click(screen.getByTestId('channel-override-ack'));
    expect(confirm).toBeDisabled();
    fireEvent.change(screen.getByTestId('channel-override-reason'), { target: { value: 'Salah channel' } });
    expect(confirm).toBeEnabled();

    fireEvent.click(confirm);
    await waitFor(() => expect(screen.getByTestId('admin-order-detail-channel')).toHaveTextContent('B2B Sales'));
    const patch = calls.find((c) => c.url.endsWith('/admin/orders/5/sales-channel'));
    expect(patch?.method).toBe('PATCH');
    expect(patch?.body).toEqual({ sales_channel_id: 2, reason: 'Salah channel' });
    expect(calls.filter((c) => c.url.includes('/admin/orders?')).length).toBeGreaterThan(1);   // list refreshed
  });

  it('keeps the dialog open and shows the server reason when the override is refused', async () => {
    mockApi(ok({ message: 'The channel of a cancelled order cannot be changed.' }, 409));
    render(<Page />);
    await openDetail();
    fireEvent.click(screen.getByTestId('admin-order-channel-override'));
    fireEvent.change(await screen.findByTestId('channel-override-select'), { target: { value: '2' } });
    fireEvent.change(screen.getByTestId('channel-override-reason'), { target: { value: 'Koreksi data' } });
    fireEvent.click(screen.getByTestId('channel-override-ack'));
    fireEvent.click(screen.getByTestId('channel-override-confirm'));

    expect(await screen.findByText(/cancelled order cannot be changed/)).toBeInTheDocument();
    expect(screen.getByTestId('channel-override-confirm')).toBeEnabled();
  });

  it('hides the override for roles that cannot edit orders', async () => {
    useRbacStore.getState().reset();
    as('sales_rep');
    mockApi();
    render(<Page />);
    await openDetail();
    expect(screen.queryByTestId('admin-order-channel-override')).not.toBeInTheDocument();
  });

  it('blocks the override in Dummy Mode without any network write', async () => {
    mockApi();
    render(<Page />);
    await openDetail();
    fireEvent.click(screen.getByTestId('admin-order-channel-override'));
    fireEvent.change(await screen.findByTestId('channel-override-select'), { target: { value: '2' } });
    fireEvent.change(screen.getByTestId('channel-override-reason'), { target: { value: 'Koreksi data' } });
    fireEvent.click(screen.getByTestId('channel-override-ack'));
    useDummyStore.setState({ isDummy: true });
    fireEvent.click(screen.getByTestId('channel-override-confirm'));

    expect(await screen.findByRole('alert')).toBeInTheDocument();
    expect(calls.some((c) => c.method === 'PATCH')).toBe(false);
  });
});
