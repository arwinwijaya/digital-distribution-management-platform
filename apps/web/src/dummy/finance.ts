/**
 * Dummy Mode B2B payment lifecycle (DM-2): record, verify, reject and reverse with the same rules as the live API
 * (SYSTEM_DESIGN 6.2) over the shared dummy graph, so invoices, credit exposure and the payments list reconcile.
 *
 * - Only a `finance` actor recording a cash method is applied at once (trusted cash); everything else is
 *   `pending_verification` and has NO financial effect until an independent reviewer verifies it.
 * - Maker-checker: the recorder cannot verify or reject their own payment; the verifier cannot reverse it. Authorization
 *   (403) is evaluated before state (409). Only simulated actors exist; nothing here reaches a real user or endpoint.
 * - A reversal never rewrites the original payment; the balances are restored and the state becomes `reversed`.
 */
import { ApiError } from '@/lib/api-error';
import type { DummyInvoice, DummyOrder, DummyPayment } from './factory-transactions';
import { getSimGraph, patchSimGraph, simActor, simAudit, simRefreshAggregates } from './sim-store';

export type SimPayment = DummyPayment & {
  recorded_by?: number | null; verification_source?: 'reviewer' | 'trusted_cash' | null; verified_by?: number | null; verified_at?: string | null;
  verification_reference?: string | null; rejected_by?: number | null; rejection_reason?: string | null;
  reversal?: { reason: string; reversed_by: number | null; reversed_at: string; invoice_balance_before: string | null; invoice_balance_after: string | null } | null;
};

const REVIEWER_ROLES = ['admin', 'platform_owner'];
const money = (value: number) => (Math.round(value * 100) / 100).toFixed(2);

const payments = (): SimPayment[] => (getSimGraph().payments as SimPayment[] | undefined) ?? [];
const invoices = (): DummyInvoice[] => (getSimGraph().invoices as DummyInvoice[] | undefined) ?? [];
const orders = (): DummyOrder[] => (getSimGraph().orders as DummyOrder[] | undefined) ?? [];

function find(id: number): SimPayment {
  const payment = payments().find((entry) => entry.id === id);
  if (!payment) throw new ApiError(404, 'Pembayaran tidak ditemukan.');
  return payment;
}

function replace(next: SimPayment): void {
  patchSimGraph({ payments: payments().map((entry) => (entry.id === next.id ? next : entry)) } as never);
}

/** Recompute an invoice (and its order's paid amount) from the payments that are effective right now. */
function settle(orderId: number): void {
  const effective = payments().filter((entry) => entry.order_id === orderId && entry.status === 'completed').reduce((sum, entry) => sum + Number(entry.amount), 0);
  patchSimGraph({
    invoices: invoices().map((invoice) => {
      if (invoice.order_id !== orderId) return invoice;
      const balance = Math.max(0, Number(invoice.total_amount) - effective);
      return { ...invoice, paid_amount: money(effective), balance_amount: money(balance), status: balance <= 0 ? 'paid' : invoice.status === 'paid' ? 'issued' : invoice.status };
    }),
    orders: orders().map((order) => (order.id === orderId ? { ...order, paid_amount: money(effective) } : order)),
  } as never);
}

const balanceOf = (orderId: number): number => Number(invoices().find((invoice) => invoice.order_id === orderId)?.balance_amount ?? 0);

/** Record a payment with the live lifecycle rules (P1): only finance + cash is applied immediately. */
export function recordSimPayment(input: { order_id: number; amount: number; payment_method: string }): { receipt_reference: string } {
  const actor = simActor();
  if (input.amount <= 0) throw new ApiError(422, 'Nominal harus lebih dari 0.');
  const outstanding = balanceOf(input.order_id);
  if (input.amount > outstanding + 0.005) throw new ApiError(422, `Nominal melebihi sisa tagihan (${money(outstanding)}).`);
  const trusted = actor.role === 'finance' && input.payment_method === 'cash';
  const id = Math.min(0, ...payments().map((entry) => entry.id), ...orders().map((entry) => entry.id), ...invoices().map((entry) => entry.id)) - 1;
  const now = new Date().toISOString();
  const payment: SimPayment = {
    id, order_id: input.order_id, amount: money(input.amount), payment_method: input.payment_method, receipt_reference: trusted ? `dummy-REC-${-id}` : null,
    created_at: now, status: trusted ? 'completed' : 'pending_verification', recorded_by: actor.id, verification_source: trusted ? 'trusted_cash' : null,
    verified_at: trusted ? now : null,
  };
  patchSimGraph({ payments: [...payments(), payment] } as never);
  if (trusted) settle(input.order_id);
  simAudit('payment.recorded', 'payment', id, { order_id: input.order_id, amount: payment.amount, classification: trusted ? 'trusted_cash' : 'pending_verification' });
  simRefreshAggregates();

  return { receipt_reference: payment.receipt_reference ?? `dummy-PENDING-${-id}` };
}

