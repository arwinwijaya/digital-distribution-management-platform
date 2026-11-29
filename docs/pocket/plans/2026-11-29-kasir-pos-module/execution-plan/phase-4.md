# Kasir / POS Module — Implement owned persisted holds and audited void (Phase 4 of 6)

**Date:** 2026-11-29
**Original plan:** ../execution-plan.md
**Prerequisite:** Phase 3 must be COMPLETE — all tests green, all commits created
**Contains tasks:** {T14, T15, T16, T17, T18}
**Unlocks next:** Phase 5

---

## Task List

Total: 5 tasks | Prerequisite phases must be complete before starting

- **T14:** Implement owned persisted holds and audited void [depends: T13,T2,T5] [test-risk] → [tasks/T14-implement-owned-persisted-holds-and-audited-void.md](tasks/T14-implement-owned-persisted-holds-and-audited-void.md)
- **T15:** Implement atomic idempotent cash checkout and stock locking [depends: T14,T11,T4] [test-risk] → [tasks/T15-implement-atomic-idempotent-cash-checkout-and-stock-locking.md](tasks/T15-implement-atomic-idempotent-cash-checkout-and-stock-locking.md)
- **T16:** Add verified non-cash checkout and reusable-reference protection [depends: T15,T2] [test-risk] → [tasks/T16-add-verified-non-cash-checkout-and-reusable-reference-protection.md](tasks/T16-add-verified-non-cash-checkout-and-reusable-reference-protection.md)
- **T17:** Implement POS walk-in and existing-outlet buyer metadata [depends: T16,T4] → [tasks/T17-implement-pos-walk-in-and-existing-outlet-buyer-metadata.md](tasks/T17-implement-pos-walk-in-and-existing-outlet-buyer-metadata.md)
- **T18:** Build POS history, invoice access and browser-ready receipt/PDF [depends: T17,T2] [test-risk] → [tasks/T18-build-pos-history-invoice-access-and-browser-ready-receipt-pdf.md](tasks/T18-build-pos-history-invoice-access-and-browser-ready-receipt-pdf.md)

---

## Phase Completion Gate

DONE when ALL of the following:
- Every task in this phase: status DONE
- All tests pass
- All commits created with correct format
- No task has status BLOCKED or NEEDS_CONTEXT

Hand off to Phase 5 ONLY after this gate passes.
