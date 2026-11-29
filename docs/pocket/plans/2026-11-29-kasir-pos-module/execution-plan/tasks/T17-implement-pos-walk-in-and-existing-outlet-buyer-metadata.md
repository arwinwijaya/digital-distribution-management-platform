# Task T17 — Implement POS walk-in and existing-outlet buyer metadata

**Phase:** 4
**Depends:** T16, T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 17: Implement POS walk-in and existing-outlet buyer metadata [depends: T16,T4]

## OBJECTIVE
Steps:
1. Write failing test for: Walk-in (`pos_spec_33`).
   Test file: `apps/api/tests/Feature/PosBuyerTest.php`
   Level: integration
   Test intent: Given tidak ada pembeli dipilih / When checkout / Then Order.outlet_id = outlet POS, metadata customer_type=walk_in
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Order.outlet_id = outlet POS, metadata customer_type=walk_in is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_33`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_33` to verify PASS, then refactor while green.

4. Write failing test for: Outlet pembeli dipilih (`pos_spec_34`).
   Test file: `apps/api/tests/Feature/PosBuyerTest.php`
   Level: integration
   Test intent: Given outlet aktif id 7 bukan outlet teknis / When checkout / Then metadata customer_outlet_id=7; Order.outlet_id tetap outlet POS; penjualan tidak masuk skor/segmentasi/kredit outlet 7 (A5)
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: metadata customer_outlet_id=7; Order.outlet_id tetap outlet POS; penjualan tidak masuk skor/segmentasi/kredit outlet 7 (A5) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_34`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_34` to verify PASS, then refactor while green.

7. Write failing test for: Outlet pembeli tidak aktif, tidak ada, atau outlet teknis (`pos_spec_35`).
   Test file: `apps/api/tests/Feature/PosBuyerTest.php`
   Level: integration
   Test intent: When checkout dengan id tersebut / Then 422 dan tidak ada data yang ditulis
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 422 dan tidak ada data yang ditulis is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_35`
9. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_35` to verify PASS, then refactor while green.

10. Complete task within scope: Add buyer metadata validation and technical outlet resolution to POS checkout without treating buyer as credit customer. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 17 implement pos walkin and existingoutlet buyer metadata`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6; Outlet model and shared rule from T4; checkout request/service; schema foundation T1.

## WHY THIS APPROACH
Complexity: standard. Justification: metadata buyer and canonical seller outlet differ intentionally.

## SANDWICH CONTEXT
[CRITICAL: orders.outlet_id always identifies protected POS seller, never the buyer.]
You are adding POS buyer handling.
Files in scope: `apps/api/database/migrations/2026_11_29_000008_add_pos_buyer_metadata.php`, `apps/api/app/Services/PosCheckoutService.php`, `apps/api/app/Models/PosSale.php`, `apps/api/app/Http/Requests/StorePosCheckoutRequest.php`, `apps/api/tests/Feature/PosBuyerTest.php`.
Available after: T16,T4.
Architecture rule: no credit, score or segmentation linkage to buyer outlet.
[RESTATE: orders.outlet_id always identifies protected POS seller, never the buyer.]

## DELIVERABLE
Given walk-in/outlet buyer, When checkout, Then seller outlet and buyer metadata are distinct and validated.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: active existing nontechnical outlet only; optional walk-in fields validated.
Must-not-have: new customer table or B2B credit effects.
Open question risks: technical seller flag/config identified in T1.
Rollback note: keep metadata and ledger.

## STOP CONDITIONS
Done when both buyer variants and invalid outlets pass.
