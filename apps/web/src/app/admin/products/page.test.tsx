import React from 'react';
import '@testing-library/jest-dom';
import { render, screen, waitFor, fireEvent, act, within } from '@testing-library/react';

const mockGetStoredToken = jest.fn(() => 'test-token');
jest.mock('@/lib/api', () => ({
  apiUrl: (p: string) => `http://localhost:8000/api${p}`,
  authHeaders: (token: string) => ({ Authorization: `Bearer ${token}` }),
  getStoredToken: (...args: unknown[]) => (mockGetStoredToken as (...a: unknown[]) => string | null)(...args),
}));
import { useDummyStore } from '@/dummy/store';
import { useRbacStore } from '@/store/useRbacStore';
import { installDummy } from '@/dummy/install';
import { SORT_ALLOWLISTS } from '@/lib/admin-table';

const productsResponse = {
  status: 'success',
  data: [
    { id: 1, name: 'Kopi Kapal', sku: 'SKU-001', price: '15000.00', stock_quantity: 40 },
    { id: 2, name: 'Gula Pasir 1kg', sku: 'SKU-002', price: '19000.00', stock_quantity: 0 },
  ],
};

const historyResponse = {
  status: 'success',
  data: {
    data: [{ id: 5, product_id: 1, old_price: '14000.00', new_price: '15000.00', changed_by: 1, changed_at: '2026-09-12T10:00:00Z' }],
    meta: { limit: 20, cursor: 0, has_more: false, next_cursor: null },
  },
};

const updateResponse = {
  status: 'success',
  data: { id: 1, name: 'Kopi Kapal', price: '16000.00' },
};

/** A list response with meta.total/meta.summary + timestamp columns. */
function listResponse(overrides?: { data?: unknown[]; total?: number; outOfStock?: number; hasMore?: boolean; categories?: string[] }) {
  const data = overrides?.data ?? [
    { id: 2, name: 'Kopi Kapal', sku: 'SKU-001', price: '15000.00', stock_quantity: 40, created_at: '2026-09-05T08:00:00Z', updated_at: '2026-09-10T10:00:00Z' },
    { id: 1, name: 'Gula Pasir 1kg', sku: 'SKU-002', price: '19000.00', stock_quantity: 0, created_at: '2026-09-01T08:00:00Z', updated_at: '2026-09-11T10:00:00Z' },
  ];
  const total = overrides?.total ?? data.length;
  const outOfStock = overrides?.outOfStock ?? 1;
  return {
    status: 'success',
    data,
    meta: {
      has_more: overrides?.hasMore ?? false,
      limit: 15,
      cursor: 0,
      total,
      summary: { total, out_of_stock: outOfStock },
      ...(overrides?.categories ? { categories: overrides.categories } : {}),
    },
  };
}

function jsonResponse(body: unknown): Response {
  return { ok: true, status: 200, json: async () => body } as Response;
}

function lastProductsUrl(fetchMock: jest.Mock): string {
  const calls = fetchMock.mock.calls.filter((c) => String(c[0]).includes('/products'));
  return String(calls[calls.length - 1][0]);
}

