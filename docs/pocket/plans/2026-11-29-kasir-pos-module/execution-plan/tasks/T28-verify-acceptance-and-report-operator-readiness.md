# Task T28 — Verify acceptance and report operator readiness

**Phase:** 6
**Depends:** T26, T27, T5, T6, T7, T8, T9, T10, T11, T12, T18, T19, T25
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 28: Verify acceptance and report operator readiness [depends: T26,T27,T5,T6,T7,T8,T9,T10,T11,T12,T18,T19,T25] [test-risk]

## OBJECTIVE
Verification-only: run all focused 67-scenario checks (identify deferred optional camera scenarios separately), SQLite and PostgreSQL migration/legacy suites, Jest and browser acceptance. Run `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter PosPostgresConcurrencyTest`; zero required POS skips and positive test count. Verify default-off HTTP writes have no side effects using T14/T25 tests; do not enable production. Record evidence and commit `docs(pos): record release verification`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec scenarios S1–S13; all focused tests from preceding tasks; rollback plan; verification-before-completion skill; PostgreSQL concurrency harness.

## WHY THIS APPROACH
Complexity: deep. Justification: final operational release gate only after backend, UI, source consumers and PostgreSQL races.

## SANDWICH CONTEXT
[CRITICAL: do not enable POS until every source isolation and PostgreSQL concurrency gate passes non-skipped.]
You are performing the POS launch gate.
Files in scope: `docs/pocket/plans/2026-11-29-kasir-pos-module/release-verification.md`.
Available after: required backend/reporting/auth/concurrency tasks.
Architecture rule: switch stays disabled on any failure; never destructively rollback history.
[RESTATE: do not enable POS until every source isolation and PostgreSQL concurrency gate passes non-skipped.]

## DELIVERABLE
Given all approved scenarios and release gates, When cutover is approved, Then report readiness to the designated operator; deployment config is not changed by this task.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: all 67 scenarios map to test intent; migrations on SQLite/PostgreSQL; non-skipped race gate; dashboard/async/source audit.
Must-not-have: cutover by passing SQLite suite alone; camera/printer hardware requirement.
Open question risks: camera compatibility, pipeline registration and external docs/runtime distinction remain documented.
Rollback note: immediately disable nav and server POS writes, preserve read history/audit/ledger; don't rollback schema after records.

## STOP CONDITIONS
Done only after full acceptance/regression suites and PostgreSQL release gate pass; any skip/failure means kill switch remains off.

---

## Scenario-to-task traceability

| Spec scenario | Primary verification packet |
|---|---|
| 1. Scan barcode menambah produk | T21 |
| 2. Scan berulang yang disengaja menaikkan qty | T21 |
| 3. Barcode tidak dikenal | T21 |
| 4. Produk nonaktif atau supplier tidak aktif | T13 |
| 5. Qty melebihi stok | T21 |
| 6. Harga klien tidak menentukan harga jual | T15 |
| 7. Ekspektasi harga tidak dikirim | T15 |
| 8. Qty tidak valid | T15 |
| 9. Diskon nominal valid | T15 |
| 10. Diskon persen dan batas payable | T15 |
| 11. Diskon melebihi subtotal | T15 |
| 12. Kasir tanpa izin diskon | T15 |
| 13. Tahan keranjang | T14 |
| 14. Lanjutkan keranjang | T14 |
| 15. Akses keranjang tertahan orang lain | T14 |
| 16. Tunai dengan kembalian | T15 |
| 17. Uang diterima kurang | T15 |
| 18. Retry dengan key sama dan payload sama | T15 |
| 19. Key sama, payload berbeda | T15 |
| 20. Harga berubah setelah persetujuan kasir | T15 |
| 21. Produk tidak lagi dapat dijual | T15 |
| 22. Keranjang kosong atau diskon menghasilkan payable nol | T15 |
| 23. Void bersaing dengan checkout | T26 |
| 24. Hold sama difinalisasi lewat dua key | T26 |
| 25. Dua kasir menjual stok terakhir bersamaan | T26 |
| 26. Kegagalan di tengah checkout | T15 |
| 27. Transfer terverifikasi | T16 |
| 28. Referensi verifikasi dipakai ulang | T16 |
| 29. Non-tunai tanpa verifikasi | T16 |
| 30. Dana diterima tetapi harga/stok berubah | T16 |
| 31. Nominal verifikasi tidak sama dengan total server | T16 |
| 32. Verifikator tanpa izin | T16 |
| 33. Walk-in | T17 |
| 34. Outlet pembeli dipilih | T17 |
| 35. Outlet pembeli tidak aktif, tidak ada, atau outlet teknis | T17 |
| 36. Pasca-checkout | T21 |
| 37. Cetak struk 80 mm dari browser | T22 |
| 38. Printer tidak tersedia | T22 |
| 39. Cetak ulang | T18 |
| 40. Refund penuh | T19 |
| 41. Void hold | T14 |
| 42. Refund tanpa barang kembali | T19 |
| 43. Kuantitas restock melebihi penjualan | T19 |
| 44. Refund dua kali | T19 |
| 45. Refund tanpa izin | T19 |
| 46. Refund transaksi B2B lewat endpoint POS | T19 |
| 47. Refund tanpa alasan | T19 |
| 48. Satu penjualan POS | T5 |
| 49. Refund lintas periode merevisi periode asli | T27 |
| 50. Keranjang tertahan | T14 |
| 51. Analitik non-dasbor | T9 |
| 52. Role tanpa akses | T25 |
| 53. Menu tampil sesuai RBAC | T25 |
| 54. Outlet POS tidak ada/ tidak aktif | T15 |
| 55. Order POS di alur B2B | T3 |
| 56. Outlet POS di daftar outlet | T4 |
| 57. Checkout di dummy mode | T20 |
| 58. Live setelah dummy | T20 |
| 59. Keranjang saat toggle | T20 |
| 60. Kamera ditolak | T23 (conditional camera) |
| 61. Scanner HID mengetik cepat lalu Enter | T23 |
| 62. Enter kosong tidak menambah qty | T23 |
| 63. Kamera melihat barcode sama pada beberapa frame | T23 (conditional camera) |
| 64. Pengaturan tidak dapat dipakai tanpa izin | T25 |
| 65. Set barcode | T13 |
| 66. Barcode duplikat | T13 |
| 67. Hasil lookup ganda (SKU sama dengan barcode produk lain) | T13 |
