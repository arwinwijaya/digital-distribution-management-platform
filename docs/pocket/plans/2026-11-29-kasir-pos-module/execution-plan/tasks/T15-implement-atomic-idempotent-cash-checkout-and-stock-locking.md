# Task T15 — Implement atomic idempotent cash checkout and stock locking

**Phase:** 4
**Depends:** T14, T11, T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 15: Implement atomic idempotent cash checkout and stock locking [depends: T14,T11,T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Harga klien tidak menentukan harga jual (`pos_spec_06`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given klien mengirim ekspektasi harga 1 untuk produk berharga 5000 / When checkout / Then 409 PRICE_CHANGED dan tidak ada penjualan pada harga 1
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 409 PRICE_CHANGED dan tidak ada penjualan pada harga 1 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_06`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_06` to verify PASS, then refactor while green.

4. Write failing test for: Ekspektasi harga tidak dikirim (`pos_spec_07`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given checkout tanpa ekspektasi harga per item / When dikirim / Then 422 tanpa catatan finansial atau perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 tanpa catatan finansial atau perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_07`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_07` to verify PASS, then refactor while green.

7. Write failing test for: Qty tidak valid (`pos_spec_08`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given payload qty 0, negatif, pecahan, atau non-numerik / When checkout/validasi / Then 422 dengan pesan per baris
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dengan pesan per baris is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_08`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_08` to verify PASS, then refactor while green.

10. Write failing test for: Diskon nominal valid (`pos_spec_09`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given subtotal 100000 dan kasir punya izin diskon / When diskon 10000 dengan alasan promosi diterapkan / Then total 90000 dan audit mencatat kasir, nilai, alasan
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: total 90000 dan audit mencatat kasir, nilai, alasan is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_09`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_09` to verify PASS, then refactor while green.

13. Write failing test for: Diskon persen dan batas payable (`pos_spec_10`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given subtotal 100000 dan izin diskon / When diskon 10% dengan alasan valid diterapkan / Then total 90000; diskon 100% atau diskon positif tanpa alasan ditolak dengan 422
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: total 90000; diskon 100% atau diskon positif tanpa alasan ditolak dengan 422 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_10`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_10` to verify PASS, then refactor while green.

16. Write failing test for: Diskon melebihi subtotal (`pos_spec_11`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given subtotal 50000 / When diskon 60000 diterapkan / Then 422 dan total tidak berubah
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan total tidak berubah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
17. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_11`
18. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_11` to verify PASS, then refactor while green.

19. Write failing test for: Kasir tanpa izin diskon (`pos_spec_12`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given user tanpa `kasir_discount:edit` / When mengirim diskon > 0 / Then 403
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 403 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
20. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_12`
21. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_12` to verify PASS, then refactor while green.

22. Write failing test for: Tunai dengan kembalian (`pos_spec_16`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given keranjang total 90000, stok cukup / When checkout tunai dengan uang diterima 100000 / Then Order Paid, Invoice paid, Payment amount 90000, kembalian 10000, stok berkurang, nomor invoice terbit
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Order Paid, Invoice paid, Payment amount 90000, kembalian 10000, stok berkurang, nomor invoice terbit is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
23. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_16`
24. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_16` to verify PASS, then refactor while green.

25. Write failing test for: Uang diterima kurang (`pos_spec_17`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given total 90000 / When uang diterima 80000 / Then 422 dan tidak ada record atau perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada record atau perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
26. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_17`
27. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_17` to verify PASS, then refactor while green.

28. Write failing test for: Retry dengan key sama dan payload sama (`pos_spec_18`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given checkout berhasil dengan key K / When klien mengirim ulang key K dengan payload sama (mis. timeout) / Then respons yang sama dikembalikan; tidak ada Order/Payment kedua; stok tidak berkurang lagi
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: respons yang sama dikembalikan; tidak ada Order/Payment kedua; stok tidak berkurang lagi is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
29. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_18`
30. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_18` to verify PASS, then refactor while green.

31. Write failing test for: Key sama, payload berbeda (`pos_spec_19`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given key K sudah dipakai / When dikirim payload berbeda / Then 422 konflik idempotency
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 konflik idempotency is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
32. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_19`
33. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_19` to verify PASS, then refactor while green.

34. Write failing test for: Harga berubah setelah persetujuan kasir (`pos_spec_20`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given kasir menyetujui harga 5000 dan harga resmi berubah menjadi 6000, with separate direct-cart and owned-hold datasets / When checkout is attempted / Then 409 PRICE_CHANGED includes the current price and Order, OrderItem, Invoice, Payment, PosSale, completed-sale audit and stock snapshots are unchanged; the existing hold remains intact and unconsumed.
   Exercise through: Laravel checkout HTTP route and persisted before/after snapshots, including hold state and payload.
   Test doubles: none for authorization, pricing, transaction or database.
   Expected RED: checkout accepts the stale expected price or fails to return the specified 409 and current price before price-consent handling is implemented; the snapshots guard against rejection after partial writes.
35. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_20`
36. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_20` to verify PASS, then refactor while green.

37. Write failing test for: Produk tidak lagi dapat dijual (`pos_spec_21`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given produk yang telah masuk keranjang dinonaktifkan atau supplier tidak lagi aktif / When checkout / Then 422 per item tanpa catatan finansial atau perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 per item tanpa catatan finansial atau perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
38. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_21`
39. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_21` to verify PASS, then refactor while green.

40. Write failing test for: Keranjang kosong atau diskon menghasilkan payable nol (`pos_spec_22`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: When checkout dikirim / Then 422 dan tidak ada perubahan finansial atau stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada perubahan finansial atau stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
41. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_22`
42. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_22` to verify PASS, then refactor while green.

43. Write failing test for: Kegagalan di tengah checkout (`pos_spec_26`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given kegagalan setelah pembuatan Order sebelum Payment / Then seluruh transaksi di-rollback; tidak ada Order/stok sebagian
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: inject a test-only fault after real Order persistence and before Payment; no DB/service mock.
   Expected RED: seluruh transaksi di-rollback; tidak ada Order/stok sebagian is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
44. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_26`
45. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_26` to verify PASS, then refactor while green.

46. Write failing test for: Outlet POS tidak ada/ tidak aktif (`pos_spec_54`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given konfigurasi outlet POS hilang / When checkout / Then 503/422 dengan pesan konfigurasi, tanpa membuat data
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 503/422 dengan pesan konfigurasi, tanpa membuat data is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
47. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_54`
48. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_54` to verify PASS, then refactor while green.

49. Write failing test for: Stable duplicate line handling (`pos_duplicate_lines`).
   Test file: `apps/api/tests/Feature/PosCheckoutTest.php`
   Level: integration
   Test intent: Given multiple lines for one product / When expected prices agree or disagree / Then equivalent lines merge within qty limits; conflicting prices fail without writes
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: equivalent lines merge within qty limits; conflicting prices fail without writes is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
50. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_duplicate_lines`
51. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_duplicate_lines` to verify PASS, then refactor while green.

52. Complete task within scope: Implement PosCheckoutService using one transaction, lock products in stable ID order, integer minor units/2 decimals, validate expected prices and saleability, cash tender, hash canonical request, namespaced <=64-char Order/Payment idempotency keys with raw scoped POS key in metadata; create invoice per existing invoice-number convention; rollback all on exception. Route remains kill-switched. Verify and commit. Use a POS-specific paid creation method on InvoiceService; leave createForApprovedOrder() unchanged. Validate missing/inactive seller before financial writes (503/422). Inject an exception after Order persists and before Payment using a test-only Order-created listener; assert no Order, Invoice, Payment, stock, hold or audit changes. Positive discounts require permission and reason, integer half-up and audit. Distinguish 422 key conflict from 409 PRICE_CHANGED. Run the focused and affected legacy suites; commit `feat(pos): implement task 15 implement atomic idempotent cash checkout and stock locking`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S2,S4; `OrderCreationService.php`, `PaymentService.php`, `InvoiceService.php`, `Order/Invoice/Payment` models and migrations; unique order_items `(order_id,product_id)`; Context7 Laravel 11 transaction retry docs (not runtime evidence).

## WHY THIS APPROACH
Complexity: deep. Justification: financial atomicity, stock race, idempotency and canonical ledger.

## SANDWICH CONTEXT
[CRITICAL: payment, invoice, order, stock, audit and hold consume together or none do.]
You are implementing POS cash checkout.
Files in scope: `apps/api/database/migrations/2026_11_29_000006_create_pos_sales.php`, `apps/api/app/Models/PosSale.php`, `apps/api/app/Services/PosCheckoutService.php`, `apps/api/app/Services/PosCartPricing.php`, `apps/api/app/Services/InvoiceService.php`, `apps/api/app/Http/Controllers/PosCheckoutController.php`, `apps/api/app/Http/Requests/StorePosCheckoutRequest.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosCheckoutTest.php`.
Available after: T14,T11,T4.
Architecture rule: no B2B order/payment lifecycle reuse; canonical ledger source=pos.
[RESTATE: payment, invoice, order, stock, audit and hold consume together or none do.]

## DELIVERABLE
Given valid cash request, When POST checkout, Then exactly one paid sale and stock decrement; invalid/replayed cases satisfy scenarios.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: 1–9999 qty, authoritative price, lock order, integer money, key replay, stable codes, atomicity, unique line merging.
Must-not-have: stock below zero, B2B credit/delivery, unguarded write.
Open question risks: global unique key namespacing and retries need proof; SQLite is not race proof.
Rollback note: default-off gate retains records.

## STOP CONDITIONS
Done when serial feature tests pass and no partial writes occur; concurrent proof is T26 only.
