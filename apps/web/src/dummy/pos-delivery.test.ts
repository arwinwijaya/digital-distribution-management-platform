import { installDummy } from './install';
import { useDummyStore } from './store';
import {
  DUMMY_DELIVERY_FEE, dummyDrivers, dummyAdvancePosDelivery, dummyAssignPosDriver, dummyBarcode, dummyPosCheckout, dummyPosDeliveryBoard, dummyPosHistory,
  dummyPosLookup, dummyPosOptions, dummyPosReceipt, dummyPosRefund, dummyReassignPosDriver, dummyRecordPosReturn,
} from './pos';

const stockOf = (id: number) => dummyPosLookup(dummyBarcode(id)).product!.stock_quantity;
const details = { recipient_name: 'Ibu Sari', phone: '081234567', address: 'Jl. Melati 5, Bandung' };
const sell = (key: string, over: Record<string, unknown> = {}) => dummyPosCheckout({
  items: [{ product_id: 1, quantity: 3 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'delivery', delivery: details, idempotency_key: key, ...over,
} as never);
const refundBody = (itemId: number, restock: number, key = 'rf') => ({ reason: 'Pengiriman gagal', reference: 'Tunai', idempotency_key: key, items: [{ order_item_id: itemId, quantity_restocked: restock }] });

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

describe('Dummy Mode POS delivery simulation (POS-2)', () => {
  it('adds the simulated server fee only for delivery, ignores a client fee, and keeps the sale paid and awaiting a driver', () => {
    expect(dummyPosOptions().delivery).toEqual({ mode: 'fixed', fee: DUMMY_DELIVERY_FEE });
    const pickup = sell('p1', { fulfillment: 'pickup', delivery: undefined });
    const delivery = sell('d1', { delivery_fee: '0' });

    expect(pickup.delivery_fee).toBe('0.00');
    expect(pickup.delivery).toBeNull();
    expect(Number(delivery.total) - Number(delivery.subtotal)).toBe(Number(DUMMY_DELIVERY_FEE));
    expect(delivery.invoice_status).toBe('paid');
    expect(delivery.delivery?.status).toBe('awaiting_driver');
    expect(dummyPosHistory().rows[0].delivery_status).toBe('awaiting_driver');
  });

  it('needs recipient details and the full payable total, including for non-cash', () => {
    expect(() => sell('x1', { delivery: undefined })).toThrow(/wajib/);
    expect(() => sell('x2', { delivery: { ...details, address: 'x' } })).toThrow(/wajib/);
    const total = Number(sell('probe').total);
    expect(() => sell('x3', { payment_method: 'bank_transfer', verification_reference: 'B1', amount_received: String(total - Number(DUMMY_DELIVERY_FEE)) })).toThrow(/sama dengan total/);
    expect(sell('x4', { payment_method: 'bank_transfer', verification_reference: 'B1', amount_received: String(total) }).total).toBe(total.toFixed(2));
  });

  it('walks assign, reassign, start and complete without touching stock or the paid state', () => {
    const before = stockOf(1);
    const sale = sell('w1');
    const afterSale = stockOf(1);
    expect(afterSale).toBe(before - 3);

    dummyAssignPosDriver(sale.order_pk, dummyDrivers()[0].id);
    expect(() => dummyAssignPosDriver(sale.order_pk, dummyDrivers()[1].id)).toThrow(/already/);
    expect(() => dummyReassignPosDriver(sale.order_pk, dummyDrivers()[1].id, 'abc')).toThrow(/minimal/);
    expect(() => dummyReassignPosDriver(sale.order_pk, dummyDrivers()[0].id, 'Driver sakit')).toThrow(/already/);
    dummyReassignPosDriver(sale.order_pk, dummyDrivers()[1].id, 'Driver sakit');
    expect(dummyPosReceipt(sale.order_pk).delivery?.driver?.name).toBe(dummyDrivers()[1].name);

    dummyAdvancePosDelivery(sale.order_pk, 'in_progress');
    expect(() => dummyReassignPosDriver(sale.order_pk, dummyDrivers()[2].id, 'Terlambat')).toThrow(/not started/);
    dummyAdvancePosDelivery(sale.order_pk, 'delivered');
    expect(() => dummyAdvancePosDelivery(sale.order_pk, 'delivered')).toThrow(/Cannot transition/);

    expect(dummyPosReceipt(sale.order_pk).delivery?.status).toBe('delivered');
    expect(dummyPosReceipt(sale.order_pk).invoice_status).toBe('paid');
    expect(stockOf(1)).toBe(afterSale);
  });

  it('refuses pickup orders and unknown drivers', () => {
    const pickup = sell('pk', { fulfillment: 'pickup', delivery: undefined });
    expect(() => dummyAssignPosDriver(pickup.order_pk, dummyDrivers()[0].id)).toThrow(/not a POS delivery/);
    const sale = sell('uk');
    expect(() => dummyAssignPosDriver(sale.order_pk, 99999)).toThrow(/driver/);
  });

  it('a failed delivery needs a reason, never restocks or refunds, and caps the later refund at the confirmed saleable units', () => {
    const before = stockOf(1);
    const sale = sell('f1');
    const item = sale.items[0].order_item_id as number;
    dummyAssignPosDriver(sale.order_pk, dummyDrivers()[0].id);
    dummyAdvancePosDelivery(sale.order_pk, 'in_progress');
    expect(() => dummyPosRefund(sale.order_pk, refundBody(item, 0))).toThrow(/out for delivery/);
    expect(() => dummyAdvancePosDelivery(sale.order_pk, 'failed', 'abc')).toThrow(/reason/);
    dummyAdvancePosDelivery(sale.order_pk, 'failed', 'Penerima menolak');

    expect(stockOf(1)).toBe(before - 3);
    expect(dummyPosReceipt(sale.order_pk).refund).toBeNull();
    expect(() => dummyRecordPosReturn(sale.order_pk, { items: [{ order_item_id: item, quantity_returned: 4, quantity_saleable: 1 }] })).toThrow(/melebihi/);
    expect(() => dummyRecordPosReturn(sale.order_pk, { items: [{ order_item_id: item, quantity_returned: 2, quantity_saleable: 3 }] })).toThrow(/layak jual/);
    dummyRecordPosReturn(sale.order_pk, { items: [{ order_item_id: item, quantity_returned: 3, quantity_saleable: 2 }] });
    expect(() => dummyRecordPosReturn(sale.order_pk, { items: [{ order_item_id: item, quantity_returned: 3, quantity_saleable: 2 }] })).toThrow(/already recorded/);
    expect(stockOf(1)).toBe(before - 3);

    expect(() => dummyPosRefund(sale.order_pk, refundBody(item, 3))).toThrow(/dikonfirmasi/);
    const refunded = dummyPosRefund(sale.order_pk, refundBody(item, 2));
    expect(refunded.refund?.amount).toBe(sale.total);
    expect(stockOf(1)).toBe(before - 3 + 2);
    dummyPosRefund(sale.order_pk, refundBody(item, 2));
    expect(stockOf(1)).toBe(before - 3 + 2);
  });

  it('a failed delivery refunded with no confirmed return restocks nothing, and a refunded order cannot be dispatched', () => {
    const before = stockOf(1);
    const failed = sell('g1');
    const item = failed.items[0].order_item_id as number;
    dummyAssignPosDriver(failed.order_pk, dummyDrivers()[0].id);
    dummyAdvancePosDelivery(failed.order_pk, 'failed', 'Alamat tidak ada');
    expect(() => dummyPosRefund(failed.order_pk, refundBody(item, 1))).toThrow(/dikonfirmasi/);
    dummyPosRefund(failed.order_pk, refundBody(item, 0));
    expect(stockOf(1)).toBe(before - 3);

    const second = sell('g2');
    dummyPosRefund(second.order_pk, refundBody(second.items[0].order_item_id as number, 3, 'rf2'));
    expect(() => dummyAssignPosDriver(second.order_pk, dummyDrivers()[0].id)).toThrow(/refunded/);
  });

  it('lists the board for the dispatcher panel with no network access', () => {
    const waiting = sell('b1');
    const assigned = sell('b2');
    dummyAssignPosDriver(assigned.order_pk, dummyDrivers()[2].id);

    const board = dummyPosDeliveryBoard();

    expect(board.rows.map((row) => row.order_pk).sort()).toEqual([waiting.order_pk, assigned.order_pk].sort());
    expect(board.rows.find((row) => row.order_pk === assigned.order_pk)?.driver?.name).toBe(dummyDrivers()[2].name);
    expect(board.drivers).toEqual(dummyDrivers());
    expect(fetchSpy).not.toHaveBeenCalled();
  });
});
