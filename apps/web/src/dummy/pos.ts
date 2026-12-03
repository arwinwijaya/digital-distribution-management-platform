/**
 * Dummy Mode POS simulation (DM-1/DM-2). Everything here is in-memory in the shared dummy graph:
 *
 * - the sale/refund/delivery bookkeeping (receipts, idempotency) lives in the `pos_sim` slice;
 * - every sale also posts a simulated order, completed payment and paid invoice into the graph, moves simulated stock
 *   through the shared ledger helper and writes simulated audit events, so inventory, invoices, payments, the audit log
 *   and the dashboards derive from the same state (no hardcoded totals);
 * - nothing touches the network, localStorage or a real endpoint. `store.toggle()` / `resetSimulation()` regenerate it all.
 *
 * It mirrors the real POS rules so the simulation teaches the real workflow: cash must cover the total, non-cash needs a
 * verification reference (D6), one idempotent sale per key, delivery with a server-side fixed fee and separate payment
 * and fulfilment states (POS-2), and a full refund per sale (D7/D8) that restocks only the units stated returned and,
 * after a failed delivery, only what was confirmed returned and saleable.
 */
import { ApiError } from '@/lib/api-error';
import { useDummyStore } from './store';
import type { DummyOutlet, DummyProduct } from './factory';
import type { DummyInvoice, DummyOrder, DummyPayment } from './factory-transactions';
import { nextDummyNumericId } from './mutations';
import { dummyBarcode, getSimGraph, patchSimGraph, simAudit, simRefreshAggregates, simStockMove } from './sim-store';
import { simChannels, simDeliveryFee, simMethods, simSettings } from './transport';
import type { CheckoutInput, LookupResult, PosDeliveryInfo, PosHistoryRow, PosOptions, PosProduct, Receipt, RefundInput } from '@/app/pos/api';
import { WALK_IN_PHONE_PATTERN } from '@/app/pos/api';
import type { DriverChoice, PosDeliveryBoard, PosDeliveryRow, ReturnInput } from '@/app/delivery/posApi';

type SimSale = { receipt: Receipt; key: string; hash: string };
export interface PosSim {
  sales: SimSale[];
  refundKeys: Record<number, { key: string; hash: string }>;
}

type Graph = { products?: DummyProduct[]; pos_sim?: PosSim; [key: string]: unknown };

/** Fictional fixed delivery fee configured for the simulation (mirrors the real server-side setting). */
export const DUMMY_DELIVERY_FEE = '15000.00';
const SETTING_KEYS = ['company_name', 'company_address', 'company_phone', 'receipt_footer', 'receipt_default_paper'] as const;
/**
 * The simulated driver registry is the SAME roster the Roster Driver page edits (`driverProfiles` in the dummy graph), so
 * POS and B2B deliveries and the roster can never disagree. Only available drivers can be assigned.
 */
export function dummyDrivers(): DriverChoice[] {
  const profiles = (getSimGraph().driverProfiles as { id: string; is_available?: boolean; user?: { name: string } }[] | undefined) ?? [];
  return profiles.filter((profile) => profile.is_available !== false).map((profile, index) => ({ id: Number(String(profile.id).replace(/^dummy-driver-/, '')) || index + 1, name: profile.user?.name ?? `Driver ${index + 1}` }));
}

function graph(): Graph {
  return getSimGraph() as Graph;
}

function sim(): PosSim {
  return graph().pos_sim ?? { sales: [], refundKeys: {} };
}

function save(next: PosSim): void {
  patchSimGraph({ pos_sim: next } as never);
}

/** Regenerate the whole simulation (sales, stock, orders, audit) back to the deterministic seed. */
export function resetDummyPos(): void {
  useDummyStore.getState().regenerate();
}

// ─── Posting into the shared graph (orders / payments / invoices) ───────────────────────────────────────────────

/** Dashboard-facing order status for a POS sale: counter sales are done at once; delivery follows the delivery track. */
function orderStatus(receipt: Receipt): string {
  if (receipt.refund) return 'cancelled';
  const delivery = receipt.delivery;
  if (!delivery) return 'delivered';
  return delivery.status === 'delivered' ? 'delivered' : delivery.status === 'in_progress' ? 'shipped' : 'confirmed';
}

export const POS_SIM_OUTLET_ID = 'dummy-pos-sim';

