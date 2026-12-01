'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import LoginForm from '@/components/LoginForm';
import { apiUrl, authHeaders, getStoredToken } from '@/lib/api';
import type { Order } from '@/components/OrderForm';
import { Button, Card, EmptyState, Modal, PageHeader, Select, StatusBadge, Table, TablePagination, TableSummary, TableDensityToggle, Textarea } from '@/components/ui';
import { formatDateTime, toggleSort, type ColumnSort } from '@/lib/admin-table';
import { useTableDensity } from '@/hooks/useTableDensity';
import { assertRealWriteAllowed } from '@/dummy/guards';
import { useRbacStore } from '@/store/useRbacStore';
import { useDummyStore } from '@/dummy/store';
import { dummyAdminOrder, dummyAdminOrders, dummyApproveOrder, dummyOverrideOrderChannel } from '@/dummy/orders';
import { loadActiveSalesChannels, type ActiveSalesChannel } from '@/app/admin/outlets/api';

/** Local row type: the shared `Order` shape plus the list-only timestamps. */
type ChannelRef = { id: number; code: string; name: string } | null;
type AdminOrder = Order & { created_at?: string | null; updated_at?: string | null; sales_channel?: ChannelRef };

const PAGE_LIMIT = 100;

export default function AdminOrdersPage() {
  const [token, setToken] = useState<string | null>(null);
  const [orders, setOrders] = useState<AdminOrder[]>([]);
  const [selected, setSelected] = useState<Order | null>(null);
  const [ready, setReady] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Table state
  const [sort, setSort] = useState<ColumnSort>({ column: 'created_at', order: 'desc' });
  const [cursor, setCursor] = useState(0);
  const [total, setTotal] = useState<number>();
  const [hasMore, setHasMore] = useState(false);
  const { density, setDensity } = useTableDensity();
  const [channels, setChannels] = useState<ActiveSalesChannel[]>([]);
  const [channelFilter, setChannelFilter] = useState('');
  const [overrideOpen, setOverrideOpen] = useState(false);
  const role = useRbacStore((state) => state.role);
  const canEditOrders = useRbacStore((state) => state.canEdit('admin_orders'));
  // The server enforces admin/owner + admin_orders:edit; the button is only hidden for those who cannot succeed.
  const canOverride = canEditOrders && (role === 'admin' || role === 'platform_owner');
  const channelFilterRef = useRef(channelFilter);
  channelFilterRef.current = channelFilter;

  // Latest sort/cursor readable inside `loadOrders` WITHOUT adding them to its
  // dependency list (which would otherwise re-run the mount effect on change).
  const sortRef = useRef(sort);
  sortRef.current = sort;
  const cursorRef = useRef(cursor);
  cursorRef.current = cursor;

  const loadOrders = useCallback(async (authToken: string, opts?: { resetCursor?: boolean; cursor?: number; sort?: ColumnSort }) => {
    setLoading(true); setError(null);
    try {
      const nextSort = opts?.sort ?? sortRef.current;
      const nextCursor = opts?.cursor ?? (opts?.resetCursor ? 0 : cursorRef.current);
      const query = new URLSearchParams({
        limit: String(PAGE_LIMIT),
        cursor: String(nextCursor),
        sort: nextSort.column,
        order: nextSort.order,
        include_channel: '1',
      });
      if (channelFilterRef.current) query.set('sales_channel_id', channelFilterRef.current);
      // Dummy Mode (DM-3): the approval queue is simulated over the shared dummy orders; nothing is requested.
      const dummyMode = useDummyStore.getState().isDummy;
      const response = dummyMode ? { ok: true } : await fetch(apiUrl(`/admin/orders?${query.toString()}`), { headers: authHeaders(authToken) });
      const data = dummyMode ? dummyAdminOrders({ limit: PAGE_LIMIT, cursor: nextCursor, sort: nextSort.column, order: nextSort.order, channelId: channelFilterRef.current ? Number(channelFilterRef.current) : null }) : await (response as Response).json();
      if (!response.ok) throw new Error(data.message || 'Pesanan tidak dapat dimuat.');
      const meta = data.meta as { has_more?: boolean; cursor?: number; total?: number } | undefined;
      setOrders(data.data);
      setHasMore(Boolean(meta?.has_more));
      setCursor(meta?.cursor ?? nextCursor);
      if (meta?.total !== undefined) setTotal(Number(meta.total));
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Pesanan tidak dapat dimuat.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { const stored = getStoredToken(); setToken(stored); setReady(true); if (stored) { loadOrders(stored, { resetCursor: true }); loadActiveSalesChannels(stored).then(setChannels).catch(() => setChannels([])); } }, [loadOrders]);
  async function showOrder(id: number) { if (!token) return; const dummyMode = useDummyStore.getState().isDummy; const response = dummyMode ? { ok: true } : await fetch(apiUrl(`/admin/orders/${id}`), { headers: authHeaders(token) }); const data = dummyMode ? { data: dummyAdminOrder(id) } : await (response as Response).json(); if (response.ok) { const row = orders.find((order) => order.id === id); setSelected({ ...data.data, sales_channel: data.data.sales_channel ?? row?.sales_channel ?? null }); } else setError(data.message || 'Detail pesanan tidak dapat dimuat.'); }
  async function approve(id: number) { if (!token) return; try { assertRealWriteAllowed(); } catch (reason) { setError(reason instanceof Error ? reason.message : 'Dummy Mode aktif.'); return; } const dummyMode = useDummyStore.getState().isDummy; let response: { ok: boolean } = { ok: true }; let data: { data?: unknown; message?: string };
    if (dummyMode) { try { data = { data: dummyApproveOrder(id) }; } catch (reason) { response = { ok: false }; data = { message: reason instanceof Error ? reason.message : 'Pesanan tidak dapat disetujui.' }; } } else { const live = await fetch(apiUrl(`/orders/${id}/approve`), { method: 'PUT', headers: authHeaders(token) }); response = live; data = await live.json(); } if (!response.ok) { setError(data.message || 'Pesanan tidak dapat disetujui.'); return; } setSelected(data.data as Order); await loadOrders(token); }

  if (!ready) return <p className="text-sm text-gray-500">Memuat...</p>;
  if (!token) return <div className="mx-auto max-w-6xl"><PageHeader title="Kelola pesanan" description="Tinjau dan setujui pesanan dari outlet." /><div className="mb-5 rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">Masuk sebagai administrator untuk mengelola pesanan.</div><LoginForm expectedRole="admin" onLogin={(nextToken) => { setToken(nextToken); loadOrders(nextToken); }} /></div>;
  const columns = [
    { key: 'order_id', header: 'Pesanan', render: (order: AdminOrder) => <button onClick={() => showOrder(order.id)} className="font-semibold text-primary-700 hover:underline" data-testid={`admin-order-detail-${order.id}`}>{order.order_id}</button> },
    { key: 'status', header: 'Status', render: (order: AdminOrder) => <StatusBadge status={order.status} /> },
    { key: 'sales_channel', header: 'Channel', render: (order: AdminOrder) => <span className="text-xs text-gray-700" data-testid={`admin-order-channel-${order.id}`}>{order.sales_channel?.name ?? '—'}</span> },
    { key: 'total_amount', header: 'Total', render: (order: AdminOrder) => <span className="font-medium">Rp {Number(order.total_amount).toLocaleString('id-ID')}</span> },
    { key: 'created_at', header: 'Dibuat', render: (order: AdminOrder) => <span className="text-xs text-gray-600">{formatDateTime(order.created_at ?? null)}</span> },
    { key: 'updated_at', header: 'Diperbarui', render: (order: AdminOrder) => <span className="text-xs text-gray-600">{formatDateTime(order.updated_at ?? null)}</span> },
    { key: 'action', header: 'Aksi', render: (order: AdminOrder) => <Button size="sm" onClick={() => approve(order.id)} disabled={order.status.toLowerCase() !== 'new'} data-testid={`admin-order-approve-${order.id}`}>Setujui</Button> },
  ];
  return <div className="mx-auto max-w-6xl"><PageHeader title="Kelola pesanan" description="Tinjau, setujui, dan pantau pesanan outlet." />{error && <p role="alert" className="mb-5 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700" data-testid="admin-orders-error">{error}</p>}<div className="grid gap-5 lg:grid-cols-[1.35fr_1fr]"><Card className="overflow-hidden"><div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3"><TableSummary total={total ?? orders.length} noun="pesanan" /><div className="flex items-center gap-3"><label className="flex items-center gap-2 text-xs text-gray-600">Channel<select aria-label="Filter channel" data-testid="admin-orders-channel-filter" className="rounded border border-gray-200 px-2 py-1 text-xs" value={channelFilter} onChange={(e) => { setChannelFilter(e.target.value); channelFilterRef.current = e.target.value; if (token) void loadOrders(token, { resetCursor: true }); }}><option value="">Semua channel</option>{channels.map((channel) => <option key={channel.id} value={channel.id}>{channel.name}</option>)}</select></label><TableDensityToggle value={density} onChange={setDensity} /></div></div>{loading && orders.length === 0 ? <p className="p-8 text-sm text-gray-500">Memuat pesanan...</p> : <div data-testid="admin-orders-table"><Table columns={columns} rows={orders} rowKey={(order) => order.id} density={density} sortableColumns={['created_at', 'updated_at', 'order_id', 'status', 'total_amount']} sort={sort} onSort={(column) => { const next = toggleSort(sortRef.current, column); setSort(next); if (token) void loadOrders(token, { resetCursor: true, sort: next }); }} empty={<EmptyState icon={<span>🛒</span>} title="Belum ada pesanan" description="Pesanan baru dari outlet akan muncul di sini." />}/></div>}<TablePagination cursor={cursor} limit={PAGE_LIMIT} total={total} hasMore={hasMore} onPageChange={(nextCursor) => { setCursor(nextCursor); if (token) void loadOrders(token, { cursor: nextCursor }); }} /></Card><Card className="p-5" data-testid="admin-order-detail">{selected ? <><div className="flex items-center justify-between"><h2 className="text-base font-semibold text-gray-900">{selected.order_id}</h2><StatusBadge status={selected.status} /></div><p className="mt-3 text-lg font-bold text-gray-900">Rp {Number(selected.total_amount).toLocaleString('id-ID')}</p><p className="mt-2 flex items-center gap-2 text-sm text-gray-600" data-testid="admin-order-detail-channel">Channel: <span className="font-medium text-gray-800">{(selected as AdminOrder).sales_channel?.name ?? 'Belum ditetapkan'}</span>{canOverride && <Button size="sm" variant="secondary" onClick={() => setOverrideOpen(true)} data-testid="admin-order-channel-override">Ubah channel</Button>}</p><h3 className="mt-6 border-b border-gray-100 pb-2 text-sm font-semibold text-gray-900">Riwayat status</h3><ol className="mt-3 space-y-3 border-l-2 border-primary-100 pl-4 text-sm text-gray-600">{(selected.status_history || []).map((history) => <li key={`${history.status}-${history.created_at}`}><span className="font-medium text-gray-800">{history.status}</span><br /><span className="text-xs">{new Date(history.created_at).toLocaleString('id-ID')}</span></li>)}</ol></> : <EmptyState icon={<span>👆</span>} title="Pilih pesanan" description="Pilih nomor pesanan di tabel untuk melihat detail." />}</Card></div><ChannelOverrideDialog open={overrideOpen && !!selected} order={selected as AdminOrder | null} channels={channels} onClose={() => setOverrideOpen(false)} onSubmit={async (channelId, reason) => {
    if (!token || !selected) return;
    if (useDummyStore.getState().isDummy) {
      dummyOverrideOrderChannel(selected.id, channelId, reason);
    } else {
      assertRealWriteAllowed();
      const response = await fetch(apiUrl(`/admin/orders/${selected.id}/sales-channel`), { method: 'PATCH', headers: { ...authHeaders(token), 'Content-Type': 'application/json' }, body: JSON.stringify({ sales_channel_id: channelId, reason }) });
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Channel tidak dapat diubah.');
    }
    const next = channels.find((channel) => channel.id === channelId) ?? null;
    setSelected({ ...selected, sales_channel: next } as AdminOrder);
    setOverrideOpen(false);
    await loadOrders(token);
  }} /></div>;
}

