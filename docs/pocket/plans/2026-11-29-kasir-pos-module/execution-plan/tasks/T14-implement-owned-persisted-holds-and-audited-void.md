# Task T14 — Implement owned persisted holds and audited void

**Phase:** 4
**Depends:** T13, T2, T5
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 14: Implement owned persisted holds and audited void [depends: T13,T2,T5] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Tahan keranjang (`pos_spec_13`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given keranjang berisi 3 item / When kasir menahan transaksi / Then tersimpan di Transaksi Tertahan; stok produk tidak berubah; jumlah Order/Invoice/Payment tidak bertambah
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tersimpan di Transaksi Tertahan; stok produk tidak berubah; jumlah Order/Invoice/Payment tidak bertambah is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_13`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_13` to verify PASS, then refactor while green.

4. Write failing test for: Lanjutkan keranjang (`pos_spec_14`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given keranjang tertahan milik kasir yang sama / When dilanjutkan / Then item, pembeli, dan diskon dipulihkan; harga terkini ditampilkan untuk ditinjau ulang dan item yang tidak tersedia ditandai
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: item, pembeli, dan diskon dipulihkan; harga terkini ditampilkan untuk ditinjau ulang dan item yang tidak tersedia ditandai is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_14`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_14` to verify PASS, then refactor while green.

7. Write failing test for: Akses keranjang tertahan orang lain (`pos_spec_15`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given keranjang tertahan milik kasir B / When kasir A mencoba mengambil via id / Then 404; akses hold hanya untuk pemilik, termasuk saat checkout atau void
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 404; akses hold hanya untuk pemilik, termasuk saat checkout atau void is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_15`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_15` to verify PASS, then refactor while green.

10. Write failing test for: Void hold (`pos_spec_41`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given hold tersimpan aktif milik kasir dengan kasir:edit / When kasir mengirim alasan void yang valid / Then hold ditutup secara teraudit dan tidak bisa di-checkout; tidak ada perubahan finansial atau stok
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: hold ditutup secara teraudit dan tidak bisa di-checkout; tidak ada perubahan finansial atau stok is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_41`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_41` to verify PASS, then refactor while green.

13. Write failing test for: Keranjang tertahan (`pos_spec_50`).
   Test file: `apps/api/tests/Feature/PosHoldTest.php`
   Level: integration
   Test intent: Given 5 keranjang tertahan / Then tidak ada perubahan pada metrik
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tidak ada perubahan pada metrik is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
14. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_50`
15. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_50` to verify PASS, then refactor while green.

16. Complete task within scope: Implement PosHold/PosAuditEvent models, service/controller endpoints, payload snapshot, owner isolation, no expiry, repeat hold updates same hold, explicit reasoned void, and atomic consumed/void state; do not create financial records or reserve stock. Feature writes remain default off. With five actual holds created through HTTP, assert the before/after dashboard output is unchanged. Check authorized hold/void with default-off config returns 503 and has no side effects. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 14 implement owned persisted holds and audited void`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S3,S4,S8,S10; `OrderCreationService.php`, `OrderItem.php`, `OrderController.php`, DB transaction patterns, existing concurrency support.

## WHY THIS APPROACH
Complexity: deep. Justification: ownership, persisted state and checkout/void race.

## SANDWICH CONTEXT
[CRITICAL: holds are not Orders and never reserve stock or enter financial metrics.]
You are implementing persisted POS holds.
Files in scope: `apps/api/database/migrations/2026_11_29_000005_create_pos_holds_and_audit_events.php`, `apps/api/app/Models/PosHold.php`, `apps/api/app/Models/PosAuditEvent.php`, `apps/api/app/Services/PosHoldService.php`, `apps/api/app/Http/Controllers/PosHoldController.php`, `apps/api/app/Http/Requests/StorePosHoldRequest.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosHoldTest.php`.
Available after: T13,T2,T5.
Architecture rule: owner-only, explicit void, no auto-expiry, one atomic winner for terminal state.
[RESTATE: holds are not Orders and never reserve stock or enter financial metrics.]

## DELIVERABLE
Given hold/resume/void, When accessed, Then ownership and no-ledger/no-stock behavior hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: checkout/void lock ordering documented and consistent; audit actor/time/reason.
Must-not-have: hold metrics, stock reservation, creating invoice/payment.
Open question risks: none beyond idempotency integration in T15.
Rollback note: holds retained and writes disabled on rollback.

## STOP CONDITIONS
Done when hold ownership and no-financial-effects tests pass; PostgreSQL race gate remains T26.