/**
 * The simulated technical POS seller, appended to the dummy outlets on the first sale (so every outlet-based aggregate
 * resolves). It is clearly labelled as a simulation artefact, never a real customer, and removed on Reset Simulation.
 */
function posOutletIndex(): number {
  const g = graph();
  const outlets = (g.outlets as DummyOutlet[] | undefined) ?? [];
  const existing = outlets.findIndex((outlet) => outlet.id === POS_SIM_OUTLET_ID);
  if (existing >= 0) return existing + 1;
  const base = outlets[0];
  patchSimGraph({ outlets: [...outlets, { id: POS_SIM_OUTLET_ID, name: '[Simulasi] POS Pusat', territoryId: base?.territoryId ?? '', city: base?.city ?? '-', lat: base?.lat ?? 0, lon: base?.lon ?? 0 }] } as never);
  return outlets.length + 1;
}

function postToGraph(receipt: Receipt): void {
  const outletIndex = posOutletIndex();
  const g = graph();
  const at = receipt.paid_at ?? new Date().toISOString();
  const order: DummyOrder = {
    id: receipt.order_pk, order_id: receipt.order_id, outlet_id: outletIndex, outlet_code: POS_SIM_OUTLET_ID, status: orderStatus(receipt), total_amount: receipt.total,
    paid_amount: receipt.total, created_at: at,
    items: receipt.items.map((item) => ({ id: item.order_item_id as number, product_id: item.product_id, sku: dummyProductSku(item.product_id), product_name: item.name, quantity: item.quantity, unit_price: item.unit_price, subtotal: item.subtotal })),
    status_history: [{ status: 'paid', notes: 'POS checkout (simulasi)', created_at: at }],
  };
  const payment: DummyPayment = { id: receipt.order_pk - 1, order_id: receipt.order_pk, amount: receipt.total, payment_method: receipt.payment_method, receipt_reference: receipt.invoice_number, created_at: at, status: 'completed' };
  const day = at.slice(0, 10);
  const invoice: DummyInvoice = { id: receipt.order_pk - 2, order_id: receipt.order_pk, invoice_number: receipt.invoice_number ?? receipt.order_id, issue_date: day, due_date: day, total_amount: receipt.total, paid_amount: receipt.total, balance_amount: '0.00', status: 'paid' };
  patchSimGraph({
    orders: [...((g.orders as DummyOrder[] | undefined) ?? []), order], payments: [...((g.payments as DummyPayment[] | undefined) ?? []), payment],
    invoices: [...((g.invoices as DummyInvoice[] | undefined) ?? []), invoice],
  } as never);
}

/** Keep the posted order's status in step with the delivery/refund state of its receipt. */
function syncOrder(receipt: Receipt): void {
  const g = graph();
  patchSimGraph({
    orders: ((g.orders as DummyOrder[] | undefined) ?? []).map((order) => (order.id === receipt.order_pk ? { ...order, status: orderStatus(receipt) } : order)),
  } as never);
}

const dummyProductSku = (productId: number): string => (graph().products ?? [])[productId - 1]?.sku ?? `SKU-${productId}`;

export { dummyBarcode };

function catalogue(): PosProduct[] {
  return (graph().products ?? [])
    .map((product, index) => ({ product, id: index + 1 }))
    .filter(({ product }) => product.is_active !== false)
    .map(({ product, id }) => ({
      id, name: product.name, sku: product.sku, barcode: dummyBarcode(id), price: product.price.toFixed(2),
      stock_quantity: product.stock_quantity ?? 100, category: product.category ?? null,
    }));
}

const money = (cents: number) => (cents / 100).toFixed(2);

export function dummyPosOptions(): PosOptions {
  const fee = simDeliveryFee();
  const settings = simSettings();
  return {
    writes_enabled: true, seller_provisioned: true, can_refund: true, can_verify_noncash: true,
    delivery: { mode: fee.mode, fee: fee.mode === 'unconfigured' ? null : (fee.cents / 100).toFixed(2) },
    settings: Object.fromEntries(SETTING_KEYS.map((key) => [key, settings[key]])) as PosOptions['settings'],
    payment_methods: simMethods().filter((method) => method.is_active).map(({ code, name, type }) => ({ code, name, type })),
    sales_channels: simChannels().filter((channel) => channel.is_active).map(({ id, code, name, type }) => ({ id, code, name, type })), outlets: [],
  };
}

