# Frontend (`apps/web`)

Next.js 16 App Router SPA, React 18, TypeScript, Tailwind, Zustand. Talks to the API only via browser `fetch` with a Bearer token.

## Entry points
- `src/app/layout.tsx` - root layout; mounts `<DummyBootstrap/>` (registers dummy generator at module eval) + `<AppShell/>`.
- `src/app/page.tsx` - public landing; `AppShell` renders children bare (no chrome) when `pathname === '/'`.
- `src/app/manifest.ts` - PWA manifest.

## Routes (21 `page.tsx`)
Public: `/` (landing), `/outlets` (registration). App: `/dashboard`, `/orders`, `/products`, `/marketplace`, `/payments`, `/invoices`, `/delivery`, `/sales`, `/sales/orders`, `/sales/performance`, `/analytics`, `/data-intelligence`, `/operations`. Admin: `/admin/orders`, `/admin/outlets`, `/admin/products`, `/admin/users`, `/admin/promotions`, `/admin/sales-performance`.

## Layout / navigation
- `src/components/AppShell.tsx` - shell; hides sidebar/topbar on `/`.
- `src/lib/navigation.ts` - SINGLE source of the sidebar (6 groups / 15 items, approved contract in SYSTEM_DESIGN.md §6.1; guarded by navigation.test.ts). `src/components/Sidebar.tsx` only renders it (SVG icons via NavIcon, collapse state from AppShell). Visibility = rbac key != none; `availability:'unavailable'` items (POS, Persediaan, Audit Log) are admin/platform_owner-only and their pages use `FeatureUnavailable`. Old admin tools are reached from `/settings`. `/marketplace` redirects to `/sales-channels` via next.config.js. Role resolved from `/auth/me` (or localStorage when dummy ON).
- `src/components/Topbar.tsx` - logout (clears token + reloads to `/`) and the dummy-mode toggle.

## Data layer
- `src/lib/api.ts`: `API_URL` (`NEXT_PUBLIC_API_URL` default `http://localhost:8000/api`), `apiUrl`, `authHeaders`, `getStoredToken/storeToken/clearStoredToken` (`localStorage.ddp_token`).
- Per-route loaders: `src/app/<route>/api.ts`, `src/lib/operations-api.ts`, `src/lib/data-intelligence-api.ts`.
- All loaders return typed shapes and throw on non-OK; pages hold data in local `useState`.

## Auth in the client
- Token + `ddp_role` in `localStorage`. Login (`LoginForm`) stores token, dispatches `ddp-auth-change` CustomEvent `{token, role}`.
- Components also listen to the `storage` event so multi-tab logout/login stays in sync.
- `LoginForm` accepts `expectedRole` and rejects wrong-role logins client-side.

## UI primitives
- `src/components/ui/*` (Button, Card, Input, Select, Textarea, Modal, Table, TablePagination/Summary/DensityToggle, Badge, StatusBadge, StatCard, EmptyState, Skeleton, PageHeader, ViewModeToggle) re-exported from `src/components/ui/index.ts`.
- Charts: `src/components/Charts.tsx`; maps: `src/components/data-intelligence/GeoMap.tsx` (leaflet).

See `mem:web/dummy_mode` for the offline dataset system.
- Admin modules (POS `/pos`, `/inventory`, `/audit-logs`, SalesChannelManager) share `src/lib/admin-api.ts` (`adminGet`/`adminWrite` + `newIdempotencyKey`, never call `crypto.randomUUID` directly) and `useAdminAccess` + `accessNotice` (dummy mode = no network, writes blocked via `assertRealWriteAllowed`). They reuse RBAC keys `kasir`, `admin_products`, `rbac_matrix`, and `kasir_settings` for Pengaturan panels (`SettingsPanels`) — no new menu keys.
- Payments page (`/payments`): lifecycle status column + verify/reject/reverse dialogs (`paymentStatusView` in payments/api.ts); actions gated by `payments_verify`/`payments_reverse` edit, maker-checker mirrored from `/auth/me` id (the API is authoritative). POS has a payment-method select; non-cash needs `can_verify_noncash` (kasir_verify) and locks the amount to the total. BarcodeLabel scales to its container on screen and prints at 0.33 mm bars (verified by independent ZXing decode, not a project dependency).
