# Kasir / POS Module — Exclude POS from measurement; preserve credit service (Phase 3 of 6)

**Date:** 2026-11-29
**Original plan:** ../execution-plan.md
**Prerequisite:** Phase 2 must be COMPLETE — all tests green, all commits created
**Contains tasks:** {T10, T11, T12}
**Unlocks next:** Phase 4

---

## Task List

Total: 3 tasks | Prerequisite phases must be complete before starting

- **T10:** Exclude POS from measurement; preserve credit service [depends: T4] [test-risk] → [tasks/T10-exclude-pos-from-measurement-preserve-credit-service.md](tasks/T10-exclude-pos-from-measurement-preserve-credit-service.md)
- **T11:** Preserve POS demand in global stock planning [depends: T3] [test-risk] → [tasks/T11-preserve-pos-demand-in-global-stock-planning.md](tasks/T11-preserve-pos-demand-in-global-stock-planning.md)
- **T12:** Isolate reminders and outbound outlet broadcasts from POS [depends: T3,T4] [test-risk] → [tasks/T12-isolate-reminders-and-outbound-outlet-broadcasts-from-pos.md](tasks/T12-isolate-reminders-and-outbound-outlet-broadcasts-from-pos.md)

---

## Phase Completion Gate

DONE when ALL of the following:
- Every task in this phase: status DONE
- All tests pass
- All commits created with correct format
- No task has status BLOCKED or NEEDS_CONTEXT

Hand off to Phase 4 ONLY after this gate passes.
