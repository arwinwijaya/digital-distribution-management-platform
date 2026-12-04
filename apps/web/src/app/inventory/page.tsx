'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import AccessNotice, { accessNotice } from '@/components/AccessNotice';
import { Button, Card, EmptyState, Input, PageHeader, Select, Table } from '@/components/ui';
import { useAdminAccess } from '@/lib/use-admin-access';
import { useDummyStore } from '@/dummy/store';
import { newIdempotencyKey, type ListMeta } from '@/lib/admin-api';
import { MOVEMENT_LABEL, loadBalances, loadMovements, recordMovement, type MovementInput, type StockBalance, type StockMovement } from './api';

type Draft = { type: MovementInput['type']; quantity: string; reason: string };
const EMPTY_DRAFT: Draft = { type: 'stock_in', quantity: '', reason: '' };

export default function InventoryPage() {
  const access = useAdminAccess('admin_products');
  const simulation = useDummyStore((state) => state.dummyEntities);
  const notice = accessNotice(access, 'Persediaan');
  const canEdit = access.level === 'edit';

  const [search, setSearch] = useState('');
  const [balances, setBalances] = useState<StockBalance[]>([]);
  const [balanceMeta, setBalanceMeta] = useState<ListMeta | undefined>();
  const [balancePage, setBalancePage] = useState(1);
  const [movements, setMovements] = useState<StockMovement[]>([]);
  const [movementMeta, setMovementMeta] = useState<ListMeta | undefined>();
  const [movementPage, setMovementPage] = useState(1);
  const [selected, setSelected] = useState<StockBalance | null>(null);
  const [draft, setDraft] = useState<Draft>(EMPTY_DRAFT);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  const [saving, setSaving] = useState(false);
  // One key per form attempt: a double submit/retry is applied once by the server.
  const attemptKey = useRef<string>(newIdempotencyKey());

  const refresh = useCallback(async (token: string) => {
    try {
      const [b, m] = await Promise.all([loadBalances(token, search, balancePage), loadMovements(token, movementPage)]);
      setBalances(b.rows); setBalanceMeta(b.meta);
      setMovements(m.rows); setMovementMeta(m.meta);
      setError('');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Data persediaan tidak dapat dimuat.');
    }
  }, [search, balancePage, movementPage]);

  // In Dummy Mode the balances and ledger come from the in-memory simulation: reload when it changes (a sale, Reset
  // Simulation) so the page never keeps showing rows that no longer exist.
  useEffect(() => {
    if (!notice && access.token) void refresh(access.token);
  }, [notice, access.token, refresh, simulation]);

  async function submit() {
    if (!access.token || !selected) return;
    const quantity = Number(draft.quantity);
    if (!Number.isInteger(quantity) || quantity === 0) { setError('Jumlah harus bilangan bulat bukan nol.'); return; }
    setSaving(true); setError(''); setSuccess('');
    try {
      const movement = await recordMovement(access.token, { product_id: selected.id, type: draft.type, quantity, reason: draft.reason, idempotency_key: attemptKey.current });
      setSuccess(`${MOVEMENT_LABEL[movement.type] ?? movement.type} tercatat. Saldo ${selected.name}: ${movement.balance_after}.`);
      attemptKey.current = newIdempotencyKey();
      setSelected(null); setDraft(EMPTY_DRAFT);
      await refresh(access.token);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Pergerakan stok gagal dicatat.');
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="mx-auto max-w-6xl space-y-6">
      <PageHeader title="Persediaan" description="Saldo stok per produk dan buku besar pergerakan stok. Saldo dihitung dari data produk; riwayat dimulai dari pergerakan pertama yang tercatat." />
      {notice ? <AccessNotice message={notice} /> : <>
        {error && <p role="alert" className="text-sm text-danger-600">{error}</p>}
        {success && <p role="status" className="text-sm text-success-700">{success}</p>}

        <Card className="p-4">
          <form className="mb-4 flex items-end gap-3" onSubmit={(e) => { e.preventDefault(); setBalancePage(1); }}>
            <div className="w-72"><Input label="Cari produk (nama / SKU / barcode)" value={search} onChange={(e) => setSearch(e.target.value)} /></div>
          </form>
          <Table
            rows={balances}
            rowKey={(row) => row.id}
            empty={<EmptyState title="Tidak ada produk" description="Belum ada produk yang cocok." />}
            columns={[
              { key: 'name', header: 'Produk', render: (row) => <span>{row.name}{!row.is_active && <span className="ml-2 text-xs text-gray-400">nonaktif</span>}</span> },
              { key: 'sku', header: 'SKU', render: (row) => row.sku },
              { key: 'barcode', header: 'Barcode', render: (row) => row.barcode ?? '—' },
              { key: 'stock', header: 'Saldo', className: 'text-right', render: (row) => <strong>{row.stock_quantity}</strong> },
              { key: 'action', header: '', render: (row) => canEdit ? <Button size="sm" variant="secondary" onClick={() => { setSelected(row); setSuccess(''); }}>Catat pergerakan</Button> : null },
            ]}
          />
          <div className="mt-3 flex justify-between text-sm text-gray-600">
            <span>{balanceMeta ? `${balanceMeta.total} produk` : ''}</span>
            <span className="flex gap-2">
              <Button size="sm" variant="secondary" disabled={balancePage <= 1} onClick={() => setBalancePage(balancePage - 1)}>Sebelumnya</Button>
              <Button size="sm" variant="secondary" disabled={!balanceMeta?.has_more} onClick={() => setBalancePage(balancePage + 1)}>Berikutnya</Button>
            </span>
          </div>
        </Card>

        {selected && canEdit && (
          <Card className="p-4">
            <h2 className="mb-3 text-sm font-semibold text-gray-900">Pergerakan stok — {selected.name} (saldo {selected.stock_quantity})</h2>
            <div className="grid gap-3 sm:grid-cols-4">
              <Select label="Jenis" value={draft.type} onChange={(e) => setDraft({ ...draft, type: e.target.value as Draft['type'] })}>
                <option value="stock_in">Stok masuk</option>
                <option value="stock_out">Stok keluar</option>
                <option value="adjustment">Penyesuaian (+/−)</option>
              </Select>
              <Input label={draft.type === 'adjustment' ? 'Perubahan (mis. -3)' : 'Jumlah'} inputMode="numeric" value={draft.quantity} onChange={(e) => setDraft({ ...draft, quantity: e.target.value })} />
              <div className="sm:col-span-2"><Input label="Alasan / referensi" value={draft.reason} onChange={(e) => setDraft({ ...draft, reason: e.target.value })} /></div>
            </div>
            <div className="mt-3 flex gap-2">
              <Button disabled={saving || draft.reason.trim().length < 3} onClick={() => void submit()}>{saving ? 'Menyimpan...' : 'Simpan'}</Button>
              <Button variant="ghost" onClick={() => { setSelected(null); setDraft(EMPTY_DRAFT); }}>Batal</Button>
            </div>
          </Card>
        )}

        <Card className="p-4">
          <h2 className="mb-3 text-sm font-semibold text-gray-900">Riwayat pergerakan</h2>
          <Table
            rows={movements}
            rowKey={(row) => row.id}
            empty={<EmptyState title="Belum ada pergerakan" description="Pergerakan tercatat saat stok dimasukkan, disesuaikan, atau terjual." />}
            columns={[
              { key: 'time', header: 'Waktu', render: (row) => new Date(row.created_at).toLocaleString('id-ID') },
              { key: 'product', header: 'Produk', render: (row) => row.product?.name ?? `#${row.product_id}` },
              { key: 'type', header: 'Jenis', render: (row) => MOVEMENT_LABEL[row.type] ?? row.type },
              { key: 'change', header: 'Perubahan', className: 'text-right', render: (row) => <span className={row.quantity_change < 0 ? 'text-danger-600' : 'text-success-700'}>{row.quantity_change > 0 ? `+${row.quantity_change}` : row.quantity_change}</span> },
              { key: 'after', header: 'Saldo', className: 'text-right', render: (row) => row.balance_after },
              { key: 'ref', header: 'Keterangan', render: (row) => <span className="text-xs text-gray-600">{row.reason ?? '—'}{row.user ? ` · ${row.user.name}` : ''}</span> },
            ]}
          />
          <div className="mt-3 flex justify-between text-sm text-gray-600">
            <span>{movementMeta ? `${movementMeta.total} pergerakan` : ''}</span>
            <span className="flex gap-2">
              <Button size="sm" variant="secondary" disabled={movementPage <= 1} onClick={() => setMovementPage(movementPage - 1)}>Sebelumnya</Button>
              <Button size="sm" variant="secondary" disabled={!movementMeta?.has_more} onClick={() => setMovementPage(movementPage + 1)}>Berikutnya</Button>
            </span>
          </div>
        </Card>
      </>}
    </div>
  );
}
