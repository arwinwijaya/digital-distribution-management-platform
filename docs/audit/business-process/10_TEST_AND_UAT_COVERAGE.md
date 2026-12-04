# 10 — Test and UAT Coverage

Status: **In Progress**. This inventory reflects source files inspected, not test execution. The presence of an assertion in a test file is **E3 mapping only**; this audit ran no tests. Historical test counts in prior Pocket closeouts are historical implementation evidence, not fresh results.

## POS backend tests inspected this session

| Test File | Requirement / Scope Covered by Assertions Read | Audit Evidence | Executed? |
|---|---|---|---|
| `apps/api/tests/Feature/PosCheckoutTest.php` | Cash checkout transaction creates canonical Order/Invoice/Payment and stock movement; client pricing ignored; same-key retry replays/no duplicates; changed payload with same key rejected; stock/tender/inactive/missing seller validation; buyer outlet vs technical seller separation; write kill switch; role denial; dashboard count behavior. | E3 | No |
| `apps/api/tests/Feature/PosNonCashCheckoutTest.php` | Atomic non-cash finalization; no pending record or stock movement for missing/incorrect reference or inexact amount; server price change requires fresh exact amount; dedicated `kasir_verify`; denied actor audited; uniqueness of `(payment_method, reference)` enforced by direct DB insert; idempotency/replay; failure audit; inactive methods; options capability. | E3 | No |
| `apps/api/tests/Feature/PosRefundTest.php` | Full refund amount only; only returned saleable stock restored; original order/invoice/payment immutable; reason/reference mandatory; permission and role denial; one refund per order; replay/idempotency conflict; B2B order rejected; non-cash reference remains occupied after refund; shared POS write kill switch; DB one-refund-per-order constraint. | E3 | No |
| `apps/api/tests/Feature/PosB2bIsolationTest.php` | POS blocked from B2B approve/cancel/payment/delivery/WhatsApp/invoice/backfill/recommendation mutations with no ledger changes; B2B happy paths preserved; POS order detail requires `kasir:read`; generic order/payment lists filter POS before pagination/counts. | E3 | No |
| `apps/api/tests/Feature/PosBarcodeLookupTest.php` | Unpurchasable products rejected; barcode persistence preserves leading zeroes, clears/omits correctly; case-sensitive unique constraint; name search cap/truncation; exact barcode beats SKU; ambiguities return choices; wildcard input is literal; barcode excluded from general catalogs; RBAC roles enforced. | E3 | No |
| `apps/api/tests/Feature/PosTechnicalOutletBoundaryTest.php` | Technical seller outlet is hidden from payment-term reads and writes; sales visits/orders cannot target technical outlet; ordinary outlets and legacy validation continue working. | E3 | No |
| `apps/api/tests/Feature/PosDeliveryTest.php` | POS-2 pickup/delivery fulfilment: fee modes (fixed/free/unconfigured), fee frozen at checkout, non-cash full-total verification, admin-only dispatch, driver-scoped visibility, reassignment with reason+audit, failed delivery requires reason and never auto-restocks, return recording validated and stock-neutral, refund restock capped at confirmed-saleable, delivery-in-progress blocks refund, refunded order cannot be dispatched, dispatcher queue filtering, B2B deliveries unaffected. | E3 | No |
| `apps/api/tests/Feature/PosTechnicalOutletTest.php` | Technical seller excluded from outlet list/orders/summary/credit-limit, territory assignment, AI recommendations, recommendation actions, measurement events; provisioning idempotent and inert; deletion blocked at both Eloquent and DB layers with ledger unchanged; ordinary-outlet cascade delete unaffected. | E3 | No |
| `apps/api/tests/Feature/PosTechnicalOutletMessagingTest.php` | Technical seller excluded from WhatsApp inbound webhook resolution, catalog send, confirmed-order notification, failed-message retry, promotional broadcast, and invoice-due reminders; ordinary-outlet counterpart confirmed still working in each test. | E3 | No |
| `apps/api/tests/Feature/RbacPosCatalogTest.php` | Exact POS menu-key catalog (`kasir`, `kasir_discount`, `kasir_verify`, `kasir_refund`, `kasir_settings`) and default role levels; migration is additive, idempotent, and preserves operator customization of POS cells across reseeding. | E3 | No |
| `apps/web/src/dummy/pos.ts` (frontend Dummy Mode simulator, full file) | In-memory-only POS simulation mirroring D6 (cash/non-cash verification), idempotent replay with content-hash drift detection, server-set delivery fee, refund restock capped by simulated failed-delivery return; independently reproduces the D3 walk-in name/phone gap. | E2 (direct source read of implementation, not a test) | No |
| `apps/api/tests/Feature/FinancialReportingDatesTest.php` | Refund removes original-period sale/payment and does not post a negative in the refund period; same-day/cross-year/midnight boundaries; reconciliation. Read earlier in this session, not re-opened this continuation. | E3, carried forward | No |
| `apps/api/tests/Feature/Concurrency/PosRefundConcurrencyTest.php` | Real-PostgreSQL race: two simultaneous different refunds on the same order resolve to exactly one 201/one 409, exactly one `PosRefund`, one stock-restock movement, one audit-log row, and stock lands at the single-restock value (never double-counted); a same-idempotency-key concurrent retry resolves to one 200 replay + one 201 original with still only one refund/restock. Test explicitly `markTestSkipped` if the PostgreSQL race database is unreachable — a skip is not a pass. | E3 (assertions inspected; not executed) | No |
| `apps/api/tests/Feature/Concurrency/PosDeliveryConcurrencyTest.php` | Real-PostgreSQL race: a refund attempt and a delivery-start ("in_progress") attempt on the same order are mutually exclusive — exactly one succeeds, confirmed consistent across refund count, delivery status, and stock quantity, with the Order remaining `Paid` either way; two simultaneous "mark delivered" requests resolve to one 200/one 422, the delivery settles into exactly one final state, and stock is confirmed never touched by delivery completion itself. Same skip-if-unreachable guard. | E3 (assertions inspected; not executed) | No |
| `apps/api/tests/Feature/PosFoundationTest.php` | Additive migration defaults and write-gate default. | E3 read earlier in this overall session; not re-opened this continuation | No |

