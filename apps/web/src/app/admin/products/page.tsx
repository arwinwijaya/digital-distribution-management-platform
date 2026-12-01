'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import LoginForm from '@/components/LoginForm';
import { getStoredToken } from '@/lib/api';
import {
  createProduct, deleteProduct, fetchAdminProducts, updateProductDetails, updateProductPrice,
  NO_CATEGORY_FILTER, type AdminProduct, type ProductFormInput, type ProductDetailsInput,
} from './api';
import { useRbacStore } from '@/store/useRbacStore';
import { useDummyRefresh } from '@/dummy/guards';
import { useDummyStore } from '@/dummy/store';
import BarcodeLabel from '@/components/BarcodeLabel';
import { Button, Badge, Card, EmptyState, Input, PageHeader, Table, TableSummary, TablePagination, TableDensityToggle, Select, Modal } from '@/components/ui';
import { useTableDensity } from '@/hooks/useTableDensity';
import { toggleSort, formatDateTime, type ColumnSort } from '@/lib/admin-table';
import {
  STOCK_UNIT_LABEL,
  categoryDisplay,
  classifyStockHealth,
  deriveDisplayStatus,
  normalizeStock,
  stockHealthLabel,
  type DisplayStatus,
} from './product-clarity';
import ProductRowDetail, { PRICE_TOOLTIP, ProductRowPriceAction, ProductRowTrigger } from './ProductRowDetail';
import { type PriceHistoryFetchParams } from './PriceHistoryPanel';
import { fetchPriceHistory, loadAdminProductBarcode } from './api';

/** Badge colour per derived display status (single badge, explicit precedence). */
const STATUS_BADGE_VARIANT: Record<DisplayStatus, 'green' | 'yellow' | 'gray'> = {
  Aktif: 'green',
  'Tidak bisa dibeli': 'yellow',
  Nonaktif: 'gray',
};

