'use client';

import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import LoginForm from '@/components/LoginForm';
import { apiUrl, authHeaders, getStoredToken } from '@/lib/api';
import { loadPaymentsList, paymentStatusView, rejectPayment, reversePayment, verifyPayment, type Payment } from '@/app/payments/api';
import { useRbacStore } from '@/store/useRbacStore';
import { newIdempotencyKey } from '@/lib/admin-api';
import { useDummyRefresh } from '@/dummy/guards';
import { useDummyStore } from '@/dummy/store';
import { createDummyPayment } from '@/dummy/mutations';
import { Badge, Button, Card, EmptyState, Input, Modal, PageHeader, Select, StatCard, Table, TablePagination, Textarea } from '@/components/ui';

type CreditSummary = { credit_limit: string | null; outstanding_balance: string; available_credit: string | null };
type PageMeta = { page: number; limit: number; total: number; has_more: boolean };
type PaymentState = {
  payments: Payment[];
  paymentMeta: PageMeta;
  invoiceMeta: PageMeta;
  summary: CreditSummary | null;
  loading: boolean;
  error: string;
  setError: (error: string) => void;
  load: (token: string, role: string, page?: number) => Promise<void>;
};

type PaymentSession = {
  token: string | null;
  role: string | null;
  userId: number | null;
  setToken: (token: string | null) => void;
  setRole: (role: string | null) => void;
};

const PAGE_SIZE = 15;
const money = (value: string | number | null | undefined) => value === null ? 'Tidak terbatas' : `Rp ${Number(value ?? 0).toLocaleString('id-ID')}`;

function usePaymentData(): PaymentState {
  const [payments, setPayments] = useState<Payment[]>([]);
  const [paymentMeta, setPaymentMeta] = useState<PageMeta>({ page: 1, limit: PAGE_SIZE, total: 0, has_more: false });
  const [invoiceMeta, setInvoiceMeta] = useState<PageMeta>({ page: 1, limit: PAGE_SIZE, total: 0, has_more: false });
  const [summary, setSummary] = useState<CreditSummary | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const load = useCallback(async (authToken: string, currentRole: string, page = 1) => {
    setLoading(true);
    setError('');
    try {
      const result = await loadPaymentsList(authToken, currentRole, page);
      setPayments(result.payments);
      setPaymentMeta(result.paymentMeta);
      setInvoiceMeta(result.invoiceMeta);
      setSummary(result.summary);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Data pembayaran tidak dapat dimuat.');
    } finally {
      setLoading(false);
    }
  }, []);

  return { payments, paymentMeta, invoiceMeta, summary, loading, error, setError, load };
}

function usePaymentSession(load: PaymentState['load'], setError: PaymentState['setError']): PaymentSession {
  const [token, setToken] = useState<string | null>(null);
  const [role, setRole] = useState<string | null>(null);
  const [userId, setUserId] = useState<number | null>(null);

  useEffect(() => {
    const stored = getStoredToken();
    if (!stored) return;
    let active = true;
    fetch(apiUrl('/auth/me'), { headers: authHeaders(stored) })
      .then(async (response) => {
        const body = await response.json();
        if (!response.ok) throw new Error(body.message || 'Sesi tidak dapat diverifikasi.');
        setUserId(typeof body.data.id === 'number' ? body.data.id : null);
        return body.data.role as string;
      })
      .then((currentRole) => {
        if (!active) return;
        setToken(stored);
        setRole(currentRole);
        void load(stored, currentRole);
      })
      .catch((reason) => {
        if (active) setError(reason instanceof Error ? reason.message : 'Sesi tidak dapat diverifikasi.');
      });
    return () => { active = false; };
  }, [load, setError]);

  return { token, role, userId, setToken, setRole };
}

type PaymentActionKind = 'verify' | 'reject' | 'reverse';
type PaymentRowContext = { userId: number | null; canVerify: boolean; canReverse: boolean; onAction: (kind: PaymentActionKind, payment: Payment) => void };

