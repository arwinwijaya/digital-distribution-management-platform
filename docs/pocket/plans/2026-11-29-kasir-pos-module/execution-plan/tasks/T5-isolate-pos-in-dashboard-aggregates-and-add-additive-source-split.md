# Task T5 — Isolate POS in dashboard aggregates and add additive source split

**Phase:** 2
**Depends:** T3, T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 5: Isolate POS in dashboard aggregates and add additive source split [depends: T3,T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Satu penjualan POS (`pos_spec_48`).
   Test file: `apps/api/tests/Feature/PosReportingDashboardTest.php`
   Level: integration
   Test intent: Given satu checkout POS total 90000 dan tidak ada order lain / Then Total Penjualan 90000, Total Pembayaran 90000, outstanding 0, pembagian sumber POS=90000
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: Total Penjualan 90000, Total Pembayaran 90000, outstanding 0, pembagian sumber POS=90000 is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_48`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_48` to verify PASS, then refactor while green.

4. Complete task within scope: Implement explicit source and refunded-status filters in AnalyticsService order/payment/outlet queries and source split additively. Add `Refunded` to excluded statuses; do not mutate Payment. Verify and commit. Seed paid/refunded ledger rows here; T14 proves actual holds do not affect aggregates, T27 proves real refund restatement. Run the focused and affected legacy suites; commit `feat(pos): implement task 5 isolate pos in dashboard aggregates and add additive source split`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9,D5,D8; preflight AnalyticsService query audit; `apps/api/app/Services/AnalyticsService.php`; `apps/api/tests/Feature/AnalyticsTest.php`; `apps/api/app/Models/Order.php`.

## WHY THIS APPROACH
Complexity: deep. Justification: financial aggregates and historical period restatement interact with source and status semantics.

## SANDWICH CONTEXT
[CRITICAL: POS counted once; a refund reverses original-period contribution and never mutates original Payment.]
You are implementing dashboard source isolation.
Files in scope: `apps/api/app/Services/AnalyticsService.php`, `apps/api/tests/Feature/PosReportingDashboardTest.php`.
Available after: T3,T4.
Architecture rule: preserve existing response keys, add source split; no refund-period negative accounting.
[RESTATE: POS counted once; a refund reverses original-period contribution and never mutates original Payment.]

## DELIVERABLE
Given completed POS sale/refund, When dashboard periods are queried, Then D5/D8 totals hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: orders, payments, outlet performance source filters; refunded-order exclusion; November/December regression.
Must-not-have: count POS receivable or mutate original payment.
Open question risks: status projection is a labeled assumption for approval.
Rollback note: feature gate blocks writes; read records retained.

## STOP CONDITIONS
Done when both source split and cross-period tests pass. Escalate if aggregate contracts cannot be extended additively.
