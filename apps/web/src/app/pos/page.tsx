'use client';

import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import AccessNotice, { accessNotice } from '@/components/AccessNotice';
import { Button, Card, EmptyState, Input, PageHeader, Select, Table } from '@/components/ui';
import { newIdempotencyKey, rupiah } from '@/lib/admin-api';
import { useAdminAccess } from '@/lib/use-admin-access';
import {
  addToCart, cartTotalCents, loadPosHistory, loadPosOptions, loadReceipt, lookupProduct, submitCheckout,
  type PosHistoryRow, type PosOptions, type PosProduct, type Receipt,
} from './api';

type Line = { product: PosProduct; quantity: number };

const cents = (value: number) => `${Math.floor(value / 100)}.${String(value % 100).padStart(2, '0')}`;

export default function PosPage() {
  const access = useAdminAccess('kasir');
  const notice = accessNotice(access, 'Kasir / POS');
  const canCheckout = access.level === 'edit';

  const [options, setOptions] = useState<PosOptions | null>(null);
  const [history, setHistory] = useState<PosHistoryRow[]>([]);
  const [code, setCode] = useState('');
  const [cart, setCart] = useState<Line[]>([]);
  const [choices, setChoices] = useState<PosProduct[]>([]);
  const [buyerId, setBuyerId] = useState('');
  const [channelId, setChannelId] = useState('');
  const [fulfillment, setFulfillment] = useState<'handover' | 'pickup'>('handover');
  const [received, setReceived] = useState('');
  const [method, setMethod] = useState('cash');
  const [reference, setReference] = useState('');
  const [receipt, setReceipt] = useState<Receipt | null>(null);
  const [paper, setPaper] = useState<'a4' | '80' | '58'>('80');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const scanRef = useRef<HTMLInputElement>(null);
  // One idempotency key per basket: a retry/double click can never create a second sale.
  const attemptKey = useRef<string>(newIdempotencyKey());

  const refreshHistory = useCallback(async (token: string) => {
    try { setHistory((await loadPosHistory(token)).rows); } catch { /* history is secondary */ }
  }, []);

  useEffect(() => {
    if (notice || !access.token) return;
    const token = access.token;
    loadPosOptions(token)
      .then((loaded) => {
        setOptions(loaded);
        setPaper(loaded.settings?.receipt_default_paper ?? '80');
        setChannelId((current) => current || String(loaded.sales_channels.find((c) => c.code === 'POS-PUSAT')?.id ?? loaded.sales_channels[0]?.id ?? ''));
      })
      .catch((e) => setError(e instanceof Error ? e.message : 'Opsi POS tidak dapat dimuat.'));
    void refreshHistory(token);
  }, [notice, access.token, refreshHistory]);

  const totalCents = cartTotalCents(cart);
  const methods = (options?.payment_methods ?? [{ code: 'cash', name: 'Tunai', type: 'cash' as const }])
    .filter((entry) => entry.type === 'cash' || options?.can_verify_noncash);
  const nonCash = (methods.find((entry) => entry.code === method)?.type ?? 'cash') !== 'cash';
  // Non-cash is verified for exactly the server total (D6): no change, no partial amount.
  const receivedCents = nonCash ? totalCents : Math.round(Number(received || 0) * 100);
  const changeCents = Math.max(0, receivedCents - totalCents);
  const writesBlocked = !options?.writes_enabled || !options?.seller_provisioned;
  const canPay = canCheckout && !writesBlocked && cart.length > 0 && receivedCents >= totalCents && !busy && (!nonCash || reference.trim().length > 0);

  async function scan(event: FormEvent) {
    event.preventDefault();
    const value = code.trim();
    if (!value || !access.token) return;
    setError(''); setChoices([]);
    try {
      const result = await lookupProduct(access.token, value);
      if (result.product) setCart((current) => addToCart(current, result.product as PosProduct));
      else setChoices(result.choices);
      setCode('');
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Produk tidak ditemukan.');
      setCode('');
    } finally {
      scanRef.current?.focus();
    }
  }

  async function pay() {
    if (!access.token || !canPay) return;
    setBusy(true); setError('');
    try {
      const result = await submitCheckout(access.token, {
        items: cart.map((line) => ({ product_id: line.product.id, quantity: line.quantity })),
        payment_method: method,
        verification_reference: nonCash ? reference.trim() : undefined,
        amount_received: cents(receivedCents),
        fulfillment,
        buyer_outlet_id: buyerId ? Number(buyerId) : null,
        sales_channel_id: channelId ? Number(channelId) : null,
        idempotency_key: attemptKey.current,
      });
      setReceipt(result);
      setCart([]); setReceived(''); setReference(''); setBuyerId('');
      attemptKey.current = newIdempotencyKey();
      await refreshHistory(access.token);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Checkout gagal. Keranjang dipertahankan; coba lagi.');
    } finally {
      setBusy(false);
    }
  }

  const setQuantity = (productId: number, quantity: number) =>
    setCart((current) => quantity <= 0 ? current.filter((l) => l.product.id !== productId) : current.map((l) => (l.product.id === productId ? { ...l, quantity } : l)));

  return (
    <div className="mx-auto max-w-6xl">
      <PageHeader title="Kasir / POS" description="Scan barcode atau cari produk, lalu selesaikan penjualan tunai." />
      {notice ? <AccessNotice message={notice} /> : <>
        {options && writesBlocked && (
          <p role="status" className="mb-4 rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700">
            {!options.writes_enabled
              ? 'Penulisan transaksi POS dinonaktifkan di server (POS_WRITES_ENABLED = off). Pemindaian dan pencarian tetap bisa dipakai, tetapi checkout tidak akan diproses.'
              : 'Penjual teknis POS belum disiapkan (php artisan pos:provision-seller). Checkout belum bisa diproses.'}
          </p>
        )}
        {!canCheckout && <p role="status" className="mb-4 text-sm text-gray-600">Akses baca saja: Anda dapat melihat riwayat tetapi tidak dapat melakukan checkout.</p>}
        {error && <p role="alert" className="mb-3 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">{error}</p>}

        <div className="grid gap-6 lg:grid-cols-3">
          <div className="space-y-4 lg:col-span-2">
            <Card className="p-4">
              <form onSubmit={(e) => void scan(e)} className="flex items-end gap-3">
                <div className="flex-1"><Input ref={scanRef} autoFocus label="Barcode / SKU / nama produk" placeholder="Scan atau ketik lalu Enter" value={code} onChange={(e) => setCode(e.target.value)} disabled={!canCheckout} /></div>
                <Button type="submit" disabled={!canCheckout || !code.trim()}>Tambah</Button>
              </form>
              {choices.length > 0 && (
                <ul className="mt-3 divide-y rounded-lg border border-gray-200 text-sm" aria-label="Pilih produk">
                  {choices.map((product) => (
                    <li key={product.id} className="flex items-center justify-between px-3 py-2">
                      <span>{product.name} <span className="text-gray-500">· {product.sku} · {rupiah(product.price)}</span></span>
                      <Button size="sm" variant="secondary" onClick={() => { setCart((current) => addToCart(current, product)); setChoices([]); scanRef.current?.focus(); }}>Pilih</Button>
                    </li>
                  ))}
                </ul>
              )}
            </Card>

            <Card>
              <Table
                rows={cart}
                rowKey={(line) => line.product.id}
                empty={<EmptyState title="Keranjang kosong" description="Scan barcode atau cari produk untuk memulai." />}
                columns={[
                  { key: 'name', header: 'Produk', render: (l) => <span>{l.product.name}<span className="block text-xs text-gray-500">{l.product.sku}{l.product.barcode ? ` · ${l.product.barcode}` : ''}</span></span> },
                  { key: 'price', header: 'Harga', className: 'text-right', render: (l) => rupiah(l.product.price) },
                  { key: 'qty', header: 'Jumlah', render: (l) => (
                    <span className="flex items-center gap-1">
                      <Button size="sm" variant="secondary" aria-label={`Kurangi ${l.product.name}`} onClick={() => setQuantity(l.product.id, l.quantity - 1)}>−</Button>
                      <span className="w-8 text-center" aria-label={`Jumlah ${l.product.name}`}>{l.quantity}</span>
                      <Button size="sm" variant="secondary" aria-label={`Tambah ${l.product.name}`} onClick={() => setQuantity(l.product.id, l.quantity + 1)}>+</Button>
                    </span>
                  ) },
                  { key: 'sub', header: 'Subtotal', className: 'text-right', render: (l) => rupiah((Math.round(Number(l.product.price) * 100) * l.quantity) / 100) },
                ]}
              />
            </Card>
          </div>

          <div className="space-y-4">
            <Card className="space-y-3 p-4">
              <Select label="Pembeli" value={buyerId} onChange={(e) => setBuyerId(e.target.value)} disabled={!canCheckout}>
                <option value="">Walk-in (tanpa outlet)</option>
                {options?.outlets.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
              </Select>
              <Select label="Sales channel" value={channelId} onChange={(e) => setChannelId(e.target.value)} disabled={!canCheckout}>
                {options?.sales_channels.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </Select>
              <Select label="Fulfillment" value={fulfillment} onChange={(e) => setFulfillment(e.target.value as 'handover' | 'pickup')} disabled={!canCheckout}>
                <option value="handover">Serah terima langsung di kasir</option>
                <option value="pickup">Diambil pelanggan</option>
              </Select>
              <Select label="Metode pembayaran" value={method} onChange={(e) => { setMethod(e.target.value); setReference(''); }} disabled={!canCheckout} data-testid="pos-method">
                {methods.map((entry) => <option key={entry.code} value={entry.code}>{entry.name}</option>)}
              </Select>
              {nonCash && <>
                <Input label="Referensi verifikasi (wajib)" maxLength={64} value={reference} onChange={(e) => setReference(e.target.value)} placeholder="No. referensi bank / QRIS" data-testid="pos-reference" />
                <p className="text-xs text-gray-500" data-testid="pos-verify-note">Dengan memproses, Anda menyatakan dana sudah diterima dan diverifikasi sebesar total. Tidak ada transaksi yang dibuat sebelum itu.</p>
              </>}
              <p className="text-xs text-gray-500">Pengiriman belum didukung di POS (hanya serah terima langsung atau diambil).</p>
              <div className="flex justify-between text-base font-semibold"><span>Total</span><span>{rupiah(totalCents / 100)}</span></div>
              <Input label="Uang diterima (Rp)" inputMode="decimal" value={nonCash ? cents(totalCents) : received} onChange={(e) => setReceived(e.target.value.replace(/[^0-9.]/g, ''))} disabled={!canCheckout || nonCash} />
              <div className="flex justify-between text-sm"><span>Kembalian</span><span data-testid="pos-change">{rupiah(changeCents / 100)}</span></div>
              <Button className="w-full" disabled={!canPay} onClick={() => void pay()}>{busy ? 'Memproses...' : 'Bayar & cetak struk'}</Button>
            </Card>
          </div>
        </div>

        {receipt && <ReceiptView receipt={receipt} settings={options?.settings} paper={paper} onPaper={setPaper} onClose={() => { setReceipt(null); scanRef.current?.focus(); }} />}

        <Card className="mt-8 p-4">
          <h2 className="mb-3 text-sm font-semibold text-gray-900">Riwayat transaksi POS</h2>
          <Table
            rows={history}
            rowKey={(row) => row.id}
            empty={<EmptyState title="Belum ada transaksi" description="Transaksi POS yang selesai tampil di sini." />}
            columns={[
              { key: 'order', header: 'Pesanan', render: (row) => row.order_id },
              { key: 'time', header: 'Waktu', render: (row) => row.created_at ? new Date(row.created_at).toLocaleString('id-ID') : '—' },
              { key: 'total', header: 'Total', className: 'text-right', render: (row) => rupiah(row.total) },
              { key: 'status', header: 'Status', render: (row) => row.status },
              { key: 'view', header: '', render: (row) => <Button size="sm" variant="secondary" onClick={() => access.token && void loadReceipt(access.token, row.id).then(setReceipt).catch((e) => setError(e instanceof Error ? e.message : 'Struk tidak dapat dimuat.'))}>Struk</Button> },
            ]}
          />
        </Card>
      </>}
    </div>
  );
}

function ReceiptView({ receipt, settings, paper, onPaper, onClose }: { receipt: Receipt; settings?: PosOptions['settings']; paper: 'a4' | '80' | '58'; onPaper: (p: 'a4' | '80' | '58') => void; onClose: () => void }) {
  const width = paper === 'a4' ? '190mm' : paper === '80' ? '72mm' : '50mm';
  return (
    <Card className="mt-6 p-4" >
      <style>{`@media print { body * { visibility: hidden !important; } #pos-receipt, #pos-receipt * { visibility: visible !important; } #pos-receipt { position: absolute; left: 0; top: 0; } }`}</style>
      <div className="mb-3 flex flex-wrap items-center gap-3 print:hidden">
        <h2 className="text-sm font-semibold text-gray-900">Struk / Invoice</h2>
        <Select aria-label="Ukuran kertas" label="" value={paper} onChange={(e) => onPaper(e.target.value as 'a4' | '80' | '58')}>
          <option value="80">Thermal 80 mm</option>
          <option value="58">Thermal 58 mm</option>
          <option value="a4">A4</option>
        </Select>
        <Button size="sm" onClick={() => window.print()}>Cetak / Simpan PDF</Button>
        <Button size="sm" variant="ghost" onClick={onClose}>Tutup</Button>
      </div>
      <div id="pos-receipt" style={{ width }} className="mx-auto bg-white p-3 font-mono text-[12px] leading-snug text-gray-900">
        <p className="text-center font-bold">{(settings?.company_name ?? 'Digital Distribution').toUpperCase()}</p>
        {settings?.company_address && <p className="text-center">{settings.company_address}</p>}
        {settings?.company_phone && <p className="text-center">{settings.company_phone}</p>}
        <p className="text-center">{receipt.invoice_number ?? receipt.order_id}</p>
        <p className="text-center">{receipt.paid_at ? new Date(receipt.paid_at).toLocaleString('id-ID') : ''}</p>
        <hr className="my-2 border-dashed" />
        <p>Pesanan: {receipt.order_id}</p>
        <p>Pembeli: {receipt.buyer.name}</p>
        <p>Channel: {receipt.sales_channel?.name ?? '—'}</p>
        <hr className="my-2 border-dashed" />
        {receipt.items.map((item) => (
          <div key={item.product_id} className="mb-1">
            <div>{item.name}</div>
            <div className="flex justify-between"><span>{item.quantity} × {rupiah(item.unit_price)}</span><span>{rupiah(item.subtotal)}</span></div>
          </div>
        ))}
        <hr className="my-2 border-dashed" />
        <div className="flex justify-between font-bold"><span>TOTAL</span><span>{rupiah(receipt.total)}</span></div>
        <div className="flex justify-between"><span>{receipt.payment_method === 'cash' ? 'Tunai' : receipt.payment_method.replace('_', ' ')}</span><span>{rupiah(receipt.amount_received)}</span></div>
        {receipt.verification_reference && <div className="flex justify-between"><span>Ref</span><span>{receipt.verification_reference}</span></div>}
        {receipt.payment_method === 'cash' && <div className="flex justify-between"><span>Kembali</span><span>{rupiah(receipt.change)}</span></div>}
        <p className="mt-2 text-center">Status: {receipt.invoice_status === 'paid' ? 'LUNAS' : receipt.invoice_status}</p>
        <p className="text-center">{settings?.receipt_footer ?? 'Terima kasih'}</p>
      </div>
    </Card>
  );
}
