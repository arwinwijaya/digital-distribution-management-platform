import { installDummy } from './install';
import { useDummyStore } from './store';
import { DUMMY_COVERAGE } from './coverage';
import { ADMIN_NAVIGATION, SETTINGS_HUB_LINKS } from '@/lib/navigation';
import { dummyTransport, DUMMY_READ_BLOCKED_MESSAGE, simDeliveryFee } from './transport';
import { recordSimPayment, rejectSimPayment, reverseSimPayment, verifySimPayment, type SimPayment } from './finance';
import { dummyBarcode, dummyPosCheckout, dummyPosLookup, dummyPosOptions } from './pos';
import { blockedDummyRequests, installDummyNetworkGuard, resetDummyNetworkGuardForTests } from './network-guard';
import { adminGet, adminWrite } from '@/lib/admin-api';
import { loadPosDeliveryBoard } from '@/app/delivery/posApi';
import { API_URL } from '@/lib/api';

type G = { invoices: { order_id: number; total_amount: string; paid_amount: string; balance_amount: string; status: string }[]; payments: SimPayment[]; sim_audit: { action: string; result: string }[]; products: { stock_quantity?: number }[] };
const graph = () => useDummyStore.getState().dummyEntities as unknown as G;
const as = (role: string) => useDummyStore.getState().setRole(role);
const open = () => graph().invoices.find((invoice) => Number(invoice.balance_amount) >= 100000)!;
const payment = (id: number) => graph().payments.find((entry) => entry.id === id)!;

let fetchSpy: jest.Mock;
beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  installDummy();
  useDummyStore.getState().toggle();
  fetchSpy = jest.fn(async () => ({ ok: true, status: 200, json: async () => ({}) }));
  (globalThis as unknown as { fetch: unknown }).fetch = fetchSpy;
  resetDummyNetworkGuardForTests();
});
afterEach(() => useDummyStore.getState().reset());

describe('Dummy Mode coverage registry', () => {
  it('classifies every navigation item and settings-hub module, with no duplicates', () => {
    const keys = DUMMY_COVERAGE.map((entry) => entry.key);
    expect(new Set(keys).size).toBe(keys.length);
    for (const item of ADMIN_NAVIGATION) expect(keys).toContain(item.id);
    for (const link of SETTINGS_HUB_LINKS) expect(keys).toContain(link.key);
  });

  it('only claims sync with modules that exist in the registry', () => {
    const keys = new Set(DUMMY_COVERAGE.map((entry) => entry.key));
    for (const entry of DUMMY_COVERAGE) for (const other of entry.sync) expect(keys.has(other)).toBe(true);
  });
});

