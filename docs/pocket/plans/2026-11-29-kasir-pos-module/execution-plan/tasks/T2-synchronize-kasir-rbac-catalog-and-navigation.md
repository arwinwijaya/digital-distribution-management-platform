# Task T2 — Synchronize Kasir RBAC catalog and navigation

**Phase:** 1
**Depends:** T1
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 2: Synchronize Kasir RBAC catalog and navigation [depends: T1]

## OBJECTIVE
Steps:
1. Write failing test for: POS RBAC matrix mirrors canonical catalog and defaults (`pos_t02_boundary_1`).
   Test file: `apps/api/tests/Feature/RbacPosCatalogTest.php`
   Level: unit
   Test intent: Given five new keys, When seeder/matrix is evaluated, Then admin/owner have intended edit, finance read history only, others none, with old keys unchanged and count assertions reconciled
   Exercise through: RBAC migration/seeder and real matrix endpoint.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: admin/owner have intended edit, finance read history only, others none, with old keys unchanged and count assertions reconciled is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_t02_boundary_1`
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_t02_boundary_1` to verify PASS, then refactor while green.

4. Write failing test for: Dummy RBAC list and sidebar match POS permissions (`pos_t02_boundary_2`).
   Test file: `apps/web/src/dummy/rbac.test.ts`
   Level: unit
   Test intent: Given roles and menu keys, When FE matrix/sidebar renders, Then 25 existing keys plus POS five keys align and only allowed users see four Kasir submenus
   Exercise through: the real dummy role permission resolver.
   Test doubles: stub API at transport only and browser media/print as applicable; keep store real.
   Expected RED: 25 existing keys plus POS five keys align and only allowed users see four Kasir submenus is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/dummy/rbac.test.ts --runInBand -t pos_t02_boundary_2`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/dummy/rbac.test.ts --runInBand -t pos_t02_boundary_2` to verify PASS, then refactor while green.

7. Complete task within scope: Update MenuDefinition, RbacMatrixSeeder, count/parity tests, FE MENU_KEYS and dummy permissions (Sidebar implementation T25); five keys are `kasir`, `kasir_discount`, `kasir_verify`, `kasir_refund`, `kasir_settings`. Admin/owner edit all; finance read base only. Verify green and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 2 synchronize kasir rbac catalog and navigation`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S10; `apps/api/app/Models/MenuDefinition.php`; `apps/api/database/seeders/RbacMatrixSeeder.php`; `apps/api/tests/Feature/RbacAiActionsCatalogTest.php`; `apps/web/src/dummy/rbac.ts`, `apps/web/src/dummy/rbac.test.ts`; `apps/web/src/components/Sidebar.tsx`, `Sidebar.test.tsx`.

## WHY THIS APPROACH
Complexity: standard. Justification: backend/FE catalog and existing parity assertions must remain synchronized.

## SANDWICH CONTEXT
[CRITICAL: API authorization is authoritative; frontend visibility never grants access.]
You are implementing Kasir RBAC for the approved spec.
Files in scope: `apps/api/app/Models/MenuDefinition.php`, `apps/api/database/seeders/RbacMatrixSeeder.php`, `apps/api/database/migrations/2026_11_29_000002_provision_pos_rbac.php`, `apps/api/tests/Feature/RbacAiActionsCatalogTest.php`, `apps/api/tests/Feature/RbacFieldOpsCatalogTest.php`, `apps/api/tests/Feature/RbacMatrixEndpointTest.php`, `apps/api/tests/Feature/RbacTestInfraTest.php`, `apps/web/src/dummy/rbac.ts`, `apps/api/tests/Feature/RbacPosCatalogTest.php`, `apps/web/src/dummy/rbac.test.ts`.
Available after: T1.
Architecture rule: preserve existing access levels and no role enum changes.
[RESTATE: API authorization is authoritative; frontend visibility never grants access.]

## DELIVERABLE
Given finance, When accessing Kasir, Then history only. Given unprivileged role, Then no menu/API access.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: five keys, exact defaults, reconcile 24/25 comments/tests and derive expected non-none cells from named permissions rather than a stale fixed total.
Must-not-have: new role, UI-only authorization.
Open question risks: none beyond approval assumptions in overview.
Rollback note: hide menu and deny writes server-side.

## STOP CONDITIONS
Done when API/FE parity tests pass (Sidebar in T25). Escalate if existing access changes.
