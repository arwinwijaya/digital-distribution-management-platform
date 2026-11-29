# Kasir / POS Module — Isolate POS in dashboard aggregates and add additive source split (Phase 2 of 6)

**Date:** 2026-11-29
**Original plan:** ../execution-plan.md
**Prerequisite:** Phase 1 must be COMPLETE — all tests green, all commits created
**Contains tasks:** {T5, T6, T7, T8, T9}
**Unlocks next:** Phase 3

---

## Task List

Total: 5 tasks | Prerequisite phases must be complete before starting

- **T5:** Isolate POS in dashboard aggregates and add additive source split [depends: T3,T4] [test-risk] → [tasks/T5-isolate-pos-in-dashboard-aggregates-and-add-additive-source-split.md](tasks/T5-isolate-pos-in-dashboard-aggregates-and-add-additive-source-split.md)
- **T6:** Exclude POS invoices from receivables and collection metrics [depends: T3] [test-risk] → [tasks/T6-exclude-pos-invoices-from-receivables-and-collection-metrics.md](tasks/T6-exclude-pos-invoices-from-receivables-and-collection-metrics.md)
- **T7:** Filter geographic and outlet-scoring analytics from POS [depends: T4] [test-risk] → [tasks/T7-filter-geographic-and-outlet-scoring-analytics-from-pos.md](tasks/T7-filter-geographic-and-outlet-scoring-analytics-from-pos.md)
- **T8:** Exclude POS from sales-performance and outlet segmentation [depends: T4] [test-risk] → [tasks/T8-exclude-pos-from-sales-performance-and-outlet-segmentation.md](tasks/T8-exclude-pos-from-sales-performance-and-outlet-segmentation.md)
- **T9:** Exclude POS from forecast and recommendation projections [depends: T4] [test-risk] → [tasks/T9-exclude-pos-from-forecast-and-recommendation-projections.md](tasks/T9-exclude-pos-from-forecast-and-recommendation-projections.md)

---

## Phase Completion Gate

DONE when ALL of the following:
- Every task in this phase: status DONE
- All tests pass
- All commits created with correct format
- No task has status BLOCKED or NEEDS_CONTEXT

Hand off to Phase 3 ONLY after this gate passes.
