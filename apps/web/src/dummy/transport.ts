/**
 * Dummy Mode transport adapter (DM-2). In Dummy Mode `adminGet`/`adminWrite` never reach the network: they are answered
 * here from the shared simulation graph, or refused with a clear notice when a module has no simulation. This is the
 * single place that decides which live endpoints have a simulated counterpart.
 *
 * Simulated here: inventory + stock movements, audit log, sales channels, application settings (incl. the POS delivery
 * fee) and payment methods. POS and the B2B payment lifecycle have their own simulators (pos.ts, finance.ts).
 */
import { ApiError } from '@/lib/api-error';
import { DUMMY_WRITE_BLOCKED_MESSAGE } from './guards';
import { dummyBarcode, getSimGraph, paginate, patchSimGraph, simAudit, simStockMove, type SimAudit, type SimMovement } from './sim-store';

export type Envelope<T> = { data: T; meta?: { page: number; limit: number; total: number; has_more: boolean }; message?: string };

export const DUMMY_READ_BLOCKED_MESSAGE = 'Mode Dummy aktif: modul ini belum memiliki simulasi, sehingga tidak ada data yang dimuat dan tidak ada permintaan ke server. Matikan Dummy Mode untuk melihat data nyata.';

// ─── Simulated master data (settings, channels, payment methods) ────────────────────────────────────────────────

export type SimSettings = Record<string, string>;
export type SimChannel = { id: number; code: string; name: string; type: string; description: string | null; address: string | null; contact: string | null; is_active: boolean };
export type SimMethod = { id: number; code: string; name: string; type: 'cash' | 'transfer' | 'other'; is_active: boolean };

const DEFAULT_SETTINGS: SimSettings = {
  company_name: 'Toko Simulasi (Dummy)', company_address: 'Alamat contoh', company_phone: '-', receipt_footer: 'SIMULASI — bukan transaksi nyata', receipt_default_paper: '80',
  pos_delivery_fee_mode: 'fixed', pos_delivery_fee_amount: '15000.00',
};
const DEFAULT_CHANNELS: SimChannel[] = [
  { id: -1, code: 'POS-DUMMY', name: 'POS Pusat (simulasi)', type: 'pos_pusat', description: null, address: null, contact: null, is_active: true },
  { id: -2, code: 'B2B-OUTLET', name: 'B2B Outlet (simulasi)', type: 'direct_sales', description: null, address: null, contact: null, is_active: true },
  { id: -3, code: 'B2B-SALES', name: 'B2B Sales (simulasi)', type: 'direct_sales', description: null, address: null, contact: null, is_active: true },
];
const DEFAULT_METHODS: SimMethod[] = [
  { id: -1, code: 'cash', name: 'Tunai', type: 'cash', is_active: true },
  { id: -2, code: 'bank_transfer', name: 'Transfer bank', type: 'transfer', is_active: true },
];

type Slices = { sim_settings?: SimSettings; sim_channels?: SimChannel[]; sim_methods?: SimMethod[] };
const slices = (): Slices => getSimGraph() as Slices;

export const simSettings = (): SimSettings => ({ ...DEFAULT_SETTINGS, ...(slices().sim_settings ?? {}) });
export const simChannels = (): SimChannel[] => slices().sim_channels ?? DEFAULT_CHANNELS;
export const simMethods = (): SimMethod[] => slices().sim_methods ?? DEFAULT_METHODS;

/** Delivery fee rules shared with the POS simulator: `unconfigured` is never treated as free. */
export function simDeliveryFee(): { mode: 'unconfigured' | 'free' | 'fixed'; cents: number } {
  const settings = simSettings();
  const mode = settings.pos_delivery_fee_mode;
  if (mode === 'free') return { mode, cents: 0 };
  if (mode === 'fixed') return { mode, cents: Math.round(Number(settings.pos_delivery_fee_amount) * 100) };
  return { mode: 'unconfigured', cents: 0 };
}

const put = (patch: Slices) => patchSimGraph(patch as never);
const page = (query: URLSearchParams) => ({ page: Math.max(1, Number(query.get('page') ?? 1)), limit: Math.min(100, Math.max(1, Number(query.get('limit') ?? 25))) });

// ─── Handlers ───────────────────────────────────────────────────────────────────────────────────────────────────