function assertReviewer(): { id: number; role: string } {
  const actor = simActor();
  if (!REVIEWER_ROLES.includes(actor.role)) {
    simAudit('payment.review_denied', 'payment', null, { role: actor.role }, 'denied');
    throw new ApiError(403, 'Unauthorized. Hanya admin/owner yang dapat memverifikasi atau membalik pembayaran.');
  }
  return actor;
}

export function verifySimPayment(id: number, reference?: string): SimPayment {
  const reviewer = assertReviewer();
  const payment = find(id);
  if (payment.recorded_by === reviewer.id) {
    simAudit('payment.verify_denied', 'payment', id, { reason: 'maker_checker' }, 'denied');
    throw new ApiError(403, 'Maker-checker: pencatat pembayaran tidak boleh memverifikasi pembayarannya sendiri.');
  }
  if (payment.status !== 'pending_verification') throw new ApiError(409, 'Hanya pembayaran berstatus menunggu verifikasi yang dapat diverifikasi.');
  if (Number(payment.amount) > balanceOf(payment.order_id) + 0.005) throw new ApiError(409, 'Nominal melebihi sisa tagihan saat ini.');
  const next: SimPayment = {
    ...payment, status: 'completed', verification_source: 'reviewer', verified_by: reviewer.id, verified_at: new Date().toISOString(),
    verification_reference: reference?.trim() || null, receipt_reference: `dummy-REC-${-id}`,
  };
  replace(next);
  settle(payment.order_id);
  simAudit('payment.verified', 'payment', id, { order_id: payment.order_id, amount: payment.amount });
  simRefreshAggregates();
  return next;
}

export function rejectSimPayment(id: number, reason: string): SimPayment {
  const reviewer = assertReviewer();
  const payment = find(id);
  if (payment.recorded_by === reviewer.id) {
    simAudit('payment.reject_denied', 'payment', id, { reason: 'maker_checker' }, 'denied');
    throw new ApiError(403, 'Maker-checker: pencatat pembayaran tidak boleh menolak pembayarannya sendiri.');
  }
  if (reason.trim().length < 5) throw new ApiError(422, 'Alasan penolakan minimal 5 karakter.');
  if (payment.status !== 'pending_verification') throw new ApiError(409, 'Hanya pembayaran berstatus menunggu verifikasi yang dapat ditolak.');
  const next: SimPayment = { ...payment, status: 'rejected', rejected_by: reviewer.id, rejection_reason: reason.trim() };
  replace(next);
  simAudit('payment.rejected', 'payment', id, { order_id: payment.order_id, reason: reason.trim() });
  simRefreshAggregates();
  return next;
}

export function reverseSimPayment(id: number, reason: string): SimPayment {
  const reviewer = assertReviewer();
  const payment = find(id);
  if (payment.verified_by === reviewer.id || payment.recorded_by === reviewer.id) {
    simAudit('payment.reverse_denied', 'payment', id, { reason: 'maker_checker' }, 'denied');
    throw new ApiError(403, 'Maker-checker: pencatat atau pemverifikasi pembayaran tidak boleh membalik pembayaran yang sama.');
  }
  if (reason.trim().length < 5) throw new ApiError(422, 'Alasan pembalikan minimal 5 karakter.');
  if (payment.status !== 'completed') throw new ApiError(409, 'Hanya pembayaran yang berlaku (completed) yang dapat dibalik.');
  const before = balanceOf(payment.order_id);
  const next: SimPayment = { ...payment, status: 'reversed', reversal: { reason: reason.trim(), reversed_by: reviewer.id, reversed_at: new Date().toISOString(), invoice_balance_before: money(before), invoice_balance_after: null } };
  replace(next);
  settle(payment.order_id);
  const after = balanceOf(payment.order_id);
  const final: SimPayment = { ...next, reversal: { ...next.reversal!, invoice_balance_after: money(after) } };
  replace(final);
  simAudit('payment.reversed', 'payment', id, { order_id: payment.order_id, amount: payment.amount, reason: reason.trim() });
  simRefreshAggregates();
  return final;
}
