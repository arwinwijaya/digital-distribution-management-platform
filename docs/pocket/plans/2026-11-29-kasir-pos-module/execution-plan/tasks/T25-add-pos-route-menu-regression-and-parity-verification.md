# Task T25 — Add POS route/menu regression and parity verification

**Phase:** 6
**Depends:** T21, T22, T23, T24
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 25: Add POS route/menu regression and parity verification [depends: T21,T22,T23,T24]

## OBJECTIVE
Steps:
1. Write failing test for: Role tanpa akses (`pos_spec_52`).
   Test file: `apps/web/src/app/kasir/navigation.test.tsx`
   Level: integration
   Test intent: Given user role outlet/supplier/driver/sales / When memanggil endpoint kasir / Then 403 dan menu Kasir tidak tampil di Sidebar
   Exercise through: rendered Sidebar plus HTTP response from companion PosRouteAuthorizationTest.
   Test doubles: session/RBAC fixture and HTTP transport only.
   Expected RED: 403 dan menu Kasir tidak tampil di Sidebar is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
2. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_52`
3. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_52` to verify PASS, then refactor while green.

4. Write failing test for: Menu tampil sesuai RBAC (`pos_spec_53`).
   Test file: `apps/web/src/app/kasir/navigation.test.tsx`
   Level: integration
   Test intent: Given admin dengan kasir=edit / Then Sidebar menampilkan Kasir dengan 4 sub-menu sesuai izin
   Exercise through: rendered Sidebar with actual menu resolver.
   Test doubles: session fixture only.
   Expected RED: Sidebar menampilkan Kasir dengan 4 sub-menu sesuai izin is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
5. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_53`
6. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_53` to verify PASS, then refactor while green.

7. Write failing test for: Pengaturan tidak dapat dipakai tanpa izin (`pos_spec_64`).
   Test file: `apps/web/src/app/kasir/navigation.test.tsx`
   Level: integration
   Test intent: Given a user with kasir access but no kasir_settings:edit / When opening settings by direct URL or navigation / Then controls are absent, options cannot write browser preferences, and any server settings writer (if present) returns 403
   Exercise through: rendered Sidebar, route guard and settings page.
   Test doubles: session fixture only.
   Expected RED: settings route/control is not capability-gated yet.
8. Run test — verify FAIL: `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_64`
9. Implement only this scenario slice; rerun `cd apps/web && npx jest src/app/kasir/navigation.test.tsx --runInBand -t pos_spec_64` to verify PASS, then refactor while green.

10. Write failing test for: POS rejects stale JWT (`pos_stale_jwt`).
   Test file: `apps/api/tests/Feature/PosRouteAuthorizationTest.php`
   Level: integration
   Test intent: Given a stale JWT / When requesting any protected POS route / Then auth rejects without persisted effects
   Exercise through: the Laravel HTTP entry point and database.
   Test doubles: none for database, business logic or middleware; fake only external messaging for notification tests.
   Expected RED: auth rejects without persisted effects is not guaranteed before this slice; require a failed observable assertion (not a missing import, fixture or skipped test).
11. Run test — verify FAIL: `cd apps/api && php artisan test --filter=pos_stale_jwt`
12. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_stale_jwt` to verify PASS, then refactor while green.

13. Complete task within scope: Implement permission-aware Sidebar with Transaksi, Tertahan, Riwayat and Pengaturan Perangkat; finance read-only sees Riwayat; settings requires kasir_settings:edit. Keep settings device/user-scoped in browser, do not add a settings API unless it has a spec-backed need. Verify every server endpoint uses auth:api, reject.stale_jwt, appropriate rbac middleware and server-side feature gate on writes; add contract regression only for newly introduced routes. Run focused API/web tests and commit.  Run the focused and affected legacy suites; commit `feat(pos): implement task 25 add pos routemenu regression and parity verification`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S10-S12; `apps/api/routes/api.php`, RBAC middleware/tests; FE Sidebar and dummy RBAC parity tests.

## WHY THIS APPROACH
Complexity: standard. Justification: cross-layer RBAC contract needs independent integration verification.

## SANDWICH CONTEXT
[CRITICAL: every POS server operation enforces API-side auth, feature gate and granular permission.]
You are verifying POS authorization and navigation.
Files in scope: `apps/api/routes/api.php`, `apps/web/src/components/Sidebar.tsx`, `apps/web/src/app/kasir/layout.tsx`, `apps/web/src/app/kasir/settings/page.tsx`, `apps/web/src/app/kasir/navigation.test.tsx`, `apps/api/tests/Feature/PosRouteAuthorizationTest.php`.
Available after: T21,T22,T23,T24.
Architecture rule: frontend cannot substitute for server authorization.
[RESTATE: every POS server operation enforces API-side auth, feature gate and granular permission.]

## DELIVERABLE
Given each role/path, When request/navigation occurs, Then only assigned capability appears or succeeds.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: unauthorized tests before payload validation; stale JWT, read/edit/granular permissions.
Must-not-have: B2B role expansion.
Open question risks: current auth middleware is known; test legacy behavior.
Rollback note: hide menu + reject writes.

## STOP CONDITIONS
Done when route matrix and FE nav tests pass.
