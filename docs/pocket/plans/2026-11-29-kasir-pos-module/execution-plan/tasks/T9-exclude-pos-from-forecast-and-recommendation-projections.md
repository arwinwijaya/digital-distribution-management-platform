# Task T9 — Exclude POS from forecast and recommendation projections

**Phase:** 2
**Depends:** T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 9: Exclude POS from forecast and recommendation projections [depends: T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Analitik non-dasbor (`pos_spec_51`).
   Test file: `apps/api/tests/Feature/PosReportingForecastRecommendationsTest.php`
   Level: integration
   Test intent: Given Forecast/Rekomendasi/Segmentasi/Skor outlet / Then tidak memasukkan Order source=pos pada outlet POS atau pembeli
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: tidak memasukkan Order source=pos pada outlet POS atau pembeli is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_51`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_51` to verify PASS, then refactor while green.

4. Complete task within scope: Filter POS orders and technical outlet/buyer data in ForecastService and RecommendationService and any direct consumer identified in source audit. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 9 exclude pos from forecast and recommendation projections`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9; `apps/api/app/Services/{ForecastService,RecommendationService}.php`; existing tests; source-isolation audit.

## WHY THIS APPROACH
Complexity: standard. Justification: forecast/recommendation outputs are downstream of source-aware order projections.

## SANDWICH CONTEXT
[CRITICAL: POS demand is not B2B forecast or outlet recommendation evidence.]
You are filtering two analytical projections.
Files in scope: `apps/api/app/Services/ForecastService.php`, `apps/api/app/Services/RecommendationService.php`, `apps/api/tests/Feature/PosReportingForecastRecommendationsTest.php`.
Available after: T4.
Architecture rule: explicit source filters preserve shared stock but isolate buyer analytics.
[RESTATE: POS demand is not B2B forecast or outlet recommendation evidence.]

## DELIVERABLE
Given POS appended to unchanged B2B history, When projection runs, Then B2B projection remains unchanged.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: test technical outlet and buyer outlet exclusion.
Must-not-have: remove POS stock decrement.
Open question risks: consumer inventory must be checked for relation/raw SQL paths.
Rollback note: disable POS writes; retain history.

## STOP CONDITIONS
Done when focused and existing forecast/recommendation tests pass.