export function dummyPosLookup(code: string): LookupResult {
  const needle = code.trim().toLowerCase();
  const all = catalogue();
  const exact = all.find((p) => p.barcode === code.trim()) ?? all.find((p) => p.sku.toLowerCase() === needle);
  if (exact) return { match: exact.barcode === code.trim() ? 'barcode' : 'sku', product: exact, choices: [], total: 1, truncated: false };
  const matches = needle ? all.filter((p) => p.name.toLowerCase().includes(needle)) : [];
  if (matches.length === 0) throw new ApiError(404, 'Produk tidak ditemukan');
  if (matches.length === 1) return { match: 'name', product: matches[0], choices: [], total: 1, truncated: false };
  return { match: 'name', product: null, choices: matches.slice(0, 10), total: matches.length, truncated: matches.length > 10 };
}

/** D3: normalized optional walk-in identity (trimmed, blank = absent), mirroring the server. */
function walkInIdentity(input: CheckoutInput): { name: string | null; phone: string | null } | null {
  const name = (input.walk_in_name ?? '').trim() || null;
  const phone = (input.walk_in_phone ?? '').trim() || null;
  return name === null && phone === null ? null : { name, phone };
}

export function dummyPosCheckout(input: CheckoutInput): Receipt {
  const state = sim();
  const walkIn = walkInIdentity(input);
  const hashParts: unknown[] = [input.items, input.payment_method, input.amount_received, input.verification_reference ?? '', input.fulfillment, input.delivery ?? null];
  if (walkIn) hashParts.push(walkIn);
  const hash = JSON.stringify(hashParts);
  const replay = state.sales.find((sale) => sale.key === input.idempotency_key);
  if (replay) {
    if (replay.hash !== hash) throw new ApiError(422, 'Kunci idempotensi sudah dipakai dengan isi berbeda.');
    return replay.receipt;
  }
  if (input.items.length === 0) throw new ApiError(422, 'Keranjang kosong.');
  if (walkIn && input.buyer_outlet_id) throw new ApiError(422, 'Data walk-in hanya boleh diisi bila pembeli bukan outlet terdaftar.');
  if (walkIn && walkIn.name && (walkIn.name.length > 120 || /[\u0000-\u001F\u007F<>]/.test(walkIn.name))) throw new ApiError(422, 'Nama walk-in tidak valid.');
  if (walkIn && walkIn.phone && !WALK_IN_PHONE_PATTERN.test(walkIn.phone)) throw new ApiError(422, 'No. telepon walk-in tidak valid.');
  const isDelivery = input.fulfillment === 'delivery';
  const details = input.delivery;
  if (isDelivery && (!details || details.recipient_name.trim().length < 2 || details.phone.trim().length < 6 || details.address.trim().length < 5)) {
    throw new ApiError(422, 'Data penerima pengiriman (nama, telepon, alamat) wajib diisi.');
  }

  const all = new Map(catalogue().map((p) => [p.id, p]));
  const id = nextDummyNumericId(graph() as never);
  let subtotalCents = 0;
  const lines = input.items.map((item, index) => {
    const product = all.get(item.product_id);
    if (!product) throw new ApiError(422, `Produk ${item.product_id} tidak tersedia.`);
    if (item.quantity < 1) throw new ApiError(422, 'Jumlah harus minimal 1.');
    if (item.quantity > product.stock_quantity) throw new ApiError(422, `Stok ${product.name} tidak cukup (tersisa ${product.stock_quantity}).`);
    const subtotal = Math.round(Number(product.price) * 100) * item.quantity;
    subtotalCents += subtotal;
    return { order_item_id: id * 10 - index, product_id: product.id, name: product.name, quantity: item.quantity, unit_price: product.price, subtotal: money(subtotal) };
  });
  // The fee is the simulated server setting, never the client's value; pickup/handover never pays it. Unconfigured is not free.
  const feeSetting = simDeliveryFee();
  if (isDelivery && feeSetting.mode === 'unconfigured') throw new ApiError(422, 'Biaya pengiriman belum dikonfigurasi di Pengaturan; pengiriman belum dapat dipakai.');
  const feeCents = isDelivery ? feeSetting.cents : 0;
  const totalCents = subtotalCents + feeCents;

  const method = simMethods().find((entry) => entry.code === input.payment_method && entry.is_active);
  if (!method) throw new ApiError(422, 'Metode pembayaran tidak aktif.');
  const channel = simChannels().find((entry) => entry.is_active && (input.sales_channel_id ? entry.id === input.sales_channel_id : true)) ?? null;
  if (!channel) throw new ApiError(422, 'Sales channel tidak aktif.');
  const nonCash = method.type !== 'cash';
  const receivedCents = Math.round(Number(input.amount_received) * 100);
  if (nonCash) {
    if (!(input.verification_reference ?? '').trim()) throw new ApiError(422, 'Referensi verifikasi wajib untuk pembayaran non-tunai.');
    if (receivedCents !== totalCents) throw new ApiError(422, 'Pembayaran non-tunai harus sama dengan total.');
  } else if (receivedCents < totalCents) {
    throw new ApiError(422, 'Uang diterima kurang dari total.');
  }

  const delivery: PosDeliveryInfo | null = isDelivery && details ? {
    recipient_name: details.recipient_name.trim(), phone: details.phone.trim(), address: details.address.trim(), notes: details.notes?.trim() || null,
    scheduled_for: null, fee: money(feeCents), fee_mode: feeSetting.mode, status: 'awaiting_driver', delivery_id: null, driver: null, failure_reason: null, refunded: false, return: null,
  } : null;
  const receipt: Receipt = {
    order_id: `DUMMY-POS-${Math.abs(id)}`, order_pk: id, invoice_number: `DUMMY-INV-${Math.abs(id)}`, invoice_status: 'paid',
    paid_at: new Date().toISOString(), sales_channel: { id: channel.id, code: channel.code, name: channel.name }, buyer: { name: walkIn?.name ?? 'Walk-in (simulasi)', phone: walkIn?.phone ?? null, type: 'walk_in' }, fulfillment: input.fulfillment,
    payment_method: input.payment_method, verification_reference: nonCash ? (input.verification_reference ?? '').trim() : null, refund: null,
    items: lines, subtotal: money(subtotalCents), delivery_fee: money(feeCents), delivery,
    total: money(totalCents), amount_received: money(receivedCents), change: money(Math.max(0, receivedCents - totalCents)),
  };
  save({ ...state, sales: [{ receipt, key: input.idempotency_key, hash }, ...state.sales] });
  postToGraph(receipt);
  for (const line of lines) simStockMove(line.product_id, -line.quantity, 'pos_sale', { type: 'order', id }, `Penjualan POS ${receipt.order_id}`);
  simRefreshAggregates();
  // Like the server, the simulated audit event never carries the walk-in name/phone.
  simAudit('pos.checkout', 'order', id, { order_id: receipt.order_id, total: receipt.total, fulfillment: input.fulfillment, payment_method: input.payment_method, delivery_fee: receipt.delivery_fee ?? '0.00', buyer_type: 'walk_in', walk_in_identity_captured: walkIn !== null });

  return receipt;
}