## POS test files discovered but not inspected this continuation

## Frontend POS test files discovered but not inspected

- `apps/web/src/app/pos/page.test.tsx`
- `apps/web/src/app/pos/noncash.test.tsx`
- `apps/web/src/app/pos/refund.test.tsx`
- `apps/web/src/app/pos/delivery.test.tsx`

These filenames are not evidence of actual scenario coverage until their contents are inspected. None were executed. The Dummy Mode *implementation* (`pos.ts`) has now been read directly (table above), but these are separate frontend *test* files exercising `page.tsx`/live-vs-dummy branching, not the simulator itself, and remain unread.

## Executed evidence added 2026-12-03, synced 2026-12-04

Details and commands: `docs/testing/TEST_EXECUTION_REPORT.md`. The "Executed? No" columns above describe the original audit read and are kept for history; the statements below supersede them where stated.

| Area | Test / run | Result | Level |
|---|---|---|---|
| Backend POS/reporting/RBAC/proxy (SQLite) | Run B0 (13 classes) / B1 (+ `PosWalkInBuyerTest`) | 128 passed / 143 passed, 0 failed, 0 skipped | E4 |
| Backend on PostgreSQL | POS/reporting/RBAC classes | 136 tests, 979 assertions, 0 skipped | E4 |
| PG concurrency | `Concurrency` suite (incl. `PosRefundConcurrencyTest`, `PosDeliveryConcurrencyTest`) | 24/24, 130 assertions, 0 skipped | E4 |
| PG concurrency (new) | `PosCheckoutConcurrencyTest` | 6/6 after fixing a real defect | E4 |
| Frontend POS Jest (RV-13..16) | `page`, `noncash`, `refund`, `delivery` | PASS | E4 |
| Frontend D3 | `walkin.test.tsx` 4, `dummy/pos-walkin.test.ts` 5 | PASS | E4 |
| Frontend C.1 | `me.test.ts` 10, `role-sync.test.ts` 13, `AccessNotice.test.ts` 10, `inventory/page.test.tsx` Reset regressions 2 | PASS; full web suite 125 suites / 996 tests | E4 |
| Backend C.1 | `ApiRateLimitConfigTest` | 2/2 | E4 |
| Harness | `node --test scripts/e2e-lifecycle.test.js` | 11/11 (SIGTERM/repeat-cleanup live path not executed) | E4 |
| Browser E2E | Run `c58b2529`: a 2/2, b 1/1, d 4/4, j 5/5, k 23/23, i 6/7, g 0/1; `5b7fa65d`: i 7/7 | 41/43 full run; gate G4 **PENDING** | E5 (partial) |

