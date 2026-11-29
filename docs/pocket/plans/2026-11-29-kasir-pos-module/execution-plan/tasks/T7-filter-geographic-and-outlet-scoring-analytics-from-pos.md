# Task T7 — Filter geographic and outlet-scoring analytics from POS

**Phase:** 2
**Depends:** T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 7: Filter geographic and outlet-scoring analytics from POS [depends: T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Technical seller and POS buyer are absent from geographic and scoring metrics (`pos_t07_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingGeographyTest.php`
   Level: integration
   Test intent: Given POS sale using technical seller plus selected buyer outlet, When geographic stage and outlet score run, Then neither seller nor buyer's POS volume contaminates outlet metrics
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: neither seller nor buyer's POS volume contaminates outlet metrics is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t07_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t07_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Add explicit source and technical-outlet exclusions in GeographicAnalyticsService and OutletScoringService; preserve stock demand for separate T11. Verify callback/service and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 7 filter geographic and outletscoring analytics from pos`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S9; `apps/api/app/Services/{GeographicAnalyticsService,OutletScoringService}.php`; `DataPipelineService`; tests GeographicAnalyticsTest/OutletScoringTest. No production registerStage caller found; only test setup callbacks were found.

## WHY THIS APPROACH
Complexity: standard. Justification: separate operational analytics modules share outlet projection risk.

## SANDWICH CONTEXT
[CRITICAL: POS is not outlet performance or geographic buyer demand.]
You are filtering POS from geography and scoring.
Files in scope: `apps/api/app/Services/GeographicAnalyticsService.php`, `apps/api/app/Services/OutletScoringService.php`, `apps/api/tests/Feature/PosReportingGeographyTest.php`.
Available after: T4.
Architecture rule: explicit filters, not global scopes.
[RESTATE: POS is not outlet performance or geographic buyer demand.]

## DELIVERABLE
Given POS sale under technical seller/buyer metadata, When geography/scoring run, Then POS contributes to neither outlet.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: callback output and direct report test; future pipeline registration remains safe.
Must-not-have: remove POS stock demand.
Open question risks: production pipeline registration unverified; filter even if not currently registered.
Rollback note: filters can be reverted without deleting history.

## STOP CONDITIONS
Done when service outputs exclude both outlets and ordinary B2B fixtures remain.