export function dummyPosReceipt(orderPk: number): Receipt {
  const sale = sim().sales.find((s) => s.receipt.order_pk === orderPk);
  if (!sale) throw new ApiError(404, 'Transaksi tidak ditemukan.');
  return sale.receipt;
}

export function dummyPosHistory(): { rows: PosHistoryRow[] } {
  return {
    rows: sim().sales.slice(0, 10).map(({ receipt }) => ({
      id: receipt.order_pk, order_id: receipt.order_id, total: receipt.total, status: 'Paid', fulfillment: receipt.fulfillment,
      created_at: receipt.paid_at, refunded: receipt.refund != null, delivery_status: receipt.delivery?.status ?? null,
    })),
  };
}

/** Restock ceiling per order line for a delivery order (null = no delivery constraint), mirroring the real service. */
function restockCap(receipt: Receipt): Record<number, number> | null {
  const delivery = receipt.delivery;
  if (!delivery || delivery.status === 'awaiting_driver' || delivery.status === 'assigned' || delivery.status === 'delivered') return null;
  if (delivery.status === 'in_progress') throw new ApiError(409, 'The goods are out for delivery; fail or complete the delivery before refunding.');
  const cap: Record<number, number> = {};
  for (const item of delivery.return?.items ?? []) cap[item.order_item_id] = item.quantity_saleable;
  return cap;
}

