# Task T18 — Build POS history, invoice access and browser-ready receipt/PDF

**Phase:** 4
**Depends:** T17, T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 18: Build POS history, invoice access and browser-ready receipt/PDF [depends: T17,T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Cetak ulang (`pos_spec_39`).
   Test file: `apps/api/tests/Feature/PosInvoiceReceiptTest.php`
   Level: integration
   Test intent: Given a finalized POS sale / When an authorized reader initiates reprint / Then returned receipt data is marked "SALINAN", exactly one audit event records actor and sale, and original Order, OrderItems, Invoice, Payment, PosSale and stock snapshots remain unchanged.
   Exercise through: the real source-authorized Laravel reprint endpoint, receipt payload and database. Keep the browser-print action separate from financial state.
   Test doubles: none for authorization, receipt semantics, audit or database.
   Expected RED: the reprint path lacks the copy marker or audit event before this slice; assert both and unchanged financial rows.
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_spec_39`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_39` to verify PASS, then refactor while green.

4. Write failing test for: Source-aware invoice authorization (`pos_invoice_auth`).
   Test file: `apps/api/tests/Feature/PosInvoiceReceiptTest.php`
   Level: integration
   Test intent: Given kasir:read without invoices:read and a legacy invoices:read control / When fetching generic list and POS/B2B detail/PDF / Then generic list stays B2B-only, cashier accesses POS only, and B2B authorization remains unchanged
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: generic list stays B2B-only, cashier accesses POS only, and B2B authorization remains unchanged is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_invoice_auth`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_invoice_auth` to verify PASS, then refactor while green.

7. Complete task within scope: Add POS sale history, invoice source exposure and `kasir:read`/admin/finance authorization; reuse invoice PDF. Provide receipt service/data for client HTML print; audit reprint. Verify no endpoint contract change; commit. Keep generic invoice index B2B-only before pagination; change detail/PDF authorization after identifying the order source without weakening B2B permissions. Assert kasir:read alone succeeds for POS. Use the canonical A4 PDF and render POS buyer metadata rather than seller as customer. Run the focused and affected legacy suites; commit `feat(pos): implement task 18 build pos history invoice access and browserready receiptpdf`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S7,S10; `InvoiceController.php`, `PdfGeneratorService.php`, Invoice routes, invoice detail/PDF parity/auth tests, ReceiptService.php (currently creates payment receipt reference only).

## WHY THIS APPROACH
Complexity: standard. Justification: access control spans POS history and existing invoice/PDF paths.

## SANDWICH CONTEXT
[CRITICAL: POS history is separate; canonical Invoice remains the only receipt/PDF data source.]
You are implementing POS history and receipts.
Files in scope: `apps/api/app/Http/Controllers/PosHistoryController.php`, `apps/api/app/Http/Controllers/InvoiceController.php`, `apps/api/app/Services/PosReceiptService.php`, `apps/api/app/Http/Middleware/AuthorizeInvoiceSource.php`, `apps/api/resources/views/invoices/pdf.blade.php`, `apps/api/routes/api.php`, `apps/api/tests/Feature/PosInvoiceReceiptTest.php`.
Available after: T17,T2.
Architecture rule: generic `/invoices` list remains B2B; reprint is read-only/audited.
[RESTATE: POS history is separate; canonical Invoice remains the only receipt/PDF data source.]

## DELIVERABLE
Given POS sale, When history/invoice/receipt is opened, Then canonical invoice data renders and authorized user can reprint.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: 58,80,A4 browser print data, existing invoice PDF, 404/authorization safety.
Must-not-have: new invoice ledger or printer service.
Open question risks: PDF authorization must preserve existing admin/finance behavior.
Rollback note: read-only history/PDF can remain available while writes disabled.

## STOP CONDITIONS
Done when route and PDF parity/authorization tests pass.
