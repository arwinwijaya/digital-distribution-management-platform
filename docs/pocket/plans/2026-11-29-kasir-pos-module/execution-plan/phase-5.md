# Kasir / POS Module — Implement immutable full refund with audited restock (Phase 5 of 6)

**Date:** 2026-11-29
**Original plan:** ../execution-plan.md
**Prerequisite:** Phase 4 must be COMPLETE — all tests green, all commits created
**Contains tasks:** {T19, T20, T21, T27, T22, T23}
**Unlocks next:** Phase 6

---

## Task List

Total: 6 tasks | Prerequisite phases must be complete before starting

- **T19:** Implement immutable full refund with audited restock [depends: T18,T2] [test-risk] → [tasks/T19-implement-immutable-full-refund-with-audited-restock.md](tasks/T19-implement-immutable-full-refund-with-audited-restock.md)
- **T20:** Add client POS API contract and isolated in-memory dummy/live store [depends: T18,T2] [test-risk] → [tasks/T20-add-client-pos-api-contract-and-isolated-in-memory-dummy-live-store.md](tasks/T20-add-client-pos-api-contract-and-isolated-in-memory-dummy-live-store.md)
- **T21:** Build Kasir transaction entry, lookup, cart and discount UI [depends: T20,T13,T16,T17,T2] → [tasks/T21-build-kasir-transaction-entry-lookup-cart-and-discount-ui.md](tasks/T21-build-kasir-transaction-entry-lookup-cart-and-discount-ui.md)
- **T27:** Verify real refund-to-dashboard restatement [depends: T5,T19] [test-risk] → [tasks/T27-verify-real-refund-to-dashboard-restatement.md](tasks/T27-verify-real-refund-to-dashboard-restatement.md)
- **T22:** Build holds, history, refund and device settings screens [depends: T21,T14,T18,T19,T2] → [tasks/T22-build-holds-history-refund-and-device-settings-screens.md](tasks/T22-build-holds-history-refund-and-device-settings-screens.md)
- **T23:** Implement deterministic USB HID/manual scan and safe optional camera [depends: T21] [test-risk] → [tasks/T23-implement-deterministic-usb-hid-manual-scan-and-safe-optional-camera.md](tasks/T23-implement-deterministic-usb-hid-manual-scan-and-safe-optional-camera.md)

---

## Phase Completion Gate

DONE when ALL of the following:
- Every task in this phase: status DONE
- All tests pass
- All commits created with correct format
- No task has status BLOCKED or NEEDS_CONTEXT

Hand off to Phase 6 ONLY after this gate passes.
