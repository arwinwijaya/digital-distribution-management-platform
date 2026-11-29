# Task T20 — Add client POS API contract and isolated in-memory dummy/live store

**Phase:** 5
**Depends:** T18, T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 20: Add client POS API contract and isolated in-memory dummy/live store [depends: T18,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Checkout di dummy mode (`pos_spec_57`).
   Test file: `apps/web/src/app/kasir/posStore.test.ts`
   Level: unit
   Test intent: Given dummy aktif / When checkout / Then data berubah hanya di store memori, tanpa request ke API POS, dan hilang saat toggle/refresh
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: data berubah hanya di store memori, tanpa request ke API POS, dan hilang saat toggle/refresh is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_57`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_57` to verify PASS, then refactor while green.

4. Write failing test for: Live setelah dummy (`pos_spec_58`).
   Test file: `apps/web/src/app/kasir/posStore.test.ts`
   Level: unit
   Test intent: When dummy dimatikan / Then riwayat/keranjang live hanya dari API; tidak ada baris dummy
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: riwayat/keranjang live hanya dari API; tidak ada baris dummy is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_58`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_58` to verify PASS, then refactor while green.

7. Write failing test for: Keranjang saat toggle (`pos_spec_59`).
   Test file: `apps/web/src/app/kasir/posStore.test.ts`
   Level: unit
   Test intent: Given keranjang aktif di dummy / When mode dialihkan / Then keranjang dikosongkan setelah konfirmasi; logout atau ganti akun tidak memulihkan keranjang akun sebelumnya; respons lookup yang terlambat dari mode lama diabaikan
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: keranjang dikosongkan setelah konfirmasi; logout atau ganti akun tidak memulihkan keranjang akun sebelumnya; respons lookup yang terlambat dari mode lama diabaikan is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_59`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/posStore.test.ts --runInBand -t pos_spec_59` to verify PASS, then refactor while green.

10. Complete task within scope: Define typed `/kasir/*` API client and session/mode/account-scoped store, stale-request cancellation/generation guards, no dummy writes; verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 20 add client pos api contract and isolated inmemory dummylive store`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S11; `apps/web/src/dummy/{useDummyStore,mutations,rbac}.ts`; `apps/web/src/lib/api.ts`; existing dummy-mode and invoice tests.

## WHY THIS APPROACH
Complexity: standard. Justification: frontend mode/auth lifecycle state must be independent of live backend mutations.

## SANDWICH CONTEXT
[CRITICAL: dummy mode never sends POS writes and never leaks data into live mode.]
You are building POS FE state/API contract.
Files in scope: `apps/web/src/app/kasir/api.ts`, `apps/web/src/app/kasir/posStore.ts`, `apps/web/src/app/kasir/posStore.test.ts`.
Available after: T18,T2 (contract anchored in backend task).
Architecture rule: clear/cart-scope on mode/user transition and ignore stale async responses.
[RESTATE: dummy mode never sends POS writes and never leaks data into live mode.]

## DELIVERABLE
Given mode/account transitions, When state/actions execute, Then no cross-mode or cross-account cart/data leak occurs.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: zero API write mock calls in dummy; verify live-only records and stale-response guard.
Must-not-have: new offline queue or API writes from dummy.
Open question risks: none.
Rollback note: disable POS nav and server writes.

## STOP CONDITIONS
Done when state/API unit tests pass.
