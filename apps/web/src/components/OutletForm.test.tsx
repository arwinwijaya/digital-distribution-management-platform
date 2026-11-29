import React from 'react';
import '@testing-library/jest-dom';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import OutletForm from '@/components/OutletForm';
import { useDummyStore } from '@/dummy/store';

const mockStoreToken = jest.fn();
jest.mock('@/lib/api', () => ({
  apiUrl: (path: string) => `http://localhost:8000/api${path}`,
  storeToken: (token: string) => mockStoreToken(token),
}));

describe('OutletForm Dummy Mode write guard', () => {
  let originalFetch: typeof fetch | undefined;
  let fetchMock: jest.Mock;

  beforeEach(() => {
    jest.clearAllMocks();
    useDummyStore.getState().reset();
    originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
    fetchMock = jest.fn(async () => ({
      ok: true,
      status: 201,
      json: async () => ({ data: { token: 'real-token' } }),
    }) as Response);
    (globalThis as unknown as { fetch: unknown }).fetch = fetchMock;
  });

  afterEach(() => {
    useDummyStore.getState().reset();
    if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
    else delete (globalThis as unknown as { fetch?: unknown }).fetch;
  });

  function fillAndSubmit() {
    for (const [label, value] of [
      [/nama outlet/i, 'Warung Berkah'],
      [/nomor telepon/i, '08123456789'],
      [/email/i, 'outlet@example.com'],
      [/^kata sandi/i, 'password123'],
      [/konfirmasi kata sandi/i, 'password123'],
      [/alamat/i, 'Jl. Test'],
      [/kota/i, 'Jakarta'],
      [/kecamatan/i, 'Menteng'],
    ] as const) {
      fireEvent.change(screen.getByLabelText(label), { target: { value } });
    }
    fireEvent.submit(screen.getByRole('button', { name: /daftar/i }).closest('form') as HTMLFormElement);
  }

  it('blocks registration in Dummy Mode without a network call, token, or fake success', async () => {
    render(<OutletForm />);
    useDummyStore.getState().toggle();

    fillAndSubmit();

    expect(await screen.findByRole('alert')).toHaveTextContent(/dummy mode/i);
    expect(fetchMock).not.toHaveBeenCalled();
    expect(mockStoreToken).not.toHaveBeenCalled();
    expect(screen.queryByText(/pendaftaran berhasil/i)).not.toBeInTheDocument();
  });

  it('keeps real registration unchanged when Dummy Mode is off', async () => {
    render(<OutletForm />);

    fillAndSubmit();

    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    expect(String(fetchMock.mock.calls[0][0])).toContain('/auth/register');
    expect(mockStoreToken).toHaveBeenCalledWith('real-token');
  });
});
