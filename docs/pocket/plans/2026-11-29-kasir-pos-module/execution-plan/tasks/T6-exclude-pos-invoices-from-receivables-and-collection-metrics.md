# Task T6 — Exclude POS invoices from receivables and collection metrics

**Phase:** 2
**Depends:** T3
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 6: Exclude POS invoices from receivables and collection metrics [depends: T3] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: POS invoice never counts as outstanding overdue or collection time (`pos_t06_boundary_1`).
   Test file: `apps/api/tests/Feature/PosReportingInvoiceMetricsTest.php`
   Level: integration
   Test intent: Given paid POS invoice and ordinary B2B unpaid/paid invoices, When metrics requested, Then POS excluded from collection time, overdue, outstanding; sale/payment contribution is counted only in the agreed source-separated totals
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: POS excluded from collection time, overdue, outstanding; sale/payment contribution is counted only in the agreed source-separated totals is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t06_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t06_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Implement source-aware InvoiceMetricsService filtering and add `refunded` status handling. Verify existing finance metrics contract and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 6 exclude pos invoices from receivables and collection metrics`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9; `apps/api/app/Services/InvoiceMetricsService.php`; `apps/api/app/Http/Controllers/FinanceMetricsController.php`; existing InvoiceMetrics tests. `Invoice::statuses()` has explicit status list. No DB constraint on order/invoice statuses was found; DB check constraints inspected apply to users role and invoice-template singleton, not order/invoice/payment statuses.

## WHY THIS APPROACH
Complexity: standard. Justification: independent finance-aggregate contract.

## SANDWICH CONTEXT
[CRITICAL: a POS paid invoice must not be interpreted as B2B receivable.]
You are isolating invoice metrics.
Files in scope: `apps/api/app/Services/InvoiceMetricsService.php`, `apps/api/tests/Feature/PosReportingInvoiceMetricsTest.php`.
Available after: T3.
Architecture rule: source filter explicitly; no generic B2B contract regression.
[RESTATE: a POS paid invoice must not be interpreted as B2B receivable.]

## DELIVERABLE
Given POS paid/refunded invoices, When finance metrics load, Then outstanding and overdue ignore them.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: outstanding, overdue, collection-time and status-count semantics tested.
Must-not-have: POS receivable or payment duplication.
Open question risks: source-split details remain assumption at approval.
Rollback note: retain invoices and payments.

## STOP CONDITIONS
Done when focused and existing invoice metric tests pass.