/** Authorized correction of a B2B order's sales channel. The server audits previous and new channel with this reason. */
function ChannelOverrideDialog({ open, order, channels, onClose, onSubmit }: { open: boolean; order: AdminOrder | null; channels: ActiveSalesChannel[]; onClose: () => void; onSubmit: (channelId: number, reason: string) => Promise<void> }) {
  const [channelId, setChannelId] = useState('');
  const [reason, setReason] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => { setChannelId(''); setReason(''); setConfirmed(false); setError(''); }, [open, order?.id]);
  if (!open || !order) return null;
  const valid = channelId !== '' && reason.trim().length >= 5 && confirmed;
  async function submit() { setBusy(true); setError(''); try { await onSubmit(Number(channelId), reason.trim()); } catch (e) { setError(e instanceof Error ? e.message : 'Channel tidak dapat diubah.'); } finally { setBusy(false); } }
  return (
    <Modal open onClose={() => { if (!busy) onClose(); }} title={`Ubah channel — ${order.order_id}`} footer={<>
      <Button variant="ghost" onClick={onClose} disabled={busy}>Batal</Button>
      <Button disabled={busy || !valid} onClick={() => void submit()} data-testid="channel-override-confirm">{busy ? 'Menyimpan...' : 'Simpan channel'}</Button>
    </>}>
      <div className="space-y-3">
        <p className="text-xs text-gray-600">Channel normalnya ditetapkan otomatis oleh server. Perubahan manual dicatat di audit log bersama channel sebelumnya dan alasan di bawah.</p>
        {error && <p role="alert" className="rounded-lg border border-danger-200 bg-danger-50 p-2 text-danger-700">{error}</p>}
        <Select label="Channel baru" value={channelId} onChange={(e) => setChannelId(e.target.value)} data-testid="channel-override-select">
          <option value="">Pilih channel</option>
          {channels.map((channel) => <option key={channel.id} value={channel.id}>{channel.name}</option>)}
        </Select>
        <Textarea label="Alasan (wajib, min. 5 karakter)" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} data-testid="channel-override-reason" />
        <label className="flex items-start gap-2 text-xs"><input type="checkbox" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} data-testid="channel-override-ack" />Saya mengonfirmasi perubahan channel pesanan ini.</label>
      </div>
    </Modal>
  );
}

