'use client';

import { useCallback, useEffect, useState } from 'react';
import { Badge, Button, Card, EmptyState, Input, Select, Table } from '@/components/ui';
import { useAdminAccess } from '@/lib/use-admin-access';
import {
  PAYMENT_TYPES, createPaymentMethod, loadPaymentMethods, loadSettings, saveSettings, updatePaymentMethod,
  type AppSettings, type PaymentMethod,
} from './api';

/** Company/receipt settings and payment-method master. Needs `kasir_settings` (admin/platform_owner). */
export default function SettingsPanels({ token }: { token: string }) {
  const access = useAdminAccess('kasir_settings');
  const canEdit = access.level === 'edit';
  const [settings, setSettings] = useState<AppSettings | null>(null);
  const [methods, setMethods] = useState<PaymentMethod[]>([]);
  const [draft, setDraft] = useState({ code: '', name: '', type: 'transfer' as PaymentMethod['type'] });
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const refresh = useCallback(async () => {
    try {
      const [loadedSettings, loadedMethods] = await Promise.all([loadSettings(token), loadPaymentMethods(token)]);
      setSettings(loadedSettings);
      setMethods(loadedMethods);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Pengaturan tidak dapat dimuat.');
    }
  }, [token]);

  useEffect(() => {
    if (!access.isDummy && access.level !== 'none') void refresh();
  }, [access.isDummy, access.level, refresh]);

  if (!access.ready || access.level === 'none') return null;
  if (access.isDummy) {
    return <p role="status" className="mb-6 rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">Mode Dummy aktif: pengaturan aplikasi dan metode pembayaran tidak ditampilkan dan tidak dapat diubah.</p>;
  }

  const run = async (action: () => Promise<unknown>, success: string) => {
    setError(''); setMessage('');
    try { await action(); setMessage(success); await refresh(); } catch (e) { setError(e instanceof Error ? e.message : 'Aksi gagal.'); }
  };
  const set = (patch: Partial<AppSettings>) => setSettings((current) => (current ? { ...current, ...patch } : current));

  return (
    <div className="mb-8 space-y-6">
      {error && <p role="alert" className="text-sm text-danger-600">{error}</p>}
      {message && <p role="status" className="text-sm text-success-700">{message}</p>}

      {settings && (
        <Card className="p-4">
          <h2 className="mb-1 text-base font-semibold text-gray-900">Identitas perusahaan & struk</h2>
          <p className="mb-3 text-xs text-gray-500">Dipakai pada kepala dan kaki struk/invoice Kasir / POS serta ukuran kertas bawaan.</p>
          <div className="grid gap-3 sm:grid-cols-2">
            <Input label="Nama perusahaan" value={settings.company_name} onChange={(e) => set({ company_name: e.target.value })} disabled={!canEdit} />
            <Input label="Telepon" value={settings.company_phone} onChange={(e) => set({ company_phone: e.target.value })} disabled={!canEdit} />
            <Input label="Alamat" value={settings.company_address} onChange={(e) => set({ company_address: e.target.value })} disabled={!canEdit} />
            <Input label="Teks kaki struk" value={settings.receipt_footer} onChange={(e) => set({ receipt_footer: e.target.value })} disabled={!canEdit} />
            <Select label="Ukuran kertas bawaan" value={settings.receipt_default_paper} onChange={(e) => set({ receipt_default_paper: e.target.value as AppSettings['receipt_default_paper'] })} disabled={!canEdit}>
              <option value="80">Thermal 80 mm</option>
              <option value="58">Thermal 58 mm</option>
              <option value="a4">A4</option>
            </Select>
          </div>
          {canEdit && <div className="mt-3"><Button onClick={() => void run(() => saveSettings(token, settings), 'Pengaturan tersimpan.')}>Simpan pengaturan</Button></div>}
        </Card>
      )}

      <Card className="p-4">
        <h2 className="mb-1 text-base font-semibold text-gray-900">Metode pembayaran</h2>
        <p className="mb-3 text-xs text-gray-500">Metode nonaktif ditolak oleh API pembayaran dan Kasir / POS. Metode tidak dihapus karena dirujuk riwayat pembayaran.</p>
        <Table
          rows={methods}
          rowKey={(row) => row.id}
          empty={<EmptyState title="Belum ada metode pembayaran" description="Tambahkan metode pertama." />}
          columns={[
            { key: 'code', header: 'Kode', render: (row) => <code className="text-xs">{row.code}</code> },
            { key: 'name', header: 'Nama', render: (row) => row.name },
            { key: 'type', header: 'Jenis', render: (row) => PAYMENT_TYPES.find((t) => t.value === row.type)?.label ?? row.type },
            { key: 'status', header: 'Status', render: (row) => <Badge variant={row.is_active ? 'green' : 'gray'}>{row.is_active ? 'Aktif' : 'Nonaktif'}</Badge> },
            { key: 'action', header: '', render: (row) => canEdit ? (
              <Button size="sm" variant="secondary" onClick={() => void run(() => updatePaymentMethod(token, row.id, { is_active: !row.is_active }), `${row.name} ${row.is_active ? 'dinonaktifkan' : 'diaktifkan'}.`)}>{row.is_active ? 'Nonaktifkan' : 'Aktifkan'}</Button>
            ) : null },
          ]}
        />
        {canEdit && (
          <div className="mt-4 grid gap-3 sm:grid-cols-4">
            <Input label="Kode (huruf kecil)" value={draft.code} onChange={(e) => setDraft({ ...draft, code: e.target.value })} />
            <Input label="Nama" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} />
            <Select label="Jenis" value={draft.type} onChange={(e) => setDraft({ ...draft, type: e.target.value as PaymentMethod['type'] })}>
              {PAYMENT_TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
            </Select>
            <div className="flex items-end"><Button disabled={!draft.code.trim() || !draft.name.trim()} onClick={() => void run(async () => { await createPaymentMethod(token, draft); setDraft({ code: '', name: '', type: 'transfer' }); }, 'Metode pembayaran ditambahkan.')}>Tambah metode</Button></div>
          </div>
        )}
      </Card>
    </div>
  );
}
