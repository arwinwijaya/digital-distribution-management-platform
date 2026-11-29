# Task T27 — Verify real refund-to-dashboard restatement

**Phase:** 5
**Depends:** T5, T19
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 27: Verify real refund-to-dashboard restatement [depends: T5,T19] [test-risk]

## OBJECTIVE
Verification-only for “Refund lintas periode merevisi periode asli” (scenario 49). Add `apps/api/tests/Feature/PosRefundDashboardIntegrationTest.php`: use real checkout/refund/dashboard endpoints and DB. Checkout on Nov 29, verify sale/payment and POS trend totals with B2B control; refund Dec 2 using an approved cashier, reload both periods. Assert original November sales/payment disappear, December never shows a negative sale/payment, B2B unchanged, audit date Dec 2 and original Payment immutable. No query or ledger mocks. Verify the test detects breaking mutations of the refund status update or original-payment source filter; revert mutation before reporting green. If it fails on actual code, fix T5/T19 rather than weakening the test.

Run verification: `cd apps/api && php artisan test --filter PosRefundDashboardIntegrationTest`. Commit `test(pos): prove refund dashboard restatement`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S9 scenario 49; `apps/api/app/Services/AnalyticsService.php`; `apps/api/app/Services/PosRefundService.php` (created by T19).

## WHY THIS APPROACH
Complexity: standard. A seeded Refunded row cannot prove the real state transition or month-to-month behavior.

## SANDWICH CONTEXT
[CRITICAL: keep Payment immutable; refund restates the original period.]
Files in scope: `apps/api/tests/Feature/PosRefundDashboardIntegrationTest.php`.
Available after: T5,T19.
[RESTATE: keep Payment immutable; refund restates the original period.]

## DELIVERABLE
Given a real November checkout, When refunded in December, Then November sale/payment are restated and the immutable audit dates the refund in December.
Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: actual public endpoint and persisted rows, fixed clock, both report windows and B2B control.
Must-not-have: payment mutation or compensating negative sale.
Rollback note: keep ledger; disable writes if verification fails.

## STOP CONDITIONS
Done only when the end-to-end assertion passes and is sensitive to removing the exclusion.
