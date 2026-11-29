# Kasir / POS Module — Define additive POS foundation and server kill switch (Phase 1 of 6)

**Date:** 2026-11-29
**Original plan:** ../execution-plan.md
**Prerequisite:** None (first phase)
**Contains tasks:** {T1, T2, T13, T3, T4}
**Unlocks next:** Phase 2

---

## Task List

Total: 5 tasks | Prerequisite phases must be complete before starting

- **T1:** Define additive POS foundation and server kill switch [prereq] → [tasks/T1-define-additive-pos-foundation-and-server-kill-switch.md](tasks/T1-define-additive-pos-foundation-and-server-kill-switch.md)
- **T2:** Synchronize Kasir RBAC catalog and navigation [depends: T1] → [tasks/T2-synchronize-kasir-rbac-catalog-and-navigation.md](tasks/T2-synchronize-kasir-rbac-catalog-and-navigation.md)
- **T13:** Add POS barcode persistence, uniqueness and deterministic lookup [depends: T1] → [tasks/T13-add-pos-barcode-persistence-uniqueness-and-deterministic-lookup.md](tasks/T13-add-pos-barcode-persistence-uniqueness-and-deterministic-lookup.md)
- **T3:** Guard B2B Order, invoice, payment, delivery and async mutation paths [depends: T2] [test-risk] → [tasks/T3-guard-b2b-order-invoice-payment-delivery-and-async-mutation-paths.md](tasks/T3-guard-b2b-order-invoice-payment-delivery-and-async-mutation-paths.md)
- **T4:** Protect the technical seller outlet across selectors, deletion and outlet logic [depends: T2] [test-risk] → [tasks/T4-protect-the-technical-seller-outlet-across-selectors-deletion-and-outlet-logic.md](tasks/T4-protect-the-technical-seller-outlet-across-selectors-deletion-and-outlet-logic.md)

---

## Phase Completion Gate

DONE when ALL of the following:
- Every task in this phase: status DONE
- All tests pass
- All commits created with correct format
- No task has status BLOCKED or NEEDS_CONTEXT

Hand off to Phase 2 ONLY after this gate passes.
