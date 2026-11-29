# Task T1 — Define additive POS foundation and server kill switch

**Phase:** 1
**Depends:** none
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 1: Define additive POS foundation and server kill switch [prereq]

## OBJECTIVE
Steps:
1. Write failing test for: POS schema foundations and write kill switch (`pos_t01_boundary_1`).
   Test file: `apps/api/tests/Feature/PosFoundationTest.php`
   Level: integration
   Test intent: Given preexisting B2B rows, When migrations run on SQLite and PostgreSQL, Then old rows default to source b2b and source/outlet configuration fields exist without changing B2B semantics
   Exercise through: migration runner with seeded legacy DB, or middleware directly with request and callback spy; route verification follows T14.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: old rows default to source b2b and source/outlet configuration fields exist without changing B2B semantics is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t01_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t01_boundary_1` to verify PASS, then refactor while green.

4. Write failing test for: POS writes disabled until explicit cutover (`pos_t01_boundary_2`).
   Test file: `apps/api/tests/Feature/PosFoundationTest.php`
   Level: integration
   Test intent: Given POS writes default disabled, When a POS write is attempted, Then 503 and no writes
   Exercise through: migration runner with seeded legacy DB, or middleware directly with request and callback spy; route verification follows T14.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: 503 and no writes is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t01_boundary_2`
6. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t01_boundary_2` to verify PASS, then refactor while green.

7. Complete task within scope: Implement SQLite/PostgreSQL-compatible additive migration and explicit named outlet scope/technical flag or config, provisioning contract (implementation T4), and default-off `config/pos.php` write gate; verify both migrations in test environment, refactor green, commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 1 define additive pos foundation and server kill switch`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S4,S6,S10, rollback plan; `apps/api/database/migrations/2024_01_04_000000_create_orders_table.php`; `apps/api/app/Models/{Order,Outlet}.php`; `apps/api/app/Services/InvoiceService.php`; `apps/api/tests/Feature/Support/PostgresConcurrencyFeatureCase.php`; Laravel 11.x transaction docs via Context7 (documentation only, runtime behavior unverified).

## WHY THIS APPROACH
Complexity: deep. Justification: shared schema contract and rollout safety precede all POS code.

## SANDWICH CONTEXT
[CRITICAL: Existing B2B records and contracts must remain unchanged; POS writes are rejected by default.]
You are implementing the POS foundation for the approved spec.
Files in scope: `apps/api/database/migrations/2026_11_29_000001_add_pos_foundation.php`, `apps/api/config/pos.php`, `apps/api/app/Http/Middleware/RequirePosWrites.php`, `apps/api/app/Models/Order.php`, `apps/api/app/Models/Outlet.php`, `apps/api/tests/Feature/PosFoundationTest.php`.
Available after: none (prereq).
Architecture rule: additive PostgreSQL/SQLite-compatible schema, no global outlet scope, no schema rollback after POS records exist.
[RESTATE: Existing B2B records and contracts must remain unchanged; POS writes are rejected by default.]

## DELIVERABLE
Given existing orders, When migration runs, Then their source is b2b. Given kill switch off, When POS write is attempted, Then 503 and no mutation.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: safe idempotent configuration; named scope; write-off default; tests both SQLite/PostgreSQL migration behavior.
Must-not-have: B2B lifecycle mutation, Docker changes, POS record destruction rollback.
Open question risks: flag/config implementation and technical outlet provisioning are planning assumptions; report NEEDS_CONTEXT if user-facing behavior changes.
Rollback note: disable menu and server writes; keep historical POS data.
Red flags: generic/global scope; existing-row source ambiguity.

## STOP CONDITIONS
Done when migration/source and kill-switch tests pass. Uncertain when no safe seller outlet can be configured. Escalate on any B2B schema/contract break.
