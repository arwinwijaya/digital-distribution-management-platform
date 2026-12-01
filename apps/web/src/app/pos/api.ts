import { adminGet, adminWrite, type ListMeta } from '@/lib/admin-api';

export type PosProduct = { id: number; name: string; sku: string; barcode: string | null; price: string; stock_quantity: number; category: string | null };
export type LookupResult = { match: string; product: PosProduct | null; choices: PosProduct[]; total: number; truncated: boolean };
export type PosOptions = {
  writes_enabled: boolean;
  /** Active methods; non-cash ones require `can_verify_noncash` (kasir_verify) to be used. */
  payment_methods?: { code: string; name: string; type: 'cash' | 'transfer' | 'other' }[];
  can_verify_noncash?: boolean;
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
  buyer: { id?: number; name: string };
  fulfillment: string;
  payment_method: string;
  verification_reference?: string | null;
  items: { product_id: number; name: string; quantity: number; unit_price: string; subtotal: string }[];
  total: string;
  amount_received: string;
  change: string;
};
export type PosHistoryRow = { id: number; order_id: string; total: string; status: string; fulfillment: string | null; created_at: string | null };
export type CheckoutInput = {
  items: { product_id: number; quantity: number }[];
  payment_method: string;
  /** Required for non-cash: the authorized actor attests the funds were verified (D6). */
  verification_reference?: string;
  amount_received: string;
  fulfillment: 'handover' | 'pickup';
  buyer_outlet_id?: number | null;
  sales_channel_id?: number | null;
  idempotency_key: string;
};

export const loadPosOptions = async (token: string): Promise<PosOptions> => (await adminGet<PosOptions>(token, '/pos/options')).data;

/** Barcode / SKU / name lookup. 404 → ApiError(404, 'Produk tidak ditemukan'). */
export const lookupProduct = async (token: string, code: string): Promise<LookupResult> =>
  (await adminGet<LookupResult>(token, `/pos/lookup?code=${encodeURIComponent(code)}`)).data;

export const submitCheckout = async (token: string, input: CheckoutInput): Promise<Receipt> =>
  (await adminWrite<Receipt>(token, 'POST', '/pos/checkout', input)).data;

export const loadReceipt = async (token: string, orderPk: number): Promise<Receipt> =>
  (await adminGet<Receipt>(token, `/pos/transactions/${orderPk}/receipt`)).data;

export async function loadPosHistory(token: string): Promise<{ rows: PosHistoryRow[]; meta?: ListMeta }> {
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
