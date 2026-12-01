# Frontend Dummy Mode (offline dataset)

A deterministic in-memory dataset lets the whole UI run with ZERO network. Only the `isDummy` flag is persisted.

## Pieces
- `src/dummy/store.ts` - Zustand singleton. State: `isDummy`, `dummyEntities`, `role`. Persists ONLY the flag to `localStorage['dummy:isDummy']` ('1'/absent); entities are never serialized. `toggle()` regenerates a fresh dataset when turning ON; `setDummyGenerator` injects the generator (module-level slot, not in state) and eagerly builds entities if the persisted flag is ON but entities are null.
- `src/dummy/install.ts` - `installDummy()` registers `buildFullDummy` as the generator; idempotent. Called from `src/components/DummyBootstrap.tsx` at module evaluation.
- `src/dummy/index.ts` - barrel + `buildFullDummy(today?)` composition: seeded RNG -> `buildMasterData` -> `buildTransactions` -> `buildAggregates`. Type `FullDummy = Omit<MasterData,'suppliers'> & Transactions & Aggregates` (aggregate suppliers shadow master suppliers).
- `src/dummy/guards.ts` - `withDummyRead(isDummy, dummyValue, realFetch)` short-circuits reads; `commitIfCurrent` discards stale in-flight results; `useDummyRefresh(onChange)` fires when the flag flips (React.StrictMode-safe).
- Sub-modules: `rng.ts` (seeded RNG), `seed.ts` (constants incl. `JABODETABEK_TERRITORIES`), `dates.ts`, `factory.ts`, `factory-transactions.ts`, `aggregates.ts`, `mutations.ts`.

## Rules
- DM-2 central model: in Dummy Mode `lib/admin-api.ts` (`adminGet`/`adminWrite`) is answered by `dummy/transport.ts` (inventory, stock movements, audit log, sales channels, settings, payment methods) or refused locally; unsupported reads throw the module notice, unsupported writes throw `DUMMY_WRITE_BLOCKED_MESSAGE`. Raw-`fetch` pages are stopped by `dummy/network-guard.ts` (installed in `DummyBootstrap`; refuses any URL under `API_URL` with a local 503, recorded in `blockedDummyRequests()`).
- Shared simulation state lives in the dummy graph: `sim-store.ts` (stock via `simStockMove`, `simAudit`, `simRefreshAggregates` -> `rebuildAggregates` in `index.ts`, simulated identities `SIM_USERS`), `pos.ts` (POS checkout/receipt/history/refund/delivery; slice `pos_sim`; posts order+payment+invoice into the graph; simulated technical outlet `dummy-pos-sim`), `finance.ts` (B2B payment lifecycle with maker-checker). Ids are negative and come from `nextDummyNumericId`.
- `coverage.ts` classifies every navigation/settings-hub module (simulated/derived/read-only/blocked); `dm2.test.ts` fails when a module is missing. Update it when adding a module.
- Reset Simulation = `useDummyStore.getState().regenerate()`.
- Legacy read paths may still call `withDummyRead`; new code should rely on the transport/simulator and never `fetch` directly.
- When dummy is ON, `/auth/me` role resolution is replaced by `localStorage.ddp_role` (see Sidebar `useSidebarAuth`).
- Toggle lives in `Topbar`; logout resets dummy state (`reset()`).

## Caution
- This couples production code + bundle to test scaffolding; keep generator imports out of modules that don't need them (store imports the generator lazily via the seam).
