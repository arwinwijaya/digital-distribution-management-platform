# Task T16 — Add verified non-cash checkout and reusable-reference protection

**Phase:** 4
**Depends:** T15, T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 16: Add verified non-cash checkout and reusable-reference protection [depends: T15,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Transfer terverifikasi (`pos_spec_27`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given keranjang valid dan user berizin `kasir_verify:edit` / When checkout bank_transfer dengan referensi "TRX-123", nominal terverifikasi sama dengan total server, dan verifikasi dinyatakan / Then satu pembayaran final dibuat dengan metode bank_transfer; referensi eksternal, aktor dan waktu verifikasi tersimpan; tidak mengklaim konfirmasi gateway
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: satu pembayaran final dibuat dengan metode bank_transfer; referensi eksternal, aktor dan waktu verifikasi tersimpan; tidak mengklaim konfirmasi gateway is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_27`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_27` to verify PASS, then refactor while green.

4. Write failing test for: Referensi verifikasi dipakai ulang (`pos_spec_28`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given referensi eksternal (dinormalisasi trim dan case) pernah dipakai untuk metode yang sama, termasuk penjualan yang direfund / When kasir memakai referensi itu untuk penjualan berbeda / Then 409 REFERENCE_REUSED tanpa catatan finansial tambahan; retry idempotent transaksi asli tetap replay
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 409 REFERENCE_REUSED tanpa catatan finansial tambahan; retry idempotent transaksi asli tetap replay is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_28`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_28` to verify PASS, then refactor while green.

7. Write failing test for: Non-tunai tanpa verifikasi (`pos_spec_29`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: When checkout bank_transfer tanpa referensi/verifikasi / Then 422 dan tidak ada Order/Invoice/Payment/stok berubah
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada Order/Invoice/Payment/stok berubah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_29`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_29` to verify PASS, then refactor while green.

10. Write failing test for: Dana diterima tetapi harga/stok berubah (`pos_spec_30`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given dana non-tunai terverifikasi untuk total lama / When harga/stok/total berubah sebelum finalisasi / Then 409 untuk harga/total atau 422 untuk stok, penjualan tidak final dan tidak ada stok/Payment; staf harus rekonsiliasi dana di luar sistem
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 409 untuk harga/total atau 422 untuk stok, penjualan tidak final dan tidak ada stok/Payment; staf harus rekonsiliasi dana di luar sistem is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_30`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_30` to verify PASS, then refactor while green.

13. Write failing test for: Nominal verifikasi tidak sama dengan total server (`pos_spec_31`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given non-tunai dengan nominal terverifikasi berbeda dari total server / When checkout / Then 422 tanpa catatan finansial
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 tanpa catatan finansial is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_31`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_31` to verify PASS, then refactor while green.

16. Write failing test for: Verifikator tanpa izin (`pos_spec_32`).
   Test file: `apps/api/tests/Feature/PosVerifiedPaymentTest.php`
   Level: integration
   Test intent: Given user tanpa `kasir_verify:edit` / When menyatakan terverifikasi / Then 403
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 403 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
17. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_32`
18. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_32` to verify PASS, then refactor while green.

19. Complete task within scope: Extend checkout service with actor self-verification permission, existing allowed payment methods, mandatory reference and exact verified amount, normalized method+reference uniqueness; verify changed price/stock leaves draft/hold and no sale. Commit. Verification = authorized cashier explicitly attests they checked the official channel, with method, reference and exact amount. Persist actor/time/reference; no gateway, no claimed provider proof. Match normalized method+reference even for refunded sales; replay before duplicate check; no ledger change on failure or price/stock conflict. Run the focused and affected legacy suites; commit `feat(pos): implement task 16 add verified noncash checkout and reusablereference protection`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S5; `PaymentService.php`, StorePaymentRequest, Payment model, RBAC middleware patterns, POS checkout task.

## WHY THIS APPROACH
Complexity: deep. Justification: verified money and reference uniqueness are financially sensitive.

## SANDWICH CONTEXT
[CRITICAL: no non-cash payment is finalized without same-actor verification of exact server total.]
You are adding verified non-cash payments.
Files in scope: `apps/api/database/migrations/2026_11_29_000007_add_pos_payment_verification.php`, `apps/api/app/Services/PosCheckoutService.php`, `apps/api/app/Models/PosSale.php`, `apps/api/app/Http/Requests/StorePosCheckoutRequest.php`, `apps/api/app/Http/Controllers/PosCheckoutController.php`, `apps/api/tests/Feature/PosVerifiedPaymentTest.php`.
Available after: T15,T2.
Architecture rule: no gateway claims; verified metadata only.
[RESTATE: no non-cash payment is finalized without same-actor verification of exact server total.]

## DELIVERABLE
Given verified noncash, When checkout succeeds, Then one payment records reference/actor/time; invalid verification causes no writes.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: permission precedes validation, normalized uniqueness across refunded refs, idempotent replay priority.
Must-not-have: fake gateway confirmation or supervisor override.
Open question risks: no new payment method outside currently allowed existing set without approval.
Rollback note: disable POS writes; never release used references.

## STOP CONDITIONS
Done when positive and negative verification/reference tests pass.
