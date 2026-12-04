'use client';

import { useCallback, useEffect, useState } from 'react';
import AccessNotice, { accessNotice } from '@/components/AccessNotice';
import { Button, Card, EmptyState, Input, PageHeader, Table } from '@/components/ui';
import { useAdminAccess } from '@/lib/use-admin-access';
import { useDummyStore } from '@/dummy/store';
import type { ListMeta } from '@/lib/admin-api';
import { loadAuditLogs, type AuditEvent } from './api';

const summaryText = (summary: AuditEvent['summary']) =>
  summary ? Object.entries(summary).map(([key, value]) => `${key}: ${String(value)}`).join(' · ') : '—';

export default function AuditLogsPage() {
  const access = useAdminAccess('rbac_matrix');
  const [rows, setRows] = useState<AuditEvent[]>([]);
  const [meta, setMeta] = useState<ListMeta | undefined>();
  const [page, setPage] = useState(1);
  const [action, setAction] = useState('');
  const [entityType, setEntityType] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const simulation = useDummyStore((state) => state.dummyEntities);
  const notice = accessNotice(access, 'Audit Log');

  const load = useCallback(async (token: string, nextPage: number) => {
    setLoading(true);
    setError('');
    try {
      const result = await loadAuditLogs(token, nextPage, { action, entity_type: entityType });
      setRows(result.rows);
      setMeta(result.meta);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Audit log tidak dapat dimuat.');
    } finally {
      setLoading(false);
    }
  }, [action, entityType]);

  // In Dummy Mode the rows come from the in-memory simulation. Reload when it changes (a sale, Reset Simulation) so the
  // page never keeps showing rows that no longer exist.
  useEffect(() => {
    if (!notice && access.token) void load(access.token, page);
  }, [notice, access.token, page, load, simulation]);

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader title="Audit Log" description="Riwayat perubahan data bisnis yang tercatat sistem (terbaru lebih dulu)." />
      {notice ? <AccessNotice message={notice} /> : <>
        <form className="mb-4 flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); setPage(1); if (access.token) void load(access.token, 1); }}>
          <div className="w-56"><Input label="Aksi" placeholder="mis. product.created" value={action} onChange={(e) => setAction(e.target.value)} /></div>
          <div className="w-56"><Input label="Entitas" placeholder="mis. product" value={entityType} onChange={(e) => setEntityType(e.target.value)} /></div>
          <Button type="submit" variant="secondary">Terapkan</Button>
        </form>
        {error && <p role="alert" className="mb-3 text-sm text-danger-600">{error}</p>}
        <Card>
          <Table
            rows={rows}
            rowKey={(row) => row.id}
            empty={<EmptyState title={loading ? 'Memuat...' : 'Belum ada catatan'} description="Catatan hanya dibuat untuk kejadian yang terekam setelah modul ini aktif." />}
            columns={[
              { key: 'time', header: 'Waktu', render: (row) => new Date(row.created_at).toLocaleString('id-ID') },
              { key: 'user', header: 'Pengguna', render: (row) => row.user ? `${row.user.name} (${row.user.role})` : 'Sistem' },
              { key: 'action', header: 'Aksi', render: (row) => <code className="text-xs">{row.action}</code> },
              { key: 'entity', header: 'Entitas', render: (row) => `${row.entity_type}${row.entity_id ? ` #${row.entity_id}` : ''}` },
              { key: 'result', header: 'Hasil', render: (row) => row.result },
              { key: 'summary', header: 'Ringkasan', render: (row) => <span className="text-xs text-gray-600">{summaryText(row.summary)}</span> },
            ]}
          />
        </Card>
        <div className="mt-3 flex items-center justify-between text-sm text-gray-600">
          <span>{meta ? `Halaman ${meta.page} · ${meta.total} catatan` : ''}</span>
          <span className="flex gap-2">
            <Button variant="secondary" size="sm" disabled={page <= 1 || loading} onClick={() => setPage(page - 1)}>Sebelumnya</Button>
            <Button variant="secondary" size="sm" disabled={!meta?.has_more || loading} onClick={() => setPage(page + 1)}>Berikutnya</Button>
          </span>
        </div>
      </>}
    </div>
  );
}
