import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';

jest.mock('@/lib/api', () => ({
  apiUrl: (path: string) => `http://localhost:8000/api${path}`,
  authHeaders: (token: string) => ({ Authorization: `Bearer ${token}` }),
  getStoredToken: () => 'test-token',
}));
jest.mock('@/dummy/guards', () => ({
  useDummyRefresh: () => undefined,
  assertRealWriteAllowed: () => undefined,
}));
jest.mock('@/dummy/store', () => ({ useDummyStore: { getState: () => ({ isDummy: false }) } }));
jest.mock('@/app/payments/api', () => ({
  ...jest.requireActual('@/app/payments/api'),
  loadPaymentsList: jest.fn(),
}));

import PaymentsPage from '@/app/payments/page';
import { loadPaymentsList } from '@/app/payments/api';

const ME = 5;
const base = { order_id: 10, payment_method: 'bank_transfer', receipt_reference: null, created_at: '2026-12-01T08:00:00Z' };
const PAYMENTS = [
  { ...base, id: 1, amount: '400000.00', status: 'pending_verification', recorded_by: 9 },                       // someone else's: actionable
  { ...base, id: 2, amount: '100000.00', status: 'pending_verification', recorded_by: ME },                      // mine: maker-checker
  { ...base, id: 3, amount: '250000.00', status: 'completed', verification_source: 'reviewer', verified_by: 7, recorded_by: 9, verification_reference: 'BNK-77' },
  { ...base, id: 4, amount: '50000.00', status: 'rejected', rejection_reason: 'Tidak ada di mutasi bank', recorded_by: 9 },
  { ...base, id: 5, amount: '75000.00', status: 'reversed', reversal: { reason: 'Salah invoice', reversed_by: 8, reversed_at: '2026-12-02T08:00:00Z', invoice_balance_before: '0.00', invoice_balance_after: '75000.00' } },
  { ...base, id: 6, amount: '30000.00', payment_method: 'cash', status: 'completed', verification_source: null },   // legacy applied
];

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi(overrides: Partial<Record<'verify' | 'reject' | 'reverse' | 'create', Response>> = {}) {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.endsWith('/auth/me')) return ok({ data: { id: ME, role: 'admin' } });
    if (target.endsWith('/verify')) return overrides.verify ?? ok({ data: { ...PAYMENTS[0], status: 'completed' } });
    if (target.endsWith('/reject')) return overrides.reject ?? ok({ data: { ...PAYMENTS[0], status: 'rejected' } });
    if (target.endsWith('/reverse')) return overrides.reverse ?? ok({ data: { ...PAYMENTS[2], status: 'reversed' } }, 201);
    if (target.endsWith('/payments') && init?.method === 'POST') return overrides.create ?? ok({ data: { receipt_reference: null, status: 'pending_verification' } }, 201);
    return ok({}, 404);
  });
}

function mockList() {
  (loadPaymentsList as jest.Mock).mockResolvedValue({
    payments: PAYMENTS,
    paymentMeta: { page: 1, limit: 15, total: PAYMENTS.length, has_more: false },
    invoiceMeta: { page: 1, limit: 15, total: 0, has_more: false },
    summary: null,
  });
}

beforeEach(() => {
  localStorage.clear();
  useRbacStore.getState().reset();
  useRbacStore.getState().hydrateFromMe(getDummyMatrix('admin'), 'admin');
  (loadPaymentsList as jest.Mock).mockReset();
  mockList();
});
afterEach(() => {
  cleanup();
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
});

async function renderPage() {
  mockApi();
  render(<PaymentsPage />);
  await screen.findByText('Menunggu verifikasi', { selector: 'span' }).catch(() => screen.findAllByText('Menunggu verifikasi'));
}

const row = (id: number) => screen.getByTestId(`payment-detail-${id}`).closest('tr') as HTMLTableRowElement;

