import { installDummy } from './install';
import { useDummyStore } from './store';
import { dummyAssignPosDriver, dummyAdvancePosDelivery, dummyBarcode, dummyPosCheckout, dummyPosLookup, dummyPosRefund, DUMMY_DRIVERS, resetDummyPos } from './pos';

type G = Record<string, unknown> & { orders: { id: number; status: string }[]; sim_audit?: { action: string }[] };
const graph = () => useDummyStore.getState().dummyEntities as unknown as G;
const sell = (key: string, over: Record<string, unknown> = {}) => dummyPosCheckout({
  items: [{ product_id: 1, quantity: 2 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', idempotency_key: key, ...over,
} as never);

beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  installDummy();
  useDummyStore.getState().toggle();
});
afterEach(() => useDummyStore.getState().reset());

describe('cross-module simulation sync (DM-2)', () => {
  it('flows a simulated sale into the derived aggregates and back out on refund', () => {
    const keys = Object.keys(graph()).filter((key) => key !== 'orders' && key !== 'payments' && key !== 'invoices' && key !== 'products' && !key.startsWith('sim_') && key !== 'pos_sim');
    const snapshot = () => Object.fromEntries(keys.map((key) => [key, JSON.stringify(graph()[key])]));
    const before = snapshot();

    const sale = sell('agg');
    const afterSale = snapshot();
    expect(keys.filter((key) => before[key] !== afterSale[key]).length).toBeGreaterThan(0);

    dummyPosRefund(sale.order_pk, { reason: 'Salah barang', reference: 'Tunai', idempotency_key: 'agg-r', items: [] });
    expect(graph().orders.find((order) => order.id === sale.order_pk)?.status).toBe('cancelled');
  });

  it('follows a delivery through the order status the dashboards read', () => {
    const sale = sell('dlv', { fulfillment: 'delivery', delivery: { recipient_name: 'Ibu Sari', phone: '081234567', address: 'Jl. Melati 5' } });
    const status = () => graph().orders.find((order) => order.id === sale.order_pk)?.status;
    expect(status()).toBe('confirmed');
    dummyAssignPosDriver(sale.order_pk, DUMMY_DRIVERS[0].id);
    dummyAdvancePosDelivery(sale.order_pk, 'in_progress');
    expect(status()).toBe('shipped');
    dummyAdvancePosDelivery(sale.order_pk, 'delivered');
    expect(status()).toBe('delivered');
    expect(graph().sim_audit?.map((event) => event.action)).toEqual(expect.arrayContaining(['pos.checkout', 'pos.delivery_assigned', 'delivery.status_changed']));
  });

  it('Reset Simulation restores the seeded data (stock, orders, audit) and stays in Dummy Mode', () => {
    const baseline = graph().orders.length;
    const stock = dummyPosLookup(dummyBarcode(1)).product!.stock_quantity;
    sell('rst');
    expect(graph().orders.length).toBe(baseline + 1);

    resetDummyPos();

    expect(useDummyStore.getState().isDummy).toBe(true);
    expect(graph().orders.length).toBe(baseline);
    expect(dummyPosLookup(dummyBarcode(1)).product!.stock_quantity).toBe(stock);
    expect(graph().sim_audit).toBeUndefined();
  });
});
