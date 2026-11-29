# Task T24 — Document future printer integration boundary

**Phase:** 6
**Depends:** T22
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 24: Document future printer integration boundary [depends: T22] [no-tdd — structural task]

## OBJECTIVE
1. Write `docs/printer-integration.md` describing future browser receipt integration, approved integration seam, supported widths/data source, security/privacy, and explicitly excluded direct ESC/POS/local service/hardware management.
2. Verify links and scope: `rg -n "ESC/POS|58|80|invoice" docs/printer-integration.md`.
3. Commit: `docs(pos): document printer integration boundary`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S7,S12; `apps/web/src/app/kasir/receipt-print.css`; Invoice/PDF contract.

## WHY THIS APPROACH
Complexity: lightweight. Justification: documentation-only nonbehavioral task.

## SANDWICH CONTEXT
[CRITICAL: do not implement or promise local printer hardware support.]
You are documenting a future integration seam.
Files in scope: `docs/printer-integration.md`.
Available after: T22.
Architecture rule: current printing is browser print/PDF only.
[RESTATE: do not implement or promise local printer hardware support.]

## DELIVERABLE
Given future implementer, When document read, Then supported browser print boundary and exclusions are clear.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
[no-tdd — structural task]
Must-have: no direct printer integration implementation.
Must-not-have: ESC/POS, local service or device management in scope.
Open question risks: none.
Rollback note: doc may be revised without data impact.

## STOP CONDITIONS
Done when document exists and link/scope check passes.
