import { installDummy } from './install';
import { useDummyStore } from './store';
import { dummyBarcode, dummyPosCheckout, dummyPosHistory, dummyPosLookup, dummyPosOptions, dummyPosReceipt, dummyPosRefund, resetDummyPos } from './pos';
import { loadPosHistory, loadPosOptions, lookupProduct, refundTransaction, submitCheckout } from '@/app/pos/api';

type Graph = { products: { sku: string; name: string; price: number; stock_quantity?: number }[]; orders: unknown[]; payments: unknown[]; invoices: unknown[]; deliveries: unknown[]; pos_sim?: unknown };
const graph = () => useDummyStore.getState().dummyEntities as unknown as Graph;
const stockOf = (id: number) => dummyPosLookup(dummyBarcode(id)).product!.stock_quantity;
const checkout = (key: string, over: Record<string, unknown> = {}) => dummyPosCheckout({
  items: [{ product_id: 1, quantity: 2 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', idempotency_key: key, ...over,
} as never);

let fetchSpy: jest.Mock;
beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  installDummy();
  useDummyStore.getState().toggle();
  fetchSpy = jest.fn();
  (globalThis as unknown as { fetch: unknown }).fetch = fetchSpy;
});
afterEach(() => useDummyStore.getState().reset());

describe('Dummy Mode POS simulation (DM-1)', () => {
  it('looks products up by barcode, SKU and name from the dummy catalogue', () => {
    const first = graph().products[0];
    expect(dummyPosLookup(dummyBarcode(1)).product?.name).toBe(first.name);
    expect(dummyPosLookup(first.sku).product?.id).toBe(1);
    expect(dummyPosLookup(first.name).choices.length + (dummyPosLookup(first.name).product ? 1 : 0)).toBeGreaterThan(0);
    expect(() => dummyPosLookup('no-such-product-zzz')).toThrow(/tidak ditemukan/);
  });

  it('sells, deducts the simulated stock only, and replays an idempotent retry without a second deduction', () => {
    const before = stockOf(1);
    const receipt = checkout('k1');
    expect(receipt.order_pk).toBeLessThan(0);
    expect(stockOf(1)).toBe(before - 2);
    expect(checkout('k1').order_pk).toBe(receipt.order_pk);
    expect(stockOf(1)).toBe(before - 2);
    expect(() => checkout('k1', { items: [{ product_id: 1, quantity: 3 }] })).toThrow(/idempotensi/);
    expect(dummyPosHistory().rows).toHaveLength(1);
  });

  it('applies the real tender rules: cash must cover the total, non-cash needs a reference and the exact amount', () => {
    expect(() => checkout('c1', { amount_received: '1' })).toThrow(/kurang/);
    expect(() => checkout('n1', { payment_method: 'bank_transfer', amount_received: '1' })).toThrow(/Referensi/);
    const total = Number(checkout('probe').total);
    expect(() => checkout('n2', { payment_method: 'bank_transfer', verification_reference: 'TRX1', amount_received: String(total + 1) })).toThrow(/sama dengan total/);
    expect(checkout('n3', { payment_method: 'bank_transfer', verification_reference: 'TRX1', amount_received: String(total) }).verification_reference).toBe('TRX1');
    expect(() => checkout('big', { items: [{ product_id: 1, quantity: 99999 }] })).toThrow(/Stok/);
  });

  it('refunds once in full, restocks only the units stated returned, and records the funds as returned outside the system', () => {
    const before = stockOf(1);
    const sale = checkout('r1');
    const line = sale.items[0].order_item_id as number;
    const input = { reason: 'Salah barang', reference: 'Tunai di kasir', idempotency_key: 'rf1', items: [{ order_item_id: line, quantity_restocked: 1 }] };

    const refunded = dummyPosRefund(sale.order_pk, input);
    expect(refunded.refund?.funds_returned_outside_system).toBe(true);
    expect(refunded.refund?.amount).toBe(sale.total);
    expect(stockOf(1)).toBe(before - 2 + 1);
    expect(dummyPosRefund(sale.order_pk, input).refund?.id).toBe(refunded.refund?.id);
    expect(stockOf(1)).toBe(before - 1);
    expect(() => dummyPosRefund(sale.order_pk, { ...input, idempotency_key: 'other' })).toThrow(/already been refunded/);
    expect(dummyPosHistory().rows[0].refunded).toBe(true);
    expect(dummyPosReceipt(sale.order_pk).refund).not.toBeNull();
  });

  it('validates the refund before changing anything', () => {
    const sale = checkout('r2');
    const line = sale.items[0].order_item_id as number;
    const base = { reason: 'Salah barang', reference: 'Tunai', idempotency_key: 'rf2', items: [{ order_item_id: line, quantity_restocked: 0 }] };
    expect(() => dummyPosRefund(sale.order_pk, { ...base, reason: 'abc' })).toThrow(/minimal 5/);
    expect(() => dummyPosRefund(sale.order_pk, { ...base, reference: ' ' })).toThrow(/Referensi/);
    expect(() => dummyPosRefund(sale.order_pk, { ...base, items: [{ order_item_id: line, quantity_restocked: 9 }] })).toThrow(/melebihi/);
    expect(dummyPosReceipt(sale.order_pk).refund).toBeNull();
    expect(() => dummyPosRefund(-12345, base)).toThrow(/tidak ditemukan/);
  });

  it('is synchronized: a sale posts an order, a paid payment and invoice, simulated stock and audit events into the shared graph', () => {
    const orders = graph().orders.length;
    const payments = graph().payments.length;
    const invoices = graph().invoices.length;
    const before = stockOf(1);
    const sale = checkout('sync');

    const g = graph() as unknown as { orders: { id: number; status: string; outlet_code: string }[]; payments: { order_id: number; status: string; amount: string }[]; invoices: { order_id: number; status: string; balance_amount: string }[]; products: { stock_quantity?: number }[]; sim_audit: { action: string }[]; sim_movements: { type: string; quantity_change: number }[] };
    expect(g.orders).toHaveLength(orders + 1);
    expect(g.payments).toHaveLength(payments + 1);
    expect(g.invoices).toHaveLength(invoices + 1);
    expect(g.orders.find((o) => o.id === sale.order_pk)).toMatchObject({ status: 'delivered', outlet_code: 'dummy-pos-sim' });
    expect(g.payments.find((p) => p.order_id === sale.order_pk)).toMatchObject({ status: 'completed', amount: sale.total });
    expect(g.invoices.find((i) => i.order_id === sale.order_pk)).toMatchObject({ status: 'paid', balance_amount: '0.00' });
    expect(g.products[0].stock_quantity).toBe(before - 2);
    expect(g.sim_movements[0]).toMatchObject({ type: 'pos_sale', quantity_change: -2 });
    expect(g.sim_audit[0].action).toBe('pos.checkout');

    dummyPosRefund(sale.order_pk, { reason: 'Salah barang', reference: 'Tunai', idempotency_key: 'sync-r', items: [{ order_item_id: sale.items[0].order_item_id as number, quantity_restocked: 1 }] });
    const after = graph() as unknown as typeof g;
    expect(after.orders.find((o) => o.id === sale.order_pk)?.status).toBe('cancelled');
    expect(after.products[0].stock_quantity).toBe(before - 1);
    expect(after.sim_movements[0]).toMatchObject({ type: 'pos_refund', quantity_change: 1 });
    expect(after.sim_audit[0].action).toBe('pos.refund');
  });

  it('never reuses an id of the existing dummy orders, payments or invoices', () => {
    const existing = new Set<number>([...graph().orders, ...graph().payments, ...graph().invoices].map((row) => (row as { id: number }).id));
    const first = checkout('ids-1');
    const second = checkout('ids-2');
    for (const id of [first.order_pk, first.order_pk - 1, first.order_pk - 2, second.order_pk, second.order_pk - 1, second.order_pk - 2]) expect(existing.has(id)).toBe(false);
    expect(new Set([first.order_pk, second.order_pk]).size).toBe(2);
    expect(second.order_pk).toBeLessThan(first.order_pk - 2);
  });

  it('resets on demand and when Dummy Mode is toggled off and on again', () => {
    const before = stockOf(1);
    checkout('rst');
    expect(dummyPosHistory().rows).toHaveLength(1);
    resetDummyPos();
    expect(dummyPosHistory().rows).toHaveLength(0);
    expect(stockOf(1)).toBe(before);

    checkout('rst2');
    useDummyStore.getState().toggle();
    useDummyStore.getState().toggle();
    expect(dummyPosHistory().rows).toHaveLength(0);
  });

  it('answers every POS api call from the simulator with no network access', async () => {
    const options = await loadPosOptions('t');
    expect(options).toEqual(dummyPosOptions());
    expect(options.settings.receipt_footer).toMatch(/SIMULASI/);
    expect((await lookupProduct('t', dummyBarcode(1))).product?.id).toBe(1);
    const sale = await submitCheckout('t', { items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'pickup', idempotency_key: 'api-1' });
    await refundTransaction('t', sale.order_pk, { reason: 'Salah barang', reference: 'Tunai', idempotency_key: 'api-r', items: [] });
    expect((await loadPosHistory('t')).rows[0].refunded).toBe(true);
    expect(fetchSpy).not.toHaveBeenCalled();
  });
});
