/**
 * Dummy Mode order administration (DM-3): the approval queue, approval history and the audited sales-channel override over
 * the SAME simulated orders every other module reads. Rules mirror Live Mode: only a New (pending) order can be approved,
 * a cancelled order cannot be re-attributed, POS orders are not part of the B2B queue, an override needs a reason, and no
 * amount, price or stock is touched by attribution. Live Mode has no reject action on this page, so none is simulated.
 */
import { ApiError } from '@/lib/api-error';
import type { DummyOrder } from './factory-transactions';
import { getSimGraph, patchSimGraph, simAudit, simRefreshAggregates } from './sim-store';
import { simChannels } from './transport';

const DEFAULT_CHANNEL_ID = -2; // B2B-OUTLET
export const POS_SIM_OUTLET = 'dummy-pos-sim';

export type SimAdminOrder = {
  id: number; order_id: string; status: string; total_amount: string; items: DummyOrder['items'];
  created_at: string; updated_at: string; sales_channel: { id: number; code: string; name: string } | null;
  status_history: { status: string; notes?: string; created_at: string }[];
};

const orders = (): DummyOrder[] => ((getSimGraph().orders as DummyOrder[] | undefined) ?? []).filter((order) => order.outlet_code !== POS_SIM_OUTLET);
const overrides = (): Record<number, number> => (getSimGraph().sim_order_channels as Record<number, number> | undefined) ?? {};

/** Live status vocabulary for the dummy order status. */
export function liveStatus(status: string): string {
  if (status === 'pending') return 'New';
  if (status === 'confirmed') return 'Confirmed';
  if (status === 'shipped' || status === 'delivered') return 'Delivered';
  if (status === 'cancelled') return 'Cancelled';
  return status;
}

function view(order: DummyOrder): SimAdminOrder {
  const channelId = overrides()[order.id] ?? DEFAULT_CHANNEL_ID;
  const channel = simChannels().find((entry) => entry.id === channelId) ?? null;
  const last = order.status_history[order.status_history.length - 1];
  return {
    id: order.id, order_id: order.order_id, status: liveStatus(order.status), total_amount: order.total_amount, items: order.items, created_at: order.created_at,
    updated_at: last?.created_at ?? order.created_at, sales_channel: channel ? { id: channel.id, code: channel.code, name: channel.name } : null,
    status_history: order.status_history.map((entry) => ({ ...entry, status: liveStatus(entry.status) })),
  };
}

export function dummyAdminOrders(query: { limit: number; cursor: number; sort: string; order: 'asc' | 'desc'; channelId?: number | null }): { data: SimAdminOrder[]; meta: { has_more: boolean; limit: number; cursor: number; total: number } } {
  let rows = orders().map(view).filter((order) => !query.channelId || order.sales_channel?.id === query.channelId);
  const key = (['order_id', 'status', 'total_amount', 'updated_at'].includes(query.sort) ? query.sort : 'created_at') as keyof SimAdminOrder;
  rows = [...rows].sort((a, b) => {
    const left = key === 'total_amount' ? Number(a[key]) : String(a[key]);
    const right = key === 'total_amount' ? Number(b[key]) : String(b[key]);
    return (left < right ? -1 : left > right ? 1 : 0) * (query.order === 'asc' ? 1 : -1);
  });
  const page = rows.slice(query.cursor, query.cursor + query.limit);
  return { data: page, meta: { has_more: query.cursor + query.limit < rows.length, limit: query.limit, cursor: query.cursor, total: rows.length } };
}

export function dummyAdminOrder(id: number): SimAdminOrder {
  const order = orders().find((entry) => entry.id === id);
  if (!order) throw new ApiError(404, 'Pesanan tidak ditemukan.');
  return view(order);
}

export function dummyApproveOrder(id: number): SimAdminOrder {
  const order = orders().find((entry) => entry.id === id);
  if (!order) throw new ApiError(404, 'Pesanan tidak ditemukan.');
  if (order.status !== 'pending') throw new ApiError(409, 'Hanya pesanan berstatus New yang dapat disetujui.');
  const now = new Date().toISOString();
  const next: DummyOrder = { ...order, status: 'confirmed', status_history: [...order.status_history, { status: 'confirmed', notes: 'Disetujui (simulasi)', created_at: now }] };
  patchSimGraph({ orders: ((getSimGraph().orders as DummyOrder[]) ?? []).map((entry) => (entry.id === id ? next : entry)) } as never);
  simAudit('order.approved', 'order', id, { order_id: order.order_id });
  simRefreshAggregates();
  return view(next);
}

export function dummyOverrideOrderChannel(id: number, channelId: number, reason: string): { id: number; sales_channel_id: number; changed: boolean } {
  const order = orders().find((entry) => entry.id === id);
  if (!order) throw new ApiError(404, 'Pesanan tidak ditemukan.');
  if (order.status === 'cancelled') throw new ApiError(409, 'The channel of a cancelled order cannot be changed.');
  if (reason.trim().length < 5) throw new ApiError(422, 'Alasan minimal 5 karakter.');
  const channel = simChannels().find((entry) => entry.id === channelId && entry.is_active);
  if (!channel) throw new ApiError(422, 'Sales channel tidak aktif.');
  const previous = overrides()[id] ?? DEFAULT_CHANNEL_ID;
  if (previous === channelId) return { id, sales_channel_id: channelId, changed: false };
  patchSimGraph({ sim_order_channels: { ...overrides(), [id]: channelId } } as never);
  simAudit('order.channel_overridden', 'order', id, { previous_channel_id: previous, new_channel_id: channelId, reason: reason.trim() });
  return { id, sales_channel_id: channelId, changed: true };
}
