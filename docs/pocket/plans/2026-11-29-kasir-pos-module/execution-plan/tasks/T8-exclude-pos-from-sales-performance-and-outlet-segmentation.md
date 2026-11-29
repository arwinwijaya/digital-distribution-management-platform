# Task T8 — Exclude POS from sales-performance and outlet segmentation

**Phase:** 2
**Depends:** T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 8: Exclude POS from sales-performance and outlet segmentation [depends: T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: POS not attributed to sales staff or outlet segment (`pos_t08_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingSalesSegmentationTest.php`
   Level: integration
   Test intent: Given POS orders and B2B comparison fixtures, When sales performance and segmentation run, Then POS and its technical outlet/buyer do not affect commission, sales targets or segments
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: POS and its technical outlet/buyer do not affect commission, sales targets or segments is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t08_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t08_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Add explicit source/technical outlet filters to SalesPerformanceService and SegmentationService; verify ordinary B2B totals unchanged and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 8 exclude pos from salesperformance and outlet segmentation`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S9; `apps/api/app/Services/{SalesPerformanceService,SegmentationService}.php`; current eligible status lists; existing feature tests.

## WHY THIS APPROACH
Complexity: standard. Justification: two distinct attribution consumers with one shared POS exclusion rule.

## SANDWICH CONTEXT
[CRITICAL: POS never creates B2B seller commission or outlet segments.]
You are isolating sales and segmentation analytics.
Files in scope: `apps/api/app/Services/SalesPerformanceService.php`, `apps/api/app/Services/SegmentationService.php`, `apps/api/tests/Feature/PosReportingSalesSegmentationTest.php`.
Available after: T4.
Architecture rule: source-aware explicit filtering; preserve B2B semantics.
[RESTATE: POS never creates B2B seller commission or outlet segments.]

## DELIVERABLE
Given POS and B2B fixtures, When sales/segments run, Then only B2B is attributed.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: prove no commission/target and no segmentation contamination.
Must-not-have: change commission rules for B2B.
Open question risks: none beyond listed reporting assumptions.
Rollback note: retain records and disable POS writes.

## STOP CONDITIONS
Done when focused and existing sales/segmentation tests pass.
