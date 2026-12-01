/**
 * Dummy Mode POS simulation (DM-1). Everything here is in-memory and lives in ONE isolated slice of the shared dummy
 * store (`dummyEntities.pos_sim`):
 *
 * - it reads the dummy product catalogue but never writes `orders`, `payments`, `invoices` or `deliveries`, so dummy
 *   dashboards, reports and analytics are not contaminated by simulated counter sales;
 * - stock changes live in the slice's own overlay (`stock`), never in the catalogue or any real data;
 * - nothing touches the network, localStorage or a real endpoint. `store.toggle()` / `resetEntities()` drop the whole
 *   slice, and `resetDummyPos()` resets it on demand.
 *
 * It mirrors the real POS rules so the simulation teaches the real workflow: cash must cover the total, non-cash needs a
 * verification reference (D6), one idempotent sale per key, and a full refund per sale (D7/D8) that restocks only the
 * units stated returned and records the funds as returned outside the system.
 */
import { ApiError } from '@/lib/api-error';
import { useDummyStore } from './store';
import type { DummyProduct } from './factory';
import type { CheckoutInput, LookupResult, PosHistoryRow, PosOptions, PosProduct, Receipt, RefundInput } from '@/app/pos/api';

type SimSale = { receipt: Receipt; key: string; hash: string };
export interface PosSim {
  stock: Record<number, number>;
  sales: SimSale[];
  refundKeys: Record<number, { key: string; hash: string }>;
  nextId: number;
}

type Graph = { products?: DummyProduct[]; pos_sim?: PosSim; [key: string]: unknown };

const CHANNEL = { id: -1, code: 'POS-DUMMY', name: 'POS Pusat (simulasi)', type: 'pos_pusat' };

function graph(): Graph {
  return (useDummyStore.getState().dummyEntities ?? {}) as Graph;
}

function sim(): PosSim {
  return graph().pos_sim ?? { stock: {}, sales: [], refundKeys: {}, nextId: -1 };
}

function save(next: PosSim): void {
  useDummyStore.setState({ dummyEntities: { ...graph(), pos_sim: next } as Record<string, unknown> });
}

/** Drop every simulated sale/refund/stock change without touching the rest of the dummy graph. */
export function resetDummyPos(): void {
  const { pos_sim: _dropped, ...rest } = graph();
  void _dropped;
  useDummyStore.setState({ dummyEntities: rest as Record<string, unknown> });
}

/** Deterministic EAN-13-shaped barcode for a dummy product (the catalogue has none). */
export const dummyBarcode = (id: number): string => `899${String(id).padStart(9, '0')}0`;

function catalogue(): PosProduct[] {
  const overlay = sim().stock;
  return (graph().products ?? [])
    .map((product, index) => ({ product, id: index + 1 }))
    .filter(({ product }) => product.is_active !== false)
    .map(({ product, id }) => ({
      id, name: product.name, sku: product.sku, barcode: dummyBarcode(id), price: product.price.toFixed(2),
      stock_quantity: overlay[id] ?? product.stock_quantity ?? 100, category: product.category ?? null,
    }));
}

const money = (cents: number) => (cents / 100).toFixed(2);

