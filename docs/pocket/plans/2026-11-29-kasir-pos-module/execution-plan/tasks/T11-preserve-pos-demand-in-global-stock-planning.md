# Task T11 — Preserve POS demand in global stock planning

**Phase:** 3
**Depends:** T3
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 11: Preserve POS demand in global stock planning [depends: T3] [test-risk]

## OBJECTIVE
Verification-only: preserve the existing product-level StockPlanningService demand calculation. Write the focused test `apps/api/tests/Feature/PosReportingStockPlanningTest.php` with real Order/OrderItem/Product fixtures: mixed B2B+POS Paid movement contributes once per canonical product and seller is not a dimension. Detect a regression by temporarily excluding source=pos locally, then restore the routine and confirm the test passes. Assert current stock reads the canonical quantity. Do not invent a preship failure or rewrite demand math.

Run verification: `cd apps/api && php artisan test --filter PosReportingStockPlanningTest`. Commit `test(pos): pin global stock planning demand`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec D1,S9; `apps/api/app/Services/StockPlanningService.php`; product global stock model; no production pipeline registration caller found.

## WHY THIS APPROACH
Complexity: standard. Justification: stock planning is the explicit exception to general POS analytics exclusion.

## SANDWICH CONTEXT
[CRITICAL: POS decrements the shared global inventory and remains relevant to replenishment.]
You are implementing stock-planning source semantics.
Files in scope: `apps/api/tests/Feature/PosReportingStockPlanningTest.php`.
Available after: T3.
Architecture rule: product demand may include POS; outlet performance cannot.
[RESTATE: POS decrements the shared global inventory and remains relevant to replenishment.]

## DELIVERABLE
Given POS stock sale, When replenishment calculated, Then global demand includes it without seller/buyer outlet attribution.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: test POS demand and ordinary B2B result.
Must-not-have: per-outlet inventory or POS outlet scoring.
Open question risks: stock-planning treatment is assumption pending user approval.
Rollback note: no historical row deletion.

## STOP CONDITIONS
Done when product replenishment includes POS and outlet segmentation does not.
