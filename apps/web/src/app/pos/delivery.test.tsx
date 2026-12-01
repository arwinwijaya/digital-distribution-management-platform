import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import PosPage from './page';

const PRODUCT = { id: 7, name: 'Teh Botol', sku: 'TEH-1', barcode: '0001234', price: '30000.00', stock_quantity: 9, category: null };
const options = (delivery: unknown) => ({
  writes_enabled: true, seller_provisioned: true, can_refund: true, can_verify_noncash: true, delivery,
  settings: { company_name: 'PT Maju', company_address: '', company_phone: '', receipt_footer: 'Terima kasih', receipt_default_paper: '80' },
  payment_methods: [{ code: 'cash', name: 'Tunai', type: 'cash' }, { code: 'bank_transfer', name: 'Transfer', type: 'transfer' }],
  sales_channels: [{ id: 1, code: 'POS-PUSAT', name: 'POS Pusat', type: 'pos_pusat' }], outlets: [],
});
const RECEIPT = {
  order_id: 'ORD-9', order_pk: 9, invoice_number: 'POS-9', invoice_status: 'paid', paid_at: '2026-12-02T08:00:00Z', sales_channel: null,
  buyer: { name: 'Walk-in' }, fulfillment: 'delivery', payment_method: 'cash', verification_reference: null, refund: null,
  items: [{ order_item_id: 41, product_id: 7, name: 'Teh Botol', quantity: 1, unit_price: '30000.00', subtotal: '30000.00' }],
  subtotal: '30000.00', delivery_fee: '15000.00',
  delivery: { recipient_name: 'Ibu Sari', phone: '081234567', address: 'Jl. Melati 5', notes: null, scheduled_for: null, fee: '15000.00', fee_mode: 'fixed', status: 'awaiting_driver', delivery_id: null, driver: null, failure_reason: null, return: null },
  total: '45000.00', amount_received: '50000.00', change: '5000.00',
};

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi(delivery: unknown) {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/pos/options')) return ok({ data: options(delivery) });
    if (target.endsWith('/pos/checkout')) return ok({ data: RECEIPT }, 201);
    if (target.includes('/pos/transactions')) return ok({ data: [{ id: 9, order_id: 'ORD-9', total: '45000.00', status: 'Paid', fulfillment: 'delivery', created_at: '2026-12-02T08:00:00Z', refunded: false, delivery_status: 'awaiting_driver' }], meta: { page: 1, limit: 10, total: 1, has_more: false } });
    if (target.includes('/pos/lookup')) return ok({ data: { match: 'barcode', product: PRODUCT, choices: [], total: 1, truncated: false } });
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

async function addProduct() {
  const input = await screen.findByLabelText(/Barcode \/ SKU/);
  fireEvent.change(input, { target: { value: '0001234' } });
  fireEvent.submit(input.closest('form') as HTMLFormElement);
  await screen.findByText('Teh Botol');
}

const fill = () => {
  fireEvent.change(screen.getByTestId('pos-delivery-recipient'), { target: { value: 'Ibu Sari' } });
  fireEvent.change(screen.getByTestId('pos-delivery-phone'), { target: { value: '081234567' } });
  fireEvent.change(screen.getByTestId('pos-delivery-address'), { target: { value: 'Jl. Melati 5' } });
};

describe('POS delivery checkout (POS-2)', () => {
  it('shows the server fee as a transparent breakdown and adds it to the total', async () => {
    mockApi({ mode: 'fixed', fee: '15000.00' });
    render(<PosPage />);
    await addProduct();
    fireEvent.change(screen.getByTestId('pos-fulfillment'), { target: { value: 'delivery' } });

    expect(screen.getByTestId('pos-subtotal')).toHaveTextContent('30.000');
    expect(screen.getByTestId('pos-delivery-fee')).toHaveTextContent('15.000');
    expect(screen.getByTestId('pos-total')).toHaveTextContent('45.000');
  });

  it('keeps payment disabled until the recipient details are complete, then sends them without any client fee', async () => {
    mockApi({ mode: 'fixed', fee: '15000.00' });
    render(<PosPage />);
    await addProduct();
    fireEvent.change(screen.getByTestId('pos-fulfillment'), { target: { value: 'delivery' } });
    fireEvent.change(screen.getByLabelText(/Uang diterima/), { target: { value: '50000' } });
    const pay = screen.getByRole('button', { name: /Bayar & cetak struk/ });
    expect(pay).toBeDisabled();

    fill();
    expect(pay).toBeEnabled();
    fireEvent.click(pay);

    await screen.findByTestId('receipt-delivery');
    const post = calls.find((c) => c.url.endsWith('/pos/checkout'));
    expect(post?.body).toMatchObject({ fulfillment: 'delivery', amount_received: '50000.00', delivery: { recipient_name: 'Ibu Sari', phone: '081234567', address: 'Jl. Melati 5' } });
    expect(post?.body).not.toHaveProperty('delivery_fee');
    expect(screen.getByTestId('receipt-delivery')).toHaveTextContent('Menunggu driver');
  });

  it('requires the cash tendered to cover the delivery fee too', async () => {
    mockApi({ mode: 'fixed', fee: '15000.00' });
    render(<PosPage />);
    await addProduct();
    fireEvent.change(screen.getByTestId('pos-fulfillment'), { target: { value: 'delivery' } });
    fill();
    fireEvent.change(screen.getByLabelText(/Uang diterima/), { target: { value: '30000' } });

    expect(screen.getByRole('button', { name: /Bayar & cetak struk/ })).toBeDisabled();
  });

  it('is unavailable while the delivery fee is not configured, and free delivery costs nothing', async () => {
    mockApi({ mode: 'unconfigured', fee: null });
    render(<PosPage />);
    await addProduct();
    expect(screen.getByRole('option', { name: /biaya belum dikonfigurasi/ })).toBeDisabled();
    cleanup();

    mockApi({ mode: 'free', fee: '0.00' });
    render(<PosPage />);
    await addProduct();
    fireEvent.change(screen.getByTestId('pos-fulfillment'), { target: { value: 'delivery' } });
    await waitFor(() => expect(screen.getByTestId('pos-delivery-fee')).toHaveTextContent('0'));
    expect(screen.getByTestId('pos-total')).toHaveTextContent('30.000');
  });

  it('shows the delivery state in the transaction history', async () => {
    mockApi({ mode: 'fixed', fee: '15000.00' });
    render(<PosPage />);
    expect(await screen.findByTestId('pos-delivery-status-9')).toHaveTextContent('Menunggu driver');
  });
});
