'use client';

import { useCallback, useEffect, useState } from 'react';
import { Badge, Button, Card, EmptyState, Input, Select, Textarea } from '@/components/ui';
import { useDummyStore } from '@/dummy/store';
import {
  advancePosDelivery, assignPosDriver, loadPosDeliveryBoard, reassignPosDriver, recordPosReturn,
  type DriverChoice, type PosDeliveryRow,
} from '@/app/delivery/posApi';
import { rupiah } from '@/lib/admin-api';

export const POS_DELIVERY_LABEL: Record<string, string> = {
  awaiting_driver: 'Menunggu driver', assigned: 'Driver ditugaskan', in_progress: 'Dalam pengiriman', delivered: 'Terkirim', failed: 'Gagal kirim',
};

/**
 * Dispatcher view of POS deliveries (POS-2C). Payment stays "Lunas" throughout: this panel only moves the fulfilment
 * track. A failed delivery never refunds and never restocks by itself; it records what physically came back, and the
 * cashier then refunds through the POS refund (which restocks only the confirmed saleable units).
 */
export default function PosDeliveryPanel({ token }: { token: string }) {
  const [rows, setRows] = useState<PosDeliveryRow[]>([]);
  const [drivers, setDrivers] = useState<DriverChoice[]>([]);
  const [error, setError] = useState('');
  const [hidden, setHidden] = useState(false);
  const isDummy = useDummyStore((state) => state.isDummy);
  const dummyEntities = useDummyStore((state) => state.dummyEntities);

  const load = useCallback(async () => {
    try {
      const board = await loadPosDeliveryBoard(token);
      setRows(board.rows); setDrivers(board.drivers); setError(''); setHidden(false);
    } catch (reason) {
      // Not an administrator/owner (403): the dispatcher queue simply is not theirs to see.
      const status = (reason as { status?: number }).status;
      if (status === 403) { setHidden(true); return; }
      setError(reason instanceof Error ? reason.message : 'Pengiriman POS tidak dapat dimuat.');
    }
  }, [token]);

  useEffect(() => { void load(); }, [load, isDummy, dummyEntities]);

  if (hidden) return null;

  return (
    <Card className="mb-5 p-4" data-testid="pos-delivery-panel">
      <h2 className="mb-1 text-sm font-semibold text-gray-900">Pengiriman POS</h2>
      <p className="mb-3 text-xs text-gray-500">Penjualan kasir yang sudah dibayar dan perlu dikirim. Status bayar tetap Lunas; hanya status pengiriman yang berubah.{isDummy ? ' (Mode simulasi)' : ''}</p>
      {error && <p role="alert" className="mb-3 rounded-lg border border-danger-200 bg-danger-50 p-2 text-sm text-danger-700">{error}</p>}
      {rows.length === 0 ? (
        <EmptyState icon={<span>📦</span>} title="Tidak ada pengiriman POS" description="Penjualan POS dengan pengiriman akan muncul di sini." />
      ) : (
        <div className="divide-y divide-gray-100">
          {rows.map((row) => <PosDeliveryRowView key={row.order_pk} row={row} drivers={drivers} token={token} onChanged={load} />)}
        </div>
      )}
    </Card>
  );
}

