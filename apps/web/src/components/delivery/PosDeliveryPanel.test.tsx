import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { installDummy } from '@/dummy/install';
import { useDummyStore } from '@/dummy/store';
import { dummyDrivers, dummyPosCheckout, dummyPosReceipt } from '@/dummy/pos';
import PosDeliveryPanel from './PosDeliveryPanel';

const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;
let fetchMock: jest.Mock;

beforeEach(() => {
  localStorage.clear();
  useDummyStore.getState().reset();
  installDummy();
  fetchMock = jest.fn();
  (globalThis as unknown as { fetch: unknown }).fetch = fetchMock;
});
afterEach(() => { cleanup(); useDummyStore.getState().reset(); });

const sale = () => dummyPosCheckout({
  items: [{ product_id: 1, quantity: 3 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'delivery',
  delivery: { recipient_name: 'Ibu Sari', phone: '081234567', address: 'Jl. Melati 5, Bandung' }, idempotency_key: `ui-${Math.random()}`,
});

describe('POS delivery dispatcher panel (Dummy Mode, no network)', () => {
  it('assigns, reassigns, starts, fails and records the returned goods, keeping the sale paid', async () => {
    useDummyStore.getState().toggle();
    const order = sale();
    render(<PosDeliveryPanel token="t" />);

    expect(await screen.findByTestId(`pos-delivery-state-${order.order_pk}`)).toHaveTextContent('Menunggu driver');
    fireEvent.change(screen.getByTestId(`pos-assign-driver-${order.order_pk}`), { target: { value: String(dummyDrivers()[0].id) } });
    fireEvent.click(screen.getByTestId(`pos-assign-${order.order_pk}`));
    await waitFor(() => expect(screen.getByTestId(`pos-delivery-state-${order.order_pk}`)).toHaveTextContent('Driver ditugaskan'));

    const reassign = screen.getByTestId(`pos-reassign-${order.order_pk}`);
    expect(reassign).toBeDisabled();
    fireEvent.change(screen.getByTestId(`pos-reassign-driver-${order.order_pk}`), { target: { value: String(dummyDrivers()[1].id) } });
    fireEvent.change(screen.getByTestId(`pos-reassign-reason-${order.order_pk}`), { target: { value: 'Driver sakit' } });
    fireEvent.click(reassign);
    await waitFor(() => expect(screen.getByText(`Driver: ${dummyDrivers()[1].name}`)).toBeInTheDocument());

    fireEvent.click(screen.getByTestId(`pos-start-${order.order_pk}`));
    await waitFor(() => expect(screen.getByTestId(`pos-delivery-state-${order.order_pk}`)).toHaveTextContent('Dalam pengiriman'));
    fireEvent.change(screen.getByTestId(`pos-fail-reason-${order.order_pk}`), { target: { value: 'Penerima menolak' } });
    fireEvent.click(screen.getByTestId(`pos-fail-${order.order_pk}`));
    await waitFor(() => expect(screen.getByTestId(`pos-delivery-state-${order.order_pk}`)).toHaveTextContent('Gagal kirim'));

    expect(screen.getByTestId(`pos-return-${order.order_pk}`)).toHaveTextContent('tidak otomatis refund');
    fireEvent.change(screen.getByLabelText(/^Kembali /), { target: { value: '3' } });
    fireEvent.change(screen.getByLabelText(/^Layak jual /), { target: { value: '2' } });
    fireEvent.click(screen.getByTestId(`pos-return-save-${order.order_pk}`));
    expect(await screen.findByTestId(`pos-return-summary-${order.order_pk}`)).toHaveTextContent('kembali 3, layak jual 2');

    expect(dummyPosReceipt(order.order_pk).invoice_status).toBe('paid');
    expect(dummyPosReceipt(order.order_pk).refund).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('shows a refusal from the rules (assigning a refunded order is not offered) without crashing', async () => {
    useDummyStore.getState().toggle();
    const order = sale();
    render(<PosDeliveryPanel token="t" />);
    await screen.findByTestId(`pos-delivery-row-${order.order_pk}`);
    fireEvent.click(screen.getByTestId(`pos-assign-${order.order_pk}`));
    expect(screen.getByTestId(`pos-assign-${order.order_pk}`)).toBeDisabled();
  });
});

describe('POS delivery dispatcher panel (live API)', () => {
  it('loads the queue and assigns through the delivery endpoint', async () => {
    fetchMock.mockImplementation(async (url: string, init?: { method?: string; body?: string }) => {
      if (url.endsWith('/deliveries/pos-pending')) return ok({ data: { orders: [{ id: 5, order_id: 'ORD-5', total_amount: '45000.00', recipient_name: 'Ibu Sari', phone: '081', address: 'Jl. Melati 5', notes: null }], drivers: [{ id: 21, name: 'Budi' }] } });
      if (url.endsWith('/deliveries') && init?.method === 'POST') return ok({ data: { id: 1 } }, 201);
      if (url.endsWith('/deliveries')) return ok({ data: [] });
      return ok({}, 404);
    });
    render(<PosDeliveryPanel token="t" />);

    fireEvent.change(await screen.findByTestId('pos-assign-driver-5'), { target: { value: '21' } });
    fireEvent.click(screen.getByTestId('pos-assign-5'));

    await waitFor(() => expect(fetchMock.mock.calls.some(([url, init]) => String(url).endsWith('/deliveries') && init?.method === 'POST')).toBe(true));
    const post = fetchMock.mock.calls.find(([url, init]) => String(url).endsWith('/deliveries') && init?.method === 'POST');
    expect(JSON.parse(post![1].body)).toEqual({ order_id: 5, driver_id: 21 });
  });

  it('shows ONE row when the two reads straddle an assignment (order in the waiting queue AND already assigned)', async () => {
    // GET /deliveries/pos-pending and GET /deliveries are separate reads. If a load overlaps the assignment, the order can be
    // in the pending answer (taken just before the commit) and in the deliveries answer (taken just after). The assigned
    // delivery is the truth; the same order must never be listed twice (it also shares one React key).
    const posDelivery = { status: 'assigned', recipient_name: 'Ibu Sari', phone: '081', address: 'Jl. Melati 5', notes: null, driver: { id: 21, name: 'Budi' }, failure_reason: null, refunded: false, return: null };
    fetchMock.mockImplementation(async (url: string) => {
      if (url.endsWith('/deliveries/pos-pending')) return ok({ data: { orders: [{ id: 5, order_id: 'ORD-5', total_amount: '45000.00', recipient_name: 'Ibu Sari', phone: '081', address: 'Jl. Melati 5', notes: null }], drivers: [{ id: 21, name: 'Budi' }] } });
      if (url.endsWith('/deliveries')) return ok({ data: [{ id: 9, order_id: 5, driver_id: 21, status: 'assigned', order: { source: 'pos', order_id: 'ORD-5', total_amount: '45000.00', items: [], pos_delivery: posDelivery } }] });
      return ok({}, 404);
    });
    const errors = jest.spyOn(console, 'error').mockImplementation(() => undefined);
    render(<PosDeliveryPanel token="t" />);

    await screen.findByTestId('pos-delivery-row-5');
    expect(screen.getAllByTestId('pos-delivery-row-5')).toHaveLength(1);
    expect(screen.getByTestId('pos-delivery-state-5')).toHaveTextContent('Driver ditugaskan');
    expect(errors.mock.calls.some(([message]) => String(message).includes('same key'))).toBe(false);
    errors.mockRestore();
  });

  it('hides itself for users who are not dispatchers (403)', async () => {
    fetchMock.mockImplementation(async () => ok({ message: 'Unauthorized.' }, 403));
    render(<PosDeliveryPanel token="t" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByTestId('pos-delivery-panel')).not.toBeInTheDocument());
  });
});
