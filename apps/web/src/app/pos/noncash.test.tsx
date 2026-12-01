import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import PosPage from './page';

const PRODUCT = { id: 7, name: 'Teh Botol', sku: 'TEH-1', barcode: '0001234', price: '7500.00', stock_quantity: 9, category: null };
const SETTINGS = { company_name: 'PT Maju', company_address: '', company_phone: '', receipt_footer: 'Terima kasih', receipt_default_paper: '80' };
const METHODS = [
  { code: 'cash', name: 'Tunai', type: 'cash' },
  { code: 'bank_transfer', name: 'Transfer Bank', type: 'transfer' },
];
const baseOptions = {
  writes_enabled: true, seller_provisioned: true, settings: SETTINGS, payment_methods: METHODS, can_verify_noncash: true,
  sales_channels: [{ id: 1, code: 'POS-PUSAT', name: 'POS Pusat', type: 'pos_pusat' }], outlets: [],
};
const RECEIPT = {
  order_id: 'ORD-9', order_pk: 9, invoice_number: 'POS-1', invoice_status: 'paid', paid_at: '2026-12-02T08:00:00Z', sales_channel: null,
  buyer: { name: 'Walk-in' }, fulfillment: 'handover', payment_method: 'bank_transfer', verification_reference: 'BNK-77',
  items: [{ product_id: 7, name: 'Teh Botol', quantity: 1, unit_price: '7500.00', subtotal: '7500.00' }], total: '7500.00', amount_received: '7500.00', change: '0.00',
};

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi(options: Record<string, unknown> = baseOptions) {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/pos/options')) return ok({ data: options });
    if (target.includes('/pos/transactions')) return ok({ data: [], meta: { page: 1, limit: 10, total: 0, has_more: false } });
    if (target.includes('/pos/lookup')) return ok({ data: { match: 'barcode', product: PRODUCT, choices: [], total: 1, truncated: false } });
    if (target.includes('/pos/checkout')) return ok({ data: RECEIPT }, 201);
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

describe('POS non-cash payment (D6)', () => {
  it('locks the amount to the server total and needs a reference before it can be processed', async () => {
    mockApi();
    render(<PosPage />);
    await addProduct();

    fireEvent.change(await screen.findByTestId('pos-method'), { target: { value: 'bank_transfer' } });
    expect(screen.getByTestId('pos-reference')).toBeInTheDocument();
    expect(screen.getByLabelText('Uang diterima (Rp)')).toBeDisabled();
    expect(screen.getByLabelText('Uang diterima (Rp)')).toHaveValue('7500.00');
    expect(screen.getByTestId('pos-change')).toHaveTextContent('Rp 0');
    expect(screen.getByRole('button', { name: /Bayar/ })).toBeDisabled();   // no reference yet
    expect(screen.getByTestId('pos-verify-note')).toHaveTextContent('Tidak ada transaksi yang dibuat sebelum itu');

    fireEvent.change(screen.getByTestId('pos-reference'), { target: { value: ' BNK-77 ' } });
    expect(screen.getByRole('button', { name: /Bayar/ })).toBeEnabled();
  });

  it('sends the method, the trimmed reference and exactly the total, then shows them on the receipt', async () => {
    mockApi();
    render(<PosPage />);
    await addProduct();
    fireEvent.change(await screen.findByTestId('pos-method'), { target: { value: 'bank_transfer' } });
    fireEvent.change(screen.getByTestId('pos-reference'), { target: { value: ' BNK-77 ' } });
    fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

    await screen.findByText('Struk / Invoice');
    const body = calls.find((c) => c.url.includes('/pos/checkout'))?.body;
    expect(body).toMatchObject({ payment_method: 'bank_transfer', verification_reference: 'BNK-77', amount_received: '7500.00' });
    expect(screen.getByText('BNK-77')).toBeInTheDocument();
    expect(screen.queryByText('Kembali')).not.toBeInTheDocument();   // no change for non-cash
  });

  it('still lets cash work as before and sends no reference', async () => {
    mockApi();
    render(<PosPage />);
    await addProduct();
    fireEvent.change(screen.getByLabelText('Uang diterima (Rp)'), { target: { value: '10000' } });
    fireEvent.click(screen.getByRole('button', { name: /Bayar/ }));

    await waitFor(() => expect(calls.some((c) => c.url.includes('/pos/checkout'))).toBe(true));
    const body = calls.find((c) => c.url.includes('/pos/checkout'))?.body as Record<string, unknown>;
    expect(body.payment_method).toBe('cash');
    expect(body.verification_reference).toBeUndefined();
  });

  it('offers only cash to a user who may not verify non-cash payments', async () => {
    mockApi({ ...baseOptions, can_verify_noncash: false });
    render(<PosPage />);
    await addProduct();

    const select = await screen.findByTestId('pos-method');
    expect(Array.from((select as HTMLSelectElement).options).map((option) => option.value)).toEqual(['cash']);
  });
});