describe('B2B payment lifecycle simulation', () => {
  it('a non-finance payment waits for verification, has no financial effect, and an independent reviewer applies it', () => {
    const invoice = open();
    const balance = invoice.balance_amount;
    as('sales');
    recordSimPayment({ order_id: invoice.order_id, amount: 50000, payment_method: 'bank_transfer' });
    const pending = graph().payments.find((entry) => entry.status === 'pending_verification')!;
    expect(graph().invoices.find((i) => i.order_id === invoice.order_id)!.balance_amount).toBe(balance);

    as('sales');
    expect(() => verifySimPayment(pending.id)).toThrow(/Hanya admin/);
    as('admin');
    const verified = verifySimPayment(pending.id, 'BNK-1');
    expect(verified.status).toBe('completed');
    expect(Number(graph().invoices.find((i) => i.order_id === invoice.order_id)!.balance_amount)).toBeCloseTo(Number(balance) - 50000, 2);
    expect(() => verifySimPayment(pending.id)).toThrow(/menunggu verifikasi/);
  });

  it('enforces maker-checker: the recorder cannot verify or reject their own payment', () => {
    const invoice = open();
    as('admin');
    recordSimPayment({ order_id: invoice.order_id, amount: 20000, payment_method: 'bank_transfer' });
    const pending = graph().payments.find((entry) => entry.status === 'pending_verification')!;

    expect(() => verifySimPayment(pending.id)).toThrow(/Maker-checker/);
    expect(() => rejectSimPayment(pending.id, 'Bukti tidak valid')).toThrow(/Maker-checker/);
    expect(graph().sim_audit.filter((event) => event.result === 'denied').length).toBeGreaterThanOrEqual(2);

  });

  it('the verifier cannot reverse their own verification; an independent reviewer can, restoring the balance', () => {
    const invoice = open();
    as('sales');
    recordSimPayment({ order_id: invoice.order_id, amount: 20000, payment_method: 'bank_transfer' });
    const pending = graph().payments.find((entry) => entry.status === 'pending_verification')!;
    as('platform_owner');
    verifySimPayment(pending.id);
    expect(() => reverseSimPayment(pending.id, 'Salah transfer')).toThrow(/Maker-checker/);

    as('admin');
    expect(() => reverseSimPayment(pending.id, 'abc')).toThrow(/minimal/);
    const reversed = reverseSimPayment(pending.id, 'Salah transfer');
    expect(reversed.status).toBe('reversed');
    expect(reversed.reversal?.invoice_balance_before).not.toBe(reversed.reversal?.invoice_balance_after);
    expect(graph().invoices.find((i) => i.order_id === invoice.order_id)!.balance_amount).toBe(invoice.balance_amount);
    expect(payment(pending.id).amount).toBe('20000.00');
    expect(() => reverseSimPayment(pending.id, 'Sekali lagi')).toThrow(/berlaku/);
  });

  it('rejection keeps the record and never touches the balance; trusted cash by finance applies immediately; overpayment is refused', () => {
    const invoice = open();
    as('sales');
    recordSimPayment({ order_id: invoice.order_id, amount: 10000, payment_method: 'bank_transfer' });
    const pending = graph().payments.find((entry) => entry.status === 'pending_verification')!;
    as('admin');
    expect(() => rejectSimPayment(pending.id, 'abc')).toThrow(/minimal/);
    expect(rejectSimPayment(pending.id, 'Bukti palsu').status).toBe('rejected');
    expect(graph().invoices.find((i) => i.order_id === invoice.order_id)!.balance_amount).toBe(invoice.balance_amount);
    expect(() => verifySimPayment(pending.id)).toThrow(/menunggu verifikasi/);

    as('finance');
    recordSimPayment({ order_id: invoice.order_id, amount: 10000, payment_method: 'cash' });
    const cash = graph().payments.find((entry) => entry.verification_source === 'trusted_cash')!;
    expect(cash.status).toBe('completed');
    expect(Number(graph().invoices.find((i) => i.order_id === invoice.order_id)!.balance_amount)).toBeCloseTo(Number(invoice.balance_amount) - 10000, 2);
    expect(() => recordSimPayment({ order_id: invoice.order_id, amount: Number(invoice.total_amount) * 2, payment_method: 'cash' })).toThrow(/melebihi/);
  });
});

