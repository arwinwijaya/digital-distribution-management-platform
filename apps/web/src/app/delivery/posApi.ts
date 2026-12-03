/**
 * Admin-side API for POS deliveries (POS-2). One delivery module serves B2B and POS; this file only covers the POS
 * dispatcher actions: the awaiting-driver queue, assignment, reassignment, failure, and the returned-goods record.
 *
 * Dummy Mode is answered entirely by the in-memory simulator (zero network, never a real write).
 */
import { adminGet, adminWrite } from '@/lib/admin-api';
import { useDummyStore } from '@/dummy/store';
import {
  dummyAdvancePosDelivery, dummyAssignPosDriver, dummyPosDeliveryBoard, dummyReassignPosDriver, dummyRecordPosReturn,
} from '@/dummy/pos';
import type { PosDeliveryInfo } from '@/app/pos/api';
import type { Delivery } from '@/app/delivery/api';

export type PosDeliveryRow = {
  order_pk: number;
  order_id: string;
  delivery_id: number | null;
  status: PosDeliveryInfo['status'];
  recipient_name: string;
  phone: string;
  address: string;
  notes: string | null;
  total: string;
  driver: { id: number; name: string } | null;
  failure_reason: string | null;
  refunded: boolean;
  items: { order_item_id: number; name: string; quantity: number }[];
  return: PosDeliveryInfo['return'];
};
export type DriverChoice = { id: number; name: string };
export type PosDeliveryBoard = { rows: PosDeliveryRow[]; drivers: DriverChoice[] };

const dummy = () => useDummyStore.getState().isDummy;

type Pending = { orders: { id: number; order_id: string; total_amount: string; recipient_name: string; phone: string; address: string; notes: string | null }[]; drivers: DriverChoice[] };

/** Awaiting-driver orders first, then every POS delivery that already has a driver, newest first. */
export async function loadPosDeliveryBoard(token: string): Promise<PosDeliveryBoard> {
  if (dummy()) return dummyPosDeliveryBoard();
  const [pending, deliveries] = await Promise.all([
    adminGet<Pending>(token, '/deliveries/pos-pending'),
    adminGet<Delivery[]>(token, '/deliveries'),
  ]);
  const awaiting: PosDeliveryRow[] = pending.data.orders.map((order) => ({
    order_pk: order.id, order_id: order.order_id, delivery_id: null, status: 'awaiting_driver', recipient_name: order.recipient_name, phone: order.phone,
    address: order.address, notes: order.notes, total: order.total_amount, driver: null, failure_reason: null, refunded: false, items: [], return: null,
  }));
  const assigned: PosDeliveryRow[] = deliveries.data
    .filter((delivery) => delivery.order?.source === 'pos' && delivery.order.pos_delivery)
    .map((delivery) => {
      const order = delivery.order!;
      const info = order.pos_delivery!;
      return {
        order_pk: delivery.order_id, order_id: order.order_id, delivery_id: delivery.id, status: info.status, recipient_name: info.recipient_name, phone: info.phone,
        address: info.address, notes: info.notes, total: order.total_amount, driver: info.driver, failure_reason: info.failure_reason, refunded: Boolean(info.refunded),
        items: order.items.filter((item) => item.order_item_id != null).map((item) => ({ order_item_id: item.order_item_id as number, name: item.product_name ?? `Produk #${item.product_id}`, quantity: item.quantity })),
        return: info.return,
      };
    });
  // The two reads are separate requests: if they straddle an assignment, the same order can be in both answers. The
  // assigned delivery is the truth, so it replaces the waiting entry (rows are keyed by order).
  const assignedOrders = new Set(assigned.map((row) => row.order_pk));
  return { rows: [...awaiting.filter((row) => !assignedOrders.has(row.order_pk)), ...assigned], drivers: pending.data.drivers };
}

export async function assignPosDriver(token: string, orderPk: number, driverId: number): Promise<void> {
  if (dummy()) { dummyAssignPosDriver(orderPk, driverId); return; }
  await adminWrite(token, 'POST', '/deliveries', { order_id: orderPk, driver_id: driverId });
}

export async function reassignPosDriver(token: string, row: PosDeliveryRow, driverId: number, reason: string): Promise<void> {
  if (dummy()) { dummyReassignPosDriver(row.order_pk, driverId, reason); return; }
  await adminWrite(token, 'PATCH', `/deliveries/${row.delivery_id}/driver`, { driver_id: driverId, reason });
}

export type AdvanceExtra = { failure_reason?: string; recipient_name?: string; proof_of_delivery_url?: string };

export async function advancePosDelivery(token: string, row: PosDeliveryRow, status: 'in_progress' | 'delivered' | 'failed', extra: AdvanceExtra = {}): Promise<void> {
  if (dummy()) { dummyAdvancePosDelivery(row.order_pk, status, extra.failure_reason); return; }
  await adminWrite(token, 'PATCH', `/deliveries/${row.delivery_id}/status`, { status, ...extra });
}

export type ReturnInput = { notes?: string; items: { order_item_id: number; quantity_returned: number; quantity_saleable: number }[] };

export async function recordPosReturn(token: string, row: PosDeliveryRow, input: ReturnInput): Promise<void> {
  if (dummy()) { dummyRecordPosReturn(row.order_pk, input); return; }
  await adminWrite(token, 'POST', `/deliveries/${row.delivery_id}/return`, input);
}
