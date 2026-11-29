# Kasir / POS Module — Document future printer integration boundary (Phase 6 of 6)

**Date:** 2026-11-29
**Original plan:** ../execution-plan.md
**Prerequisite:** Phase 5 must be COMPLETE — all tests green, all commits created
**Contains tasks:** {T24, T25, T26, T28}
**Unlocks next:** All phases complete — proceed to final validation

---

## Task List

Total: 4 tasks | Prerequisite phases must be complete before starting

- **T24:** Document future printer integration boundary [depends: T22] [no-tdd — structural task] → [tasks/T24-document-future-printer-integration-boundary.md](tasks/T24-document-future-printer-integration-boundary.md)
- **T25:** Add POS route/menu regression and parity verification [depends: T21,T22,T23,T24] → [tasks/T25-add-pos-route-menu-regression-and-parity-verification.md](tasks/T25-add-pos-route-menu-regression-and-parity-verification.md)
- **T26:** Prove POS concurrency, rollback and numbering on PostgreSQL [depends: T15,T16,T19,T25] [test-risk] → [tasks/T26-prove-pos-concurrency-rollback-and-numbering-on-postgresql.md](tasks/T26-prove-pos-concurrency-rollback-and-numbering-on-postgresql.md)
- **T28:** Verify acceptance and report operator readiness [depends: T26,T27,T5,T6,T7,T8,T9,T10,T11,T12,T18,T19,T25] [test-risk] → [tasks/T28-verify-acceptance-and-report-operator-readiness.md](tasks/T28-verify-acceptance-and-report-operator-readiness.md)

---

## Phase Completion Gate

DONE when ALL of the following:
- Every task in this phase: status DONE
- All tests pass
- All commits created with correct format
- No task has status BLOCKED or NEEDS_CONTEXT

Hand off to (none — all phases complete) ONLY after this gate passes.