describe('Dummy transport (inventory, audit, channels, settings, methods)', () => {
  it('lists balances and movements from the shared stock and records stock changes with audit', () => {
    const barcode = dummyBarcode(1);
    const before = dummyPosLookup(barcode).product!.stock_quantity;
    const list = dummyTransport('GET', '/admin/inventory?page=1&limit=5');
    expect((list.data as unknown[]).length).toBe(5);
    expect(list.meta?.total).toBe(graph().products.length);

    dummyTransport('POST', '/admin/stock-movements', { product_id: 1, type: 'stock_in', quantity: 7, reason: 'Penerimaan simulasi', idempotency_key: 'k1' });
    expect(dummyPosLookup(barcode).product!.stock_quantity).toBe(before + 7);
    expect(() => dummyTransport('POST', '/admin/stock-movements', { product_id: 1, type: 'stock_out', quantity: before + 100, reason: 'Terlalu banyak', idempotency_key: 'k2' })).toThrow(/negatif/);
    expect(() => dummyTransport('POST', '/admin/stock-movements', { product_id: 1, type: 'adjustment', quantity: 0, reason: 'Nol', idempotency_key: 'k3' })).toThrow(/nol/);

    const movements = dummyTransport('GET', '/admin/stock-movements?product_id=1').data as { type: string; quantity_change: number }[];
    expect(movements[0]).toMatchObject({ type: 'stock_in', quantity_change: 7 });
    expect((dummyTransport('GET', '/admin/audit-logs?action=stock').data as { action: string }[])[0]?.action).toBe('stock.movement');
  });

  it('manages sales channels, deactivating (not deleting) one used by a simulated sale', () => {
    const created = dummyTransport('POST', '/admin/sales-channels', { code: 'wa-1', name: 'WhatsApp 1', type: 'whatsapp' }).data as { id: number; code: string };
    expect(created.code).toBe('WA-1');
    expect(() => dummyTransport('POST', '/admin/sales-channels', { code: 'WA-1', name: 'Dup' })).toThrow(/dipakai/);
    expect(dummyTransport('PATCH', `/admin/sales-channels/${created.id}`, { name: 'WhatsApp Satu' }).data).toMatchObject({ name: 'WhatsApp Satu', code: 'WA-1' });
    expect(dummyTransport('DELETE', `/admin/sales-channels/${created.id}`).message).toMatch(/dihapus/);

    dummyPosCheckout({ items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', sales_channel_id: -1, idempotency_key: 'ch-1' });
    expect(dummyTransport('DELETE', '/admin/sales-channels/-1').message).toMatch(/dinonaktifkan/);
    expect(dummyPosOptions().sales_channels.map((c) => c.code)).not.toContain('POS-DUMMY');
  });

  it('delivery fee settings drive the POS simulation: unconfigured is never free, negatives are refused', () => {
    expect(() => dummyTransport('PATCH', '/admin/settings', { pos_delivery_fee_mode: 'distance' })).toThrow(/tidak valid/);
    expect(() => dummyTransport('PATCH', '/admin/settings', { pos_delivery_fee_mode: 'fixed', pos_delivery_fee_amount: '-5' })).toThrow(/negatif/);
    expect(() => dummyTransport('PATCH', '/admin/settings', { pos_delivery_fee_mode: 'fixed', pos_delivery_fee_amount: '0' })).toThrow(/lebih dari 0/);

    dummyTransport('PATCH', '/admin/settings', { pos_delivery_fee_mode: 'fixed', pos_delivery_fee_amount: '20000' });
    expect(simDeliveryFee()).toEqual({ mode: 'fixed', cents: 2000000 });
    expect(dummyPosOptions().delivery).toEqual({ mode: 'fixed', fee: '20000.00' });
    dummyTransport('PATCH', '/admin/settings', { pos_delivery_fee_mode: 'free' });
    expect(dummyPosOptions().delivery).toEqual({ mode: 'free', fee: '0.00' });
  });

  it('payment methods: create, deactivate, and a deactivated method is refused at the POS', () => {
    const created = dummyTransport('POST', '/admin/payment-methods', { code: 'qris', name: 'QRIS', type: 'transfer' }).data as { id: number };
    dummyTransport('PATCH', `/admin/payment-methods/${created.id}`, { is_active: false });
    expect(() => dummyPosCheckout({ items: [{ product_id: 1, quantity: 1 }], payment_method: 'qris', verification_reference: 'Q1', amount_received: '100000', fulfillment: 'handover', idempotency_key: 'm-1' })).toThrow(/tidak aktif/);
    expect(dummyPosOptions().payment_methods?.map((m) => m.code)).not.toContain('qris');
  });

  it('refuses unsupported reads with the module notice and unsupported writes with the write-blocked message', () => {
    expect(() => dummyTransport('GET', '/admin/orders?limit=10')).toThrow(DUMMY_READ_BLOCKED_MESSAGE);
    expect(() => dummyTransport('POST', '/admin/products', {})).toThrow(/Dummy Mode aktif/);
  });
});

describe('Isolation: no operational network request is generated in Dummy Mode', () => {
  it('adminGet/adminWrite are answered locally and the POS delivery board needs no request', async () => {
    await adminGet('t', '/admin/inventory');
    await adminWrite('t', 'POST', '/admin/sales-channels', { code: 'x1', name: 'X1' });
    await loadPosDeliveryBoard('t');
    await expect(adminGet('t', '/admin/orders')).rejects.toThrow(/belum memiliki simulasi/);
    await expect(adminWrite('t', 'POST', '/orders/1/approve')).rejects.toThrow(/Dummy Mode aktif/);
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('the global guard refuses any API request while ON (with a local 503) and lets other URLs and Live Mode through', async () => {
    installDummyNetworkGuard();
    const refused = await fetch(`${API_URL}/admin/orders`, { method: 'POST', body: '{}' });
    expect(refused.status).toBe(503);
    expect((await refused.json()).message).toMatch(/diblokir/);
    expect(blockedDummyRequests()).toHaveLength(1);
    expect(blockedDummyRequests()[0]).toMatchObject({ method: 'POST', url: `${API_URL}/admin/orders` });
    expect(fetchSpy).not.toHaveBeenCalled();

    await fetch('/_next/static/chunk.js');
    expect(fetchSpy).toHaveBeenCalledTimes(1);

    useDummyStore.getState().toggle();
    await fetch(`${API_URL}/admin/orders`);
    expect(fetchSpy).toHaveBeenCalledTimes(2);
  });
});