describe('admin products page', () => {
  let originalFetch: typeof fetch | undefined;
  let fetchMock: jest.Mock;

  beforeEach(() => {
    localStorage.clear();
    useDummyStore.getState().reset();
    useRbacStore.getState().reset();
    useRbacStore.getState().hydrateFromMe({ admin_products: 'edit' }, 'admin');
    installDummy();
    mockGetStoredToken.mockReturnValue('test-token');
    originalFetch = (globalThis as unknown as { fetch?: typeof fetch }).fetch;
    fetchMock = jest.fn(async (url: unknown, options?: { method?: string }) => {
      const urlString = String(url);
      if (urlString.includes('/admin/products/') && urlString.includes('/prices')) return jsonResponse(historyResponse);
      if (urlString.includes('/admin/products') && (options?.method === 'PATCH' || options?.method === 'patch')) return jsonResponse(updateResponse);
      if (urlString.includes('/products')) return jsonResponse(productsResponse);
      return jsonResponse({});
    });
    (globalThis as unknown as { fetch: unknown }).fetch = fetchMock;
  });

  afterEach(() => {
    if (originalFetch) (globalThis as unknown as { fetch: unknown }).fetch = originalFetch;
    else delete (globalThis as unknown as { fetch?: unknown }).fetch;
    jest.restoreAllMocks();
  });

  it('memuat ulang data saat Mode Dummy diaktifkan', async () => {
    const api = await import('@/app/admin/products/api');
    const spy = jest.spyOn(api, 'fetchAdminProducts');
    const { default: Page } = await import('@/app/admin/products/page');
    render(<Page />);

    await waitFor(() => expect(spy).toHaveBeenCalled());
    const before = spy.mock.calls.length;

    act(() => {
      useDummyStore.getState().toggle();
    });

    await waitFor(() => expect(spy.mock.calls.length).toBeGreaterThan(before));
  });

  it('renders product list and price edit', async () => {
    const { default: Page } = await import('@/app/admin/products/page');
    render(<Page />);

    await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());
    expect(screen.getByText('Gula Pasir 1kg')).toBeInTheDocument();

    fireEvent.click(screen.getAllByText('Ubah harga')[0]);
    await waitFor(() => expect(screen.getByText(/Ubah harga —/)).toBeInTheDocument());

    fireEvent.click(screen.getByText('Simpan harga'));
    await waitFor(() => expect(screen.getByText('Harga produk diperbarui.')).toBeInTheDocument());
  });

  it('expands the local product detail on name trigger and keeps price action independent', async () => {
    const { default: Page } = await import('@/app/admin/products/page');
    render(<Page />);

    await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

    // Closed: trigger collapsed, no detail panel, aria-controls points at the panel id.
    const trigger = screen.getByRole('button', { name: 'Kopi Kapal' });
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    expect(trigger).toHaveAttribute('aria-controls', 'product-detail-1');
    expect(screen.queryByText('Nilai stok')).not.toBeInTheDocument();

    // Keyboard: Enter opens the panel, focus stays on the trigger.
    trigger.focus();
    fireEvent.keyDown(trigger, { key: 'Enter' });
    await waitFor(() => expect(trigger).toHaveAttribute('aria-expanded', 'true'));
    expect(trigger).toHaveAttribute('aria-controls', 'product-detail-1');
    expect(document.getElementById('product-detail-1')).toBeInTheDocument();
    expect(screen.getByText(/Nilai stok/)).toBeInTheDocument();
    expect(document.activeElement).toBe(trigger);

    // Space closes it again.
    fireEvent.keyDown(trigger, { key: ' ' });
    await waitFor(() => expect(trigger).toHaveAttribute('aria-expanded', 'false'));
    expect(document.getElementById('product-detail-1')).not.toBeInTheDocument();

    // Independent price action: opens the price editor without expanding the row.
    const priceAction = screen.getAllByRole('button', { name: 'Ubah harga' })[0];
    fireEvent.click(priceAction);
    await waitFor(() => expect(screen.getByText(/Ubah harga —/)).toBeInTheDocument());
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByText('Nilai stok')).not.toBeInTheDocument();
  });

  // ── Product management: tambah / edit / hapus ────────────────────────────
  describe('product management actions', () => {
    const methodCalls = (m: string) =>
      fetchMock.mock.calls.filter((c) => (c[1] as { method?: string } | undefined)?.method === m);
    const listCalls = () =>
      fetchMock.mock.calls.filter((c) => /\/products\?/.test(String(c[0])) && !(c[1] as { method?: string } | undefined)?.method?.match(/POST|PATCH|DELETE/));

    beforeEach(() => {
      fetchMock.mockImplementation(async (url: unknown, options?: { method?: string }) => {
        const u = String(url);
        const method = options?.method;
        if (u.includes('/prices')) return jsonResponse(historyResponse);
        if (method === 'POST' && u.endsWith('/admin/products')) return jsonResponse({ status: 'success', data: { id: 3, name: 'Teh Botol', sku: 'TEH-1', price: '5000.00' } });
        if (method === 'PATCH' && u.endsWith('/details')) return jsonResponse({ status: 'success', data: { id: 1, name: 'Kopi Premium', price: '15000.00' } });
        if (method === 'PATCH') return jsonResponse(updateResponse);
        if (method === 'DELETE') return jsonResponse({ status: 'success', data: { id: 1, is_active: false } });
        if (u.includes('/products')) return jsonResponse(productsResponse);
        return jsonResponse({});
      });
    });

    it('shows write actions for users with edit access', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      expect(screen.getByRole('button', { name: 'Tambah produk' })).toBeInTheDocument();
      expect(screen.getAllByRole('button', { name: /^Edit produk/ })).toHaveLength(2);
      expect(screen.getAllByRole('button', { name: /^Hapus produk/ })).toHaveLength(2);
    });

    it('hides all write actions (incl. Ubah harga) without edit access even with a token', async () => {
      useRbacStore.getState().hydrateFromMe({ admin_products: 'read' }, 'admin');
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      expect(screen.queryByRole('button', { name: 'Tambah produk' })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /^Edit produk/ })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /^Hapus produk/ })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Ubah harga' })).not.toBeInTheDocument();
    });

    it('creates a product via POST and reloads the list', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());
      const before = listCalls().length;

      fireEvent.click(screen.getByRole('button', { name: 'Tambah produk' }));
      fireEvent.change(screen.getByLabelText('Nama produk'), { target: { value: 'Teh Botol' } });
      fireEvent.change(screen.getByLabelText('SKU'), { target: { value: 'TEH-1' } });
      fireEvent.change(screen.getByLabelText('Harga awal (Rp)'), { target: { value: '5000' } });
      fireEvent.click(screen.getByRole('button', { name: 'Simpan produk' }));

      await waitFor(() => expect(screen.getByText('Produk ditambahkan.')).toBeInTheDocument());
      const post = methodCalls('POST');
      expect(post).toHaveLength(1);
      expect(String(post[0][0])).toMatch(/\/admin\/products$/);
      expect(JSON.parse(post[0][1].body)).toMatchObject({ name: 'Teh Botol', sku: 'TEH-1', price: 5000 });
      expect(listCalls().length).toBeGreaterThan(before);
    });

    it('shows server validation errors (duplicate SKU) and keeps the form open', async () => {
      fetchMock.mockImplementation(async (url: unknown, options?: { method?: string }) => {
        if (options?.method === 'POST') {
          return { ok: false, status: 422, json: async () => ({ message: 'x', errors: { sku: ['SKU sudah digunakan.'] } }) } as Response;
        }
        return jsonResponse(productsResponse);
      });
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      fireEvent.click(screen.getByRole('button', { name: 'Tambah produk' }));
      fireEvent.change(screen.getByLabelText('Nama produk'), { target: { value: 'Dup' } });
      fireEvent.change(screen.getByLabelText('SKU'), { target: { value: 'SKU-001' } });
      fireEvent.change(screen.getByLabelText('Harga awal (Rp)'), { target: { value: '1000' } });
      fireEvent.click(screen.getByRole('button', { name: 'Simpan produk' }));

      await waitFor(() => expect(screen.getByText('SKU sudah digunakan.')).toBeInTheDocument());
      expect(screen.getByLabelText('SKU')).toBeInTheDocument();
    });

    describe('barcode management', () => {
      const withStoredBarcode = (barcode: string | null) => {
        fetchMock.mockImplementation(async (url: unknown, options?: { method?: string }) => {
          const u = String(url);
          const method = options?.method;
          if (!method && u.endsWith('/admin/products/1')) return jsonResponse({ status: 'success', data: { id: 1, name: 'Kopi Kapal', sku: 'SKU-001', barcode } });
          if (method === 'POST') return jsonResponse({ status: 'success', data: { id: 3, name: 'Teh', sku: 'T', price: '1.00' } });
          if (method === 'PATCH') return jsonResponse({ status: 'success', data: { id: 1, name: 'Kopi Kapal', price: '15000.00' } });
          if (u.includes('/prices')) return jsonResponse(historyResponse);
          if (u.includes('/products')) return jsonResponse(productsResponse);
          return jsonResponse({});
        });
      };

      it('creates a product with a barcode kept as an exact string and previews the label', async () => {
        withStoredBarcode(null);
        const { default: Page } = await import('@/app/admin/products/page');
        render(<Page />);
        await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

        fireEvent.click(screen.getByRole('button', { name: 'Tambah produk' }));
        fireEvent.change(screen.getByLabelText('Nama produk'), { target: { value: 'Teh' } });
        fireEvent.change(screen.getByLabelText('SKU'), { target: { value: 'T-1' } });
        fireEvent.change(screen.getByLabelText('Harga awal (Rp)'), { target: { value: '1000' } });
        fireEvent.change(screen.getByLabelText('Barcode (opsional)'), { target: { value: ' 0001234 ' } });
        expect(screen.getByRole('img', { name: 'Barcode 0001234' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Simpan produk' }));

        await waitFor(() => expect(screen.getByText('Produk ditambahkan.')).toBeInTheDocument());
        const post = fetchMock.mock.calls.find((c) => (c[1] as { method?: string } | undefined)?.method === 'POST');
        expect(JSON.parse((post as [unknown, { body: string }])[1].body).barcode).toBe('0001234');
      });

      it('loads the stored barcode on edit and sends only a changed value (clear sends null)', async () => {
        withStoredBarcode('000999');
        const { default: Page } = await import('@/app/admin/products/page');
        render(<Page />);
        await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

        fireEvent.click(screen.getByRole('button', { name: 'Edit produk Kopi Kapal' }));
        await waitFor(() => expect(screen.getByLabelText('Barcode (opsional)')).toHaveValue('000999'));
        fireEvent.change(screen.getByLabelText('Barcode (opsional)'), { target: { value: '' } });
        fireEvent.click(screen.getByRole('button', { name: 'Simpan produk' }));

        await waitFor(() => expect(screen.getByText('Produk diperbarui.')).toBeInTheDocument());
        const patch = fetchMock.mock.calls.find((c) => (c[1] as { method?: string } | undefined)?.method === 'PATCH') as [unknown, { body: string }];
        expect(JSON.parse(patch[1].body)).toEqual({ barcode: null });
      });

      it('lists barcodes from ONE admin request (no per-row calls) and filters by barcode status', async () => {
        fetchMock.mockImplementation(async (url: unknown) => {
          const u = String(url);
          if (u.includes('/prices')) return jsonResponse(historyResponse);
          if (u.includes('/admin/products?')) {
            return jsonResponse(listResponse({ data: [
              { id: 1, name: 'Kopi Kapal', sku: 'SKU-001', barcode: '0001234', price: '15000.00', stock_quantity: 40 },
              { id: 2, name: 'Gula Pasir 1kg', sku: 'SKU-002', barcode: null, price: '19000.00', stock_quantity: 5 },
            ] }));
          }
          return jsonResponse({});
        });
        const { default: Page } = await import('@/app/admin/products/page');
        render(<Page />);
        await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

        const kopiRow = screen.getByText('Kopi Kapal').closest('tr') as HTMLTableRowElement;
        expect(within(kopiRow).getByText('0001234')).toBeInTheDocument();
        const gulaRow = screen.getByText('Gula Pasir 1kg').closest('tr') as HTMLTableRowElement;
        expect(gulaRow.querySelectorAll('td')[2]).toHaveTextContent('\u2014');

        const listUrls = fetchMock.mock.calls.map((c) => String(c[0])).filter((u) => u.includes('/products'));
        expect(listUrls.every((u) => u.includes('/admin/products?'))).toBe(true);
        expect(listUrls.some((u) => /\/admin\/products\/\d+/.test(u))).toBe(false);

        fireEvent.change(screen.getByLabelText('Barcode'), { target: { value: 'without' } });
        await waitFor(() => expect(String(fetchMock.mock.calls[fetchMock.mock.calls.length - 1][0])).toContain('barcode_status=without'));
      });

      it('locks the field and refuses to overwrite when the stored barcode cannot be loaded', async () => {
        fetchMock.mockImplementation(async (url: unknown, options?: { method?: string }) => {
          const u = String(url);
          if (!options?.method && u.endsWith('/admin/products/1')) return { ok: false, status: 500, json: async () => ({ message: 'boom' }) } as Response;
          if (u.includes('/prices')) return jsonResponse(historyResponse);
          return jsonResponse(productsResponse);
        });
        const { default: Page } = await import('@/app/admin/products/page');
        render(<Page />);
        await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

        fireEvent.click(screen.getByRole('button', { name: 'Edit produk Kopi Kapal' }));
        expect(await screen.findByText(/Barcode tersimpan tidak dapat dimuat/)).toBeInTheDocument();
        expect(screen.getByLabelText('Barcode (opsional)')).toBeDisabled();
      });
    });

    it('edits product details via PATCH /details and reloads the list', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());
      const before = listCalls().length;

      fireEvent.click(screen.getByRole('button', { name: 'Edit produk Kopi Kapal' }));
      expect(screen.getByLabelText('Nama produk')).toHaveValue('Kopi Kapal');
      expect(screen.getByLabelText('SKU')).toHaveValue('SKU-001');
      fireEvent.change(screen.getByLabelText('Nama produk'), { target: { value: 'Kopi Premium' } });
      fireEvent.click(screen.getByRole('button', { name: 'Simpan produk' }));

      await waitFor(() => expect(screen.getByText('Produk diperbarui.')).toBeInTheDocument());
      const patch = methodCalls('PATCH');
      expect(String(patch[0][0])).toMatch(/\/admin\/products\/1\/details$/);
      expect(JSON.parse(patch[0][1].body)).toEqual({ name: 'Kopi Premium' });
      expect(listCalls().length).toBeGreaterThan(before);
    });

    it('asks for confirmation before deleting, then DELETEs and reloads', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());
      const before = listCalls().length;

      fireEvent.click(screen.getByRole('button', { name: 'Hapus produk Kopi Kapal' }));
      expect(methodCalls('DELETE')).toHaveLength(0);
      expect(screen.getByText(/dinonaktifkan/)).toBeInTheDocument();

      // Cancel: nothing sent.
      fireEvent.click(screen.getByRole('button', { name: 'Batal' }));
      expect(methodCalls('DELETE')).toHaveLength(0);

      fireEvent.click(screen.getByRole('button', { name: 'Hapus produk Kopi Kapal' }));
      fireEvent.click(screen.getByRole('button', { name: 'Ya, hapus' }));

      await waitFor(() => expect(screen.getByText('Produk dihapus (dinonaktifkan).')).toBeInTheDocument());
      const del = methodCalls('DELETE');
      expect(del).toHaveLength(1);
      expect(String(del[0][0])).toMatch(/\/admin\/products\/1$/);
      expect(listCalls().length).toBeGreaterThan(before);
    });

    it('dummy mode: add/edit/delete never hit the network and keep positional ids', async () => {
      useDummyStore.getState().toggle();
      const api = await import('@/app/admin/products/api');
      fetchMock.mockClear();

      const first = (await api.fetchAdminProducts('t', { limit: 100, cursor: 0, sort: 'id', order: 'asc' })).products;
      const created = await api.createProduct('t', { name: 'Baru', sku: 'ZZ-NEW', price: 1000, stock_quantity: 3, category: 'X', description: null, is_active: true });
      expect(created.id).toBe(first.length + 1);

      await expect(api.createProduct('t', { name: 'Dup', sku: 'zz-new', price: 1, stock_quantity: 0, category: null, description: null, is_active: true })).rejects.toThrow(/SKU/);

      await api.deleteProduct('t', 1);
      // price-only update must not resurrect a deactivated product
      const repriced = await api.updateProductPrice('t', 1, 3000);
      expect(repriced.is_active).toBe(false);
      const edited = await api.updateProductDetails('t', 1, { name: 'Diubah' });
      expect(edited).toMatchObject({ id: 1, price: 3000, is_active: false });

      const after = (await api.fetchAdminProducts('t', { limit: 100, cursor: 0, sort: 'id', order: 'asc' })).products;
      expect(after).toHaveLength(first.length + 1);
      expect(after.find((p) => p.id === 1)).toMatchObject({ name: 'Diubah', is_active: false });
      expect(after.find((p) => p.id === first.length + 1)?.name).toBe('Baru');
      expect(fetchMock).not.toHaveBeenCalled();
    });
  });

  // ── Cycle 1: default sort + summary + timestamps ─────────────────────────
  describe('default sort, summary strip and timestamp columns', () => {
    it('requests the default created_at DESC sort on first load', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(fetchMock).toHaveBeenCalled());

      const url = lastProductsUrl(fetchMock);
      expect(url).toContain('sort=created_at');
      expect(url).toContain('order=desc');
      expect(url).toContain('cursor=0');
    });

    it('renders rows newest-first (dummy products fall back to id DESC when created_at is absent)', async () => {
      // Dummy products carry no created_at, so the created_at DESC default must
      // fall back to the deterministic id DESC tiebreaker (nulls-last).
      const { fetchAdminProducts } = await import('@/app/admin/products/api');
      useDummyStore.getState().toggle();
      expect(useDummyStore.getState().isDummy).toBe(true);

      const result = await fetchAdminProducts('t-token', { limit: 200 });
      const ids = result.products.map((p) => p.id);
      expect(ids.length).toBeGreaterThan(1);
      const descending = [...ids].sort((a, b) => b - a);
      expect(ids).toEqual(descending);
      expect(result.products[0].id).toBe(Math.max(...ids));

      // Zero network while dummy mode is ON.
      expect(fetchMock.mock.calls.filter((c) => String(c[0]).includes('/products')).length).toBe(0);
    });

    it('renders the summary strip as "N produk · M stok habis"', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (urlString.includes('/products')) return jsonResponse(listResponse({ total: 2, outOfStock: 1 }));
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);

      await waitFor(() => {
        const summary = screen.getByTestId('table-summary').textContent ?? '';
        expect(summary).toContain('2 produk');
      });
      const summary = screen.getByTestId('table-summary').textContent ?? '';
      expect(summary).toContain('1 stok habis');
      expect(summary).toContain('\u00b7');
    });

    it('renders Dibuat/Diperbarui as formatted dates (not raw ISO)', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (urlString.includes('/products')) return jsonResponse(listResponse());
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      expect(screen.getByText('Dibuat')).toBeInTheDocument();
      expect(screen.getByText('Diperbarui')).toBeInTheDocument();
      expect(screen.queryByText('2026-09-05T08:00:00Z')).not.toBeInTheDocument();
      expect(screen.queryByText('2026-09-01T08:00:00Z')).not.toBeInTheDocument();
      expect(document.body.textContent ?? '').toMatch(/2026/);
    });

    it('renders an em dash for null timestamps instead of "Invalid Date"', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (urlString.includes('/products')) {
          return jsonResponse(listResponse({
            data: [{ id: 99, name: 'Produk Tanpa Tanggal', sku: 'SKU-099', price: '5000.00', stock_quantity: 1, created_at: null, updated_at: null }],
            total: 1,
            outOfStock: 0,
          }));
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Produk Tanpa Tanggal')).toBeInTheDocument());

      const row = screen.getByText('Produk Tanpa Tanggal').closest('tr') as HTMLTableRowElement;
      const cells = Array.from(row.querySelectorAll('td'));
      // Columns: name, sku, category, status, price, stock, created_at, updated_at, action
      expect(cells[7]).toHaveTextContent('\u2014');
      expect(cells[8]).toHaveTextContent('\u2014');
      expect(screen.queryByText('Invalid Date')).not.toBeInTheDocument();
    });
  });

  // ── Cycle 1: identity columns, fallbacks and status precedence ──────────
  describe('identity columns, fallbacks and status precedence', () => {
    const identityData = [
      {
        id: 11,
        name: 'Kopi Kapal',
        sku: 'SKU-001',
        category: 'Minuman',
        price: '15000.00',
        stock_quantity: 40,
        is_active: true,
        supplier: { id: 1, name: 'PT Segar', subscription_status: 'active' },
        created_at: '2026-09-05T08:00:00Z',
        updated_at: '2026-09-10T10:00:00Z',
      },
      {
        id: 12,
        name: 'Gula Pasir 1kg',
        sku: 'SKU-002',
        category: null,
        price: '19000.00',
        stock_quantity: null,
        is_active: true,
        supplier: { id: 1, name: 'PT Segar', subscription_status: 'active' },
        created_at: null,
        updated_at: null,
      },
      {
        id: 13,
        name: 'Beras Premium',
        sku: 'SKU-003',
        category: 'Sembako',
        price: '65000.00',
        stock_quantity: 5,
        is_active: true,
        supplier: { id: 2, name: 'CV Tani', subscription_status: 'expired' },
        created_at: null,
        updated_at: null,
      },
      {
        id: 14,
        name: 'Produk Lama',
        sku: 'SKU-004',
        category: 'Sembako',
        price: '10000.00',
        stock_quantity: 0,
        is_active: false,
        supplier: { id: 2, name: 'CV Tani', subscription_status: 'expired' },
        created_at: null,
        updated_at: null,
      },
      {
        id: 15,
        name: 'Tanpa Supplier',
        sku: 'SKU-005',
        category: 'Lain',
        price: '20000.00',
        stock_quantity: 3,
        is_active: true,
        supplier: null,
        created_at: null,
        updated_at: null,
      },
    ];

    beforeEach(() => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (urlString.includes('/products')) {
          return jsonResponse({
            status: 'success',
            data: identityData,
            meta: {
              has_more: false,
              limit: 15,
              cursor: 0,
              total: identityData.length,
              summary: { total: identityData.length, out_of_stock: 1 },
            },
          });
        }
        return jsonResponse({});
      });
    });

    it('renders the required identity headers in order', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const headers = Array.from(document.querySelectorAll('thead th')).map((th) => th.textContent ?? '');
      // Sortable headers append a direction glyph; strip it for comparison.
      const labels = headers.map((h) => h.replace(/[↑↓↕]/g, '').trim());
      expect(labels).toEqual(['Nama', 'SKU', 'Barcode', 'Kategori', 'Status', 'Harga Jual', 'Stok (unit)', 'Dibuat', 'Diperbarui', 'Aksi']);
    });

    it('shows the category cell with an em dash fallback for null/empty category', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const cellsOf = (name: string) =>
        Array.from((screen.getByText(name).closest('tr') as HTMLTableRowElement).querySelectorAll('td'));

      expect(cellsOf('Kopi Kapal')[3]).toHaveTextContent('Minuman');
      expect(cellsOf('Gula Pasir 1kg')[3]).toHaveTextContent('\u2014');
      expect(cellsOf('Gula Pasir 1kg')[3]).not.toHaveTextContent('Minuman');
    });

    it('explains the order price via a tooltip on the price column', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const tooltips = screen.getAllByTitle('Harga jual yang digunakan dalam order');
      expect(tooltips.length).toBeGreaterThan(0);
      expect(tooltips[0]).toHaveTextContent(/Rp\s*15\.000/);
    });

    it('renders null stock as normalized 0 with Habis', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Gula Pasir 1kg')).toBeInTheDocument());

      const row = screen.getByText('Gula Pasir 1kg').closest('tr') as HTMLTableRowElement;
      const stockCell = row.querySelectorAll('td')[6];
      expect(stockCell).toHaveTextContent('0');
      expect(stockCell).toHaveTextContent('Habis');
      expect(stockCell).not.toHaveTextContent('\u2014');
    });

    it('derives one main status badge with Nonaktif > Tidak bisa dibeli > Aktif precedence', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const statusOf = (name: string) => {
        const row = screen.getByText(name).closest('tr') as HTMLTableRowElement;
        return row.querySelectorAll('td')[4].textContent ?? '';
      };

      expect(statusOf('Kopi Kapal').trim()).toBe('Aktif');
      expect(statusOf('Tanpa Supplier').trim()).toBe('Aktif');
      expect(statusOf('Beras Premium').trim()).toBe('Tidak bisa dibeli');
      expect(statusOf('Produk Lama').trim()).toBe('Nonaktif');
      expect(statusOf('Produk Lama')).not.toContain('Tidak bisa dibeli');
    });
  });

  // ── T4 Cycle 1: server-side filters + reset/summary/options ─────────────
  describe('server-side product filters', () => {
    it('renders complete status and stock health options with correct labels and API values', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const requestUrl = new URL(String(url));
        if (requestUrl.pathname.endsWith('/products')) {
          const response = listResponse({ data: [], total: 0, outOfStock: 0, hasMore: false });
          response.meta.categories = ['Minuman'];
          return jsonResponse(response);
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByLabelText('Status')).toBeInTheDocument());

      // Wait for categories to load from metadata
      await waitFor(() => expect(screen.getByRole('option', { name: 'Minuman' })).toBeInTheDocument());

      const statusSelect = within(screen.getByLabelText('Status'));
      expect(statusSelect.getByRole('option', { name: 'Semua' })).toBeInTheDocument();
      expect(statusSelect.getByRole('option', { name: 'Aktif' })).toBeInTheDocument();
      expect(statusSelect.getByRole('option', { name: 'Nonaktif' })).toBeInTheDocument();
      expect(statusSelect.getByRole('option', { name: 'Tidak bisa dibeli' })).toBeInTheDocument();

      const healthSelect = within(screen.getByLabelText('Kesehatan stok'));
      expect(healthSelect.getByRole('option', { name: 'Semua' })).toBeInTheDocument();
      expect(healthSelect.getByRole('option', { name: 'Habis' })).toBeInTheDocument();
      expect(healthSelect.getByRole('option', { name: 'Rendah' })).toBeInTheDocument();
      expect(healthSelect.getByRole('option', { name: 'Aman' })).toBeInTheDocument();

      const categorySelect = within(screen.getByLabelText('Kategori'));
      expect(categorySelect.getByRole('option', { name: 'Semua kategori' })).toBeInTheDocument();
      expect(categorySelect.getByRole('option', { name: 'Minuman' })).toBeInTheDocument();
      expect(categorySelect.getByRole('option', { name: 'Tanpa kategori' })).toBeInTheDocument();

      // Selecting each status sends the exact backend value
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'active' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('status=active'));
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'inactive' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('status=inactive'));
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'unpurchasable' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('status=unpurchasable'));

      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'out' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('stock_health=out'));
      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'low' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('stock_health=low'));
      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'ok' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('stock_health=ok'));
    });

    it('selecting Tanpa kategori sends the explicit no-category sentinel and filters to empty rows', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const requestUrl = new URL(String(url));
        if (requestUrl.pathname.endsWith('/products')) {
          const isNoCat = requestUrl.searchParams.get('category') === '__none__';
          return jsonResponse(listResponse({
            data: isNoCat ? [{ id: 99, name: 'Uncategorized', sku: 'SKU-99', category: '', price: '1000.00', stock_quantity: 3 }] : [],
            total: isNoCat ? 1 : 0,
            outOfStock: 0,
            hasMore: false,
            categories: ['Minuman'],
          }));
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByLabelText('Kategori')).toBeInTheDocument());
      fireEvent.change(screen.getByLabelText('Kategori'), { target: { value: '__none__' } });
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('category=__none__');
      });
      await waitFor(() => expect(screen.getByText('Uncategorized')).toBeInTheDocument());
    });

    it('excludes invalid status/stock_health/category values from requests', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        if (String(url).includes('/products')) {
          return jsonResponse(listResponse({ data: [], total: 0, outOfStock: 0, hasMore: false }));
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByLabelText('Status')).toBeInTheDocument());

      // Invalid status via direct onChange with bogus value (not in option list)
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'bogus' } });
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).not.toContain('status=');
      });

      // Invalid stock health
      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'never' } });
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).not.toContain('stock_health=');
      });

      // Invalid category (not in metadata) — setting value not present in options
      fireEvent.change(screen.getByLabelText('Kategori'), { target: { value: 'DoesNotExist' } });
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        // category=DoesNotExist would be sent but backend ignores invalid scalars; frontend should not include it
        // For our implementation, we validate against metadata — expect it to be excluded
        // But since backend ignores, the key behavior is frontend doesn't store invalid state
        // Check that our URL doesn't contain it (we guard in adapter)
        expect(url).not.toContain('category=DoesNotExist');
      });
    });

    it('clearing a filter back to Semua removes its param instead of re-sending the old value', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        if (String(url).includes('/products')) {
          return jsonResponse(listResponse({ data: [], total: 0, outOfStock: 0, hasMore: false, categories: ['Minuman'] }));
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByLabelText('Status')).toBeInTheDocument());

      // Apply each filter, then clear it back to its "Semua" option.
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'active' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('status=active'));
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: '' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).not.toContain('status='));

      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'low' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('stock_health=low'));
      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: '' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).not.toContain('stock_health='));

      fireEvent.change(screen.getByLabelText('Kategori'), { target: { value: 'Minuman' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('category=Minuman'));
      fireEvent.change(screen.getByLabelText('Kategori'), { target: { value: '' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).not.toContain('category='));
    });

    it('combines filters, resets cursor, preserves sort, closes expansion, and renders filtered metadata', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const requestUrl = new URL(String(url));
        if (requestUrl.pathname.endsWith('/products')) {
          const filtered = requestUrl.searchParams.get('category') === 'Minuman'
            && requestUrl.searchParams.get('status') === 'active'
            && requestUrl.searchParams.get('stock_health') === 'low';
          const response = listResponse({
            data: filtered
              ? [{ id: 77, name: 'Teh Filtered', sku: 'SKU-077', category: 'Minuman', price: '12000.00', stock_quantity: 5 }]
              : [{ id: 2, name: 'Kopi Kapal', sku: 'SKU-001', price: '15000.00', stock_quantity: 40 }],
            total: filtered ? 1 : 100,
            outOfStock: filtered ? 0 : 1,
            hasMore: !filtered,
          });
          response.meta.categories = ['Minuman', 'Sembako'];
          return jsonResponse(response);
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      fireEvent.click(screen.getByText('Harga Jual'));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('sort=price'));
      fireEvent.click(screen.getByText('Berikutnya'));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('cursor=15'));

      const trigger = screen.getByRole('button', { name: 'Kopi Kapal' });
      fireEvent.click(trigger);
      await waitFor(() => expect(trigger).toHaveAttribute('aria-expanded', 'true'));

      await waitFor(() => expect(screen.getByLabelText('Kategori')).toBeInTheDocument());
      expect(screen.getByRole('option', { name: 'Semua kategori' })).toBeInTheDocument();
      expect(screen.getByRole('option', { name: 'Minuman' })).toBeInTheDocument();
      expect(screen.getByRole('option', { name: 'Sembako' })).toBeInTheDocument();
      expect(screen.getByRole('option', { name: 'Tanpa kategori' })).toBeInTheDocument();

      fireEvent.change(screen.getByLabelText('Kategori'), { target: { value: 'Minuman' } });
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'active' } });
      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'low' } });

      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('category=Minuman');
        expect(url).toContain('status=active');
        expect(url).toContain('stock_health=low');
        expect(url).toContain('cursor=0');
        expect(url).toContain('sort=price');
        expect(url).toContain('order=desc');
      });
      await waitFor(() => expect(screen.getByText('Teh Filtered')).toBeInTheDocument());
      expect(screen.queryByText('Nilai stok')).not.toBeInTheDocument();
      expect(screen.getByTestId('table-summary')).toHaveTextContent('1 produk');
      expect(screen.getByTestId('table-summary')).toHaveTextContent('0 stok habis');
    });
  });

  // ── Cycle 3: list failure / retry / lifecycle cleanup ──────────────────
  describe('product list failure and retry', () => {
    it('shows a retryable alert when GET /products fails and Coba lagi reloads the list', async () => {
      let requestCount = 0;
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (!urlString.includes('/products')) return jsonResponse({});
        requestCount++;
        if (requestCount === 1) {
          throw new Error('Request timeout');
        }
        return jsonResponse(listResponse({
          data: [{ id: 1, name: 'Retry OK', sku: 'RETRY-1', category: 'Minuman', price: '5000.00', stock_quantity: 10 }],
          total: 1,
          outOfStock: 0,
          hasMore: false,
          categories: ['Minuman'],
        }));
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByRole('alert')).toBeInTheDocument());
      expect(screen.getByRole('alert')).toHaveTextContent(/timeout|tidak dapat/i);
      const retryButton = screen.getByRole('button', { name: 'Coba lagi' });
      expect(retryButton).toBeInTheDocument();
      expect(retryButton).not.toBeDisabled();

      fireEvent.click(retryButton);
      await waitFor(() => expect(screen.getByText('Retry OK')).toBeInTheDocument());
      expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('retry does not duplicate the request while one is loading', async () => {
      let resolveSuccess: (value: Response) => void = () => {};
      let requestCount = 0;
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (!urlString.includes('/products')) return jsonResponse({});
        requestCount++;
        if (requestCount === 1) {
          throw new Error('Network error');
        }
        // Subsequent calls return a promise we control.
        return new Promise((resolve) => { resolveSuccess = resolve; });
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByRole('alert')).toBeInTheDocument());
      const retryButton = screen.getByRole('button', { name: 'Coba lagi' });
      expect(requestCount).toBe(1);

      // Click retry → should make exactly one additional request.
      fireEvent.click(retryButton);
      await waitFor(() => expect(requestCount).toBe(2));
      expect(retryButton).toBeDisabled(); // button disabled while loading

      // Second activation while loading must not start another request.
      fireEvent.click(retryButton);
      await act(async () => { await new Promise((r) => setTimeout(r, 0)); });
      expect(requestCount).toBe(2);

      // Resolve the pending request → success renders, error alert goes away.
      resolveSuccess(jsonResponse(listResponse({
        data: [{ id: 7, name: 'Retry Loaded', sku: 'R-7', category: 'Minuman', price: '5000.00', stock_quantity: 4 }],
        total: 1,
        outOfStock: 0,
        hasMore: false,
        categories: ['Minuman'],
      })));
      await waitFor(() => expect(screen.getByText('Retry Loaded')).toBeInTheDocument());
      expect(screen.queryByRole('button', { name: 'Coba lagi' })).not.toBeInTheDocument();
      expect(requestCount).toBe(2);
    });

    it('aborts the in-flight list request on unmount', async () => {
      let abortSignal: AbortSignal | null = null;
      fetchMock.mockImplementation(async (url: unknown, options?: RequestInit) => {
        const urlString = String(url);
        if (!urlString.includes('/products')) return jsonResponse({});
        // Return a never-resolving promise to simulate in-flight request
        abortSignal = options?.signal as AbortSignal | null;
        return new Promise(() => {});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      const { unmount: doUnmount } = render(<Page />);
      await waitFor(() => expect(abortSignal).not.toBeNull());
      expect(abortSignal!.aborted).toBe(false);

      doUnmount();
      expect(abortSignal!.aborted).toBe(true);
    });
  });

  // ── Cycle 2: sort header click + search reset cursor + paging ────────────
  describe('sort header click + reset cursor + paging', () => {
    const pagedResponse = () => listResponse({ total: 100, outOfStock: 3, hasMore: true });

    beforeEach(() => {
      fetchMock.mockImplementation(async (url: unknown, options?: { method?: string }) => {
        const urlString = String(url);
        if (urlString.includes('/admin/products/') && urlString.includes('/prices')) return jsonResponse(historyResponse);
        if (urlString.includes('/admin/products') && (options?.method === 'PATCH' || options?.method === 'patch')) return jsonResponse(updateResponse);
        if (urlString.includes('/products')) return jsonResponse(pagedResponse());
        return jsonResponse({});
      });
    });

    it('clicking "Harga" sends sort=price&order=desc&cursor=0 then flips to order=asc', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      fireEvent.click(screen.getByText('Harga Jual'));
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('sort=price');
        expect(url).toContain('order=desc');
        expect(url).toContain('cursor=0');
      });

      await waitFor(() => expect(screen.getByText('Harga Jual')).toBeInTheDocument());
      fireEvent.click(screen.getByText('Harga Jual'));
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('sort=price');
        expect(url).toContain('order=asc');
        expect(url).toContain('cursor=0');
      });
    });

    it('changing search while on page >1 resets cursor to 0', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      // Advance to page 2 (cursor=15).
      fireEvent.click(screen.getByText('Berikutnya'));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('cursor=15'));

      const searchInput = screen.getByPlaceholderText('Nama atau SKU');
      fireEvent.change(searchInput, { target: { value: 'Kopi' } });
      fireEvent.click(screen.getByText('Cari'));

      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('search=Kopi');
        expect(url).toContain('cursor=0');
      });
    });

    it('paging preserves the active sort and filter', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const searchInput = screen.getByPlaceholderText('Nama atau SKU');
      fireEvent.change(searchInput, { target: { value: 'Kopi' } });
      fireEvent.click(screen.getByText('Cari'));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('search=Kopi'));

      await waitFor(() => expect(screen.getByText('Harga Jual')).toBeInTheDocument());
      fireEvent.click(screen.getByText('Harga Jual'));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('sort=price'));

      await waitFor(() => expect(screen.getByText('Berikutnya')).toBeInTheDocument());
      fireEvent.click(screen.getByText('Berikutnya'));
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('cursor=15');
        expect(url).toContain('sort=price');
        expect(url).toContain('search=Kopi');
      });
    });

    it('marks the default created_at header aria-sort="descending" and leaves Aksi inert', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const createdHeader = () => screen.getByText('Dibuat').closest('th') as HTMLTableCellElement;
      expect(createdHeader()).toHaveAttribute('aria-sort', 'descending');

      fireEvent.click(createdHeader());
      await waitFor(() => {
        const url = lastProductsUrl(fetchMock);
        expect(url).toContain('sort=created_at');
        expect(url).toContain('order=asc');
        expect(url).toContain('cursor=0');
      });
      await waitFor(() => expect(createdHeader()).toHaveAttribute('aria-sort', 'ascending'));

      const actionHeader = screen.getByText('Aksi').closest('th') as HTMLTableCellElement;
      expect(actionHeader).not.toHaveAttribute('aria-sort');
      const callsBefore = fetchMock.mock.calls.length;
      fireEvent.click(actionHeader);
      await act(async () => { await Promise.resolve(); });
      expect(fetchMock.mock.calls.length).toBe(callsBefore);
    });
  });

  // ── Cycle 4: expanded history lifecycle follows table state ─────────────
  describe('expanded price history lifecycle', () => {
    function deferred<T>() {
      let resolve!: (value: T) => void;
      const promise = new Promise<T>((resolvePromise) => { resolve = resolvePromise; });
      return { promise, resolve };
    }

    it('closes and aborts history on filter, sort, and page changes, suppressing a late row-A response', async () => {
      const historyRequests: Array<{ signal?: AbortSignal; deferred: ReturnType<typeof deferred<Response>> }> = [];
      fetchMock.mockImplementation(async (url: unknown, options?: RequestInit) => {
        const urlString = String(url);
        if (urlString.includes('/prices')) {
          const pending = deferred<Response>();
          historyRequests.push({ signal: options?.signal as AbortSignal | undefined, deferred: pending });
          return pending.promise;
        }
        if (urlString.includes('/products')) {
          return jsonResponse(listResponse({
            data: [
              { id: 1, name: 'Produk A', sku: 'A-1', price: '1000.00', stock_quantity: 10 },
              { id: 2, name: 'Produk B', sku: 'B-2', price: '2000.00', stock_quantity: 10 },
            ],
            total: 40,
            hasMore: true,
            categories: ['Minuman'],
          }));
        }
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Produk A')).toBeInTheDocument());

      const openA = async () => {
        await waitFor(() => expect(screen.getByRole('button', { name: 'Produk A' })).toBeInTheDocument());
        fireEvent.click(screen.getByRole('button', { name: 'Produk A' }));
        await waitFor(() => expect(historyRequests.length).toBeGreaterThan(0));
      };
      const expectClosedAndAborted = async (requestIndex: number) => {
        // Wait until the table has finished reloading first — the detail row is
        // also absent while `loading` masks the table, so the assertion must
        // observe the settled state to prove the row was really closed.
        await waitFor(() => expect(screen.queryByText('Memuat produk...')).not.toBeInTheDocument());
        await waitFor(() => expect(document.getElementById('product-detail-1')).not.toBeInTheDocument());
        expect(historyRequests[requestIndex].signal).toBeDefined();
        expect(historyRequests[requestIndex].signal).toHaveProperty('aborted', true);
      };

      await openA();
      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'active' } });
      await expectClosedAndAborted(0);

      await openA();
      fireEvent.click(screen.getByText('Harga Jual'));
      await expectClosedAndAborted(1);

      await openA();
      fireEvent.click(screen.getByRole('button', { name: 'Berikutnya' }));
      await expectClosedAndAborted(2);
      await waitFor(() => expect(screen.getByText('Produk B')).toBeInTheDocument());

      // A's late response must not paint after another row is expanded.
      fireEvent.click(screen.getByRole('button', { name: 'Produk B' }));
      await waitFor(() => expect(historyRequests.length).toBe(4));
      historyRequests[0].deferred.resolve(jsonResponse({
        status: 'success',
        data: { data: [{ id: 999, product_id: 1, old_price: '1', new_price: '999999', changed_by: 1, changed_at: '2026-09-12T10:00:00Z' }], meta: { limit: 5, cursor: 0, has_more: false, next_cursor: null } },
      }));
      await act(async () => { await Promise.resolve(); });
      expect(screen.queryByText(/Rp 9\.999\.99/)).not.toBeInTheDocument();
    });

    it('keeps the same close lifecycle in dummy mode without history network calls', async () => {
      useDummyStore.getState().toggle();
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);

      const findTrigger = () => screen.getAllByRole('button').find((button) => button.getAttribute('aria-controls')?.startsWith('product-detail-'));
      await waitFor(() => expect(findTrigger()).toBeDefined());
      fireEvent.click(findTrigger()!);
      await waitFor(() => expect(findTrigger()).toHaveAttribute('aria-expanded', 'true'));
      await waitFor(() => expect(screen.queryByText(/Nilai stok/)).toBeInTheDocument());

      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'active' } });
      await waitFor(() => expect(findTrigger()).toHaveAttribute('aria-expanded', 'false'));
      expect(fetchMock.mock.calls.filter((call) => String(call[0]).includes('/prices')).length).toBe(0);
    });
  });

  // ── Cycle 3: adapter contract + dummy parity ────────────────────────────
  describe('adapter contract + dummy parity', () => {
    it('serializes clarity filters and parses supplier/meta contract in real mode', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        if (String(url).includes('/products')) {
          return jsonResponse({
            status: 'success',
            data: [{
              id: 7,
              name: 'Teh Botol',
              category: 'Minuman',
              is_active: true,
              stock_quantity: 5,
              supplier: { id: 4, name: 'PT Segar', subscription_status: 'active' },
            }],
            meta: {
              has_more: false,
              limit: 15,
              cursor: 0,
              total: 1,
              summary: { total: 1, out_of_stock: 0 },
              categories: ['Minuman'],
            },
          });
        }
        return jsonResponse({});
      });

      const { fetchAdminProducts } = await import('@/app/admin/products/api');
      const result = await fetchAdminProducts('t-token', {
        category: 'Minuman',
        status: 'active',
        stockHealth: 'low',
        sort: 'status',
        order: 'asc',
        cursor: 0,
      });

      const url = new URL(lastProductsUrl(fetchMock));
      expect(url.searchParams.get('category')).toBe('Minuman');
      expect(url.searchParams.get('status')).toBe('active');
      expect(url.searchParams.get('stock_health')).toBe('low');
      expect(url.searchParams.get('sort')).toBe('status');
      expect(url.searchParams.get('order')).toBe('asc');
      expect(url.searchParams.get('cursor')).toBe('0');
      expect(url.searchParams.get('include_unpurchasable')).toBe('1');
      expect(result.products[0].supplier).toEqual({ id: 4, name: 'PT Segar', subscription_status: 'active' });
      expect(result.categories).toEqual(['Minuman']);
      expect(result.summary).toEqual({ total: 1, out_of_stock: 0 });
      expect(result.hasMore).toBe(false);
    });

    it('keeps category/status sorting synchronized with the backend allowlist', async () => {
      expect(SORT_ALLOWLISTS.products).toEqual(expect.arrayContaining(['category', 'status']));
    });

    it('keeps dummy filters/sort/categories/summary parity without network calls', async () => {
      const { fetchAdminProducts } = await import('@/app/admin/products/api');
      useDummyStore.getState().toggle();
      expect(useDummyStore.getState().isDummy).toBe(true);

      const all = await fetchAdminProducts('t-token', { limit: 200 });
      expect(all.categories).toEqual(Array.from(new Set(all.products.map((p) => p.category).filter(Boolean))).sort());
      expect(all.products.every((p) => p.supplier === null || p.supplier?.subscription_status)).toBe(true);

      const category = all.products.find((p) => p.category)?.category;
      expect(category).toBeTruthy();
      const filtered = await fetchAdminProducts('t-token', {
        category,
        status: 'active',
        stockHealth: 'low',
        sort: 'status',
        order: 'asc',
        limit: 200,
      });
      expect(filtered.products.every((p) => p.category?.trim() === category)).toBe(true);
      expect(filtered.products.every((p) => p.is_active === true)).toBe(true);
      expect(filtered.products.every((p) => (p.stock_quantity ?? 0) >= 1 && (p.stock_quantity ?? 0) < 11)).toBe(true);
      expect(filtered.summary).toEqual({
        total: filtered.total,
        out_of_stock: filtered.products.filter((p) => (p.stock_quantity ?? 0) <= 0).length,
      });
      expect(fetchMock.mock.calls.filter((c) => String(c[0]).includes('/products')).length).toBe(0);
    });

    it('density toggle changes the table padding class and persists to localStorage', async () => {
      fetchMock.mockImplementation(async (url: unknown) => {
        const urlString = String(url);
        if (urlString.includes('/products')) return jsonResponse(listResponse());
        return jsonResponse({});
      });

      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      let headerCell = screen.getByText('Nama', { selector: 'th' }).closest('th') as HTMLTableCellElement;
      expect(headerCell).toHaveClass('py-3');

      fireEvent.click(screen.getByRole('button', { name: 'Compact' }));
      await waitFor(() => {
        headerCell = screen.getByText('Nama', { selector: 'th' }).closest('th') as HTMLTableCellElement;
        expect(headerCell).toHaveClass('py-2');
      });
      expect(localStorage.getItem('admin:table-density')).toBe('compact');

      fireEvent.click(screen.getByRole('button', { name: 'Comfortable' }));
      await waitFor(() => {
        headerCell = screen.getByText('Nama', { selector: 'th' }).closest('th') as HTMLTableCellElement;
        expect(headerCell).toHaveClass('py-4');
      });
      expect(localStorage.getItem('admin:table-density')).toBe('comfortable');
    });

    it('dummy listDummyAdminProducts mirrors sort + offset slice + total + summary', async () => {
      const { fetchAdminProducts } = await import('@/app/admin/products/api');
      const { compareRows } = await import('@/lib/admin-table');
      useDummyStore.getState().toggle();
      expect(useDummyStore.getState().isDummy).toBe(true);

      // Default: created_at DESC → id DESC fallback (dummy products have no created_at).
      const all = await fetchAdminProducts('t-token', { limit: 200 });
      const expectedDefault = [...all.products].sort((a, b) =>
        compareRows(a as unknown as Record<string, unknown>, b as unknown as Record<string, unknown>, 'created_at', 'desc'),
      );
      expect(all.products.map((p) => p.id)).toEqual(expectedDefault.map((p) => p.id));
      expect(all.total).toBe(all.products.length);
      expect(all.summary).toEqual({
        total: all.products.length,
        out_of_stock: all.products.filter((p) => (p.stock_quantity ?? 0) <= 0).length,
      });

      // Offset slice: cursor 5, limit 5 → ids 6..10 in id DESC order.
      const page = await fetchAdminProducts('t-token', { limit: 5, cursor: 5 });
      expect(page.products.map((p) => p.id)).toEqual(all.products.slice(5, 10).map((p) => p.id));
      expect(page.hasMore).toBe(all.products.length > 10);

      // Explicit name ASC matches compareRows('name','asc').
      const byName = await fetchAdminProducts('t-token', { limit: 200, sort: 'name', order: 'asc' });
      const expectedByName = [...byName.products].sort((a, b) =>
        compareRows(a as unknown as Record<string, unknown>, b as unknown as Record<string, unknown>, 'name', 'asc'),
      );
      expect(byName.products.map((p) => p.id)).toEqual(expectedByName.map((p) => p.id));

      // Zero network while dummy mode is ON.
      expect(fetchMock.mock.calls.filter((c) => String(c[0]).includes('/products')).length).toBe(0);
    });

    it('renders the summary strip from dummy data (zero network)', async () => {
      useDummyStore.getState().toggle();
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);

      await waitFor(() => {
        const summary = screen.getByTestId('table-summary').textContent ?? '';
        expect(summary).toMatch(/\d+ produk/);
        expect(summary).toContain('stok habis');
      });
      expect(fetchMock.mock.calls.filter((c) => String(c[0]).includes('/products')).length).toBe(0);
    });
  });

  // ── T6: rendered page contract with a backend-shaped response ─────────
  describe('T6 page contract: legacy defaults, clarity fields, no fallback', () => {
    /** A response shaped exactly like the real GET /products adapter contract. */
    const contractResponse = {
      status: 'success',
      data: [
        {
          id: 11,
          name: 'Kopi Kapal',
          sku: 'SKU-001',
          price: '15000.00',
          stock_quantity: 40,
          category: 'Minuman',
          is_active: true,
          supplier: { id: 1, name: 'PT Segar', subscription_status: 'active' },
          supplier_id: 1,
          description: 'Kopi kapal sachet',
          created_at: '2026-09-05T08:00:00Z',
          updated_at: '2026-09-10T10:00:00Z',
        },
        {
          id: 12,
          name: 'Gula Pasir 1kg',
          sku: 'SKU-002',
          price: '19000.00',
          stock_quantity: 0,
          category: null,
          is_active: false,
          supplier: { id: 2, name: 'CV Tani', subscription_status: 'expired' },
          supplier_id: 2,
          description: null,
          created_at: '2026-09-01T08:00:00Z',
          updated_at: '2026-09-11T10:00:00Z',
        },
      ],
      meta: {
        has_more: false,
        limit: 15,
        cursor: 0,
        total: 2,
        summary: { total: 2, out_of_stock: 1 },
        categories: ['Minuman'],
      },
    };

    beforeEach(() => {
      fetchMock.mockImplementation(async (url: unknown) => {
        if (String(url).includes('/products')) return jsonResponse(contractResponse);
        return jsonResponse({});
      });
    });

    it('keeps legacy request defaults present (limit, cursor, include_unpurchasable, sort)', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const url = new URL(lastProductsUrl(fetchMock));
      expect(url.searchParams.get('limit')).toBe('15');
      expect(url.searchParams.get('cursor')).toBe('0');
      expect(url.searchParams.get('sort')).toBe('created_at');
      expect(url.searchParams.get('order')).toBe('desc');
      expect(url.searchParams.get('include_unpurchasable')).toBe('1');
      // No new filter params are sent by default.
      expect(url.searchParams.has('category')).toBe(false);
      expect(url.searchParams.has('status')).toBe(false);
      expect(url.searchParams.has('stock_health')).toBe(false);
    });

    it('renders identity, clarity, status and summary fields from the contract response', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      const cellsOf = (name: string) =>
        Array.from((screen.getByText(name).closest('tr') as HTMLTableRowElement).querySelectorAll('td'));

      // Identity columns: category with em dash fallback.
      expect(cellsOf('Kopi Kapal')[3]).toHaveTextContent('Minuman');
      expect(cellsOf('Gula Pasir 1kg')[3]).toHaveTextContent('\u2014');

      // Status precedence: Nonaktif for inactive product with expired supplier.
      expect(cellsOf('Kopi Kapal')[4].textContent?.trim()).toBe('Aktif');
      expect(cellsOf('Gula Pasir 1kg')[4].textContent?.trim()).toBe('Nonaktif');

      // Price and stock health normalization.
      expect(cellsOf('Kopi Kapal')[6]).toHaveTextContent('40');
      expect(cellsOf('Kopi Kapal')[6]).toHaveTextContent('Aman');
      expect(cellsOf('Gula Pasir 1kg')[6]).toHaveTextContent('0');
      expect(cellsOf('Gula Pasir 1kg')[6]).toHaveTextContent('Habis');

      // Summary strip consumes meta.summary + meta.total.
      const summary = screen.getByTestId('table-summary');
      expect(summary).toHaveTextContent('2 produk');
      expect(summary).toHaveTextContent('1 stok habis');
    });

    it('sends sort=category and sort=status when those headers are clicked (no silent fallback)', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      fireEvent.click(screen.getByText('Kategori', { selector: 'th' }));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('sort=category'));
      expect(lastProductsUrl(fetchMock)).toContain('order=desc');
      expect(lastProductsUrl(fetchMock)).toContain('cursor=0');
      await waitFor(() => expect(screen.getByText('Status', { selector: 'th' })).toBeInTheDocument());

      fireEvent.click(screen.getByText('Status', { selector: 'th' }));
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('sort=status'));
      expect(lastProductsUrl(fetchMock)).toContain('order=desc');
    });

    it('sends clarity filter params when filters change (no silent omission)', async () => {
      const { default: Page } = await import('@/app/admin/products/page');
      render(<Page />);
      await waitFor(() => expect(screen.getByText('Kopi Kapal')).toBeInTheDocument());

      fireEvent.change(screen.getByLabelText('Status'), { target: { value: 'active' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('status=active'));

      fireEvent.change(screen.getByLabelText('Kesehatan stok'), { target: { value: 'low' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('stock_health=low'));

      fireEvent.change(screen.getByLabelText('Kategori'), { target: { value: 'Minuman' } });
      await waitFor(() => expect(lastProductsUrl(fetchMock)).toContain('category=Minuman'));

      // All three params coexist in the final request.
      const url = lastProductsUrl(fetchMock);
      expect(url).toContain('status=active');
      expect(url).toContain('stock_health=low');
      expect(url).toContain('category=Minuman');
      expect(url).toContain('cursor=0');
      expect(url).toContain('include_unpurchasable=1');
    });
  });
});
