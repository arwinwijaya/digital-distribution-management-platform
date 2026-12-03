'use client';

import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import AccessNotice, { accessNotice } from '@/components/AccessNotice';
import { Badge, Button, Card, EmptyState, Input, Modal, PageHeader, Select, Table, Textarea } from '@/components/ui';
import { newIdempotencyKey, rupiah } from '@/lib/admin-api';
import { useAdminAccess } from '@/lib/use-admin-access';
import {
  addToCart, cartTotalCents, loadPosHistory, loadPosOptions, loadReceipt, lookupProduct, refundTransaction, submitCheckout,
  WALK_IN_PHONE_PATTERN, type PosHistoryRow, type PosOptions, type PosProduct, type Receipt, type RefundInput,
} from './api';

type Line = { product: PosProduct; quantity: number };

const cents = (value: number) => `${Math.floor(value / 100)}.${String(value % 100).padStart(2, '0')}`;

/** Cashier-facing labels for the delivery state (fulfilment is tracked separately from payment). */
const DELIVERY_LABEL: Record<string, string> = { awaiting_driver: 'Menunggu driver', assigned: 'Driver ditugaskan', in_progress: 'Dalam pengiriman', delivered: 'Terkirim', failed: 'Gagal kirim' };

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
  // D3: optional walk-in identity, kept only in this form until checkout; never a customer record.
  const [walkInName, setWalkInName] = useState('');
  const [walkInPhone, setWalkInPhone] = useState('');
  const [channelId, setChannelId] = useState('');
  const [fulfillment, setFulfillment] = useState<'handover' | 'pickup' | 'delivery'>('handover');
  const [recipient, setRecipient] = useState('');
  const [phone, setPhone] = useState('');
  const [address, setAddress] = useState('');
  const [deliveryNotes, setDeliveryNotes] = useState('');
  const [received, setReceived] = useState('');
  const [method, setMethod] = useState('cash');
  const [reference, setReference] = useState('');
  const [receipt, setReceipt] = useState<Receipt | null>(null);
  const [refundTarget, setRefundTarget] = useState<Receipt | null>(null);
  const [voidOpen, setVoidOpen] = useState(false);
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

  const subtotalCents = cartTotalCents(cart);
  // POS-2A: the fee shown here is the server's setting for display only; the server recomputes and enforces it at checkout.
  const deliverySetting = options?.delivery ?? { mode: 'unconfigured' as const, fee: null };
  const deliveryUsable = deliverySetting.mode !== 'unconfigured';
  const isDelivery = fulfillment === 'delivery';
  const feeCents = isDelivery && deliveryUsable ? Math.round(Number(deliverySetting.fee ?? 0) * 100) : 0;
  const totalCents = subtotalCents + feeCents;
  const deliveryValid = !isDelivery || (deliveryUsable && recipient.trim().length >= 2 && phone.trim().length >= 6 && address.trim().length >= 5);
  const methods = (options?.payment_methods ?? [{ code: 'cash', name: 'Tunai', type: 'cash' as const }])
    .filter((entry) => entry.type === 'cash' || options?.can_verify_noncash);
  const nonCash = (methods.find((entry) => entry.code === method)?.type ?? 'cash') !== 'cash';
  // Non-cash is verified for exactly the server total (D6): no change, no partial amount.
  const receivedCents = nonCash ? totalCents : Math.round(Number(received || 0) * 100);
  const changeCents = Math.max(0, receivedCents - totalCents);
  const writesBlocked = !options?.writes_enabled || !options?.seller_provisioned;
  const isWalkIn = buyerId === '';
  const walkInPhoneValid = !isWalkIn || walkInPhone.trim() === '' || WALK_IN_PHONE_PATTERN.test(walkInPhone.trim());
  const canPay = canCheckout && !writesBlocked && cart.length > 0 && receivedCents >= totalCents && !busy && deliveryValid && walkInPhoneValid && (!nonCash || reference.trim().length > 0);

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
        delivery: isDelivery ? { recipient_name: recipient.trim(), phone: phone.trim(), address: address.trim(), notes: deliveryNotes.trim() || undefined } : undefined,
        buyer_outlet_id: buyerId ? Number(buyerId) : null,
        walk_in_name: isWalkIn && walkInName.trim() ? walkInName.trim() : undefined,
        walk_in_phone: isWalkIn && walkInPhone.trim() ? walkInPhone.trim() : undefined,
        sales_channel_id: channelId ? Number(channelId) : null,
        idempotency_key: attemptKey.current,
      });
      setReceipt(result);
      setCart([]); setReceived(''); setReference(''); setBuyerId(''); setWalkInName(''); setWalkInPhone('');
      setRecipient(''); setPhone(''); setAddress(''); setDeliveryNotes(''); setFulfillment('handover');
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
            {cart.length > 0 && canCheckout && <div className="flex justify-end"><Button variant="ghost" size="sm" onClick={() => setVoidOpen(true)} data-testid="pos-void">Batalkan keranjang (void)</Button></div>}
          </div>

          <div className="space-y-4">
            <Card className="space-y-3 p-4">
              <Select label="Pembeli" value={buyerId} onChange={(e) => setBuyerId(e.target.value)} disabled={!canCheckout}>
                <option value="">Walk-in (tanpa outlet)</option>
                {options?.outlets.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
              </Select>
              {isWalkIn && <div className="space-y-2" data-testid="pos-walkin-form">
                <Input label="Nama pembeli walk-in (opsional)" maxLength={120} value={walkInName} onChange={(e) => setWalkInName(e.target.value)} disabled={!canCheckout} data-testid="pos-walkin-name" />
                <Input label="No. telepon walk-in (opsional)" maxLength={40} inputMode="tel" value={walkInPhone} onChange={(e) => setWalkInPhone(e.target.value)} disabled={!canCheckout} data-testid="pos-walkin-phone" error={walkInPhoneValid ? undefined : 'Gunakan angka, spasi, + ( ) - . (6–40 karakter).'} />
                <p className="text-xs text-gray-500">Hanya dicatat pada transaksi ini; tidak membuat data pelanggan atau outlet. Struk hanya menampilkan nama.</p>
              </div>}
              <Select label="Sales channel" value={channelId} onChange={(e) => setChannelId(e.target.value)} disabled={!canCheckout}>
                {options?.sales_channels.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
              </Select>
              <Select label="Fulfillment" value={fulfillment} onChange={(e) => setFulfillment(e.target.value as 'handover' | 'pickup' | 'delivery')} disabled={!canCheckout} data-testid="pos-fulfillment">
                <option value="handover">Serah terima langsung di kasir</option>
                <option value="pickup">Diambil pelanggan</option>
                <option value="delivery" disabled={!deliveryUsable}>Dikirim ke alamat{deliveryUsable ? '' : ' (biaya belum dikonfigurasi)'}</option>
              </Select>
              {isDelivery && <div className="space-y-2 rounded-lg border border-gray-200 p-3" data-testid="pos-delivery-form">
                <Input label="Nama penerima (wajib)" maxLength={120} value={recipient} onChange={(e) => setRecipient(e.target.value)} data-testid="pos-delivery-recipient" />
                <Input label="No. telepon (wajib)" maxLength={40} inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} data-testid="pos-delivery-phone" />
                <Textarea label="Alamat pengiriman (wajib)" rows={2} maxLength={500} value={address} onChange={(e) => setAddress(e.target.value)} data-testid="pos-delivery-address" />
                <Input label="Catatan pengiriman" maxLength={500} value={deliveryNotes} onChange={(e) => setDeliveryNotes(e.target.value)} />
                <p className="text-xs text-gray-500">Pengiriman dibayar di muka (tidak ada bayar di tempat). Driver ditugaskan oleh admin setelah transaksi.</p>
              </div>}
              <Select label="Metode pembayaran" value={method} onChange={(e) => { setMethod(e.target.value); setReference(''); }} disabled={!canCheckout} data-testid="pos-method">
                {methods.map((entry) => <option key={entry.code} value={entry.code}>{entry.name}</option>)}
              </Select>
              {nonCash && <>
                <Input label="Referensi verifikasi (wajib)" maxLength={64} value={reference} onChange={(e) => setReference(e.target.value)} placeholder="No. referensi bank / QRIS" data-testid="pos-reference" />
                <p className="text-xs text-gray-500" data-testid="pos-verify-note">Dengan memproses, Anda menyatakan dana sudah diterima dan diverifikasi sebesar total. Tidak ada transaksi yang dibuat sebelum itu.</p>
              </>}
              <div className="flex justify-between text-sm"><span>Subtotal produk</span><span data-testid="pos-subtotal">{rupiah(subtotalCents / 100)}</span></div>
              {isDelivery && <div className="flex justify-between text-sm"><span>Biaya pengiriman{deliverySetting.mode === 'free' ? ' (gratis)' : ''}</span><span data-testid="pos-delivery-fee">{rupiah(feeCents / 100)}</span></div>}
              <div className="flex justify-between text-base font-semibold"><span>Total</span><span data-testid="pos-total">{rupiah(totalCents / 100)}</span></div>
              <Input label="Uang diterima (Rp)" inputMode="decimal" value={nonCash ? cents(totalCents) : received} onChange={(e) => setReceived(e.target.value.replace(/[^0-9.]/g, ''))} disabled={!canCheckout || nonCash} />
              <div className="flex justify-between text-sm"><span>Kembalian</span><span data-testid="pos-change">{rupiah(changeCents / 100)}</span></div>
              <Button className="w-full" disabled={!canPay} onClick={() => void pay()}>{busy ? 'Memproses...' : 'Bayar & cetak struk'}</Button>
            </Card>
          </div>
        </div>

        <Modal open={voidOpen} onClose={() => setVoidOpen(false)} title="Batalkan keranjang?" footer={<>
          <Button variant="ghost" onClick={() => setVoidOpen(false)}>Kembali</Button>
          <Button variant="danger" onClick={() => { setCart([]); setReceived(''); setReference(''); setChoices([]); setVoidOpen(false); scanRef.current?.focus(); }} data-testid="pos-void-confirm">Ya, batalkan</Button>
        </>}>
          <p>Keranjang ini belum dibayar, jadi pembatalan tidak membuat transaksi, pembayaran, refund, atau perubahan stok. Isi keranjang dihapus dari layar ini.</p>
        </Modal>
        <RefundDialog receipt={refundTarget} onClose={() => setRefundTarget(null)} onConfirm={async (input) => {
          if (!access.token || !refundTarget) return;
          const done = await refundTransaction(access.token, refundTarget.order_pk, input);
          setRefundTarget(null); setReceipt(done); await refreshHistory(access.token);
        }} />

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
              { key: 'status', header: 'Status', render: (row) => row.refunded ? <Badge variant="gray">Direfund</Badge> : <span>{row.status}{row.delivery_status ? <span className="ml-1 text-xs text-gray-500" data-testid={`pos-delivery-status-${row.id}`}>· {DELIVERY_LABEL[row.delivery_status] ?? row.delivery_status}</span> : null}</span> },
              { key: 'view', header: '', render: (row) => (
                <span className="flex gap-1.5">
                  <Button size="sm" variant="secondary" onClick={() => access.token && void loadReceipt(access.token, row.id).then(setReceipt).catch((e) => setError(e instanceof Error ? e.message : 'Struk tidak dapat dimuat.'))}>Struk</Button>
                  {options?.can_refund && !row.refunded && <Button size="sm" variant="danger" disabled={!options.writes_enabled} data-testid={`pos-refund-${row.id}`} onClick={() => access.token && void loadReceipt(access.token, row.id).then(setRefundTarget).catch((e) => setError(e instanceof Error ? e.message : 'Transaksi tidak dapat dimuat.'))}>Refund</Button>}
                </span>
              ) },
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
        {receipt.delivery && <>
          <div className="flex justify-between"><span>Subtotal</span><span>{rupiah(receipt.subtotal)}</span></div>
          <div className="flex justify-between"><span>Biaya kirim</span><span>{rupiah(receipt.delivery_fee)}</span></div>
        </>}
        <div className="flex justify-between font-bold"><span>TOTAL</span><span>{rupiah(receipt.total)}</span></div>
        <div className="flex justify-between"><span>{receipt.payment_method === 'cash' ? 'Tunai' : receipt.payment_method.replace('_', ' ')}</span><span>{rupiah(receipt.amount_received)}</span></div>
        {receipt.verification_reference && <div className="flex justify-between"><span>Ref</span><span>{receipt.verification_reference}</span></div>}
        {receipt.payment_method === 'cash' && <div className="flex justify-between"><span>Kembali</span><span>{rupiah(receipt.change)}</span></div>}
        {receipt.delivery && <div className="mt-1 border-t border-dashed pt-1" data-testid="receipt-delivery">
          <div className="font-bold">PENGIRIMAN</div>
          <div>{receipt.delivery.recipient_name} · {receipt.delivery.phone}</div>
          <div>{receipt.delivery.address}</div>
          <div>Status kirim: {DELIVERY_LABEL[receipt.delivery.status] ?? receipt.delivery.status}</div>
        </div>}
        <p className="mt-2 text-center">Status: {receipt.refund ? 'DIREFUND PENUH' : receipt.invoice_status === 'paid' ? 'LUNAS' : receipt.invoice_status}</p>
        {receipt.refund && <div className="mt-1 border-t border-dashed pt-1" data-testid="receipt-refund">
          <div className="flex justify-between font-bold"><span>REFUND</span><span>{rupiah(receipt.refund.amount)}</span></div>
          <div>Alasan: {receipt.refund.reason}</div>
          <div>Ref: {receipt.refund.reference}</div>
          <div>Stok kembali: {receipt.refund.items.reduce((sum, item) => sum + item.quantity_restocked, 0)} unit</div>
          <div>Dana dikembalikan di luar sistem</div>
        </div>}
        <p className="text-center">{settings?.receipt_footer ?? 'Terima kasih'}</p>
      </div>
    </Card>
  );
}

