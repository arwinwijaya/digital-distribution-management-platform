# Task T22 — Build holds, history, refund and device settings screens

**Phase:** 5
**Depends:** T21, T14, T18, T19, T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 22: Build holds, history, refund and device settings screens [depends: T21,T14,T18,T19,T2]

## OBJECTIVE
Steps:
1. Write failing test for: Cetak struk 80 mm dari browser (`pos_spec_37`).
   Test file: `apps/web/src/app/kasir/settings-receipt.test.tsx`
   Level: integration
   Test intent: Given pengaturan ukuran 80 mm / When pratinjau/cetak / Then HTML khusus dengan lebar 80 mm dan CSS cetak; tanpa layanan lokal
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: HTML khusus dengan lebar 80 mm dan CSS cetak; tanpa layanan lokal is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_37`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_37` to verify PASS, then refactor while green.

4. Write failing test for: Printer tidak tersedia (`pos_spec_38`).
   Test file: `apps/web/src/app/kasir/settings-receipt.test.tsx`
   Level: integration
   Test intent: When dialog cetak dibatalkan atau tidak ada printer / Then transaksi tetap final; struk dapat dicetak ulang dari Riwayat
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: transaksi tetap final; struk dapat dicetak ulang dari Riwayat is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_38`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_spec_38` to verify PASS, then refactor while green.

7. Write failing test for: Full refund controls (`pos_refund_ui`).
   Test file: `apps/web/src/app/kasir/refund.test.tsx`
   Level: integration
   Test intent: Given refund permissions and a POS history entry / When opening the full refund dialog / Then allowed users can provide reason, reference and sellable return counts; unauthorized users cannot submit
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: allowed users can provide reason, reference and sellable return counts; unauthorized users cannot submit is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/refund.test.tsx --runInBand -t pos_refund_ui`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/refund.test.tsx --runInBand -t pos_refund_ui` to verify PASS, then refactor while green.

10. Write failing test for: Supported sizes and isolated preferences (`pos_paper_preferences`).
   Test file: `apps/web/src/app/kasir/settings-receipt.test.tsx`
   Level: integration
   Test intent: Given two different devices or users / When setting paper width / Then 58/80/A4 print from one invoice and preferences stay device/user scoped
   Exercise through: rendered React view and real POS client store.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: 58/80/A4 print from one invoice and preferences stay device/user scoped is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_paper_preferences`
12. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/settings-receipt.test.tsx --runInBand -t pos_paper_preferences` to verify PASS, then refactor while green.

13. Complete task within scope: Build hold/resume/history/refund/settings pages and post-checkout receipt preview/action (transaction page created by T21) and shared permission/empty/loading/error states. Verify and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 22 build holds history refund and device settings screens`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S3,S7,S8,S10,S12; POS APIs from T14,T18,T19; existing invoice routes and UI.

## WHY THIS APPROACH
Complexity: standard. Justification: POS supporting screens share navigation/data contracts but separate from transaction entry.

## SANDWICH CONTEXT
[CRITICAL: holds are owner-only; finalized-sale refund is full-only and audited.]
You are building POS secondary workflows.
Files in scope: `apps/web/src/app/kasir/holds/page.tsx`, `apps/web/src/app/kasir/history/page.tsx`, `apps/web/src/app/kasir/settings/page.tsx`, `apps/web/src/app/kasir/components/Receipt.tsx`, `apps/web/src/app/kasir/receipt-print.css`, `apps/web/src/app/kasir/page.tsx`, `apps/web/src/app/kasir/settings-receipt.test.tsx`, `apps/web/src/app/kasir/refund.test.tsx`.
Available after: T21,T14,T18,T19,T2.
Architecture rule: server authorization authoritative; reprint and history do not mutate ledger.
[RESTATE: holds are owner-only; finalized-sale refund is full-only and audited.]

## DELIVERABLE
Given existing holds/sales, When cashier browses/manages them, Then ownership, source and permission constraints hold.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: 58/80/A4 settings; no auto-expiry; copy label; refund full only.
Must-not-have: receipt direct hardware integration or partial refunds.
Open question risks: camera package remains separate optional task.
Rollback note: routes/nav may be disabled while historical data remains.

## STOP CONDITIONS
Done when all screen tests pass.
