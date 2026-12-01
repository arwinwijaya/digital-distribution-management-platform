/**
 * Shared simulation primitives for Dummy Mode (DM-2). Every simulated module reads and writes the SAME in-memory dummy
 * graph held by `useDummyStore`, so a change made in one module (a POS sale, a stock adjustment, a payment decision) is
 * visible in every other module that derives from that state (inventory, audit log, invoices, dashboards).
 *
 * Nothing here persists, touches the network, or imports a live API client. `store.toggle()` / reset drops it all.
 */
import { useDummyStore } from './store';
import type { DummyProduct } from './factory';

export type SimAudit = {
  id: number; action: string; entity_type: string; entity_id: string | null; result: 'success' | 'denied' | 'failure';
  summary: Record<string, string | number | boolean | null> | null; created_at: string; user: { id: number; name: string; role: string } | null;
};
export type SimMovement = {
  id: number; product_id: number; type: string; quantity_change: number; balance_after: number; reference_type: string | null;
  reference_id: number | null; reason: string | null; created_at: string; user: { id: number; name: string } | null;
};

/** Mutable slices added to the dummy graph by the simulation layer (everything else is the factory's data). */
export type SimGraph = {
  products?: DummyProduct[];
  sim_audit?: SimAudit[];
  sim_movements?: SimMovement[];
  sim_seq?: number;
  [key: string]: unknown;
};

type AggregateRebuilder = (graph: SimGraph) => SimGraph;
let rebuildAggregates: AggregateRebuilder | null = null;

/** Registered once at bootstrap (install.ts) so this module never imports the factories. */
export function setAggregateRebuilder(fn: AggregateRebuilder): void {
  rebuildAggregates = fn;
}

/** Recompute dashboard/analytics aggregates from the current simulated rows. Cheap enough for a user-triggered mutation. */
export function simRefreshAggregates(): void {
  if (rebuildAggregates) setSimGraph(rebuildAggregates(getSimGraph()));
}

/** Deterministic EAN-13-shaped barcode for a dummy product (the catalogue has none). */
export const dummyBarcode = (id: number): string => `899${String(id).padStart(9, '0')}0`;

export const getSimGraph = (): SimGraph => (useDummyStore.getState().dummyEntities ?? {}) as SimGraph;
export const setSimGraph = (graph: SimGraph): void => useDummyStore.setState({ dummyEntities: graph as Record<string, unknown> });
export const patchSimGraph = (patch: Partial<SimGraph>): void => setSimGraph({ ...getSimGraph(), ...patch });

/** Fictional, clearly-labelled simulated identities per role (never real users). Ids are negative like all dummy ids. */
export const SIM_USERS: Record<string, { id: number; name: string }> = {
  platform_owner: { id: -1, name: 'Owner (simulasi)' },
  admin: { id: -2, name: 'Admin (simulasi)' },
  finance: { id: -3, name: 'Finance (simulasi)' },
  sales: { id: -4, name: 'Sales (simulasi)' },
  outlet: { id: -5, name: 'Outlet (simulasi)' },
  supplier: { id: -6, name: 'Supplier (simulasi)' },
  driver: { id: -7, name: 'Driver (simulasi)' },
};

export function simActor(): { id: number; name: string; role: string } {
  const role = useDummyStore.getState().role ?? 'admin';
  const user = SIM_USERS[role] ?? SIM_USERS.admin;
  return { ...user, role };
}

/** Monotonic id for simulation-only rows (audit, movements). Independent of the graph's order/payment ids. */
function nextSeq(): number {
  const graph = getSimGraph();
  const next = (graph.sim_seq ?? 0) + 1;
  patchSimGraph({ sim_seq: next });
  return next;
}

export function simAudit(action: string, entityType: string, entityId: string | number | null, summary: SimAudit['summary'] = null, result: SimAudit['result'] = 'success'): void {
  const graph = getSimGraph();
  const event: SimAudit = {
    id: nextSeq(), action, entity_type: entityType, entity_id: entityId === null ? null : String(entityId), result, summary,
    created_at: new Date().toISOString(), user: simActor(),
  };
  patchSimGraph({ sim_audit: [event, ...(graph.sim_audit ?? [])] });
}

/** Write a product's stock (the one place simulated stock changes) and record the ledger movement. */
export function simStockMove(productId: number, change: number, type: string, reference: { type: string | null; id: number | null }, reason: string | null): number {
  const graph = getSimGraph();
  const products = graph.products ?? [];
  const index = productId - 1;
  const product = products[index];
  if (!product) throw new Error(`Produk simulasi ${productId} tidak ada.`);
  const balance = (product.stock_quantity ?? 100) + change;
  const movement: SimMovement = {
    id: nextSeq(), product_id: productId, type, quantity_change: change, balance_after: balance, reference_type: reference.type,
    reference_id: reference.id, reason, created_at: new Date().toISOString(), user: simActor(),
  };
  setSimGraph({
    ...graph,
    products: products.map((entry, i) => (i === index ? { ...entry, stock_quantity: balance } : entry)),
    sim_movements: [movement, ...(graph.sim_movements ?? [])],
  });
  return balance;
}

export function paginate<T>(rows: T[], page: number, limit: number): { data: T[]; meta: { page: number; limit: number; total: number; has_more: boolean } } {
  const start = (page - 1) * limit;
  return { data: rows.slice(start, start + limit), meta: { page, limit, total: rows.length, has_more: start + limit < rows.length } };
}

export const currentStock = (productId: number): number => {
  const product = (getSimGraph().products ?? [])[productId - 1];
  return product?.stock_quantity ?? 100;
};
