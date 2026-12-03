import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import { addToCart, cartTotalCents } from './api';
import PosPage from './page';

const PRODUCT = { id: 7, name: 'Teh Botol', sku: 'TEH-1', barcode: '0001234', price: '7500.50', stock_quantity: 9, category: null };
const OPTIONS = {
  writes_enabled: true,
  seller_provisioned: true,
  sales_channels: [{ id: 1, code: 'POS-PUSAT', name: 'POS Pusat', type: 'pos_pusat' }],
  outlets: [{ id: 5, name: 'Toko Maju' }],
};
const RECEIPT = {
  order_id: 'ORD-1', order_pk: 1, invoice_number: 'POS-20261201-1', invoice_status: 'paid', paid_at: '2026-12-01T08:00:00Z',
  sales_channel: { id: 1, code: 'POS-PUSAT', name: 'POS Pusat' }, buyer: { name: 'Walk-in' }, fulfillment: 'handover', payment_method: 'cash',
  items: [{ product_id: 7, name: 'Teh Botol', quantity: 2, unit_price: '7500.50', subtotal: '15001.00' }], total: '15001.00', amount_received: '20000.00', change: '4999.00',
};

type Call = { url: string; method: string; body?: unknown };
let calls: Call[];
let originalFetch: typeof fetch | undefined;

function ok(body: unknown, status = 200): Response {
  return { ok: status < 400, status, json: async () => body } as Response;
}

function mockApi(options = OPTIONS) {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/pos/options')) return ok({ status: 'success', data: options });
    if (target.includes('/pos/transactions')) return ok({ status: 'success', data: [], meta: { page: 1, limit: 10, total: 0, has_more: false } });
    if (target.includes('/pos/lookup')) {
      return target.includes('0001234') ? ok({ status: 'success', data: { match: 'barcode', product: PRODUCT, choices: [], total: 1, truncated: false } })
        : ok({ status: 'error', message: 'Produk tidak ditemukan' }, 404);
    }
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

async function scan(code: string) {
  const input = await screen.findByLabelText(/Barcode \/ SKU/);
  fireEvent.change(input, { target: { value: code } });
  fireEvent.submit(input.closest('form') as HTMLFormElement);
}

describe('POS cart helpers', () => {
  it('increments one line per product and totals in integer cents', () => {
    const once = addToCart([], PRODUCT);
    const twice = addToCart(once, PRODUCT);
    expect(twice).toHaveLength(1);
    expect(twice[0].quantity).toBe(2);
    expect(cartTotalCents(twice)).toBe(1500100);
  });
});

describe('POS page', () => {
  it('increases quantity on repeated scans and computes total and change', async () => {
    mockApi();
    render(<PosPage />);
    await scan('0001234');
    await screen.findByText('Teh Botol');
    await scan('0001234');
    await waitFor(() => expect(screen.getByLabelText('Jumlah Teh Botol')).toHaveTextContent('2'));

    fireEvent.change(screen.getByLabelText('Uang diterima (Rp)'), { target: { value: '20000' } });
    expect(screen.getByTestId('pos-change')).toHaveTextContent('4.999');
    expect(screen.getByRole('button', { name: /Bayar/ })).toBeEnabled();
  });

  it('shows a clear error for an unknown barcode and keeps the cart empty', async () => {
    mockApi();
    render(<PosPage />);
    await scan('nope');
    expect(await screen.findByRole('alert')).toHaveTextContent('Produk tidak ditemukan');
    expect(screen.getByText('Keranjang kosong')).toBeInTheDocument();
  });

  it('submits an idempotent cash checkout, shows the receipt and clears the cart', async () => {
    mockApi();
    render(<PosPage />);
    await scan('0001234');
    await screen.findByText('Teh Botol');
    fireEvent.change(screen.getByLabelText('Uang diterima (Rp)'), { target: { value: '8000.50' } });
    fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

    await screen.findByText('Struk / Invoice');
    const checkout = calls.find((c) => c.url.includes('/pos/checkout'));
    expect(checkout?.method).toBe('POST');
    expect(checkout?.body).toMatchObject({
      items: [{ product_id: 7, quantity: 1 }], payment_method: 'cash', amount_received: '8000.50', fulfillment: 'handover', sales_channel_id: 1,
    });
    expect(typeof (checkout?.body as { idempotency_key: string }).idempotency_key).toBe('string');
    expect(screen.getByText('POS-20261201-1')).toBeInTheDocument();
    expect(screen.getByText('Keranjang kosong')).toBeInTheDocument();
  });

  it('keeps checkout disabled and says why when server POS writes are off', async () => {
    mockApi({ ...OPTIONS, writes_enabled: false });
    render(<PosPage />);
    await scan('0001234');
    await screen.findByText('Teh Botol');
    fireEvent.change(screen.getByLabelText('Uang diterima (Rp)'), { target: { value: '9000' } });
    expect(await screen.findByText(/POS_WRITES_ENABLED = off/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Bayar/ })).toBeDisabled();
  });

  it('is read-only for finance (no scanning, no checkout)', async () => {
    useRbacStore.getState().hydrateFromMe(getDummyMatrix('finance'), 'finance');
    mockApi();
    render(<PosPage />);
    expect(await screen.findByText(/Akses baca saja/)).toBeInTheDocument();
    expect(screen.getByLabelText(/Barcode \/ SKU/)).toBeDisabled();
  });

  it('is simulated in Dummy Mode: the cashier renders and no live API call is made (SYSTEM_DESIGN DM-2)', async () => {
    mockApi();
    useDummyStore.getState().toggle();
    render(<PosPage />);
    expect(await screen.findByLabelText(/Barcode \/ SKU/)).toBeInTheDocument();
    expect(screen.queryByText(/Mode Dummy aktif/)).not.toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});