/** Maker-checker mirror (the API is authoritative): you cannot act on a payment you recorded; nor reverse one you verified. */
const isMaker = (payment: Payment, userId: number | null) => userId !== null && payment.recorded_by === userId;
const isVerifier = (payment: Payment, userId: number | null) => userId !== null && payment.verified_by === userId;

function paymentDetail(payment: Payment): string {
  if (payment.status === 'rejected') return `Ditolak: ${payment.rejection_reason ?? '-'}`;
  if (payment.status === 'reversed') return `Reversal: ${payment.reversal?.reason ?? '-'}`;
  if (payment.verification_reference) return `Ref: ${payment.verification_reference}`;
  return payment.receipt_reference ? `Struk: ${payment.receipt_reference}` : '-';
}

function buildPaymentColumns(ctx: PaymentRowContext) {
  return [
    { key: 'order', header: 'Pesanan', render: (payment: Payment) => <span className="font-medium">#{payment.order_id}</span> },
    { key: 'method', header: 'Metode', render: (payment: Payment) => <span className="capitalize">{payment.payment_method.replace('_', ' ')}</span> },
    { key: 'amount', header: 'Jumlah', render: (payment: Payment) => <span className={payment.status === 'reversed' || payment.status === 'rejected' ? 'font-semibold text-gray-400 line-through' : 'font-semibold'}>{money(payment.amount)}</span> },
    { key: 'status', header: 'Status', render: (payment: Payment) => { const view = paymentStatusView(payment); return <Badge variant={view.variant}>{view.label}</Badge>; } },
    { key: 'detail', header: 'Referensi / alasan', render: (payment: Payment) => <span className="text-xs text-gray-600" data-testid={`payment-detail-${payment.id}`}>{paymentDetail(payment)}</span> },
    { key: 'date', header: 'Tanggal', render: (payment: Payment) => new Date(payment.created_at).toLocaleDateString('id-ID') },
    { key: 'actions', header: 'Aksi', render: (payment: Payment) => {
      const pending = payment.status === 'pending_verification';
      const effective = payment.status === 'completed' || payment.status === undefined;
      const blockedReview = isMaker(payment, ctx.userId);
      const blockedReverse = isMaker(payment, ctx.userId) || isVerifier(payment, ctx.userId);
      return <span className="flex flex-wrap gap-1.5">
        {pending && ctx.canVerify && <>
          <Button size="sm" variant="secondary" disabled={blockedReview} title={blockedReview ? 'Anda yang mencatat pembayaran ini' : undefined} onClick={() => ctx.onAction('verify', payment)} data-testid={`payment-verify-${payment.id}`}>Verifikasi</Button>
          <Button size="sm" variant="ghost" disabled={blockedReview} title={blockedReview ? 'Anda yang mencatat pembayaran ini' : undefined} onClick={() => ctx.onAction('reject', payment)} data-testid={`payment-reject-${payment.id}`}>Tolak</Button>
        </>}
        {effective && payment.status !== undefined && ctx.canReverse && <Button size="sm" variant="danger" disabled={blockedReverse} title={blockedReverse ? 'Anda yang mencatat/memverifikasi pembayaran ini' : undefined} onClick={() => ctx.onAction('reverse', payment)} data-testid={`payment-reverse-${payment.id}`}>Reversal</Button>}
      </span>;
    } },
  ];
}

function PaymentActionDialog({ kind, payment, busy, error, onClose, onConfirm }: { kind: PaymentActionKind | null; payment: Payment | null; busy: boolean; error: string; onClose: () => void; onConfirm: (input: { reason: string; reference: string }) => void }) {
  const [reason, setReason] = useState('');
  const [reference, setReference] = useState('');
  useEffect(() => { setReason(''); setReference(''); }, [kind, payment?.id]);
  if (!kind || !payment) return null;
  const amount = money(payment.amount);
  const needsReason = kind !== 'verify';
  const copy = {
    verify: { title: 'Verifikasi pembayaran', body: `Verifikasi menerapkan pembayaran ${amount} ke invoice dan mengurangi saldo terutang. Lakukan hanya setelah dana atau bukti pembayaran Anda periksa.`, action: 'Verifikasi pembayaran' },
    reject: { title: 'Tolak pembayaran', body: `Penolakan mencatat pembayaran ${amount} sebagai ditolak. Saldo invoice tidak berubah dan catatan tetap tampil di riwayat. Pembayaran baru harus diajukan sebagai catatan terpisah.`, action: 'Tolak pembayaran' },
    reverse: { title: 'Reversal pembayaran', body: `Reversal adalah koreksi pembukuan: efek pembayaran ${amount} dibatalkan dan saldo invoice dipulihkan. Ini BUKAN pengembalian dana (refund) ke pelanggan, dan tidak membatalkan pesanan, stok, atau pengiriman.`, action: 'Reversal pembayaran' },
  }[kind];
  const reasonOk = !needsReason || reason.trim().length >= 5;
  return <Modal open onClose={() => { if (!busy) onClose(); }} title={copy.title} footer={<>
    <Button variant="ghost" onClick={onClose} disabled={busy}>Batal</Button>
    <Button variant={kind === 'verify' ? 'primary' : 'danger'} disabled={busy || !reasonOk} onClick={() => onConfirm({ reason: reason.trim(), reference: reference.trim() })} data-testid="payment-action-confirm">{busy ? 'Memproses...' : copy.action}</Button>
  </>}>
    <div className="space-y-3">
      <p>{copy.body}</p>
      <p className="text-xs text-gray-500">Pesanan #{payment.order_id} · metode {payment.payment_method.replace('_', ' ')}</p>
      {error && <p role="alert" className="rounded-lg border border-danger-200 bg-danger-50 p-2 text-danger-700">{error}</p>}
      {kind === 'verify' && <Input label="Referensi verifikasi (opsional)" maxLength={64} value={reference} onChange={(event) => setReference(event.target.value)} placeholder="No. referensi bank / bukti" />}
      {needsReason && <Textarea label="Alasan (wajib, min. 5 karakter)" value={reason} onChange={(event) => setReason(event.target.value)} rows={3} data-testid="payment-action-reason" />}
    </div>
  </Modal>;
}

function PaymentLogin({ error, onLogin }: { error: string; onLogin: (token: string, role: string) => void }) {
  return <div className="mx-auto max-w-6xl">
    <PageHeader title="Pembayaran" description="Catat pembayaran dan pantau status invoice." />
    {error && <p role="alert" className="mb-5 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">{error}</p>}
    <LoginForm expectedRole={['finance', 'admin', 'outlet']} onLogin={onLogin} />
  </div>;
}

function PaymentSummary({ summary, paymentTotal, invoiceTotal }: { summary: CreditSummary | null; paymentTotal: number; invoiceTotal: number }) {
  return <>
    {summary && <section className="mb-6 grid gap-4 sm:grid-cols-3"><StatCard label="Batas kredit" value={money(summary.credit_limit)} icon="🎯" /><StatCard label="Piutang berjalan" value={money(summary.outstanding_balance)} icon="⏱️" changeType="down" /><StatCard label="Kredit tersedia" value={money(summary.available_credit)} icon="✅" /></section>}
    <section className="mb-6 grid gap-4 sm:grid-cols-2"><StatCard label="Total pembayaran" value={paymentTotal.toLocaleString('id-ID')} icon="💳" /><StatCard label="Total invoice" value={invoiceTotal.toLocaleString('id-ID')} icon="🧾" /></section>
  </>;
}

function PaymentEntry({ orderId, amount, method, loading, setOrderId, setAmount, setMethod, onSubmit }: { orderId: string; amount: string; method: string; loading: boolean; setOrderId: (value: string) => void; setAmount: (value: string) => void; setMethod: (value: string) => void; onSubmit: (event: FormEvent<HTMLFormElement>) => void }) {
  return <Card className="mb-6 p-5">
    <h2 className="mb-1 text-base font-semibold text-gray-900">Catat pembayaran</h2>
    <p className="mb-4 text-xs text-gray-500">Pembayaran tunai yang dicatat Finance langsung diterapkan. Pembayaran lain menunggu verifikasi petugas yang berbeda dan belum mengurangi saldo invoice.</p>
    <form onSubmit={onSubmit} className="grid gap-4 sm:grid-cols-[1fr_1fr_1fr_auto] sm:items-end">
      <Input required type="number" min="1" label="ID pesanan" value={orderId} onChange={(event) => setOrderId(event.target.value)} placeholder="Contoh: 1024" data-testid="payment-order-id" />
      <Input required type="number" min="0.01" step="0.01" label="Jumlah pembayaran" value={amount} onChange={(event) => setAmount(event.target.value)} placeholder="0" data-testid="payment-amount" />
      <Select label="Metode" value={method} onChange={(event) => setMethod(event.target.value)} data-testid="payment-method">
        <option value="cash">Tunai</option>
        <option value="bank_transfer">Transfer bank</option>
        <option value="other">Lainnya</option>
      </Select>
      <Button type="submit" disabled={loading} data-testid="payment-submit">Simpan pembayaran</Button>
    </form>
  </Card>;
}

function PaymentHistory({ data, token, role, ctx }: { data: PaymentState; token: string; role: string | null; ctx: PaymentRowContext }) {
  const { payments, paymentMeta, loading, load } = data;
  const columns = buildPaymentColumns(ctx);
  const cursor = Math.max(0, (paymentMeta.page - 1) * paymentMeta.limit);
  return <Card className="overflow-hidden">
    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4"><h2 className="font-semibold text-gray-900">Riwayat pembayaran</h2><p className="text-xs text-gray-500">{paymentMeta.total.toLocaleString('id-ID')} pembayaran</p></div>
    {loading ? <p className="p-8 text-sm text-gray-500">Memuat pembayaran...</p> : <Table columns={columns} rows={payments} rowKey={(payment) => payment.id} empty={<EmptyState icon={<span>💳</span>} title="Belum ada pembayaran" description="Pembayaran yang Anda catat akan tampil di sini." />} />}
    <TablePagination
      cursor={cursor}
      limit={paymentMeta.limit}
      total={paymentMeta.total}
      hasMore={paymentMeta.has_more}
      onPageChange={(nextCursor) => {
        const nextPage = Math.floor(nextCursor / paymentMeta.limit) + 1;
        void load(token, role ?? 'finance', nextPage);
      }}
    />
  </Card>;
}

function createPaymentIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `${Date.now()}-${Math.random().toString(36).slice(2, 10)}-${Math.random().toString(36).slice(2, 10)}`;
}