export function dummyPosRefund(orderPk: number, input: RefundInput): Receipt {
  const state = sim();
  const sale = state.sales.find((s) => s.receipt.order_pk === orderPk);
  if (!sale) throw new ApiError(404, 'Transaksi tidak ditemukan.');
  const hash = JSON.stringify([input.items, input.reason.trim(), input.reference.trim()]);
  const prior = state.refundKeys[orderPk];
  if (prior) {
    if (prior.key !== input.idempotency_key) throw new ApiError(409, 'This POS transaction has already been refunded.');
    if (prior.hash !== hash) throw new ApiError(422, 'Kunci idempotensi sudah dipakai dengan isi refund berbeda.');
    return sale.receipt;
  }
  if (input.reason.trim().length < 5) throw new ApiError(422, 'Alasan refund minimal 5 karakter.');
  if (!input.reference.trim()) throw new ApiError(422, 'Referensi pengembalian dana wajib diisi.');

  const cap = restockCap(sale.receipt);
  const restocks: { product_id: number; quantity: number }[] = [];
  const returned = sale.receipt.items.map((line) => {
    const asked = input.items.find((item) => item.order_item_id === line.order_item_id)?.quantity_restocked ?? 0;
    if (cap && asked > (cap[line.order_item_id as number] ?? 0)) throw new ApiError(422, `Jumlah kembali untuk ${line.name} melebihi yang dikonfirmasi kembali dan layak jual dari pengiriman gagal.`);
    if (asked > line.quantity) throw new ApiError(422, `Jumlah kembali untuk ${line.name} melebihi jumlah terjual (${line.quantity}).`);
    if (asked > 0) restocks.push({ product_id: line.product_id, quantity: asked });
    return { name: line.name, quantity_sold: line.quantity, quantity_restocked: asked };
  });
  const receipt: Receipt = {
    ...sale.receipt,
    delivery: sale.receipt.delivery ? { ...sale.receipt.delivery, refunded: true } : sale.receipt.delivery,
    refund: {
      id: Math.abs(orderPk), amount: sale.receipt.total, payment_method: sale.receipt.payment_method, reason: input.reason.trim(),
      reference: input.reference.trim(), refunded_at: new Date().toISOString(), refunded_by: 'Kasir (simulasi)',
      funds_returned_outside_system: true, items: returned,
    },
  };
  save({
    ...state, refundKeys: { ...state.refundKeys, [orderPk]: { key: input.idempotency_key, hash } },
    sales: state.sales.map((s) => (s.receipt.order_pk === orderPk ? { ...s, receipt } : s)),
  });
  for (const entry of restocks) simStockMove(entry.product_id, entry.quantity, 'pos_refund', { type: 'pos_refund', id: Math.abs(orderPk) }, `Refund POS ${receipt.order_id}`);
  syncOrder(receipt);
  simRefreshAggregates();
  simAudit('pos.refund', 'order', orderPk, { order_id: receipt.order_id, amount: receipt.total, reason: input.reason.trim(), reference: input.reference.trim(), units_restocked: restocks.reduce((sum, e) => sum + e.quantity, 0) });

  return receipt;
}

// ─── Delivery (POS-2): separate fulfilment track; the sale stays Paid throughout ────────────────────────────────

function mutateDelivery(orderPk: number, change: (delivery: PosDeliveryInfo, receipt: Receipt) => PosDeliveryInfo): Receipt {
  const state = sim();
  const sale = state.sales.find((s) => s.receipt.order_pk === orderPk);
  if (!sale || !sale.receipt.delivery) throw new ApiError(409, 'This order is not a POS delivery order.');
  const next: Receipt = { ...sale.receipt, delivery: change(sale.receipt.delivery, sale.receipt) };
  save({ ...state, sales: state.sales.map((s) => (s.receipt.order_pk === orderPk ? { ...s, receipt: next } : s)) });
  syncOrder(next);
  simRefreshAggregates();
  return next;
}

const driverById = (id: number): DriverChoice => {
  const driver = dummyDrivers().find((entry) => entry.id === id);
  if (!driver) throw new ApiError(422, 'An active driver is required.');
  return driver;
};

export function dummyAssignPosDriver(orderPk: number, driverId: number): void {
  const driver = driverById(driverId);
  mutateDelivery(orderPk, (delivery, receipt) => {
    if (receipt.refund) throw new ApiError(409, 'A refunded POS transaction cannot be dispatched.');
    if (delivery.status !== 'awaiting_driver') throw new ApiError(409, 'This order already has a delivery assignment.');
    return { ...delivery, status: 'assigned', driver, delivery_id: Math.abs(orderPk) };
  });
  simAudit('pos.delivery_assigned', 'delivery', Math.abs(orderPk), { order_pk: orderPk, driver_id: driver.id });
}

