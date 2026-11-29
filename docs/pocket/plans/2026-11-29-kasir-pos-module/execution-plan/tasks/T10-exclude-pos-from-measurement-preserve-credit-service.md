# Task T10 — Exclude POS from measurement; preserve credit service

**Phase:** 3
**Depends:** T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 10: Exclude POS from measurement; preserve credit service [depends: T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: POS is not credit exposure or B2B measurement input (`pos_t10_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingCreditMeasurementTest.php`
   Level: integration
   Test intent: Given paid POS order under seller plus buyer outlet, When credit exposure and measurement pipeline run, Then no POS amount affects credit or B2B measurements
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: no POS amount affects credit or B2B measurements is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t10_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t10_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Scope MeasurementService only. Leave CreditLimitService unchanged; prove seller and separate buyer ID invariants with T4 and T17. Run the focused and affected legacy suites; commit `feat(pos): implement task 10 exclude pos from creditlimit and measurement paths`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S9; `apps/api/app/Services/{CreditLimitService,MeasurementService}.php`; `apps/api/app/Http/Controllers/CreditLimitController.php`; pipeline test setup.

## WHY THIS APPROACH
Complexity: standard. Justification: high-risk financial exposure and pipeline metrics need explicit tests.

## SANDWICH CONTEXT
[CRITICAL: POS sales never create buyer credit or B2B measurements.]
You are excluding POS from credit/measurement.
Files in scope: `apps/api/app/Services/MeasurementService.php`, `apps/api/tests/Feature/PosReportingCreditMeasurementTest.php`.
Available after: T4.
Architecture rule: preserve existing B2B credit gates.
[RESTATE: POS sales never create buyer credit or B2B measurements.]

## DELIVERABLE
Given POS order, When credit/measurement runs, Then neither treats it as B2B payable or outlet purchase.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: direct credit controller and stage callback verification.
Must-not-have: weakening credit limit or PaymentService gates.
Open question risks: no production pipeline registration found; future stage still filtered.
Rollback note: keep ledger records.

## STOP CONDITIONS
Done when reporting/credit tests pass and B2B fixtures unchanged.
