import { installDummy } from './install';
import { useDummyStore } from './store';
import { dummyAdminOrder, dummyAdminOrders, dummyApproveOrder, dummyOverrideOrderChannel } from './orders';
import { dummyDrivers, dummyPosCheckout, dummyPosDeliveryBoard } from './pos';
import { createDummyOutletOrder } from './mutations';

type G = { sim_audit?: { action: string }[] };
const graph = () => useDummyStore.getState().dummyEntities as unknown as G;

beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  installDummy();
  useDummyStore.getState().toggle();
});
afterEach(() => useDummyStore.getState().reset());

describe('Dummy approval queue and channel override (DM-3)', () => {
  it('approves only a New order, records history and audit, and excludes POS sales from the queue', () => {
    const created = createDummyOutletOrder([{ product_id: 1, quantity: 2 }]);
    dummyPosCheckout({ items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', idempotency_key: 'q-1' });
    const list = dummyAdminOrders({ limit: 500, cursor: 0, sort: 'created_at', order: 'desc' });
    expect(list.data.some((order) => order.order_id.startsWith('DUMMY-POS'))).toBe(false);
    expect(dummyAdminOrder(created.id).status).toBe('New');

    const approved = dummyApproveOrder(created.id);
    expect(approved.status).toBe('Confirmed');
    expect(approved.status_history.map((entry) => entry.status)).toEqual(['New', 'Confirmed']);
    expect(() => dummyApproveOrder(created.id)).toThrow(/New/);
    expect(graph().sim_audit?.[0].action).toBe('order.approved');
  });

  it('overrides the channel with a mandatory reason, audits it, filters by it, and never changes amounts', () => {
    const created = createDummyOutletOrder([{ product_id: 1, quantity: 1 }]);
    const before = dummyAdminOrder(created.id);
    expect(before.sales_channel?.code).toBe('B2B-OUTLET');
    expect(() => dummyOverrideOrderChannel(created.id, -3, 'abc')).toThrow(/minimal/);
    expect(() => dummyOverrideOrderChannel(created.id, 99999, 'Salah channel')).toThrow(/tidak aktif/);
    expect(dummyOverrideOrderChannel(created.id, -3, 'Salah channel')).toMatchObject({ changed: true });
    expect(dummyOverrideOrderChannel(created.id, -3, 'Salah channel').changed).toBe(false);

    const after = dummyAdminOrder(created.id);
    expect(after.sales_channel?.code).toBe('B2B-SALES');
    expect(after.total_amount).toBe(before.total_amount);
    expect(dummyAdminOrders({ limit: 500, cursor: 0, sort: 'created_at', order: 'desc', channelId: -3 }).data.map((o) => o.id)).toEqual([created.id]);
    expect(graph().sim_audit?.find((event) => event.action === 'order.channel_overridden')).toBeDefined();
  });
});

describe('Shared driver registry (DM-3)', () => {
  it('POS deliveries use the same roster the Roster Driver page edits', () => {
    const roster = (useDummyStore.getState().dummyEntities as unknown as { driverProfiles: { id: string; is_available?: boolean }[] }).driverProfiles;
    expect(dummyDrivers()).toHaveLength(roster.filter((profile) => profile.is_available !== false).length);
    dummyPosCheckout({ items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'delivery', delivery: { recipient_name: 'Ibu Sari', phone: '081234567', address: 'Jl. Melati 5' }, idempotency_key: 'drv-1' });
    expect(dummyPosDeliveryBoard().drivers).toEqual(dummyDrivers());
  });
});