Still without evidence: other modules' backend suites (full `php artisan test` not run), `products/page.test.tsx` is FLAKY under load, security scans, backup/restore, production-size performance, hardware scanner/printer, and every E6 business acceptance.

## Business-user acceptance and UAT

- `docs/pocket/spec/2026-11-29-kasir-pos-module/lifecycle.json` records `approval: APPROVED`, `status: IN_PROGRESS`, and `proof_ref: null`; design approval exists, but there is no linked acceptance proof in this lifecycle record.
- Earlier in this same overall audit, `docs/UAT.md` was read and all result cells were noted as "Not Executed". The file was not re-opened in this continuation; this remains a carried-forward observation, not a re-confirmed current statement.
- The POS plan's T28 (`Verify acceptance and report operator readiness`) is still `WAITING` in `log.json` (re-read this session). This is project-tracking evidence only; it is not itself proof that no acceptance occurred elsewhere.
- No business-user sign-off, signed UAT record, actual pilot execution report, or operational rollout evidence was located in the files read this session. Classification: **Not Verified / E0 for acceptance**, not "acceptance did not happen."
- The pre-pilot plan explicitly closes at `READY_FOR_PILOT` and defers the actual pilot to a follow-on plan that has not yet been located or read (see F-002).

## Coverage gaps requiring further audit
- `PosRefundService` code enforces a completed-payment prerequisite, but the inspected `PosRefundTest` did not include a negative refund-with-no-payment scenario — a specific test-coverage gap, not evidence the guard is absent.
- D3 optional walk-in identity (name/phone) has no test found in the files inspected; the request/service/UI paths also lack such fields (G-POS-02), and the gap is independently reproduced in the Dummy Mode simulator (`pos.ts`), corroborating it from a second implementation.
- `PosRefundConcurrencyTest.php` and `PosDeliveryConcurrencyTest.php` are now read and mapped to specific assertions (table above) — the remaining gap is that neither has been executed, so the PostgreSQL-locking behavior they assert is unconfirmed at runtime (T26 still `WAITING` in Pocket log). Both tests self-skip if no PostgreSQL race database is reachable, meaning a clean CI run could in principle be silently skipping rather than passing — this has not been checked.
- `kasir_discount` menu key is confirmed to exist with defined default role levels (`RbacPosCatalogTest.php`), but no test or source file found this session (via full-repo grep) exercises an actual enforcement point for it — coverage for whatever feature it is meant to gate is unconfirmed either way. `kasir_settings`'s enforcement point (`/api/admin/settings`, `/api/admin/payment-methods`) is now located in route source (`routes/api.php:94-99`), but no dedicated settings-access-control test file was read this session to confirm role-denial behavior at that endpoint specifically.
- No manual barcode scanner / printer hardware acceptance was possible; `Hardware Acceptance Test — Hardware Not Available` remains pending.