function PosDeliveryRowView({ row, drivers, token, onChanged }: { row: PosDeliveryRow; drivers: DriverChoice[]; token: string; onChanged: () => Promise<void> }) {
  const [driverId, setDriverId] = useState('');
  const [reason, setReason] = useState('');
  const [recipient, setRecipient] = useState('');
  const [proof, setProof] = useState('');
  const [returned, setReturned] = useState<Record<number, { back: string; saleable: string }>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const key = row.order_pk;

  async function run(action: () => Promise<void>) {
    setBusy(true); setError('');
    try { await action(); await onChanged(); } catch (e) { setError(e instanceof Error ? e.message : 'Aksi gagal.'); } finally { setBusy(false); }
  }

  const number = (value: string | undefined) => Math.max(0, Math.floor(Number(value ?? 0)) || 0);
  const returnItems = row.items.map((item) => {
    const back = Math.min(item.quantity, number(returned[item.order_item_id]?.back));
    return { order_item_id: item.order_item_id, quantity_returned: back, quantity_saleable: Math.min(back, number(returned[item.order_item_id]?.saleable)) };
  });

  return (
    <div className="py-3" data-testid={`pos-delivery-row-${key}`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <span className="font-semibold text-gray-900">{row.order_id}</span>
          <span className="ml-2"><Badge variant="gray">POS</Badge></span>
          <span className="ml-2 text-xs text-gray-500">{rupiah(row.total)} · Lunas</span>
        </div>
        <Badge variant={row.status === 'failed' ? 'red' : row.status === 'delivered' ? 'green' : 'gray'}><span data-testid={`pos-delivery-state-${key}`}>{POS_DELIVERY_LABEL[row.status] ?? row.status}</span></Badge>
      </div>
      <p className="mt-1 text-sm text-gray-700">{row.recipient_name} · {row.phone}</p>
      <p className="text-xs text-gray-600">{row.address}{row.notes ? ` — ${row.notes}` : ''}</p>
      {row.driver && <p className="mt-1 text-xs text-gray-600">Driver: {row.driver.name}</p>}
      {row.refunded && <p className="mt-1 text-xs text-danger-700">Transaksi ini sudah direfund; pengiriman tidak dapat dilanjutkan.</p>}
      {error && <p role="alert" className="mt-2 text-xs text-danger-700">{error}</p>}

      {row.status === 'awaiting_driver' && !row.refunded && (
        <div className="mt-2 flex flex-wrap items-end gap-2">
          <Select label="Driver" value={driverId} onChange={(e) => setDriverId(e.target.value)} data-testid={`pos-assign-driver-${key}`}>
            <option value="">Pilih driver</option>
            {drivers.map((driver) => <option key={driver.id} value={driver.id}>{driver.name}</option>)}
          </Select>
          <Button size="sm" disabled={busy || !driverId} onClick={() => void run(() => assignPosDriver(token, row.order_pk, Number(driverId)))} data-testid={`pos-assign-${key}`}>Tugaskan driver</Button>
        </div>
      )}

      {row.status === 'assigned' && !row.refunded && (
        <div className="mt-2 space-y-2">
          <div className="flex flex-wrap items-end gap-2">
            <Select label="Ganti driver" value={driverId} onChange={(e) => setDriverId(e.target.value)} data-testid={`pos-reassign-driver-${key}`}>
              <option value="">Pilih driver</option>
              {drivers.filter((driver) => driver.id !== row.driver?.id).map((driver) => <option key={driver.id} value={driver.id}>{driver.name}</option>)}
            </Select>
            <Input label="Alasan (min. 5 karakter)" value={reason} onChange={(e) => setReason(e.target.value)} data-testid={`pos-reassign-reason-${key}`} />
            <Button size="sm" variant="secondary" disabled={busy || !driverId || reason.trim().length < 5} onClick={() => void run(() => reassignPosDriver(token, row, Number(driverId), reason.trim()))} data-testid={`pos-reassign-${key}`}>Ganti driver</Button>
          </div>
          <Button size="sm" disabled={busy} onClick={() => void run(() => advancePosDelivery(token, row, 'in_progress'))} data-testid={`pos-start-${key}`}>Mulai antar</Button>
        </div>
      )}

      {(row.status === 'assigned' || row.status === 'in_progress') && (
        <div className="mt-2 space-y-2">
          {row.status === 'in_progress' && !row.refunded && (
            <div className="flex flex-wrap items-end gap-2">
              <Input label="Nama penerima" value={recipient} onChange={(e) => setRecipient(e.target.value)} data-testid={`pos-done-recipient-${key}`} />
              <Input label="URL bukti" type="url" value={proof} onChange={(e) => setProof(e.target.value)} placeholder="https://..." data-testid={`pos-done-proof-${key}`} />
              <Button size="sm" disabled={busy || !recipient.trim() || !proof.trim()} onClick={() => void run(() => advancePosDelivery(token, row, 'delivered', { recipient_name: recipient.trim(), proof_of_delivery_url: proof.trim() }))} data-testid={`pos-done-${key}`}>Tandai terkirim</Button>
            </div>
          )}
          <div className="flex flex-wrap items-end gap-2">
            <Textarea label="Alasan gagal kirim (min. 5 karakter)" rows={1} value={reason} onChange={(e) => setReason(e.target.value)} data-testid={`pos-fail-reason-${key}`} />
            <Button size="sm" variant="danger" disabled={busy || reason.trim().length < 5} onClick={() => void run(() => advancePosDelivery(token, row, 'failed', { failure_reason: reason.trim() }))} data-testid={`pos-fail-${key}`}>Tandai gagal kirim</Button>
          </div>
        </div>
      )}

      {row.status === 'failed' && (
        <div className="mt-2 rounded-lg bg-gray-50 p-3" data-testid={`pos-return-${key}`}>
          <p className="text-xs text-danger-700">Gagal kirim: {row.failure_reason}</p>
          <p className="mt-1 text-xs text-gray-600">Pengiriman gagal tidak otomatis refund dan tidak otomatis menambah stok. Catat barang yang benar-benar kembali dan yang layak jual, lalu lakukan refund penuh dari menu Kasir (stok kembali hanya sebesar yang dikonfirmasi di sini).</p>
          {row.return ? (
            <ul className="mt-2 text-xs text-gray-700" data-testid={`pos-return-summary-${key}`}>
              {row.return.items.map((item) => <li key={item.order_item_id}>{item.name}: kembali {item.quantity_returned}, layak jual {item.quantity_saleable}</li>)}
            </ul>
          ) : !row.refunded ? (
            <div className="mt-2 space-y-2">
              <table className="w-full text-xs">
                <thead><tr className="text-left text-gray-500"><th>Barang</th><th>Terjual</th><th>Kembali</th><th>Layak jual</th></tr></thead>
                <tbody>
                  {row.items.map((item) => (
                    <tr key={item.order_item_id}>
                      <td className="py-1">{item.name}</td><td>{item.quantity}</td>
                      <td><input type="number" min={0} max={item.quantity} className="w-16 rounded border border-gray-200 px-1" aria-label={`Kembali ${item.name}`} value={returned[item.order_item_id]?.back ?? '0'} onChange={(e) => setReturned((c) => ({ ...c, [item.order_item_id]: { back: e.target.value, saleable: c[item.order_item_id]?.saleable ?? '0' } }))} /></td>
                      <td><input type="number" min={0} max={item.quantity} className="w-16 rounded border border-gray-200 px-1" aria-label={`Layak jual ${item.name}`} value={returned[item.order_item_id]?.saleable ?? '0'} onChange={(e) => setReturned((c) => ({ ...c, [item.order_item_id]: { back: c[item.order_item_id]?.back ?? '0', saleable: e.target.value } }))} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <Button size="sm" disabled={busy} onClick={() => void run(() => recordPosReturn(token, row, { items: returnItems }))} data-testid={`pos-return-save-${key}`}>Simpan pencatatan barang kembali</Button>
            </div>
          ) : null}
        </div>
      )}
    </div>
  );
}
