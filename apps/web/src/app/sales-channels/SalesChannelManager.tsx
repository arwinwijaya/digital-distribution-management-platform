'use client';

import { useCallback, useEffect, useState } from 'react';
import { Badge, Button, Card, EmptyState, Input, Select, Table } from '@/components/ui';
import { useAdminAccess } from '@/lib/use-admin-access';
import {
  CHANNEL_TYPES, createSalesChannel, deleteSalesChannel, loadSalesChannels, updateSalesChannel,
  type SalesChannel, type SalesChannelInput,
} from './api';

const BLANK: SalesChannelInput = { code: '', name: '', type: 'other', description: '', address: '', contact: '', is_active: true };
const typeLabel = (value: string) => CHANNEL_TYPES.find((t) => t.value === value)?.label ?? value;

/** Admin CRUD for sales channels (shown only to roles holding `admin_products`). */
export default function SalesChannelManager({ token }: { token: string }) {
  const access = useAdminAccess('admin_products');
  const [channels, setChannels] = useState<SalesChannel[]>([]);
  const [editing, setEditing] = useState<{ id: number | null; form: SalesChannelInput } | null>(null);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const canEdit = access.level === 'edit';

  const refresh = useCallback(async () => {
    try { setChannels(await loadSalesChannels(token)); } catch (e) { setError(e instanceof Error ? e.message : 'Sales channel tidak dapat dimuat.'); }
  }, [token]);

  useEffect(() => { if (!access.isDummy && access.level !== 'none') void refresh(); }, [access.isDummy, access.level, refresh]);

  if (!access.ready || access.level === 'none' || access.isDummy) return null;

  async function save() {
    if (!editing) return;
    setError(''); setMessage('');
    try {
      if (editing.id === null) await createSalesChannel(token, editing.form);
      else await updateSalesChannel(token, editing.id, editing.form);
      setEditing(null);
      setMessage('Sales channel tersimpan.');
      await refresh();
    } catch (e) { setError(e instanceof Error ? e.message : 'Gagal menyimpan.'); }
  }

  async function remove(channel: SalesChannel) {
    setError(''); setMessage('');
    try {
      const result = await deleteSalesChannel(token, channel.id);
      setMessage(result.message ?? `Channel ${channel.code} dihapus.`);
      await refresh();
    } catch (e) { setError(e instanceof Error ? e.message : 'Gagal menghapus.'); }
  }

  const set = (patch: SalesChannelInput) => setEditing((current) => (current ? { ...current, form: { ...current.form, ...patch } } : current));

  return (
    <Card className="mb-8 p-4" >
      <div className="mb-3 flex items-center justify-between">
        <h2 className="text-base font-semibold text-gray-900">Kelola Sales Channel</h2>
        {canEdit && <Button size="sm" onClick={() => { setEditing({ id: null, form: { ...BLANK } }); setMessage(''); }}>Tambah channel</Button>}
      </div>
      {error && <p role="alert" className="mb-2 text-sm text-danger-600">{error}</p>}
      {message && <p role="status" className="mb-2 text-sm text-success-700">{message}</p>}

      {editing && canEdit && (
        <div className="mb-4 grid gap-3 rounded-lg border border-gray-200 p-3 sm:grid-cols-3">
          <Input label="Kode" value={editing.form.code ?? ''} onChange={(e) => set({ code: e.target.value })} />
          <Input label="Nama" value={editing.form.name ?? ''} onChange={(e) => set({ name: e.target.value })} />
          <Select label="Tipe" value={editing.form.type ?? 'other'} onChange={(e) => set({ type: e.target.value })}>
            {CHANNEL_TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
          </Select>
          <Input label="Kontak" value={editing.form.contact ?? ''} onChange={(e) => set({ contact: e.target.value })} />
          <Input label="Alamat" value={editing.form.address ?? ''} onChange={(e) => set({ address: e.target.value })} />
          <Input label="Deskripsi" value={editing.form.description ?? ''} onChange={(e) => set({ description: e.target.value })} />
          <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={editing.form.is_active ?? true} onChange={(e) => set({ is_active: e.target.checked })} />Aktif</label>
          <div className="flex gap-2 sm:col-span-2"><Button onClick={() => void save()}>Simpan</Button><Button variant="ghost" onClick={() => setEditing(null)}>Batal</Button></div>
        </div>
      )}

      <Table
        rows={channels}
        rowKey={(row) => row.id}
        empty={<EmptyState title="Belum ada sales channel" description="Tambahkan channel penjualan pertama." />}
        columns={[
          { key: 'code', header: 'Kode', render: (row) => <code className="text-xs">{row.code}</code> },
          { key: 'name', header: 'Nama', render: (row) => row.name },
          { key: 'type', header: 'Tipe', render: (row) => typeLabel(row.type) },
          { key: 'contact', header: 'Kontak', render: (row) => row.contact ?? '—' },
          { key: 'status', header: 'Status', render: (row) => <Badge variant={row.is_active ? 'green' : 'gray'}>{row.is_active ? 'Aktif' : 'Nonaktif'}</Badge> },
          { key: 'actions', header: '', render: (row) => canEdit ? (
            <span className="flex gap-2">
              <Button size="sm" variant="secondary" onClick={() => setEditing({ id: row.id, form: { code: row.code, name: row.name, type: row.type, description: row.description ?? '', address: row.address ?? '', contact: row.contact ?? '', is_active: row.is_active } })}>Ubah</Button>
              <Button size="sm" variant="ghost" onClick={() => void remove(row)}>Hapus</Button>
            </span>
          ) : null },
        ]}
      />
    </Card>
  );
}
