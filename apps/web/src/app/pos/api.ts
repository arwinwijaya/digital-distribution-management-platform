import { adminGet, adminWrite, type ListMeta } from '@/lib/admin-api';
import { useDummyStore } from '@/dummy/store';
import { dummyPosCheckout, dummyPosHistory, dummyPosLookup, dummyPosOptions, dummyPosReceipt, dummyPosRefund } from '@/dummy/pos';

/** Dummy Mode (DM-1): every POS call is answered by the isolated in-memory simulator; nothing reaches the network. */
const dummy = () => useDummyStore.getState().isDummy;

export type PosProduct = { id: number; name: string; sku: string; barcode: string | null; price: string; stock_quantity: number; category: string | null };
export type LookupResult = { match: string; product: PosProduct | null; choices: PosProduct[]; total: number; truncated: boolean };
export type PosOptions = {
  writes_enabled: boolean;
  /** Active methods; non-cash ones require `can_verify_noncash` (kasir_verify) to be used. */
  payment_methods?: { code: string; name: string; type: 'cash' | 'transfer' | 'other' }[];
  can_verify_noncash?: boolean;
  /** `kasir_refund:edit`: may record a full refund of a paid POS transaction (D7/D8). */
  can_refund?: boolean;
  /** Server-side delivery fee setting (POS-2A). `unconfigured` disables delivery; the fee is never client-supplied. */
  delivery?: { mode: 'unconfigured' | 'free' | 'fixed'; fee: string | null };
  settings: { company_name: string; company_address: string; company_phone: string; receipt_footer: string; receipt_default_paper: 'a4' | '80' | '58' };
  seller_provisioned: boolean;
  sales_channels: { id: number; code: string; name: string; type: string }[];
  outlets: { id: number; name: string }[];
};
export type Receipt = {
  order_id: string;
  order_pk: number;
  invoice_number: string | null;
  invoice_status: string | null;
  paid_at: string | null;
  sales_channel: { id: number; code: string; name: string } | null;
  /** `type: 'walk_in'` carries the optional captured name/phone (D3); `outlet` carries the existing outlet id. */
  buyer: { id?: number; name: string; phone?: string | null; type?: 'walk_in' | 'outlet' };
  fulfillment: string;
  payment_method: string;
  verification_reference?: string | null;
  items: { order_item_id?: number; product_id: number; name: string; quantity: number; unit_price: string; subtotal: string }[];
  /** Present once the transaction was refunded. The system records it; returning the money happens outside it. */
  refund?: PosRefundInfo | null;
  subtotal?: string;
  delivery_fee?: string;
  delivery?: PosDeliveryInfo | null;
  total: string;
  amount_received: string;
  change: string;
};
export type PosDeliveryInfo = {
  recipient_name: string; phone: string; address: string; notes: string | null; scheduled_for: string | null; fee: string; fee_mode: string;
  status: 'awaiting_driver' | 'assigned' | 'in_progress' | 'delivered' | 'failed'; delivery_id: number | null;
  driver: { id: number; name: string } | null; failure_reason: string | null; refunded?: boolean;
  return: { recorded_at: string | null; notes: string | null; items: { order_item_id: number; name: string | null; quantity_returned: number; quantity_saleable: number }[] } | null;
};
export type DeliveryDetailsInput = { recipient_name: string; phone: string; address: string; notes?: string };
export type PosRefundInfo = {
  id: number; amount: string; payment_method: string; reason: string; reference: string; refunded_at: string | null; refunded_by: string | null;
  funds_returned_outside_system: boolean; items: { name: string | null; quantity_sold: number; quantity_restocked: number }[];
};
export type PosHistoryRow = { id: number; order_id: string; total: string; status: string; fulfillment: string | null; created_at: string | null; refunded?: boolean; delivery_status?: string | null };
export type RefundInput = { reason: string; reference: string; idempotency_key: string; items: { order_item_id: number; quantity_restocked: number }[] };
export type CheckoutInput = {
  items: { product_id: number; quantity: number }[];
  payment_method: string;
  /** Required for non-cash: the authorized actor attests the funds were verified (D6). */
  verification_reference?: string;
  amount_received: string;
  fulfillment: 'handover' | 'pickup' | 'delivery';
  delivery?: DeliveryDetailsInput;
  buyer_outlet_id?: number | null;
  /** D3: optional walk-in identity; only valid when no outlet buyer is selected. */
  walk_in_name?: string;
  walk_in_phone?: string;
  sales_channel_id?: number | null;
  idempotency_key: string;
};

/** Mirrors the server's walk-in phone rule (digits, + ( ) - . and spaces, 6–40 chars) for early feedback; the server stays authoritative. */
export const WALK_IN_PHONE_PATTERN = /^[0-9+()\-.\s]{6,40}$/;

export const loadPosOptions = async (token: string): Promise<PosOptions> => dummy() ? dummyPosOptions() : (await adminGet<PosOptions>(token, '/pos/options')).data;

/** Barcode / SKU / name lookup. 404 → ApiError(404, 'Produk tidak ditemukan'). */
export const lookupProduct = async (token: string, code: string): Promise<LookupResult> =>
  dummy() ? dummyPosLookup(code) : (await adminGet<LookupResult>(token, `/pos/lookup?code=${encodeURIComponent(code)}`)).data;

export const submitCheckout = async (token: string, input: CheckoutInput): Promise<Receipt> =>
  dummy() ? dummyPosCheckout(input) : (await adminWrite<Receipt>(token, 'POST', '/pos/checkout', input)).data;

export const refundTransaction = async (token: string, orderPk: number, input: RefundInput): Promise<Receipt> =>
  dummy() ? dummyPosRefund(orderPk, input) : (await adminWrite<Receipt>(token, 'POST', `/pos/transactions/${orderPk}/refund`, input)).data;

export const loadReceipt = async (token: string, orderPk: number): Promise<Receipt> =>
  dummy() ? dummyPosReceipt(orderPk) : (await adminGet<Receipt>(token, `/pos/transactions/${orderPk}/receipt`)).data;

export async function loadPosHistory(token: string): Promise<{ rows: PosHistoryRow[]; meta?: ListMeta }> {
  if (dummy()) return dummyPosHistory();
  const result = await adminGet<PosHistoryRow[]>(token, '/pos/transactions?limit=10');
  return { rows: result.data, meta: result.meta };
}

/** Add `quantity` to the line for `product`, preserving order; one line per product. */
export function addToCart(cart: { product: PosProduct; quantity: number }[], product: PosProduct, quantity = 1) {
  const existing = cart.find((line) => line.product.id === product.id);
  if (!existing) return [...cart, { product, quantity }];
  return cart.map((line) => (line.product.id === product.id ? { ...line, quantity: line.quantity + quantity } : line));
}

/** Total in integer cents so the on-screen figure matches the server's arithmetic. */
export function cartTotalCents(cart: { product: PosProduct; quantity: number }[]): number {
  return cart.reduce((sum, line) => sum + Math.round(Number(line.product.price) * 100) * line.quantity, 0);
}