function inventory(query: URLSearchParams): Envelope<unknown[]> {
  const search = (query.get('search') ?? '').trim().toLowerCase();
  const rows = (getSimGraph().products ?? [])
    .map((product, index) => ({ id: index + 1, name: product.name, sku: product.sku, barcode: dummyBarcode(index + 1), stock_quantity: product.stock_quantity ?? 100, is_active: product.is_active !== false }))
    .filter((row) => !search || row.name.toLowerCase().includes(search) || row.sku.toLowerCase().includes(search) || row.barcode.includes(search));
  const { page: p, limit } = page(query);
  return paginate(rows, p, limit);
}

function movements(query: URLSearchParams): Envelope<unknown[]> {
  const product = query.get('product_id') ? Number(query.get('product_id')) : null;
  const products = getSimGraph().products ?? [];
  const rows = (getSimGraph().sim_movements ?? []).filter((m: SimMovement) => !product || m.product_id === product).map((m) => ({
    ...m, product: { id: m.product_id, name: products[m.product_id - 1]?.name ?? '-', sku: products[m.product_id - 1]?.sku ?? '-' },
  }));
  const { page: p, limit } = page(query);
  return paginate(rows, p, limit);
}

function recordMovement(input: { product_id: number; type: 'stock_in' | 'stock_out' | 'adjustment'; quantity: number; reason: string; idempotency_key: string }): Envelope<unknown> {
  const products = getSimGraph().products ?? [];
  const product = products[input.product_id - 1];
  if (!product) throw new ApiError(422, 'Produk tidak ditemukan.');
  if (!input.reason || input.reason.trim().length < 3) throw new ApiError(422, 'Alasan wajib diisi.');
  if (input.type !== 'adjustment' && input.quantity < 1) throw new ApiError(422, 'Jumlah harus lebih dari 0.');
  if (input.type === 'adjustment' && input.quantity === 0) throw new ApiError(422, 'Penyesuaian tidak boleh nol.');
  const change = input.type === 'stock_out' ? -Math.abs(input.quantity) : input.type === 'stock_in' ? Math.abs(input.quantity) : input.quantity;
  if ((product.stock_quantity ?? 100) + change < 0) throw new ApiError(422, 'Stok tidak boleh menjadi negatif.');
  simStockMove(input.product_id, change, input.type, { type: null, id: null }, input.reason.trim());
  const movement = (getSimGraph().sim_movements ?? [])[0];
  simAudit('stock.movement', 'product', input.product_id, { type: input.type, change, balance_after: movement.balance_after });

  return { data: movement };
}

function auditLogs(query: URLSearchParams): Envelope<SimAudit[]> {
  const action = (query.get('action') ?? '').trim();
  const entity = (query.get('entity_type') ?? '').trim();
  const rows = (getSimGraph().sim_audit ?? []).filter((event) => (!action || event.action.includes(action)) && (!entity || event.entity_type === entity));
  const { page: p, limit } = page(query);
  return paginate(rows, p, limit);
}

function channelWrite(method: string, id: number | null, input: Partial<SimChannel>): Envelope<SimChannel | null> {
  const channels = simChannels();
  if (method === 'POST') {
    const code = (input.code ?? '').trim().toUpperCase();
    if (!code || !input.name?.trim()) throw new ApiError(422, 'Kode dan nama channel wajib diisi.');
    if (channels.some((c) => c.code === code)) throw new ApiError(422, 'Kode channel sudah dipakai.');
    const channel: SimChannel = { id: Math.min(0, ...channels.map((c) => c.id)) - 1, code, name: input.name.trim(), type: input.type ?? 'other', description: input.description ?? null, address: input.address ?? null, contact: input.contact ?? null, is_active: input.is_active ?? true };
    put({ sim_channels: [...channels, channel] });
    simAudit('sales_channel.created', 'sales_channel', channel.id, { code });
    return { data: channel };
  }
  const existing = channels.find((c) => c.id === id);
  if (!existing) throw new ApiError(404, 'Channel tidak ditemukan.');
  if (method === 'PATCH') {
    const next = { ...existing, ...input, id: existing.id, code: existing.code };
    put({ sim_channels: channels.map((c) => (c.id === existing.id ? next : c)) });
    simAudit('sales_channel.updated', 'sales_channel', existing.id, { code: existing.code });
    return { data: next };
  }
  // DELETE: a channel already used by a simulated sale is deactivated instead (history keeps its attribution).
  const used = ((getSimGraph().pos_sim as { sales?: { receipt: { sales_channel: { id: number } | null } }[] } | undefined)?.sales ?? []).some((sale) => sale.receipt.sales_channel?.id === existing.id);
  if (used) {
    put({ sim_channels: channels.map((c) => (c.id === existing.id ? { ...c, is_active: false } : c)) });
    simAudit('sales_channel.deactivated', 'sales_channel', existing.id, { code: existing.code });
    return { data: null, message: 'Channel dipakai transaksi sehingga dinonaktifkan, tidak dihapus.' };
  }
  put({ sim_channels: channels.filter((c) => c.id !== existing.id) });
  simAudit('sales_channel.deleted', 'sales_channel', existing.id, { code: existing.code });
  return { data: null, message: 'Channel dihapus.' };
}

