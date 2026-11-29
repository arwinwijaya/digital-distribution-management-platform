# Task T12 — Isolate reminders and outbound outlet broadcasts from POS

**Phase:** 3
**Depends:** T3, T4
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 12: Isolate reminders and outbound outlet broadcasts from POS [depends: T3,T4] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: POS invoices/orders cannot trigger B2B reminder or outlet broadcast (`pos_t12_boundary_1`).
   Test file: `apps/api/tests/Feature/PosAsyncIsolationTest.php`
   Level: integration
   Test intent: Given a POS paid invoice and technical outlet, When reminder selection or WhatsApp outbound target selection runs, Then it is omitted and no message/claim is created; ordinary B2B overdue target remains
   Exercise through: the named real service/query or public endpoint with mixed-order fixtures.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: it is omitted and no message/claim is created; ordinary B2B overdue target remains is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t12_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t12_boundary_1` to verify PASS, then refactor while green.

4. Complete task within scope: Filter source=pos and technical outlet in InvoiceReminderCandidateSelector, InvoiceReminderClaimService and WhatsAppOutboundService selection/targets as appropriate. Verify existing async retry tests and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 12 isolate reminders and outbound outlet broadcasts from pos`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9,S10; preflight audit; `apps/api/app/Services/{InvoiceReminderCandidateSelector,InvoiceReminderClaimService,WhatsAppOutboundService}.php`; existing reminder and WhatsApp tests.

## WHY THIS APPROACH
Complexity: standard. Justification: background/async side effects need independent negative proof.

## SANDWICH CONTEXT
[CRITICAL: POS receipts are not B2B receivable reminders or outlet broadcasts.]
You are isolating async consumers.
Files in scope: `apps/api/app/Services/InvoiceReminderCandidateSelector.php`, `apps/api/app/Services/InvoiceReminderClaimService.php`, `apps/api/app/Services/WhatsAppOutboundService.php`, `apps/api/tests/Feature/PosAsyncIsolationTest.php`.
Available after: T3,T4.
Architecture rule: skip POS before claim, queue or external side effect.
[RESTATE: POS receipts are not B2B receivable reminders or outlet broadcasts.]

## DELIVERABLE
Given POS invoice/order, When async selection runs, Then no B2B reminder/broadcast is created.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: ordinary B2B candidates still work; fake external transport only.
Must-not-have: send external communication during POS processing.
Open question risks: no production DataPipeline stage registry caller found.
Rollback note: history/audit retained.

## STOP CONDITIONS
Done when selectors and existing async regressions pass.