export function dummyReassignPosDriver(orderPk: number, driverId: number, reason: string): void {
  const driver = driverById(driverId);
  if (reason.trim().length < 5) throw new ApiError(422, 'Alasan minimal 5 karakter.');
  mutateDelivery(orderPk, (delivery, receipt) => {
    if (receipt.refund) throw new ApiError(409, 'This POS transaction was refunded; its delivery can no longer proceed.');
    if (delivery.status !== 'assigned') throw new ApiError(422, 'Only a delivery that has not started can be reassigned.');
    if (delivery.driver?.id === driver.id) throw new ApiError(422, 'This driver is already assigned.');
    return { ...delivery, driver };
  });
  simAudit('delivery.driver_reassigned', 'delivery', Math.abs(orderPk), { order_pk: orderPk, driver_id: driver.id, reason: reason.trim() });
}

export function dummyAdvancePosDelivery(orderPk: number, status: 'in_progress' | 'delivered' | 'failed', failureReason?: string): void {
  mutateDelivery(orderPk, (delivery, receipt) => {
    if (status !== 'failed' && receipt.refund) throw new ApiError(409, 'This POS transaction was refunded; its delivery can no longer proceed.');
    const allowed = (delivery.status === 'assigned' && ['in_progress', 'failed'].includes(status)) || (delivery.status === 'in_progress' && ['delivered', 'failed'].includes(status));
    if (!allowed) throw new ApiError(422, `Cannot transition delivery from ${delivery.status} to ${status}.`);
    if (status === 'failed' && (failureReason ?? '').trim().length < 5) throw new ApiError(422, 'A failure reason of at least 5 characters is required.');
    return { ...delivery, status, failure_reason: status === 'failed' ? (failureReason ?? '').trim() : delivery.failure_reason };
  });
  simAudit('delivery.status_changed', 'delivery', Math.abs(orderPk), { order_pk: orderPk, status });
}

export function dummyRecordPosReturn(orderPk: number, input: ReturnInput): void {
  mutateDelivery(orderPk, (delivery, receipt) => {
    if (delivery.status !== 'failed') throw new ApiError(409, 'Returned goods can only be recorded for a failed delivery.');
    if (delivery.return) throw new ApiError(409, 'The return for this delivery was already recorded.');
    if (receipt.refund) throw new ApiError(409, 'The transaction was already refunded; the return must be recorded before the refund.');
    const items = input.items.map((entry) => {
      const line = receipt.items.find((item) => item.order_item_id === entry.order_item_id);
      if (!line) throw new ApiError(422, `Item ${entry.order_item_id} tidak valid.`);
      if (entry.quantity_returned > line.quantity) throw new ApiError(422, `Jumlah kembali ${line.name} melebihi jumlah terjual (${line.quantity}).`);
      if (entry.quantity_saleable > entry.quantity_returned) throw new ApiError(422, `Jumlah layak jual ${line.name} melebihi jumlah yang kembali.`);
      return { order_item_id: entry.order_item_id, name: line.name, quantity_returned: entry.quantity_returned, quantity_saleable: entry.quantity_saleable };
    });
    return { ...delivery, return: { recorded_at: new Date().toISOString(), notes: input.notes?.trim() || null, items } };
  });
  simAudit('pos.delivery_return_recorded', 'delivery', Math.abs(orderPk), { order_pk: orderPk, saleable: input.items.reduce((sum, e) => sum + e.quantity_saleable, 0) });
}

export function dummyPosDeliveryBoard(): PosDeliveryBoard {
  const rows: PosDeliveryRow[] = sim().sales
    .filter(({ receipt }) => receipt.delivery && !(receipt.delivery.status === 'awaiting_driver' && receipt.refund))
    .map(({ receipt }) => {
      const info = receipt.delivery as PosDeliveryInfo;
      return {
        order_pk: receipt.order_pk, order_id: receipt.order_id, delivery_id: info.delivery_id, status: info.status, recipient_name: info.recipient_name,
        phone: info.phone, address: info.address, notes: info.notes, total: receipt.total, driver: info.driver, failure_reason: info.failure_reason,
        refunded: receipt.refund != null,
        items: receipt.items.map((item) => ({ order_item_id: item.order_item_id as number, name: item.name, quantity: item.quantity })), return: info.return,
      };
    });
  return { rows, drivers: dummyDrivers() };
}