export function dummyPosOptions(): PosOptions {
  return {
    writes_enabled: true, seller_provisioned: true, can_refund: true, can_verify_noncash: true,
    settings: { company_name: 'Toko Simulasi (Dummy)', company_address: 'Alamat contoh', company_phone: '-', receipt_footer: 'SIMULASI — bukan transaksi nyata', receipt_default_paper: '80' },
    payment_methods: [
      { code: 'cash', name: 'Tunai', type: 'cash' },
      { code: 'bank_transfer', name: 'Transfer bank', type: 'transfer' },
    ],
    sales_channels: [CHANNEL], outlets: [],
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

export function dummyPosCheckout(input: CheckoutInput): Receipt {
  const state = sim();
  const hash = JSON.stringify([input.items, input.payment_method, input.amount_received, input.verification_reference ?? '']);
  const replay = state.sales.find((sale) => sale.key === input.idempotency_key);
  if (replay) {
    if (replay.hash !== hash) throw new ApiError(422, 'Kunci idempotensi sudah dipakai dengan isi berbeda.');
    return replay.receipt;
  }
  if (input.items.length === 0) throw new ApiError(422, 'Keranjang kosong.');

  const all = new Map(catalogue().map((p) => [p.id, p]));
  let totalCents = 0;
  const lines = input.items.map((item, index) => {
    const product = all.get(item.product_id);
    if (!product) throw new ApiError(422, `Produk ${item.product_id} tidak tersedia.`);
    if (item.quantity < 1) throw new ApiError(422, 'Jumlah harus minimal 1.');
    if (item.quantity > product.stock_quantity) throw new ApiError(422, `Stok ${product.name} tidak cukup (tersisa ${product.stock_quantity}).`);
    const subtotal = Math.round(Number(product.price) * 100) * item.quantity;
    totalCents += subtotal;
    return { order_item_id: state.nextId - 1 - index, product_id: product.id, name: product.name, quantity: item.quantity, unit_price: product.price, subtotal: money(subtotal) };
  });

  const nonCash = input.payment_method !== 'cash';
  const receivedCents = Math.round(Number(input.amount_received) * 100);
  if (nonCash) {
    if (!(input.verification_reference ?? '').trim()) throw new ApiError(422, 'Referensi verifikasi wajib untuk pembayaran non-tunai.');
    if (receivedCents !== totalCents) throw new ApiError(422, 'Pembayaran non-tunai harus sama dengan total.');
  } else if (receivedCents < totalCents) {
    throw new ApiError(422, 'Uang diterima kurang dari total.');
  }

  const id = state.nextId;
  const stock = { ...state.stock };
  for (const line of lines) stock[line.product_id] = (stock[line.product_id] ?? all.get(line.product_id)!.stock_quantity) - line.quantity;
  const receipt: Receipt = {
    order_id: `DUMMY-POS-${Math.abs(id)}`, order_pk: id, invoice_number: `DUMMY-INV-${Math.abs(id)}`, invoice_status: 'paid',
    paid_at: new Date().toISOString(), sales_channel: CHANNEL, buyer: { name: 'Walk-in (simulasi)' }, fulfillment: input.fulfillment,
    payment_method: input.payment_method, verification_reference: nonCash ? (input.verification_reference ?? '').trim() : null, refund: null,
    items: lines, total: money(totalCents), amount_received: money(receivedCents), change: money(Math.max(0, receivedCents - totalCents)),
  };
  save({ ...state, stock, nextId: id - 1 - lines.length, sales: [{ receipt, key: input.idempotency_key, hash }, ...state.sales] });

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
      created_at: receipt.paid_at, refunded: receipt.refund != null,
    })),
  };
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

  const stock = { ...state.stock };
  const returned = sale.receipt.items.map((line) => {
    const asked = input.items.find((item) => item.order_item_id === line.order_item_id)?.quantity_restocked ?? 0;
    if (asked > line.quantity) throw new ApiError(422, `Jumlah kembali untuk ${line.name} melebihi jumlah terjual (${line.quantity}).`);
    if (asked > 0) stock[line.product_id] = (stock[line.product_id] ?? 0) + asked;
    return { name: line.name, quantity_sold: line.quantity, quantity_restocked: asked };
  });
  const receipt: Receipt = {
    ...sale.receipt,
    refund: {
      id: Math.abs(orderPk), amount: sale.receipt.total, payment_method: sale.receipt.payment_method, reason: input.reason.trim(),
      reference: input.reference.trim(), refunded_at: new Date().toISOString(), refunded_by: 'Kasir (simulasi)',
      funds_returned_outside_system: true, items: returned,
    },
  };
  save({
    ...state, stock, refundKeys: { ...state.refundKeys, [orderPk]: { key: input.idempotency_key, hash } },
    sales: state.sales.map((s) => (s.receipt.order_pk === orderPk ? { ...s, receipt } : s)),
  });

  return receipt;
}