interface ProductFormState {
  name: string; sku: string; price: string; stock_quantity: string;
  category: string; description: string; is_active: boolean;
}
const EMPTY_FORM: ProductFormState = { name: '', sku: '', price: '', stock_quantity: '0', category: '', description: '', is_active: true };
function formFromProduct(product: AdminProduct): ProductFormState {
  return { name: product.name, sku: product.sku ?? '', price: String(product.price ?? ''), stock_quantity: String(product.stock_quantity ?? 0), category: product.category ?? '', description: product.description ?? '', is_active: product.is_active ?? true };
}
export default function AdminProductsPage() {
  const canEditProducts = useRbacStore((state) => state.canEdit('admin_products'));
  const [formOpen, setFormOpen] = useState(false);
  const [formProduct, setFormProduct] = useState<AdminProduct | null>(null);
  const [form, setForm] = useState<ProductFormState>(EMPTY_FORM);
  const [formError, setFormError] = useState<string | null>(null);
  const isDummy = useDummyStore((state) => state.isDummy);
  const [barcode, setBarcode] = useState('');
  const [originalBarcode, setOriginalBarcode] = useState<string | null>(null);
  // 'ready' = the stored barcode is known, so a diff against it is safe to send.
  const [barcodeState, setBarcodeState] = useState<'ready' | 'loading' | 'error'>('ready');
  const [formSaving, setFormSaving] = useState(false);
  const [deletingProduct, setDeletingProduct] = useState<AdminProduct | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [token, setToken] = useState<string | null>(null);
  const [products, setProducts] = useState<AdminProduct[]>([]);
  const [ready, setReady] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionSuccess, setActionSuccess] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [category, setCategory] = useState('');
  const [status, setStatus] = useState('');
  const [stockHealth, setStockHealth] = useState('');
  const [barcodeStatus, setBarcodeStatus] = useState('');
  const [categories, setCategories] = useState<string[]>([]);
  const [editingProduct, setEditingProduct] = useState<AdminProduct | null>(null);
  const [newPrice, setNewPrice] = useState('');
  const [saving, setSaving] = useState(false);
  const [expandedProductId, setExpandedProductId] = useState<number | null>(null);

  function closeExpandedRows() {
    // Closing the expanded row unmounts PriceHistoryPanel, which aborts
    // its own in-flight request via its cleanup effect.
    setExpandedProductId(null);
  }
  // Table state
  const [hasMore, setHasMore] = useState(false);
  const [sort, setSort] = useState<ColumnSort>({ column: 'created_at', order: 'desc' });
  const [cursor, setCursor] = useState(0);
  const [total, setTotal] = useState<number>();
  const [tableSummary, setTableSummary] = useState<{ total: number; out_of_stock: number }>();
  const { density, setDensity } = useTableDensity();

  // AbortController for the in-flight list request: abort on new load + unmount.
  const listAbortRef = useRef<AbortController | null>(null);

  // Latest sort/cursor readable inside `loadProducts` WITHOUT adding them to its
  // dependency list (which would otherwise re-run the mount effect and reset the
  // page on every sort/page change).
  const sortRef = useRef(sort);
  sortRef.current = sort;
  const cursorRef = useRef(cursor);
  cursorRef.current = cursor;
  const filtersRef = useRef({ category, status, stockHealth, barcodeStatus });
  filtersRef.current = { category, status, stockHealth, barcodeStatus };

  const loadProducts = useCallback(async (authToken: string, opts?: { resetCursor?: boolean; cursor?: number; sort?: ColumnSort; filters?: { category?: string; status?: string; stockHealth?: string; barcodeStatus?: string } }) => {
    // Cancel any in-flight list request (lifecycle cleanup / race guard).
    listAbortRef.current?.abort();
    const controller = new AbortController();
    listAbortRef.current = controller;
    setLoading(true);
    try {
      const nextSort = opts?.sort ?? sortRef.current;
      const nextCursor = opts?.cursor ?? (opts?.resetCursor ? 0 : cursorRef.current);
      const selectedFilters = opts?.filters ?? filtersRef.current;
      const result = await fetchAdminProducts(authToken, {
        search: search || undefined,
        category: selectedFilters.category || undefined,
        status: selectedFilters.status || undefined,
        stockHealth: selectedFilters.stockHealth || undefined,
        barcodeStatus: selectedFilters.barcodeStatus || undefined,
        limit: 15,
        cursor: nextCursor,
        sort: nextSort.column,
        order: nextSort.order,
        signal: controller.signal,
      });
      if (controller.signal.aborted) return;
      setProducts(result.products);
      setHasMore(result.hasMore);
      setCursor(nextCursor);
      if (result.total !== undefined) setTotal(result.total);
      if (result.summary) setTableSummary(result.summary);
      setCategories(result.categories ?? []);
      setError(null);
    } catch (reason) {
      if (controller.signal.aborted) return;
      setError(reason instanceof Error ? reason.message : 'Daftar produk tidak dapat dimuat.');
    } finally {
      if (listAbortRef.current === controller) setLoading(false);
    }
  }, [search]);

  // Abort in-flight request on unmount.
  useEffect(() => () => {
    listAbortRef.current?.abort();
    listAbortRef.current = null;
  }, []);

  useEffect(() => {
    const stored = getStoredToken(); setToken(stored); setReady(true);
    if (stored) loadProducts(stored, { resetCursor: true });
  }, [loadProducts]);

  useDummyRefresh(() => { if (token) void loadProducts(token, { resetCursor: true }); });

  function startEdit(product: AdminProduct) {
    setEditingProduct(product); setNewPrice(String(product.price ?? '')); setActionError(null); setActionSuccess(null);
  }

  function toggleExpanded(product: AdminProduct) {
    setExpandedProductId((current) => (current === product.id ? null : product.id));
  }

  function openCreate() {
    setFormProduct(null); setForm(EMPTY_FORM); setBarcode(''); setOriginalBarcode(null); setBarcodeState('ready'); setFormError(null); setActionError(null); setActionSuccess(null); setFormOpen(true);
  }
  function openEditProduct(product: AdminProduct) {
    setFormProduct(product); setForm(formFromProduct(product)); setFormError(null); setActionError(null); setActionSuccess(null); setFormOpen(true);
    setBarcode(''); setOriginalBarcode(null);
    if (token && !isDummy) {
      setBarcodeState('loading');
      loadAdminProductBarcode(token, product.id)
        .then((stored) => { setBarcode(stored ?? ''); setOriginalBarcode(stored); setBarcodeState('ready'); })
        .catch(() => setBarcodeState('error'));
    } else setBarcodeState('ready');
  }
  function closeForm() {
    if (formSaving) return;
    setFormOpen(false); setFormProduct(null); setFormError(null);
  }
  async function handleSaveProduct() {
    if (!token) return;
    const name = form.name.trim(); const sku = form.sku.trim();
    const price = Number(form.price); const stock = Number(form.stock_quantity === '' ? 0 : form.stock_quantity);
    if (!name) { setFormError('Nama produk wajib diisi.'); return; }
    if (!sku) { setFormError('SKU wajib diisi.'); return; }
    if (!formProduct && (form.price.trim() === '' || !Number.isFinite(price) || price < 0)) { setFormError('Harga harus angka ≥ 0.'); return; }
    if (!Number.isInteger(stock) || stock < 0) { setFormError('Stok harus bilangan bulat ≥ 0.'); return; }
    const category = form.category.trim() || null;
    const description = form.description.trim() || null;
    setFormSaving(true); setFormError(null);
    try {
      if (formProduct) {
        // Metadata only, and only what actually changed: a stale form must not
        // overwrite a newer price/status. Price changes use "Ubah harga".
        const original = formFromProduct(formProduct);
        const changes: ProductDetailsInput = {};
        if (name !== original.name) changes.name = name;
        if (sku !== original.sku) changes.sku = sku;
        if (stock !== Number(original.stock_quantity)) changes.stock_quantity = stock;
        if (category !== (formProduct.category || null)) changes.category = category;
        if (description !== (formProduct.description || null)) changes.description = description;
        if (form.is_active !== original.is_active) changes.is_active = form.is_active;
        if (!isDummy && barcodeState === 'ready' && (barcode.trim() || null) !== originalBarcode) changes.barcode = barcode.trim() || null;
        if (Object.keys(changes).length > 0) await updateProductDetails(token, formProduct.id, changes);
      } else {
        const input: ProductFormInput = { name, sku, price, stock_quantity: stock, category, description, is_active: form.is_active };
        if (!isDummy && barcode.trim()) input.barcode = barcode.trim();
        await createProduct(token, input);
      }
      setFormOpen(false); setFormProduct(null);
      setActionSuccess(formProduct ? 'Produk diperbarui.' : 'Produk ditambahkan.');
      await loadProducts(token, { resetCursor: !formProduct, filters: filtersRef.current });
    } catch (reason) { setFormError(reason instanceof Error ? reason.message : 'Produk tidak dapat disimpan.'); }
    finally { setFormSaving(false); }
  }
  async function handleConfirmDelete() {
    if (!token || !deletingProduct) return;
    setDeleting(true); setActionError(null); setActionSuccess(null);
    try {
      await deleteProduct(token, deletingProduct.id);
      if (expandedProductId === deletingProduct.id) closeExpandedRows();
      setDeletingProduct(null); setActionSuccess('Produk dihapus (dinonaktifkan).');
      await loadProducts(token, { filters: filtersRef.current });
    } catch (reason) { setDeletingProduct(null); setActionError(reason instanceof Error ? reason.message : 'Produk tidak dapat dihapus.'); }
    finally { setDeleting(false); }
  }

  async function handleSavePrice() {
    if (!token || !editingProduct) return;
    const parsed = Number(newPrice);
    if (!Number.isFinite(parsed) || parsed < 0) { setActionError('Harga harus angka ≥ 0.'); return; }
    setSaving(true); setActionError(null); setActionSuccess(null);
    try {
      const updated = await updateProductPrice(token, editingProduct.id, parsed);
      setProducts((prev) => prev.map((p) => (p.id === editingProduct.id ? { ...p, ...updated } : p)));
      setEditingProduct(null); setActionSuccess('Harga produk diperbarui.');
    } catch (reason) { setActionError(reason instanceof Error ? reason.message : 'Harga tidak dapat diperbarui.'); } finally { setSaving(false); }
  }

  if (!ready) return <p className="text-sm text-gray-500">Memuat...</p>;
  if (!token) return <div className="mx-auto max-w-6xl"><PageHeader title="Kelola produk" description="Lihat daftar produk, ubah harga, dan lihat riwayat perubahan harga." /><div className="mb-5 rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">Masuk sebagai administrator untuk mengelola produk.</div><LoginForm expectedRole="admin" onLogin={(nextToken) => { setToken(nextToken); loadProducts(nextToken, { resetCursor: true }); }} /></div>;

  const columns = [
    {
      key: 'name',
      header: 'Nama',
      render: (p: AdminProduct) => (
        <ProductRowTrigger
          product={p}
          detailId={`product-detail-${p.id}`}
          expanded={expandedProductId === p.id}
          onToggle={() => toggleExpanded(p)}
        />
      ),
    },
    { key: 'sku', header: 'SKU', render: (p: AdminProduct) => <span className="text-sm text-gray-600">{p.sku ?? '—'}</span> },
    { key: 'barcode', header: 'Barcode', render: (p: AdminProduct) => <span className="font-mono text-xs text-gray-600">{p.barcode ?? '—'}</span> },
    {
      key: 'category',
      header: 'Kategori',
      render: (p: AdminProduct) => <span className="text-sm text-gray-600">{categoryDisplay(p.category)}</span>,
    },
    {
      key: 'status',
      header: 'Status',
      render: (p: AdminProduct) => {
        const status = deriveDisplayStatus({ is_active: p.is_active, supplier: p.supplier ?? undefined });
        return <Badge variant={STATUS_BADGE_VARIANT[status]}>{status}</Badge>;
      },
    },
    {
      key: 'price',
      header: 'Harga Jual',
      render: (p: AdminProduct) => (
        <span className="font-medium" title={PRICE_TOOLTIP}>
          Rp {Number(p.price ?? 0).toLocaleString('id-ID')}
        </span>
      ),
    },
    {
      key: 'stock_quantity',
      header: STOCK_UNIT_LABEL,
      render: (p: AdminProduct) => {
        const stock = normalizeStock(p.stock_quantity);
        const health = classifyStockHealth(p.stock_quantity);
        const tone = health === 'out' ? 'text-danger-600' : health === 'low' ? 'text-warning-700' : 'text-success-700';
        return (
          <span className="inline-flex items-baseline gap-2">
            <span className={`font-medium ${tone}`}>{stock}</span>
            <span className="text-xs">{stockHealthLabel(health)}</span>
          </span>
        );
      },
    },
    {
      key: 'created_at',
      header: 'Dibuat',
      render: (p: AdminProduct) => <span className="text-xs text-gray-600">{formatDateTime(p.created_at ?? null)}</span>,
    },
    {
      key: 'updated_at',
      header: 'Diperbarui',
      render: (p: AdminProduct) => <span className="text-xs text-gray-600">{formatDateTime(p.updated_at ?? null)}</span>,
    },
    {
      key: 'action',
      header: 'Aksi',
      render: (p: AdminProduct) => (
        <div className="flex flex-wrap items-center gap-2">
          {canEditProducts && <>
            <ProductRowPriceAction product={p} onPrice={startEdit} />
            <Button size="sm" variant="outline" type="button" aria-label={`Edit produk ${p.name}`} onClick={() => openEditProduct(p)}>Edit</Button>
            <Button size="sm" variant="danger" type="button" aria-label={`Hapus produk ${p.name}`} onClick={() => { setActionError(null); setActionSuccess(null); setDeletingProduct(p); }}>Hapus</Button>
          </>}
        </div>
      ),
    },
  ];

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader title="Kelola produk" description="Tambah, edit, dan hapus produk, perbarui harga, serta pantau riwayat perubahan."
        action={canEditProducts ? <Button type="button" onClick={openCreate}>Tambah produk</Button> : undefined} />
      {error && (
        <div role="alert" className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">
          <span>{error}</span>
          <Button size="sm" variant="secondary" onClick={() => { if (loading) return; token && loadProducts(token, { filters: filtersRef.current }); }} disabled={loading}>
            Coba lagi
          </Button>
        </div>
      )}
      {actionError && <p role="alert" className="mb-3 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">{actionError}</p>}
      {actionSuccess && <p className="mb-3 rounded-lg border border-success-200 bg-success-50 p-3 text-sm text-success-700">{actionSuccess}</p>}
      <Card className="mb-5 p-5">
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Input label="Cari produk" placeholder="Nama atau SKU" title="Nama, SKU (sebagian), atau barcode (cocok persis)" value={search} onChange={(e) => setSearch(e.target.value)} />
          <Select label="Kategori" value={category} onChange={(e) => {
            const next = e.target.value === NO_CATEGORY_FILTER || categories.includes(e.target.value) ? e.target.value : '';
            setCategory(next); closeExpandedRows();
            if (token) void loadProducts(token, { resetCursor: true, filters: { category: next, status, stockHealth, barcodeStatus } });
          }}>
            <option value="">Semua kategori</option>
            {categories.map((value) => <option key={value} value={value}>{value}</option>)}
            <option value={NO_CATEGORY_FILTER}>Tanpa kategori</option>
          </Select>
          <Select label="Status" value={status} onChange={(e) => {
            const next = ['active', 'inactive', 'unpurchasable'].includes(e.target.value) ? e.target.value : '';
            setStatus(next); closeExpandedRows();
            if (token) void loadProducts(token, { resetCursor: true, filters: { category, status: next, stockHealth, barcodeStatus } });
          }}>
            <option value="">Semua</option>
            <option value="active">Aktif</option>
            <option value="inactive">Nonaktif</option>
            <option value="unpurchasable">Tidak bisa dibeli</option>
          </Select>
          <Select label="Kesehatan stok" value={stockHealth} onChange={(e) => {
            const next = ['out', 'low', 'ok'].includes(e.target.value) ? e.target.value : '';
            setStockHealth(next); closeExpandedRows();
            if (token) void loadProducts(token, { resetCursor: true, filters: { category, status, stockHealth: next, barcodeStatus } });
          }}>
            <option value="">Semua</option>
            <option value="out">Habis</option>
            <option value="low">Rendah</option>
            <option value="ok">Aman</option>
          </Select>
          {!isDummy && (
            <Select label="Barcode" value={barcodeStatus} onChange={(e) => {
              const next = ['with', 'without'].includes(e.target.value) ? e.target.value : '';
              setBarcodeStatus(next); closeExpandedRows();
              if (token) void loadProducts(token, { resetCursor: true, filters: { category, status, stockHealth, barcodeStatus: next } });
            }}>
              <option value="">Semua</option>
              <option value="with">Sudah ada barcode</option>
              <option value="without">Belum ada barcode</option>
            </Select>
          )}
          <div className="flex items-end"><Button onClick={() => token && loadProducts(token, { resetCursor: true })} disabled={loading} className="w-full">Cari</Button></div>
        </div>
      </Card>
      <div className="grid gap-5 lg:grid-cols-[1.7fr_1fr]">
        <Card className="overflow-hidden">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3">
            <TableSummary
              total={total ?? products.length}
              breakdown={tableSummary ? [{ label: 'stok habis', value: tableSummary.out_of_stock }] : undefined}
              noun="produk"
            />
            <TableDensityToggle value={density} onChange={setDensity} />
          </div>
          {loading ? (
            <p className="p-8 text-sm text-gray-500">Memuat produk...</p>
          ) : (
            <>
              <Table
                columns={columns}
                rows={products}
                rowKey={(p) => p.id}
                density={density}
                sortableColumns={['name', 'sku', 'category', 'status', 'price', 'stock_quantity', 'created_at', 'updated_at']}
                sort={sort}
                onSort={(column) => {
                  const next = toggleSort(sortRef.current, column);
                  setSort(next);
                  closeExpandedRows();
                  if (token) void loadProducts(token, { resetCursor: true, sort: next });
                }}
                empty={<EmptyState icon={<span>📦</span>} title="Belum ada produk" description="Produk akan muncul di sini." />}
              />
              {expandedProductId !== null && (() => {
                const expandedProduct = products.find((product) => product.id === expandedProductId);
                return expandedProduct ? (
                  <ProductRowDetail
                    product={expandedProduct}
                    detailId={`product-detail-${expandedProduct.id}`}
                    onClose={closeExpandedRows}
                    historyFetch={(params: PriceHistoryFetchParams) =>
                      fetchPriceHistory(token as string, expandedProduct.id, {
                        limit: params.limit,
                        cursor: params.cursor,
                        signal: params.signal,
                      })}
                  />
                ) : null;
              })()}
            </>
          )}
          <TablePagination
            cursor={cursor}
            limit={15}
            total={total}
            hasMore={hasMore}
            onPageChange={(nextCursor) => {
              setCursor(nextCursor);
              closeExpandedRows();
              if (token) void loadProducts(token, { cursor: nextCursor, filters: filtersRef.current });
            }}
          />
        </Card>
        <div className="space-y-5">
          {editingProduct && (
            <Card className="p-5">
              <h3 className="text-sm font-semibold text-gray-900">Ubah harga — {editingProduct.name}</h3>
              <div className="mt-4 space-y-3">
                <Input label="Harga baru (Rp)" type="number" min="0" step="100" value={newPrice} onChange={(e) => setNewPrice(e.target.value)} />
                <div className="flex gap-2">
                  <Button onClick={handleSavePrice} disabled={saving}>{saving ? 'Menyimpan...' : 'Simpan harga'}</Button>
                  <Button variant="ghost" onClick={() => setEditingProduct(null)}>Batal</Button>
                </div>
              </div>
            </Card>
          )}

        </div>
      </div>
      <Modal open={formOpen} onClose={closeForm} title={formProduct ? `Edit produk — ${formProduct.name}` : 'Tambah produk'} footer={<>
        <Button variant="ghost" onClick={closeForm} disabled={formSaving}>Batal</Button>
        <Button onClick={handleSaveProduct} disabled={formSaving}>{formSaving ? 'Menyimpan...' : 'Simpan produk'}</Button>
      </>}>
        <div className="space-y-3">
          {formError && <p role="alert" className="rounded-lg border border-danger-200 bg-danger-50 p-2 text-sm text-danger-700">{formError}</p>}
          <Input id="product-form-name" label="Nama produk" maxLength={255} value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} />
          <Input id="product-form-sku" label="SKU" maxLength={255} value={form.sku} onChange={(e) => setForm((f) => ({ ...f, sku: e.target.value }))} />
          {!isDummy && <>
            <Input id="product-form-barcode" label="Barcode (opsional)" maxLength={64} inputMode="text" value={barcodeState === 'loading' ? '' : barcode} placeholder={barcodeState === 'loading' ? 'Memuat barcode...' : 'Scan atau ketik; angka nol di depan dipertahankan'} disabled={barcodeState !== 'ready'} onChange={(e) => setBarcode(e.target.value)} />
            {barcodeState === 'error' && <p role="alert" className="text-xs text-danger-600">Barcode tersimpan tidak dapat dimuat; bidang dikunci agar tidak menimpa data. Tutup dan buka kembali.</p>}
            {barcodeState === 'ready' && <BarcodeLabel value={barcode} name={form.name.trim() || undefined} sku={form.sku.trim() || undefined} />}
          </>}
          <div className="grid gap-3 sm:grid-cols-2">
            {!formProduct && <Input id="product-form-price" label="Harga awal (Rp)" type="number" min="0" step="100" value={form.price} onChange={(e) => setForm((f) => ({ ...f, price: e.target.value }))} />}
            <Input id="product-form-stock" label="Stok" type="number" min="0" step="1" value={form.stock_quantity} onChange={(e) => setForm((f) => ({ ...f, stock_quantity: e.target.value }))} />
          </div>
          <Input id="product-form-category" label="Kategori produk" maxLength={255} value={form.category} onChange={(e) => setForm((f) => ({ ...f, category: e.target.value }))} />
          <Input id="product-form-description" label="Deskripsi" maxLength={5000} value={form.description} onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))} />
          <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={form.is_active} onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))} />Produk aktif</label>
        </div>
      </Modal>
      <Modal open={deletingProduct !== null} onClose={() => { if (!deleting) setDeletingProduct(null); }} title="Hapus produk?" footer={<>
        <Button variant="ghost" onClick={() => setDeletingProduct(null)} disabled={deleting}>Batal</Button>
        <Button variant="danger" onClick={handleConfirmDelete} disabled={deleting}>{deleting ? 'Menghapus...' : 'Ya, hapus'}</Button>
      </>}>
        <p><strong>{deletingProduct?.name}</strong> akan dinonaktifkan: tidak bisa dipesan lagi, tetapi tetap tampil sebagai Nonaktif di daftar ini. Riwayat pesanan dan riwayat harga tetap tersimpan.</p>
      </Modal>
    </div>
  );
}
