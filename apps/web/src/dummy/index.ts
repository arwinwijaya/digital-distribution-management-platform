/**
 * Barrel exports for the dummy-mode foundation (pure functions + constants).
 *
 * Re-exports all sub-modules and provides the canonical `buildFullDummy`
 * composition — the sole entry point the store's `setDummyGenerator` calls.
 */

import { createSeededRng } from './rng';
import { dummyWindow } from './dates';
import type { DateWindow } from './dates';
import { DUMMY_SEED } from './seed';
import { buildMasterData } from './factory';
import { buildTransactions } from './factory-transactions';
import { buildAggregates } from './aggregates';
import type { Aggregates } from './aggregates';
import { buildPhase9Dummy } from './phase9';
import type { Phase9DummyEntities } from './phase9';
import type { MasterData } from './factory';
import type { Transactions } from './factory-transactions';
// ── Sub-module re-exports ────────────────────────────────────────────────────

export { createSeededRng } from './rng';
export type { SeededRng } from './rng';

export { dummyWindow, daysBetween } from './dates';
export type { DateWindow } from './dates';

export {
  DUMMY_SEED,
  JABODETABEK_TERRITORIES,
  OUTLET_NAMES,
  PRODUCT_SKUS,
  SUPPLIER_NAMES,
} from './seed';
export type { Territory, TerritoryAnchor, TerritoryBbox } from './seed';

export { buildMasterData } from './factory';
export type {
  MasterData,
  DummyOutlet,
  DummyProduct,
  DummySupplier,
  DummyTerritory,
} from './factory';

// ── RBAC dummy matrix (pure, zero-network) ───────────────────────────────────

export {
  DUMMY_RBAC_MATRIX,
  MENU_KEYS,
  ROLES,
  getDummyMatrix,
} from './rbac';
export type { RbacLevel, RbacRole, MenuKey } from './rbac';

export { buildTransactions } from './factory-transactions';
export type {
  Transactions,
  DummyOrder,
  DummyOrderItem,
  DummyPayment,
  DummyInvoice,
  DummyDelivery,
} from './factory-transactions';

export { buildAggregates, buildDashboardOutlet } from './aggregates';
export type { Aggregates, OutletDashboardData } from './aggregates';

export { buildPhase9Dummy } from './phase9';
export type { Phase9DummyEntities } from './phase9';

// ── Composition types ────────────────────────────────────────────────────────

/**
 * The full dummy graph: master data + transactions + aggregates flattened.
 *
 * `suppliers` appears in both MasterData (DummySupplier[]) and Aggregates
 * (SupplierPerformanceData); the aggregate value wins in the flattened object,
 * so the master array form is omitted from the intersection.
 */
export type FullDummy = Omit<MasterData, 'suppliers'> &
  Transactions &
  Aggregates &
  Phase9DummyEntities;

// ── Composition ──────────────────────────────────────────────────────────────

/**
 * Build the complete deterministic dummy graph for a given "today".
 *
 * Pure composition: master data → transactions → aggregates.
 * Defaults to `new Date()` when called with no arguments — this is the seam
 * the store's `setDummyGenerator` closure pins.
 *
 * Note: `Aggregates.suppliers` (SupplierPerformanceData) shadows
 * `MasterData.suppliers` (DummySupplier[]) in the spread. This is intentional:
 * downstream data-intelligence guards consume SupplierPerformanceData, and the
 * plain master supplier array is only needed internally by the factories.
 *
 * Returns the strongly-typed union; the store-level assignment is validated
 * by `registerDummyGenerator` in install.ts.
 */
/**
 * Recompute every derived aggregate (dashboard, analytics, invoices summary, ...) from the CURRENT transaction rows of a
 * live dummy graph, so simulated mutations flow into the read-only modules instead of leaving hardcoded totals behind.
 * Master data is regenerated deterministically (same seed/window) and overlaid with the graph's own products/outlets.
 */
export function rebuildAggregates(graph: FullDummy, today?: Date): FullDummy {
  const window: DateWindow = dummyWindow(today ?? new Date());
  const master = buildMasterData(createSeededRng(DUMMY_SEED), window);
  const baseTx = buildTransactions(master, window) as unknown as Record<string, unknown>;
  const live = graph as unknown as Record<string, unknown>;
  const tx = Object.fromEntries(Object.keys(baseTx).map((key) => [key, live[key] ?? baseTx[key]])) as unknown as Transactions;
  const currentMaster = { ...master, products: graph.products ?? master.products, outlets: graph.outlets ?? master.outlets };
  return { ...graph, ...buildAggregates(currentMaster, tx) };
}

export function buildFullDummy(today?: Date): FullDummy {
  const d = today ?? new Date();
  const window: DateWindow = dummyWindow(d);
  const rng = createSeededRng(DUMMY_SEED);
  const master = buildMasterData(rng, window);
  const tx = buildTransactions(master, window);
  const agg = buildAggregates(master, tx);
  const phase9 = buildPhase9Dummy(master, window);
  return { ...master, ...tx, ...agg, ...phase9 };
}