/**
 * Full refund of a paid POS transaction (D7/D8). Records the refund and restocks ONLY the units the cashier states
 * were physically returned and are saleable (default 0). The system never moves money: how the funds were returned
 * is the actor's own reference text, and no provider reference is generated.
 */
function RefundDialog({ receipt, onClose, onConfirm }: { receipt: Receipt | null; onClose: () => void; onConfirm: (input: RefundInput) => Promise<void> }) {
  const [reason, setReason] = useState('');
  const [reference, setReference] = useState('');
  const [returned, setReturned] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const key = useRef(newIdempotencyKey());
  useEffect(() => { setReason(''); setReference(''); setReturned({}); setError(''); key.current = newIdempotencyKey(); }, [receipt?.order_pk]);
  if (!receipt) return null;

  // After a failed delivery the confirmed saleable units are the default and the ceiling (the server enforces the same cap).
  const confirmed = (id: number | undefined) => receipt?.delivery?.status === 'failed' ? (receipt.delivery.return?.items.find((entry) => entry.order_item_id === id)?.quantity_saleable ?? 0) : null;
  const quantity = (id: number, sold: number) => Math.min(confirmed(id) ?? sold, sold, Math.max(0, Math.floor(Number(returned[id] ?? confirmed(id) ?? 0)) || 0));
  const valid = reason.trim().length >= 5 && reference.trim().length >= 1;

  async function submit() {
    if (!receipt) return;
    setBusy(true); setError('');
    try {
      await onConfirm({
        reason: reason.trim(), reference: reference.trim(), idempotency_key: key.current,
        items: receipt.items.filter((item) => item.order_item_id).map((item) => ({ order_item_id: item.order_item_id as number, quantity_restocked: quantity(item.order_item_id as number, item.quantity) })),
      });
    } catch (e) { setError(e instanceof Error ? e.message : 'Refund gagal diproses.'); } finally { setBusy(false); }
  }

  return (
    <Modal open onClose={() => { if (!busy) onClose(); }} title={`Refund penuh — ${receipt.order_id}`} footer={<>
      <Button variant="ghost" onClick={onClose} disabled={busy}>Batal</Button>
      <Button variant="danger" disabled={busy || !valid} onClick={() => void submit()} data-testid="refund-confirm">{busy ? 'Memproses...' : 'Catat refund penuh'}</Button>
    </>}>
      <div className="space-y-3">
        <p className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs">
          Refund penuh mencatat pengembalian {rupiah(receipt.total)} atas transaksi ini (metode asal: {receipt.payment_method.replace('_', ' ')}{receipt.verification_reference ? `, ref ${receipt.verification_reference}` : ''}).
          Transaksi, invoice, dan pembayaran asli tidak diubah. Sistem hanya mencatat refund: pengembalian dana dilakukan dan dikonfirmasi di luar sistem, dan tidak ada referensi penyedia pembayaran yang dibuat otomatis.
        </p>
        {error && <p role="alert" className="rounded-lg border border-danger-200 bg-danger-50 p-2 text-danger-700">{error}</p>}
        <table className="w-full text-xs">
          <thead><tr className="text-left text-gray-500"><th className="py-1">Barang</th><th>Terjual</th><th>Kembali layak jual</th></tr></thead>
          <tbody>
            {receipt.items.map((item) => (
              <tr key={item.order_item_id ?? item.product_id}>
                <td className="py-1">{item.name}</td>
                <td>{item.quantity}</td>
                <td><input type="number" min={0} max={item.quantity} aria-label={`Kembali layak jual ${item.name}`} className="w-20 rounded border border-gray-200 px-2 py-1" value={returned[item.order_item_id ?? 0] ?? String(confirmed(item.order_item_id) ?? 0)} onChange={(e) => setReturned((current) => ({ ...current, [item.order_item_id ?? 0]: e.target.value }))} /></td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="text-xs text-gray-500" data-testid="refund-stock-note">Hanya barang yang benar-benar dikembalikan dan layak jual masuk stok. Isi 0 bila barang tidak kembali, rusak, atau habis dipakai: stok tidak berubah.</p>
        <Textarea label="Alasan refund (wajib, min. 5 karakter)" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} data-testid="refund-reason" />
        <Input label="Referensi pengembalian dana (wajib, juga untuk tunai)" maxLength={64} value={reference} onChange={(e) => setReference(e.target.value)} placeholder="mis. Tunai dikembalikan di kasir / bukti transfer" data-testid="refund-reference" />
      </div>
    </Modal>
  );
}
