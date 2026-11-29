# Task T4 — Protect the technical seller outlet across selectors, deletion and outlet logic

**Phase:** 1
**Depends:** T2
**Source plan:** ../../execution-plan.md

---

### Pocket Packet

### Task 4: Protect the technical seller outlet across selectors, deletion and outlet logic [depends: T2] [test-risk]

## OBJECTIVE
Steps:
1. Write failing test for: Outlet POS di daftar outlet (`pos_spec_56`).
   Test file: `apps/api/tests/Feature/PosTechnicalOutletTest.php`
   Level: integration
   Test intent: Given a registered technical seller with canonical POS ledger rows and an ordinary control outlet / When authorized admin queries selectors, attempts `Outlet::delete()` for the seller, and attempts direct database deletion for the seller / Then HTTP selectors omit the seller, both deletion attempts are rejected while the seller and its Order, Invoice and Payment rows remain identical, and ordinary B2B outlet deletion retains its existing behavior.
   Exercise through: Laravel HTTP selector routes for visibility; separately call the Eloquent delete path and issue direct SQL deletion in rollback-isolated database tests to verify model and database-level protection. Persist named fixtures and compare seller/ledger snapshots after each attempt. Use only the canonical ledger tables and the restrictive seller registration from this packet; do not reference the future `PosSale` table. Run the identical assertions against SQLite and PostgreSQL.
   Test doubles: none for authorization, model deletion, foreign keys or database. Use canonical ledger fixtures; no nonexistent DELETE HTTP route and no mocked persistence.
   Expected RED: prior to seller-specific protection the selector exposes the seller and/or its model/SQL delete is not rejected, allowing the seller or linked POS ledger to be removed; keep selector, model-delete and SQL-delete datasets independently assertable.
2. Run test — verify FAIL on SQLite: `cd apps/api && php artisan test --filter=pos_spec_56`; require that the selector, model-delete and raw-delete datasets execute and fail on their behavioral assertions.
3. Implement only this scenario slice; rerun `cd apps/api && php artisan test --filter=pos_spec_56` to verify PASS on SQLite, then refactor while green. Also run `cd apps/api && vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite Feature --filter=pos_spec_56`; require the same deletion datasets to execute against PostgreSQL with zero skips.

4. Complete task within scope: Add explicit named scope/shared nontechnical-outlet validation rule (no global scope); hide in AdminOutlet/SalesOutlet/AI selectors, StoreSalesOrderRequest, CreditLimitController, StoreRecommendationActionRequest, territory assignment, measurement, marketplace/public listing; Protect only the technical seller with a restrictive FK to the registered seller plus a model guard; do not rewrite ordinary B2B outlet cascades. Outlet phone is required in schema: use a reserved non-contact sentinel only if verified safe and never resolve it as a recipient; otherwise report NEEDS_CONTEXT. No territory or real phone. Run the focused and affected legacy suites; commit `feat(pos): implement task 4 protect the technical seller outlet across selectors deletion and outlet logic`.

## REFERENCES LOADED
`docs/pocket/spec/2026-11-29-kasir-pos-module/kasir-pos-spec.md` (named rules/scenarios below).
Spec S6,S10; `apps/api/app/Models/Outlet.php`; preflight consumer audit; `apps/api/app/Http/Controllers/{AdminOutletController,SalesOutletController,AIController,CreditLimitController,TerritoryController,MeasurementController,MarketplaceController}.php`; `apps/api/app/Http/Requests/{StoreSalesOrderRequest,StoreRecommendationActionRequest}.php`; outlet FK migrations.

## WHY THIS APPROACH
Complexity: deep. Justification: outlet semantics are spread across selectors, writes and cascade constraints.

## SANDWICH CONTEXT
[CRITICAL: POS seller outlet is infrastructure, not a buyer or analytics/credit entity.]
You are implementing technical outlet protection.
Files in scope: `apps/api/database/migrations/2026_11_29_000003_protect_pos_seller.php`, `apps/api/app/Console/Commands/ProvisionPosSeller.php`, `apps/api/app/Rules/NonTechnicalOutlet.php`, `apps/api/app/Models/Outlet.php`, `apps/api/app/Http/Controllers/AdminOutletController.php`, `apps/api/app/Http/Controllers/SalesOutletController.php`, `apps/api/app/Http/Controllers/AIController.php`, `apps/api/app/Http/Controllers/CreditLimitController.php`, `apps/api/app/Http/Controllers/TerritoryController.php`, `apps/api/app/Http/Controllers/MarketplaceController.php`, `apps/api/app/Http/Requests/StoreSalesOrderRequest.php`, `apps/api/app/Http/Requests/StoreRecommendationActionRequest.php`, `apps/api/tests/Feature/PosTechnicalOutletTest.php`.
Available after: T2 (transitively T1).
Architecture rule: named scope/rule only; no global scope that breaks validation or POS access. The test creates canonical source=pos Order, Invoice and Payment rows against the seller; use those existing POS-linked rows to prove the seller restriction protects history without depending on future PosSale schema.
[RESTATE: POS seller outlet is infrastructure, not a buyer or analytics/credit entity.]

## DELIVERABLE
Given technical outlet, When any buyer/selector/assignment path uses it, Then absent or rejected. When deletion is attempted, Then blocked while POS history exists.

Format: DONE | DONE_WITH_CONCERNS | NEEDS_CONTEXT | BLOCKED

## QUALITY BAR
Must-have: SQLite/PostgreSQL delete guard parity; exclude from marketplace/public and territories; no territory or phone.
Must-not-have: hide real outlets or use buyer outlet as orders.outlet_id.
Open question risks: technical outlet identity flag/config is an assumption; report if existing outlet model cannot safely represent.
Rollback note: preserve seller outlet and all history.

## STOP CONDITIONS
Done when selector, validation, assignment and deletion tests pass. Escalate on unsafe cascade semantics.
