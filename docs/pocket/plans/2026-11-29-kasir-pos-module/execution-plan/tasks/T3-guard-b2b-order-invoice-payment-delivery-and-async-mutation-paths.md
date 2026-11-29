# Task T3 — Guard B2B Order, invoice, payment, delivery and async mutation paths

**Phase:** 1
**Depends:** T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 3: Guard B2B Order, invoice, payment, delivery and async mutation paths [depends: T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Order POS di alur B2B (`pos_spec_55`).
   Test file: `apps/api/tests/Feature/PosB2bIsolationTest.php`
   Level: integration
   Test intent: Given order source=pos / When endpoint approve/cancel/payment/delivery B2B dipanggil / Then ditolak (tidak boleh dimutasi lewat alur B2B)
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: ditolak (tidak boleh dimutasi lewat alur B2B) is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_55`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_55` to verify PASS, then refactor while green.

4. Write failing test for: POS excluded from generic order/payment lists (`pos_generic_lists`).
   Test file: `apps/api/tests/Feature/PosB2bIsolationTest.php`
   Level: integration
   Test intent: Given mixed ledger rows / When requesting paginated /orders and /payments / Then only B2B rows and counts appear
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: only B2B rows and counts appear is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_generic_lists`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_generic_lists` to verify PASS, then refactor while green.

7. Complete task within scope: Implement early source guards in `OrderController` show/approve/cancel/list, `InvoiceBackfillService::backfill` before `synchronizeAmounts`, `PaymentService::record` and `lockOrderForPayment`, `StorePaymentRequest`, `InvoiceService::cancelOrder`, `DeliveryController::store/updateStatus`, `WhatsAppController::notify`, `RecommendationActionService::executeDraftOrder` (invoice reminder scope belongs to T12); generic B2B order lists default to source=b2b. Preserve POS show access through kasir history. Verify routes and async consumers and commit. Scope /orders and /payments before pagination; include PaymentController.php in scope. Keep PaymentService Delivered/Partially Paid validation. Skip invoice backfill/recommendation/WhatsApp effects and leave the ordinary B2B workflow intact. Run the focused and affected legacy suites; commit `feat(pos): implement task 3 guard b2b order invoice payment delivery and async mutation paths`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S10; preflight source-isolation audit; `apps/api/app/Http/Controllers/{OrderController,DeliveryController,WhatsAppController}.php`; `apps/api/app/Services/{PaymentService,InvoiceService,InvoiceBackfillService,RecommendationActionService,InvoiceReminderCandidateSelector}.php`; `apps/api/app/Http/Requests/StorePaymentRequest.php`; `apps/api/routes/api.php`.

## WHY THIS APPROACH
Complexity: deep. Justification: broad stateful B2B boundary, with silent invoice-backfill rewrite as highest-risk defect.

## SANDWICH CONTEXT
[CRITICAL: POS orders never enter or mutate through B2B lifecycle services.]
You are implementing source isolation for the approved spec.
Files in scope: `apps/api/app/Http/Controllers/OrderController.php`, `apps/api/app/Http/Controllers/PaymentController.php`, `apps/api/app/Http/Controllers/DeliveryController.php`, `apps/api/app/Http/Controllers/WhatsAppController.php`, `apps/api/app/Services/InvoiceBackfillService.php`, `apps/api/app/Services/PaymentService.php`, `apps/api/app/Services/InvoiceService.php`, `apps/api/app/Services/RecommendationActionService.php`, `apps/api/app/Http/Requests/StorePaymentRequest.php`, `apps/api/tests/Feature/PosB2bIsolationTest.php`.
Available after: T2.
Architecture rule: reject POS before lock/write; retain generic B2B contracts.
[RESTATE: POS orders never enter or mutate through B2B lifecycle services.]

## DELIVERABLE
Given POS order, When B2B approval/payment/delivery/cancel or backfill is invoked, Then rejected/skipped with original POS ledger unchanged.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: regression tests for all listed boundaries, idempotent callbacks skip POS safely.
Must-not-have: weakening PaymentService Delivered gate or invoice B2B lifecycle.
Open question risks: async registration/callback production caller unverified; consumer filtering is still required for future registration.
Rollback note: server gate can reject writes without removing history.

## STOP CONDITIONS
Done when all source boundaries have a failing-before/passing-after regression. Escalate if route authorization requires changing legacy contracts.
