import { installDummy } from './install';
import { useDummyStore } from './store';
import { dummyPosCheckout, dummyPosReceipt } from './pos';
import { submitCheckout } from '@/app/pos/api';

/** D3 / G-POS-02 in Dummy Mode: same business semantics as the server, and strictly no network. */
const graph = () => useDummyStore.getState().dummyEntities as unknown as { sim_audit?: { action: string }[] };
const checkout = (key: string, over: Record<string, unknown> = {}) => dummyPosCheckout({
  items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', idempotency_key: key, ...over,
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

describe('Dummy Mode POS walk-in buyer (D3)', () => {
  it('records the optional walk-in name/phone on the simulated receipt without any network call', async () => {
    const receipt = await submitCheckout('t', {
      items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover',
      walk_in_name: ' Budi ', walk_in_phone: '081234567890', idempotency_key: 'w1',
    });
    expect(receipt.buyer).toMatchObject({ name: 'Budi', phone: '081234567890', type: 'walk_in' });
    expect(dummyPosReceipt(receipt.order_pk).buyer.name).toBe('Budi');
    expect(fetchSpy).not.toHaveBeenCalled();
  });

  it('keeps the default walk-in buyer when nothing is captured', () => {
    expect(checkout('w2').buyer).toMatchObject({ name: 'Walk-in (simulasi)', phone: null, type: 'walk_in' });
  });

  it('applies the server validation rules', () => {
    expect(() => checkout('v1', { walk_in_phone: '08abc12345' })).toThrow(/telepon walk-in tidak valid/);
    expect(() => checkout('v2', { walk_in_phone: '123' })).toThrow(/telepon walk-in tidak valid/);
    expect(() => checkout('v3', { walk_in_name: 'x'.repeat(121) })).toThrow(/Nama walk-in tidak valid/);
    expect(() => checkout('v4', { walk_in_name: '<script>' })).toThrow(/Nama walk-in tidak valid/);
    expect(() => checkout('v5', { buyer_outlet_id: 5, walk_in_name: 'Budi' })).toThrow(/bukan outlet terdaftar/);
  });

  it('treats a changed identity under the same key as an idempotency conflict, and an identical retry as a replay', () => {
    const first = checkout('w3', { walk_in_name: 'Budi' });
    expect(checkout('w3', { walk_in_name: 'Budi' }).order_pk).toBe(first.order_pk);
    expect(() => checkout('w3', { walk_in_name: 'Lain' })).toThrow(/idempotensi/);
  });

  it('keeps the personal data out of the simulated audit log', () => {
    checkout('w4', { walk_in_name: 'Budi Rahasia', walk_in_phone: '081299990000' });
    const audit = JSON.stringify((graph().sim_audit ?? []).filter((entry) => entry.action === 'pos.checkout'));
    expect(audit).toContain('walk_in_identity_captured');
    expect(audit).not.toContain('Budi Rahasia');
    expect(audit).not.toContain('081299990000');
  });
});