describe('payment lifecycle UI', () => {
  it('shows each lifecycle state distinctly, with its evidence or reason', async () => {
    await renderPage();

    expect(within(row(1)).getByText('Menunggu verifikasi')).toBeInTheDocument();
    expect(within(row(3)).getByText('Terverifikasi')).toBeInTheDocument();
    expect(screen.getByTestId('payment-detail-3')).toHaveTextContent('Ref: BNK-77');
    expect(within(row(4)).getByText('Ditolak')).toBeInTheDocument();
    expect(screen.getByTestId('payment-detail-4')).toHaveTextContent('Tidak ada di mutasi bank');
    expect(within(row(5)).getByText('Direversal')).toBeInTheDocument();
    expect(screen.getByTestId('payment-detail-5')).toHaveTextContent('Salah invoice');
    expect(within(row(6)).getByText('Diterapkan (data lama)')).toBeInTheDocument();
  });

  it('offers actions only where the state allows and mirrors maker-checker on your own payment', async () => {
    await renderPage();

    expect(screen.getByTestId('payment-verify-1')).toBeEnabled();
    expect(screen.getByTestId('payment-reject-1')).toBeEnabled();
    expect(screen.getByTestId('payment-verify-2')).toBeDisabled();
    expect(screen.getByTestId('payment-verify-2')).toHaveAttribute('title', 'Anda yang mencatat pembayaran ini');
    expect(screen.getByTestId('payment-reverse-3')).toBeEnabled();
    expect(screen.queryByTestId('payment-verify-3')).not.toBeInTheDocument();
    expect(screen.queryByTestId('payment-reverse-1')).not.toBeInTheDocument();   // pending cannot be reversed
    expect(screen.queryByTestId('payment-reverse-4')).not.toBeInTheDocument();   // rejected is terminal
    expect(screen.queryByTestId('payment-reverse-5')).not.toBeInTheDocument();   // already reversed
  });

  it('verifies after an explanatory confirmation, then refreshes the list', async () => {
    await renderPage();
    const before = (loadPaymentsList as jest.Mock).mock.calls.length;

    fireEvent.click(screen.getByTestId('payment-verify-1'));
    expect(screen.getByText(/mengurangi saldo terutang/)).toBeInTheDocument();
    fireEvent.change(screen.getByPlaceholderText('No. referensi bank / bukti'), { target: { value: 'BNK-1' } });
    fireEvent.click(screen.getByTestId('payment-action-confirm'));

    await waitFor(() => expect(screen.getByText('Pembayaran diverifikasi dan diterapkan ke invoice.')).toBeInTheDocument());
    const post = calls.find((c) => c.url.endsWith('/payments/1/verify'));
    expect(post?.method).toBe('POST');
    expect(post?.body).toEqual({ verification_reference: 'BNK-1' });
    expect((loadPaymentsList as jest.Mock).mock.calls.length).toBeGreaterThan(before);
  });

  it('requires a reason of at least 5 characters to reject', async () => {
    await renderPage();

    fireEvent.click(screen.getByTestId('payment-reject-1'));
    expect(screen.getByTestId('payment-action-confirm')).toBeDisabled();
    fireEvent.change(screen.getByTestId('payment-action-reason'), { target: { value: 'abc' } });
    expect(screen.getByTestId('payment-action-confirm')).toBeDisabled();
    fireEvent.change(screen.getByTestId('payment-action-reason'), { target: { value: 'Dana tidak masuk' } });
    expect(screen.getByTestId('payment-action-confirm')).toBeEnabled();
    fireEvent.click(screen.getByTestId('payment-action-confirm'));

    await waitFor(() => expect(calls.some((c) => c.url.endsWith('/payments/1/reject'))).toBe(true));
    expect(calls.find((c) => c.url.endsWith('/payments/1/reject'))?.body).toEqual({ reason: 'Dana tidak masuk' });
  });

  it('explains that a reversal is not a refund and sends an idempotency key', async () => {
    await renderPage();

    fireEvent.click(screen.getByTestId('payment-reverse-3'));
    expect(screen.getByText(/BUKAN pengembalian dana/)).toBeInTheDocument();
    expect(screen.getByText(/tidak membatalkan pesanan, stok, atau pengiriman/)).toBeInTheDocument();
    fireEvent.change(screen.getByTestId('payment-action-reason'), { target: { value: 'Dicatat ke invoice yang salah' } });
    fireEvent.click(screen.getByTestId('payment-action-confirm'));

    await waitFor(() => expect(screen.getByText(/saldo invoice dipulihkan \(bukan refund\)/i)).toBeInTheDocument());
    const body = calls.find((c) => c.url.endsWith('/payments/3/reverse'))?.body as { reason: string; idempotency_key: string };
    expect(body.reason).toBe('Dicatat ke invoice yang salah');
    expect(typeof body.idempotency_key).toBe('string');
    expect(body.idempotency_key.length).toBeGreaterThan(8);
  });

  it('keeps the dialog open and shows the backend reason when an action is refused', async () => {
    mockApi({ reverse: ok({ message: 'Maker-checker: you verified this payment and cannot reverse it.' }, 403) });
    render(<PaymentsPage />);
    await screen.findByTestId('payment-reverse-3');

    fireEvent.click(screen.getByTestId('payment-reverse-3'));
    fireEvent.change(screen.getByTestId('payment-action-reason'), { target: { value: 'Mencoba membalik sendiri' } });
    fireEvent.click(screen.getByTestId('payment-action-confirm'));

    expect(await screen.findByText(/Maker-checker: you verified this payment/)).toBeInTheDocument();
    expect(screen.getByTestId('payment-action-confirm')).toBeEnabled();
  });

  it('hides every lifecycle action from users without the dedicated permissions', async () => {
    useRbacStore.getState().hydrateFromMe(getDummyMatrix('finance'), 'finance');
    await renderPage();

    expect(screen.queryByTestId('payment-verify-1')).not.toBeInTheDocument();
    expect(screen.queryByTestId('payment-reject-1')).not.toBeInTheDocument();
    expect(screen.queryByTestId('payment-reverse-3')).not.toBeInTheDocument();
    expect(within(row(1)).getByText('Menunggu verifikasi')).toBeInTheDocument();
  });

  it('tells the submitter a non-cash payment is pending and sends the chosen method', async () => {
    await renderPage();

    fireEvent.change(screen.getByTestId('payment-order-id'), { target: { value: '10' } });
    fireEvent.change(screen.getByTestId('payment-amount'), { target: { value: '5000' } });
    fireEvent.change(screen.getByTestId('payment-method'), { target: { value: 'bank_transfer' } });
    fireEvent.click(screen.getByTestId('payment-submit'));

    expect(await screen.findByTestId('payment-success')).toHaveTextContent('menunggu verifikasi');
    expect(calls.find((c) => c.url.endsWith('/payments') && c.method === 'POST')?.body).toMatchObject({ order_id: 10, amount: 5000, payment_method: 'bank_transfer' });
  });
});
