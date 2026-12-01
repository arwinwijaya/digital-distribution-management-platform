import React from 'react';
import '@testing-library/jest-dom';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { getDummyMatrix } from '@/dummy/rbac';
import SettingsPage from './page';

jest.mock('next/link', () => {
  const React = require('react');
  return React.forwardRef(function Link({ children, href, ...rest }: { children: React.ReactNode; href: string } & Record<string, unknown>, ref: React.Ref<HTMLAnchorElement>) {
    return <a href={href} ref={ref} {...rest}>{children}</a>;
  });
});

const SETTINGS = { company_name: 'PT Maju', company_address: 'Jl. A', company_phone: '021', receipt_footer: 'Terima kasih', receipt_default_paper: '80' };
const METHODS = [{ id: 1, code: 'cash', name: 'Tunai', type: 'cash', is_active: true }];

type Call = { url: string; method: string; body?: Record<string, unknown> };
let calls: Call[];
let originalFetch: typeof fetch | undefined;
const ok = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as Response;

function mockApi() {
  calls = [];
  originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
  (globalThis as unknown as { fetch: unknown }).fetch = jest.fn(async (url: unknown, init?: { method?: string; body?: string }) => {
    const target = String(url);
    calls.push({ url: target, method: init?.method ?? 'GET', body: init?.body ? JSON.parse(init.body) : undefined });
    if (target.includes('/admin/settings')) return ok({ data: init?.method === 'PATCH' ? { ...SETTINGS, ...JSON.parse(init.body as string) } : SETTINGS });
    if (target.includes('/admin/payment-methods') && init?.method === 'PATCH') return ok({ data: { ...METHODS[0], is_active: false } });
    if (target.includes('/admin/payment-methods')) return ok({ data: METHODS });
    return ok({}, 404);
  });
}

beforeEach(() => {
  localStorage.clear();
  localStorage.setItem('ddp_token', 't');
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
  useRbacStore.getState().hydrateFromMe(getDummyMatrix('admin'), 'admin');
});
afterEach(() => {
  cleanup();
  if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
  useDummyStore.getState().reset();
  useRbacStore.getState().reset();
});

describe('Pengaturan page', () => {
  it('loads settings, saves a change, and toggles a payment method', async () => {
    mockApi();
    render(<SettingsPage />);
    const name = await screen.findByLabelText('Nama perusahaan');
    expect(name).toHaveValue('PT Maju');

    fireEvent.change(name, { target: { value: 'PT Baru' } });
    fireEvent.click(screen.getByRole('button', { name: 'Simpan pengaturan' }));
    await waitFor(() => expect(screen.getByText('Pengaturan tersimpan.')).toBeInTheDocument());
    const patch = calls.find((c) => c.method === 'PATCH' && c.url.includes('/admin/settings'));
    expect(patch?.body).toMatchObject({ company_name: 'PT Baru', receipt_default_paper: '80' });

    fireEvent.click(await screen.findByRole('button', { name: 'Nonaktifkan' }));
    await waitFor(() => expect(calls.some((c) => c.method === 'PATCH' && c.url.includes('/admin/payment-methods/1'))).toBe(true));
    expect(calls.find((c) => c.url.includes('/admin/payment-methods/1'))?.body).toEqual({ is_active: false });
  });

  it('shows no panels and makes no admin call for roles without kasir_settings', async () => {
    useRbacStore.getState().hydrateFromMe(getDummyMatrix('finance'), 'finance');
    mockApi();
    render(<SettingsPage />);
    await screen.findByText('Pengaturan');
    expect(screen.queryByLabelText('Nama perusahaan')).not.toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it('does no network in Dummy Mode', async () => {
    mockApi();
    useDummyStore.getState().toggle();
    render(<SettingsPage />);
    expect(await screen.findByText(/Mode Dummy aktif/)).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});
