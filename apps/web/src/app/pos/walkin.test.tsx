import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import PosPage from './page';

/** D3 / G-POS-02: optional walk-in name/phone on the POS checkout (live branch). */
const PRODUCT = { id: 7, name: 'Teh Botol', sku: 'TEH-1', barcode: '0001234', price: '7500.50', stock_quantity: 9, category: null };
const OPTIONS = {
  writes_enabled: true, seller_provisioned: true,
  sales_channels: [{ id: 1, code: 'POS-PUSAT', name: 'POS Pusat', type: 'pos_pusat' }],
  outlets: [{ id: 5, name: 'Toko Maju' }],
};
const RECEIPT = {
  order_id: 'ORD-1', order_pk: 1, invoice_number: 'POS-20261201-1', invoice_status: 'paid', paid_at: '2026-12-01T08:00:00Z',
  sales_channel: { id: 1, code: 'POS-PUSAT', name: 'POS Pusat' }, buyer: { name: 'Budi Santoso', phone: '081234567890', type: 'walk_in' }, fulfillment: 'handover', payment_method: 'cash',
  items: [{ product_id: 7, name: 'Teh Botol', quantity: 1, unit_price: '7500.50', subtotal: '7500.50' }], total: '7500.50', amount_received: '8000.50', change: '500.00',
};

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200): Response => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi() {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/pos/options')) return ok({ status: 'success', data: OPTIONS });
    if (target.includes('/pos/transactions')) return ok({ status: 'success', data: [], meta: { page: 1, limit: 10, total: 0, has_more: false } });
    if (target.includes('/pos/lookup')) return ok({ status: 'success', data: { match: 'barcode', product: PRODUCT, choices: [], total: 1, truncated: false } });
    if (target.includes('/pos/checkout')) return ok({ status: 'success', data: RECEIPT }, 201);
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

async function addProductAndTender() {
  const input = await screen.findByLabelText(/Barcode \/ SKU/);
  fireEvent.change(input, { target: { value: '0001234' } });
  fireEvent.submit(input.closest('form') as HTMLFormElement);
  await screen.findByText('Teh Botol');
  fireEvent.change(screen.getByLabelText('Uang diterima (Rp)'), { target: { value: '8000.50' } });
}

const checkoutBody = () => calls.find((c) => c.url.includes('/pos/checkout'))?.body ?? {};

describe('POS walk-in buyer capture (D3)', () => {
  it('shows optional walk-in fields by default and sends trimmed values with the checkout', async () => {
    mockApi();
    render(<PosPage />);
    await addProductAndTender();
    fireEvent.change(screen.getByTestId('pos-walkin-name'), { target: { value: '  Budi Santoso ' } });
    fireEvent.change(screen.getByTestId('pos-walkin-phone'), { target: { value: '081234567890' } });
    fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

    await screen.findByText('Struk / Invoice');
    expect(checkoutBody()).toMatchObject({ walk_in_name: 'Budi Santoso', walk_in_phone: '081234567890', buyer_outlet_id: null });
    expect(screen.getByText('Pembeli: Budi Santoso')).toBeInTheDocument();
    // Data minimisation: the printed receipt carries the name only, never the phone number.
    expect(screen.queryByText(/081234567890/)).not.toBeInTheDocument();
    // The form is cleared for the next sale.
    expect((screen.getByTestId('pos-walkin-name') as HTMLInputElement).value).toBe('');
  });

  it('keeps the fields optional: checkout works and sends no walk-in keys when left blank', async () => {
    mockApi();
    render(<PosPage />);
    await addProductAndTender();
    expect(screen.getByRole('button', { name: /Bayar/ })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));
    await screen.findByText('Struk / Invoice');
    expect(checkoutBody()).not.toHaveProperty('walk_in_name');
    expect(checkoutBody()).not.toHaveProperty('walk_in_phone');
  });

  it('blocks checkout on an invalid phone and explains why', async () => {
    mockApi();
    render(<PosPage />);
    await addProductAndTender();
    fireEvent.change(screen.getByTestId('pos-walkin-phone'), { target: { value: '08abc' } });
    expect(screen.getByRole('button', { name: /Bayar/ })).toBeDisabled();
    expect(screen.getByText(/Gunakan angka/)).toBeInTheDocument();
  });

  it('hides the walk-in fields and never sends them when an existing outlet is the buyer', async () => {
    mockApi();
    render(<PosPage />);
    await addProductAndTender();
    fireEvent.change(screen.getByTestId('pos-walkin-name'), { target: { value: 'Budi' } });
    fireEvent.change(screen.getByLabelText('Pembeli'), { target: { value: '5' } });
    expect(screen.queryByTestId('pos-walkin-form')).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

    await screen.findByText('Struk / Invoice');
    expect(checkoutBody()).toMatchObject({ buyer_outlet_id: 5 });
    expect(checkoutBody()).not.toHaveProperty('walk_in_name');
  });
});