function settingsWrite(input: Record<string, string>): Envelope<SimSettings> {
  const mode = input.pos_delivery_fee_mode;
  if (mode !== undefined && !['free', 'fixed'].includes(mode)) throw new ApiError(422, 'Model biaya pengiriman tidak valid.');
  if (input.pos_delivery_fee_amount !== undefined || mode === 'fixed') {
    const amount = Number(input.pos_delivery_fee_amount);
    if (!Number.isFinite(amount) || amount < 0) throw new ApiError(422, 'Biaya pengiriman tidak boleh negatif.');
    if (mode === 'fixed' && !(amount > 0)) throw new ApiError(422, 'Biaya tetap harus lebih dari 0.');
  }
  if (input.company_name !== undefined && !input.company_name.trim()) throw new ApiError(422, 'Nama perusahaan wajib diisi.');
  put({ sim_settings: { ...(slices().sim_settings ?? {}), ...input } });
  simAudit('settings.updated', 'settings', null, input);
  return { data: simSettings() };
}

function methodWrite(method: string, id: number | null, input: Partial<SimMethod>): Envelope<SimMethod> {
  const methods = simMethods();
  if (method === 'POST') {
    const code = (input.code ?? '').trim().toLowerCase();
    if (!code || !input.name?.trim()) throw new ApiError(422, 'Kode dan nama wajib diisi.');
    if (methods.some((m) => m.code === code)) throw new ApiError(422, 'Kode metode sudah dipakai.');
    const created: SimMethod = { id: Math.min(0, ...methods.map((m) => m.id)) - 1, code, name: input.name.trim(), type: input.type ?? 'other', is_active: true };
    put({ sim_methods: [...methods, created] });
    simAudit('payment_method.created', 'payment_method', created.id, { code });
    return { data: created };
  }
  const existing = methods.find((m) => m.id === id);
  if (!existing) throw new ApiError(404, 'Metode tidak ditemukan.');
  const next = { ...existing, ...input, id: existing.id, code: existing.code };
  put({ sim_methods: methods.map((m) => (m.id === existing.id ? next : m)) });
  simAudit('payment_method.updated', 'payment_method', existing.id, { code: existing.code });
  return { data: next };
}

// ─── Router ─────────────────────────────────────────────────────────────────────────────────────────────────────

/**
 * Answer a live-API call from the simulation. Unsupported reads and writes are refused here (never sent): reads throw the
 * module notice, writes throw the long-standing write-blocked message.
 */
export function dummyTransport(method: 'GET' | 'POST' | 'PATCH' | 'DELETE', fullPath: string, payload?: unknown): Envelope<unknown> {
  const [path, queryString = ''] = fullPath.split('?');
  const query = new URLSearchParams(queryString);
  const body = (payload ?? {}) as Record<string, never>;

  if (method === 'GET') {
    if (path === '/admin/inventory') return inventory(query);
    if (path === '/admin/stock-movements') return movements(query);
    if (path === '/admin/audit-logs') return auditLogs(query);
    if (path === '/admin/sales-channels') return { data: simChannels().filter((c) => query.get('active_only') !== '1' || c.is_active) };
    if (path === '/admin/settings') return { data: simSettings() };
    if (path === '/admin/payment-methods') return { data: simMethods() };
    throw new ApiError(503, DUMMY_READ_BLOCKED_MESSAGE);
  }
  if (method === 'POST' && path === '/admin/stock-movements') return recordMovement(body as never);
  if (path === '/admin/sales-channels' && method === 'POST') return channelWrite('POST', null, body as never);
  const channel = path.match(/^\/admin\/sales-channels\/(-?\d+)$/);
  if (channel) return channelWrite(method, Number(channel[1]), body as never);
  if (path === '/admin/settings' && method === 'PATCH') return settingsWrite(body as never);
  if (path === '/admin/payment-methods' && method === 'POST') return methodWrite('POST', null, body as never);
  const payMethod = path.match(/^\/admin\/payment-methods\/(-?\d+)$/);
  if (payMethod && method === 'PATCH') return methodWrite('PATCH', Number(payMethod[1]), body as never);
  throw new Error(DUMMY_WRITE_BLOCKED_MESSAGE);
}
