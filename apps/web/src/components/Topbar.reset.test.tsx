import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { installDummy } from '@/dummy/install';
import { useDummyStore } from '@/dummy/store';
import { dummyPosCheckout } from '@/dummy/pos';
import Topbar from './Topbar';

beforeEach(() => {
  localStorage.clear();
  localStorage.setItem('ddp_token', 't');
  useDummyStore.getState().reset();
  installDummy();
});
afterEach(() => { cleanup(); useDummyStore.getState().reset(); });

describe('Reset Simulation control (DM-2)', () => {
  it('is only offered in Dummy Mode and needs a confirmation before anything is reset', () => {
    render(<Topbar />);
    expect(screen.queryByTestId('dummy-reset')).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole('switch', { name: /dummy/i }));
    const before = (useDummyStore.getState().dummyEntities as unknown as { orders: unknown[] }).orders.length;
    dummyPosCheckout({ items: [{ product_id: 1, quantity: 1 }], payment_method: 'cash', amount_received: '999999999', fulfillment: 'handover', idempotency_key: 'reset-ui' });
    expect((useDummyStore.getState().dummyEntities as unknown as { orders: unknown[] }).orders.length).toBe(before + 1);

    fireEvent.click(screen.getByTestId('dummy-reset'));
    fireEvent.click(screen.getByRole('button', { name: 'Batal' }));
    expect((useDummyStore.getState().dummyEntities as unknown as { orders: unknown[] }).orders.length).toBe(before + 1);

    fireEvent.click(screen.getByTestId('dummy-reset'));
    fireEvent.click(screen.getByRole('button', { name: 'Ya, reset' }));
    expect((useDummyStore.getState().dummyEntities as unknown as { orders: unknown[] }).orders.length).toBe(before);
    expect(useDummyStore.getState().isDummy).toBe(true);
  });
});
