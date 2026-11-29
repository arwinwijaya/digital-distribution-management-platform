# Task T26 — Prove POS concurrency, rollback and numbering on PostgreSQL

**Phase:** 6
**Depends:** T15, T16, T19, T25
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 26: Prove POS concurrency, rollback and numbering on PostgreSQL [depends: T15,T16,T19,T25] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Void bersaing dengan checkout (`pos_spec_23`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given satu hold aktif dan checkout serta void dikirim bersamaan / Then tepat satu transisi berhasil; yang kalah 409 tanpa efek finansial/stok
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
2. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_23`
3. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_23` to verify PASS, then refactor while green.

4. Write failing test for: Hold sama difinalisasi lewat dua key (`pos_spec_24`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given dua permintaan checkout konkuren untuk hold yang sama / Then hanya satu yang berhasil; key lain mendapat 409 tanpa menambah catatan atau mengurangi stok
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
5. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_24`
6. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_24` to verify PASS, then refactor while green.

7. Write failing test for: Dua kasir menjual stok terakhir bersamaan (`pos_spec_25`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given stok 1 dan dua checkout bersamaan / Then satu berhasil, satu 422 stok tidak cukup, stok akhir 0 (tidak negatif)
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
8. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_25`
9. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_spec_25` to verify PASS, then refactor while green.

10. Write failing test for: Identical checkout race (`pos_checkout_key_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given same key and payload on two PostgreSQL workers / When requests overlap / Then one checkout commits and one replays its committed response
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
11. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_checkout_key_race`
12. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_checkout_key_race` to verify PASS, then refactor while green.

13. Write failing test for: Duplicate full refund race (`pos_refund_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given two PostgreSQL requests for one refund / When they overlap / Then one refund/restock and correct replay or conflict; Payment unchanged
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
14. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_refund_race`
15. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_refund_race` to verify PASS, then refactor while green.

16. Write failing test for: Noncash reference race (`pos_reference_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given distinct requests with same method and normalized reference / When they overlap / Then one commits, one returns REFERENCE_REUSED and no duplicate Payment exists
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
17. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_reference_race`
18. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_reference_race` to verify PASS, then refactor while green.

19. Write failing test for: Concurrent invoice numbering (`pos_number_race`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given two distinct valid checkouts with sufficient stock / When they commit concurrently / Then both succeed with distinct invoice/receipt numbers and unique canonical keys
   Exercise through: independent HTTP workers and PostgreSQL sessions with a verified overlap barrier.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Prove the assertions catch the named duplicate/oversell by using a controlled mutation of the relevant guard on disposable PostgreSQL; if already safe, report a verification pass, not an invented RED.
20. Run test — verify FAIL: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_number_race`
21. Implement only this scenario slice; rerun `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_number_race` to verify PASS, then refactor while green.

22. Write PostgreSQL integration verification for forced HTTP checkout rollback (`pos_pg_rollback`).
   Test file: `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`
   Level: integration
   Test intent: Given a valid owned-hold checkout, inject a test-only exception after the Order and its items are persisted and before Payment. Prove the hook reached that point, the HTTP request failed for the injected reason, and a fresh PostgreSQL connection sees no new Order, OrderItem, Invoice, Payment, PosSale or checkout audit, no stock change, and an unchanged, unconsumed hold. Retry the same key with the injection off and assert exactly one commit.
   Exercise through: Laravel HTTP checkout entry point, real transaction and migrated PostgreSQL; commit fixtures before the request and use independent post-request read-back, not an outer test transaction that can mask partial commits.
   Test doubles: deterministic temporary test-only exception; do not mock the checkout service, database, lock or transaction. No provider or network dependency.
   Expected RED: on disposable PostgreSQL, a temporary defect that commits the first ledger write outside the transaction must fail the persisted no-write assertion. T15 may already pass; do not manufacture a failing fixture or commit the defect.
23. Run test — verify FAIL under the controlled rollback mutation only: `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_pg_rollback`. Remove the mutation; if T15 already provides rollback and mutation is not performed, record this as additional verification, not a failing baseline.
24. Verify PASS against the unmodified implementation with `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Concurrency --filter=pos_pg_rollback`; require a positive executed count, actual PostgreSQL and no skip. Refactor test harness while green.

25. Complete task within scope: Subclass `Tests\Feature\Support\PostgresConcurrencyFeatureCase` and add only minimal test-only overlap/failure hooks; setup requires migrated `whatsapp_messages` and `invoice_reminders` and may skip unavailable DB. Add technical seller fixtures, then run the dedicated class and affected legacy suites. Verify actual worker overlap in each race, plus independent read-back in the forced rollback test. SQLite read-back is not concurrency evidence. Commit `test(pos): verify PostgreSQL concurrency and checkout rollback`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S4,S5,S8; `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`; `phpunit.pgsql.xml`; existing Order/Payment/Invoice concurrency tests. SQLite race harness is file-backed retry/read-back only; skipped PostgreSQL is not release proof.

## WHY THIS APPROACH
Complexity: deep. Justification: real locking/idempotency race behavior cannot be established with SQLite.

## SANDWICH CONTEXT
[CRITICAL: PostgreSQL concurrency tests must execute non-skipped to satisfy production release gate.]
You are proving POS database race safety.
Files in scope: `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`, `apps/api/tests/Feature/Concurrency/PosPostgresConcurrencyTest.php`.
Available after: T15,T16,T19,T25.
Architecture rule: no DB/lock/service mocks; use actual PostgreSQL multi-process execution.
[RESTATE: PostgreSQL concurrency tests must execute non-skipped to satisfy production release gate.]

## DELIVERABLE
Given all race contenders, When PostgreSQL requests overlap, Then one consistent terminal ledger state exists. Given forced HTTP checkout failure after a write and before Payment, When the PostgreSQL transaction aborts, Then independent read-back shows the unchanged ledger, stock and hold, and a same-key retry can commit exactly once.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: checkout-vs-void, hold double checkout, last stock, refund twice, reference reuse, invoice numbering, and forced HTTP rollback with independent PostgreSQL read-back; zero required skips.
Must-not-have: use SQLite success to claim concurrent safety.
Open question risks: PostgreSQL availability and CI execution must be verified.
Rollback note: if race fails, keep server kill switch off.

## STOP CONDITIONS
Done only when dedicated PostgreSQL suite is green and non-skipped. Otherwise report blocker, leave POS disabled.
