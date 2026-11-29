# Task T13 — Add POS barcode persistence, uniqueness and deterministic lookup

**Phase:** 1
**Depends:** T1
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 13: Add POS barcode persistence, uniqueness and deterministic lookup [depends: T1]

## OBJECTIVE
Steps:
1. Write failing test for: Produk nonaktif atau supplier tidak aktif (`pos_spec_04`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: Given produk tidak lolos isPurchasable() / When dicari lewat barcode / Then ditolak dengan pesan "Produk tidak tersedia" dan tidak masuk keranjang
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: ditolak dengan pesan "Produk tidak tersedia" dan tidak masuk keranjang is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_04`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_04` to verify PASS, then refactor while green.

4. Write failing test for: Set barcode (`pos_spec_65`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: When admin menyimpan barcode "0001234" pada produk / Then tersimpan persis "0001234"
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tersimpan persis "0001234" is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_65`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_65` to verify PASS, then refactor while green.

7. Write failing test for: Barcode duplikat (`pos_spec_66`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: Then 422
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_66`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_66` to verify PASS, then refactor while green.

10. Write failing test for: Hasil lookup ganda (SKU sama dengan barcode produk lain) (`pos_spec_67`).
   Test file: `apps/api/tests/Feature/PosBarcodeLookupTest.php`
   Level: integration
   Test intent: Then barcode eksak diprioritaskan; ambigu ditampilkan sebagai pilihan
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: barcode eksak diprioritaskan; ambigu ditampilkan sebagai pilihan is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_67`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_67` to verify PASS, then refactor while green.

13. Complete task within scope: Add nullable string barcode with SQLite/PostgreSQL uniqueness, admin permission validation, and PosLookupService barcode exact→SKU exact→name search; normalize edge whitespace but preserve leading zeroes. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 13 add pos barcode persistence uniqueness and deterministic lookup`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S1,S13; `apps/api/app/Models/Product.php`; `AdminProductController.php`, `StoreProductRequest.php`, `UpdateProductDetailsRequest.php`; migrations and product tests.

## WHY THIS APPROACH
Complexity: standard. Justification: persistent canonical lookup crosses model, admin write boundary and DB uniqueness.

## SANDWICH CONTEXT
[CRITICAL: barcode is an opaque string; never cast/normalize away leading zeroes.]
You are implementing POS product lookup.
Files in scope: `apps/api/database/migrations/2026_11_29_000004_add_product_barcode.php`, `apps/api/app/Models/Product.php`, `apps/api/app/Http/Controllers/AdminProductController.php`, `apps/api/app/Http/Requests/StoreProductRequest.php`, `apps/api/app/Http/Requests/UpdateProductDetailsRequest.php`, `apps/api/app/Services/ProductPriceService.php`, `apps/api/app/Services/PosLookupService.php`, `apps/api/app/Http/Controllers/PosLookupController.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosBarcodeLookupTest.php`.
Available after: T1.
Architecture rule: use canonical Product and current isPurchasable semantics.
[RESTATE: barcode is an opaque string; never cast/normalize away leading zeroes.]

## DELIVERABLE
Given barcode inputs, When stored/looked up, Then unique string semantics and required precedence hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: exact case-sensitive barcode, exact SKU, name search, ambiguity handling, both DB migration checks.
Must-not-have: duplicate product records or numeric barcode conversion.
Open question risks: barcode column ceiling 64 is spec-bound; camera not part of core.
Rollback note: retain product/history; disable POS routes.

## STOP CONDITIONS
Done when persistence, lookup and admin regressions pass on SQLite/PostgreSQL.
