import { adminGet, adminWrite, type ListMeta } from '@/lib/admin-api';

export type StockBalance = { id: number; name: string; sku: string; barcode: string | null; stock_quantity: number; is_active: boolean };
export type StockMovement = {
  id: number;
  product_id: number;
  type: string;
  quantity_change: number;
  balance_after: number;
  reference_type: string | null;
  reference_id: number | null;
  reason: string | null;
  created_at: string;
  product?: { id: number; name: string; sku: string };
  user?: { id: number; name: string } | null;
};
export type MovementInput = { product_id: number; type: 'stock_in' | 'stock_out' | 'adjustment'; quantity: number; reason: string; idempotency_key: string };

export const MOVEMENT_LABEL: Record<string, string> = {
  stock_in: 'Stok masuk',
  stock_out: 'Stok keluar',
  adjustment: 'Penyesuaian',
  order_deduction: 'Pesanan (pengurangan)',
  order_cancellation: 'Pembatalan pesanan (stok kembali)',
  pos_refund: 'Refund POS (stok kembali)',
  pos_sale: 'Penjualan POS',
};

export async function loadBalances(token: string, search: string, page: number): Promise<{ rows: StockBalance[]; meta?: ListMeta }> {
  const query = new URLSearchParams({ page: String(page), limit: '25' });
  if (search.trim()) query.set('search', search.trim());
  const result = await adminGet<StockBalance[]>(token, `/admin/inventory?${query}`);
  return { rows: result.data, meta: result.meta };
}

export async function loadMovements(token: string, page: number, productId?: number): Promise<{ rows: StockMovement[]; meta?: ListMeta }> {
  const query = new URLSearchParams({ page: String(page), limit: '25' });
  if (productId) query.set('product_id', String(productId));
  const result = await adminGet<StockMovement[]>(token, `/admin/stock-movements?${query}`);
  return { rows: result.data, meta: result.meta };
}

export const recordMovement = async (token: string, input: MovementInput): Promise<StockMovement> =>
  (await adminWrite<StockMovement>(token, 'POST', '/admin/stock-movements', input)).data;