export type PaymentReceipt = { receipt_reference: string | null; status?: string | null };

export async function recordPayment(token: string, payload: { order_id: number; amount: number; payment_method: string; idempotency_key: string }): Promise<PaymentReceipt> {
  if (useDummyStore.getState().isDummy) {
    return createDummyPayment(payload);
  }
  const response = await fetch(apiUrl('/payments'), { method: 'POST', headers: authHeaders(token), body: JSON.stringify(payload) });
  const body = await response.json();
  if (!response.ok) throw new Error(body.message || 'Pembayaran tidak dapat dicatat.');
  return { receipt_reference: body.data?.receipt_reference ?? null, status: body.data?.status ?? null };
}

export default function PaymentsPage() {
  const data = usePaymentData();
  const session = usePaymentSession(data.load, data.setError);
  const [orderId, setOrderId] = useState('');
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState('cash');
  const [message, setMessage] = useState('');
  const [action, setAction] = useState<{ kind: PaymentActionKind; payment: Payment } | null>(null);
  const [actionBusy, setActionBusy] = useState(false);
  const [actionError, setActionError] = useState('');
  const reverseKey = useRef<string | null>(null);
  const canVerify = useRbacStore((state) => state.canEdit('payments_verify'));
  const canReverse = useRbacStore((state) => state.canEdit('payments_reverse'));
  const pendingPaymentKey = useRef<{ signature: string; key: string } | null>(null);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!session.token) return;
    data.setError('');
    setMessage('');
    try {
      const signature = `${orderId}:${amount}:${method}`;
      if (!pendingPaymentKey.current || pendingPaymentKey.current.signature !== signature) {
        pendingPaymentKey.current = { signature, key: createPaymentIdempotencyKey() };
      }
      const idempotencyKey = pendingPaymentKey.current.key;
      const receipt = await recordPayment(session.token, { order_id: Number(orderId), amount: Number(amount), payment_method: method, idempotency_key: idempotencyKey });
      pendingPaymentKey.current = null;
      setMessage(receipt.status === 'pending_verification'
        ? 'Pembayaran diajukan dan menunggu verifikasi. Saldo invoice belum berubah.'
        : `Pembayaran berhasil dicatat. Referensi: ${receipt.receipt_reference || 'tersedia'}.`);
      setOrderId('');
      setAmount('');
      await data.load(session.token, session.role ?? 'finance', data.paymentMeta.page);
    } catch (reason) {
      data.setError(reason instanceof Error ? reason.message : 'Pembayaran tidak dapat dicatat.');
    }
  }

  function openAction(kind: PaymentActionKind, payment: Payment) {
    reverseKey.current = newIdempotencyKey();
    setActionError('');
    setAction({ kind, payment });
  }

  async function confirmAction({ reason, reference }: { reason: string; reference: string }) {
    if (!session.token || !action) return;
    setActionBusy(true);
    setActionError('');
    try {
      if (action.kind === 'verify') await verifyPayment(session.token, action.payment.id, reference || undefined);
      else if (action.kind === 'reject') await rejectPayment(session.token, action.payment.id, reason);
      else await reversePayment(session.token, action.payment.id, reason, reverseKey.current ?? newIdempotencyKey());
      setMessage({ verify: 'Pembayaran diverifikasi dan diterapkan ke invoice.', reject: 'Pembayaran ditolak. Saldo invoice tidak berubah.', reverse: 'Pembayaran direversal. Saldo invoice dipulihkan (bukan refund).' }[action.kind]);
      setAction(null);
      await data.load(session.token, session.role ?? 'finance', data.paymentMeta.page);
    } catch (reason) {
      setActionError(reason instanceof Error ? reason.message : 'Aksi pembayaran gagal.');
    } finally {
      setActionBusy(false);
    }
  }

  useDummyRefresh(() => {
    if (session.token && session.role) void data.load(session.token, session.role);
  });

  if (!session.token) return <PaymentLogin error={data.error} onLogin={(nextToken, nextRole) => { session.setToken(nextToken); session.setRole(nextRole); void data.load(nextToken, nextRole); }} />;

  return <div className="mx-auto max-w-6xl">
    <PageHeader title="Pembayaran" description="Catat pembayaran dan pantau status invoice." />
    <PaymentSummary summary={data.summary} paymentTotal={data.paymentMeta.total} invoiceTotal={data.invoiceMeta.total} />
    <PaymentEntry orderId={orderId} amount={amount} method={method} loading={data.loading} setOrderId={setOrderId} setAmount={setAmount} setMethod={setMethod} onSubmit={submit} />
    {message && <p className="mb-5 rounded-lg border border-success-200 bg-success-50 p-3 text-sm text-success-700" data-testid="payment-success">{message}</p>}
    {data.error && <p role="alert" className="mb-5 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">{data.error}</p>}
    <PaymentHistory data={data} token={session.token} role={session.role} ctx={{ userId: session.userId, canVerify, canReverse, onAction: openAction }} />
    <PaymentActionDialog kind={action?.kind ?? null} payment={action?.payment ?? null} busy={actionBusy} error={actionError} onClose={() => setAction(null)} onConfirm={(input) => void confirmAction(input)} />
  </div>;
}
