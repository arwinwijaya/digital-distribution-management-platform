import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import PosPage from './page';

const PRODUCT = { id: 7, name: 'Teh Botol', sku: 'TEH-1', barcode: '0001234', price: '30000.00', stock_quantity: 9, category: null };
const baseOptions = {
  writes_enabled: true, seller_provisioned: true, can_refund: true, can_verify_noncash: true,
  settings: { company_name: 'PT Maju', company_address: '', company_phone: '', receipt_footer: 'Terima kasih', receipt_default_paper: '80' },
  payment_methods: [{ code: 'cash', name: 'Tunai', type: 'cash' }],
  sales_channels: [{ id: 1, code: 'POS-PUSAT', name: 'POS Pusat', type: 'pos_pusat' }], outlets: [],
};
const RECEIPT = {
  order_id: 'ORD-9', order_pk: 9, invoice_number: 'POS-9', invoice_status: 'paid', paid_at: '2026-12-02T08:00:00Z', sales_channel: null,
  buyer: { name: 'Walk-in' }, fulfillment: 'handover', payment_method: 'cash', verification_reference: null, refund: null,
  items: [{ order_item_id: 41, product_id: 7, name: 'Teh Botol', quantity: 3, unit_price: '30000.00', subtotal: '90000.00' }],
  total: '90000.00', amount_received: '90000.00', change: '0.00',
};
const REFUNDED = { ...RECEIPT, refund: { id: 1, amount: '90000.00', payment_method: 'cash', reason: 'Salah barang', reference: 'Tunai di kasir', refunded_at: '2026-12-03T08:00:00Z', refunded_by: 'Ratna', funds_returned_outside_system: true, items: [{ name: 'Teh Botol', quantity_sold: 3, quantity_restocked: 2 }] } };
const HISTORY = [
  { id: 9, order_id: 'ORD-9', total: '90000.00', status: 'Paid', fulfillment: 'handover', created_at: '2026-12-02T08:00:00Z', refunded: false },
  { id: 8, order_id: 'ORD-8', total: '30000.00', status: 'Paid', fulfillment: 'handover', created_at: '2026-12-01T08:00:00Z', refunded: true },
];

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi(options: Record<string, unknown> = baseOptions, refundResponse: Response | null = null) {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/pos/options')) return ok({ data: options });
    if (target.endsWith('/refund')) return refundResponse ?? ok({ data: REFUNDED }, 201);
    if (target.includes('/pos/transactions/9/receipt')) return ok({ data: RECEIPT });
    if (target.includes('/pos/transactions')) return ok({ data: HISTORY, meta: { page: 1, limit: 10, total: 2, has_more: false } });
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

describe('POS full refund (D7/D8)', () => {
  it('offers Refund only on paid, not-yet-refunded transactions and marks refunded ones', async () => {
    mockApi();
    render(<PosPage />);

    expect(await screen.findByTestId('pos-refund-9')).toBeEnabled();
    expect(screen.queryByTestId('pos-refund-8')).not.toBeInTheDocument();
    expect(screen.getByText('Direfund')).toBeInTheDocument();
  });

  it('is hidden without refund permission and disabled while POS writes are off', async () => {
    mockApi({ ...baseOptions, can_refund: false });
    render(<PosPage />);
    await screen.findByText('ORD-9');
    expect(screen.queryByTestId('pos-refund-9')).not.toBeInTheDocument();
    cleanup();

    mockApi({ ...baseOptions, writes_enabled: false });
    render(<PosPage />);
    expect(await screen.findByTestId('pos-refund-9')).toBeDisabled();
  });

  it('explains what a refund is, needs a reason and a reference, and keeps stock unchanged by default', async () => {
    mockApi();
    render(<PosPage />);
    fireEvent.click(await screen.findByTestId('pos-refund-9'));

    expect(await screen.findByText(/Transaksi, invoice, dan pembayaran asli tidak diubah/)).toBeInTheDocument();
    expect(screen.getByText(/dilakukan dan dikonfirmasi di luar sistem/)).toBeInTheDocument();
    expect(screen.getByTestId('refund-stock-note')).toHaveTextContent('stok tidak berubah');
    expect(screen.getByLabelText('Kembali layak jual Teh Botol')).toHaveValue(0);
    expect(screen.getByTestId('refund-confirm')).toBeDisabled();
    fireEvent.change(screen.getByTestId('refund-reason'), { target: { value: 'abc' } });
    fireEvent.change(screen.getByTestId('refund-reference'), { target: { value: 'Tunai di kasir' } });
    expect(screen.getByTestId('refund-confirm')).toBeDisabled();           // reason too short
    fireEvent.change(screen.getByTestId('refund-reason'), { target: { value: 'Salah barang' } });
    expect(screen.getByTestId('refund-confirm')).toBeEnabled();
  });

  it('submits one idempotent refund with the returned quantity capped at the sold quantity and shows the refund on the receipt', async () => {
    mockApi();
    render(<PosPage />);
    fireEvent.click(await screen.findByTestId('pos-refund-9'));
    fireEvent.change(await screen.findByLabelText('Kembali layak jual Teh Botol'), { target: { value: '99' } });   // more than sold
    fireEvent.change(screen.getByTestId('refund-reason'), { target: { value: 'Salah barang' } });
    fireEvent.change(screen.getByTestId('refund-reference'), { target: { value: ' Tunai di kasir ' } });
    fireEvent.click(screen.getByTestId('refund-confirm'));

    await screen.findByTestId('receipt-refund');
    const post = calls.find((c) => c.url.endsWith('/pos/transactions/9/refund'));
    expect(post?.method).toBe('POST');
    expect(post?.body).toMatchObject({ reason: 'Salah barang', reference: 'Tunai di kasir', items: [{ order_item_id: 41, quantity_restocked: 3 }] });
    expect(typeof (post?.body as { idempotency_key: string }).idempotency_key).toBe('string');
    expect(screen.getByTestId('receipt-refund')).toHaveTextContent('Stok kembali: 2 unit');
    expect(screen.getByTestId('receipt-refund')).toHaveTextContent('Dana dikembalikan di luar sistem');
    expect(screen.getByText(/DIREFUND PENUH/)).toBeInTheDocument();
  });

  it('keeps the dialog open and shows the backend reason when the refund is refused', async () => {
    mockApi(baseOptions, ok({ message: 'This POS transaction has already been refunded.' }, 409));
    render(<PosPage />);
    fireEvent.click(await screen.findByTestId('pos-refund-9'));
    fireEvent.change(await screen.findByTestId('refund-reason'), { target: { value: 'Salah barang' } });
    fireEvent.change(screen.getByTestId('refund-reference'), { target: { value: 'Tunai' } });
    fireEvent.click(screen.getByTestId('refund-confirm'));

    expect(await screen.findByText(/already been refunded/)).toBeInTheDocument();
    expect(screen.getByTestId('refund-confirm')).toBeEnabled();
  });
});

describe('POS void (cart before payment, D7)', () => {
  it('discards an unpaid cart after confirmation without creating any transaction', async () => {
    mockApi();
    render(<PosPage />);
    const input = await screen.findByLabelText(/Barcode \/ SKU/);
    fireEvent.change(input, { target: { value: '0001234' } });
    fireEvent.submit(input.closest('form') as HTMLFormElement);
    await screen.findByText('Teh Botol');

    fireEvent.click(screen.getByTestId('pos-void'));
    expect(screen.getByText(/tidak membuat transaksi, pembayaran, refund, atau perubahan stok/)).toBeInTheDocument();
    fireEvent.click(screen.getByTestId('pos-void-confirm'));

    await waitFor(() => expect(screen.getByText('Keranjang kosong')).toBeInTheDocument());
    expect(calls.filter((c) => c.method !== 'GET')).toHaveLength(0);
    expect(screen.queryByTestId('pos-void')).not.toBeInTheDocument();
  });
});
