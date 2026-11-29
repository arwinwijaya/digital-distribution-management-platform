# Task T19 — Implement immutable full refund with audited restock

**Phase:** 5
**Depends:** T18, T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 19: Implement immutable full refund with audited restock [depends: T18,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Refund penuh (`pos_spec_40`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given transaksi POS Paid dengan 2 unit barang dan Payment 90000 / When pemegang izin refund mencatat pengembalian dana penuh, alasan "Salah barang", referensi teks pengembalian (wajib juga untuk tunai), dan 1 unit kembali layak jual; nominal diturunkan dari Payment asli / Then nominal refund tepat 90000 dan stok bertambah 1; audit menyimpan aktor, waktu, transaksi asli, alasan, referensi, dan qty yang dikembalikan; Payment asli tetap tercatat dan invoice menunjukkan status refund tanpa membentuk piutang
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: nominal refund tepat 90000 dan stok bertambah 1; audit menyimpan aktor, waktu, transaksi asli, alasan, referensi, dan qty yang dikembalikan; Payment asli tetap tercatat dan invoice menunjukkan status refund tanpa membentuk piutang is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_40`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_40` to verify PASS, then refactor while green.

4. Write failing test for: Refund tanpa barang kembali (`pos_spec_42`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given refund penuh valid / When kasir mencatat 0 unit layak jual untuk semua item / Then refund tercatat, tanpa perubahan stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: refund tercatat, tanpa perubahan stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_42`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_42` to verify PASS, then refactor while green.

7. Write failing test for: Kuantitas restock melebihi penjualan (`pos_spec_43`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given transaksi menjual 2 unit produk / When refund meminta restock 3 unit / Then 422 dan tidak ada perubahan stok atau refund
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada perubahan stok atau refund is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_43`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_43` to verify PASS, then refactor while green.

10. Write failing test for: Refund dua kali (`pos_spec_44`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Given an already-refunded sale with one unit actually restocked and a saved original Payment snapshot / When the same key and payload are retried, then a different key is submitted / Then the first returns the original result and the second returns 409; after each request there is exactly one PosRefund and refund audit event, no further stock increase, and no changes to the original Payment or duplicate financial rows.
   Exercise through: the real Laravel refund endpoint and database, snapshotting stock after the original success and before each repeat.
   Test doubles: none for refund orchestration, idempotency, stock or database.
   Expected RED: the existing refund handler lacks replay or already-refunded conflict behavior; status/identity assertions detect this, while persisted snapshots catch repeated side effects.
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_44`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_44` to verify PASS, then refactor while green.

13. Write failing test for: Refund tanpa izin (`pos_spec_45`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Then 403
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 403 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_45`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_45` to verify PASS, then refactor while green.

16. Write failing test for: Refund transaksi B2B lewat endpoint POS (`pos_spec_46`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Then 404/422 (hanya source=pos)
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 404/422 (hanya source=pos) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
17. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_46`
18. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_46` to verify PASS, then refactor while green.

19. Write failing test for: Refund tanpa alasan (`pos_spec_47`).
   Test file: `apps/api/tests/Feature/PosRefundTest.php`
   Level: integration
   Test intent: Then 422
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
20. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_47`
21. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_47` to verify PASS, then refactor while green.

22. Complete task within scope: Implement PosRefundService with immutable PosRefund, exact amount from original completed Payment, one full refund per POS sale, reason/reference actor/time and per-item 0..sold restock qty; use lock transaction, retain original Payment, status `Refunded`/`refunded`, audited event; enforce POS only. Verify and commit. Full-only amount derived from original Payment; require reason and reference including cash. Record and restock only explicitly returned sellable qty 0..sold in the same transaction using stable product lock order. Same key replay; different key 409. Keep original Payment untouched. Run the focused and affected legacy suites; commit `feat(pos): implement task 19 implement immutable full refund with audited restock`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S8,D8; `Payment`, `Invoice`, `Order` status model; generic Order/invoice consumers from T3/T5/T6; DB status constraint audit (none for these columns).

## WHY THIS APPROACH
Complexity: deep. Justification: immutable finance, stock reversal and retry/race safety.

## SANDWICH CONTEXT
[CRITICAL: original Payment remains unchanged; one immutable full refund is the source of reversal.]
You are implementing POS full refund.
Files in scope: `apps/api/database/migrations/2026_11_29_000009_create_pos_refunds.php`, `apps/api/app/Models/PosRefund.php`, `apps/api/app/Models/Invoice.php`, `apps/api/app/Services/PosRefundService.php`, `apps/api/app/Http/Controllers/PosRefundController.php`, `apps/api/app/Http/Requests/StorePosRefundRequest.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosRefundTest.php`.
Available after: T18,T2.
Architecture rule: POS-only full refund, no partial money refund, one atomic restock decision.
[RESTATE: original Payment remains unchanged; one immutable full refund is the source of reversal.]

## DELIVERABLE
Given approved refund, When submitted, Then original payment retained and full refund/restock recorded once.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: reason/reference, 0..sold restock qty, source guard, idempotent replay, refunded statuses.
Must-not-have: delete original ledger, partial financial refund, B2B refund.
Open question risks: analytics/status consumers receive `Refunded`; all known consumers are filtered in preceding tasks.
Rollback note: keep immutable refund records; disable writes, never schema rollback after use.

## STOP CONDITIONS
Done when refund happy/error cases pass; race proof belongs in T26.
