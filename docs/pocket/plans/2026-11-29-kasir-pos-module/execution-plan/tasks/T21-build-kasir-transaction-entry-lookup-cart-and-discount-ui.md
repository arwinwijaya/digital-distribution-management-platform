# Task T21 — Build Kasir transaction entry, lookup, cart and discount UI

**Phase:** 5
**Depends:** T20, T13, T16, T17, T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 21: Build Kasir transaction entry, lookup, cart and discount UI [depends: T20,T13,T16,T17,T2]

## OBJECTIVE
Steps:
1. Write failing test for: Scan barcode menambah produk (`pos_spec_01`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given produk "Teh Botol" aktif, barcode "0123456789012", stok 10 / When kasir memindai "0123456789012" / Then keranjang berisi "Teh Botol" qty 1 dan nol di depan tidak hilang
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: keranjang berisi "Teh Botol" qty 1 dan nol di depan tidak hilang is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_01`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_01` to verify PASS, then refactor while green.

4. Write failing test for: Scan berulang yang disengaja menaikkan qty (`pos_spec_02`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given keranjang berisi "Teh Botol" qty 1 / When barcode yang sama dipindai lagi / Then qty menjadi 2 (tidak ada baris duplikat)
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: qty menjadi 2 (tidak ada baris duplikat) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_02`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_02` to verify PASS, then refactor while green.

7. Write failing test for: Barcode tidak dikenal (`pos_spec_03`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given tidak ada produk dengan kode "999" / When "999" dipindai / Then tampil "Produk tidak ditemukan" dan keranjang tidak berubah
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: tampil "Produk tidak ditemukan" dan keranjang tidak berubah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_03`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_03` to verify PASS, then refactor while green.

10. Write failing test for: Qty melebihi stok (`pos_spec_05`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given stok "Teh Botol" = 2 dan keranjang qty 2 / When kasir menambah qty menjadi 3 / Then ditolak dengan pesan stok tersisa 2
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: ditolak dengan pesan stok tersisa 2 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_05`
12. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_05` to verify PASS, then refactor while green.

13. Write failing test for: Pasca-checkout (`pos_spec_36`).
   Test file: `apps/web/src/app/kasir/page.test.tsx`
   Level: integration
   Test intent: Given checkout berhasil / Then layar menampilkan nomor invoice, total, metode, tautan ke /invoices/{id}, tombol cetak struk dan unduh PDF
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: layar menampilkan nomor invoice, total, metode, tautan ke /invoices/{id}, tombol cetak struk dan unduh PDF is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_36`
15. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/page.test.tsx --runInBand -t pos_spec_36` to verify PASS, then refactor while green.

16. Complete task within scope: Show invoice number, total, method, canonical invoice link and enabled receipt/PDF actions from T18 data. Implement accessible desktop/tablet entry/cart UI with server errors/review flow, permission-gated transaction discount, walk-in/existing outlet selection, cash and noncash submission; preserve cart on recoverable 409/422. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 21 build kasir transaction entry lookup cart and discount ui`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S2,S4-S6; Sidebar/nav; `apps/web/src/app/{orders,payments}` patterns; POS API/store T20; Next.js 16.3.4 docs URL exact-version returned 200, not runtime proof.

## WHY THIS APPROACH
Complexity: deep. Justification: core cashier workflow and permission/server conflict handling.

## SANDWICH CONTEXT
[CRITICAL: client price is expectation only; final total and permission enforcement are server-authoritative.]
You are implementing Kasir transaction entry.
Files in scope: `apps/web/src/app/kasir/page.tsx`, `apps/web/src/app/kasir/components/Cart.tsx`, `apps/web/src/app/kasir/components/ProductSearch.tsx`, `apps/web/src/app/kasir/components/DiscountControl.tsx`, `apps/web/src/app/kasir/page.test.tsx`.
Available after: T20,T13,T16,T17,T2.
Architecture rule: canonical API/store; no local fabricated confirmation in live mode.
[RESTATE: client price is expectation only; final total and permission enforcement are server-authoritative.]

## DELIVERABLE
Given cashier, When cart/checkout interaction occurs, Then UI accurately expresses server cart state, tender and permissions.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: integer-friendly currency display, accessible controls, loading/error/review states, no manual price.
Must-not-have: tax, item discounts, direct payment confirmation.
Open question risks: exact device layout remains responsive desktop/tablet design choice.
Rollback note: hide nav and reject writes.

## STOP CONDITIONS
Done when component tests cover search/cart/discount/checkout affordances and no UI regression.
