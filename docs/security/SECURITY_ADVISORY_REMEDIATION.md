# Security advisory remediation (Checkpoint E.1)

Status as of 2026-12-05. Scope: dependency advisories reported by `composer audit` (PHP, `apps/api`) and `npm audit` (Node, repository root). **Nothing here claims that all advisories are resolved.** The framework advisories are *not* resolved in the repository: they need a Laravel major upgrade (BD-10, owner decision, PENDING). Compensating validation was added, the applicability of every advisory was analysed, and the upgrade was proven feasible in a scratch clone.

## 1. Sources and method

- `composer audit --locked` (Packagist security advisory database) for the exact lock file; each advisory enriched from the GitHub Advisory Database (`gh api advisories/<GHSA>`: severity, CVSS, vulnerable range, first patched version, description). Raw outputs are kept outside the repository (scratchpad) and summarized below.
- `npm audit` / `npm audit --omit=dev` for the Node workspace.
- Applicability: read-only static analysis of `apps/api` (app, routes, config, views, database), `docker/*` and the vendor code of each vulnerable path, by a reviewer agent; a human should spot-check the verdicts that rest on configuration (TrustProxies, debug mode).
- Upgrade feasibility: scratch clone outside the repository (`composer require laravel/framework:^12.75 --with-all-dependencies`), then the PostgreSQL parity and concurrency suites.
- Official release notes: the Laravel 12 upgrade guide from the `laravel/docs` repository (branch `12.x`; the website returned HTTP 403 to the fetch tool, so the Markdown source on GitHub was used).

## 2. Dependency facts

| Item | Value |
|---|---|
| Package | `laravel/framework`, **direct, production** dependency (`composer.json`: `^11.0`) |
| Installed | v11.56.1 |
| Advisory records | 27 in `composer audit` = **26 distinct advisories** (GHSA-5vg9-5847-vvmq and CVE-2026-48019 are the same issue reported twice) |
| Affected range | every 11.x release; the fixed ranges exist only in 12.x and 13.x (`>=12.74.0` or `>=13.44.1` covers all 26; the highest minimum on the 12 line is 12.74.0) |
| Severity (CVSS from GitHub) | 3 high (7.5, 7.5, 8.9), 19 medium, 4 low (26 distinct advisories, GitHub Advisory Database severity) |
| Other PHP packages | no advisories reported for any other locked package |
| Node, production dependencies | **0 advisories** (`npm audit --omit=dev`) |
| Node, development dependencies | 13 before remediation (2 critical, 4 high, 7 moderate); **2 after** (see section 6) |

## 3. Per-advisory disposition (laravel/framework)

Legend: NOT USED = the vulnerable feature is not used by the application; USED - NOT EXPLOITABLE = used but the exploit conditions are not met (reason in the evidence); USED - POTENTIALLY EXPLOITABLE = reachable with some impact. File:line evidence for each row is in the analysis working paper (`advisory-applicability.md`, scratchpad) and is summarized in section 4.

| # | Advisory (GHSA / CVE) | Severity (CVSS) | Vulnerable range | Fixed in | Feature | Applicability | Exposure | Resolution |
|---|---|---|---|---|---|---|---|---|
| 1 | GHSA-c25c-x5r7-2v5m / CVE-2026-142610 | high / 7.5 | <12.74.0; 13.0.0-<13.44.1 | 12.74.0 / 13.44.1 | `multiple_of`, and `gt/gte/lt/lte` against ANOTHER FIELD | NOT USED | none | Keep the invariant: never add `gt/lt:<field>` or `multiple_of` on unbounded numerics without a preceding `bail/min/max`. Fixed by upgrade. |
| 2 | GHSA-ww2c-pqp9-rvrq / CVE-2026-142622 | low / 3.1 | <12.53.0 | 12.53.0 | `/broadcasting/auth` (Pusher/Reverb) | NOT USED | none | None needed. |
| 3 | GHSA-ch34-gjmh-c4hp / CVE-2026-142637 | medium / 4.8 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `Rule::exists/unique(...)->where(scalar)` with user-influenced value | USED - NOT EXPLOITABLE (no user-influenced scope value) | n/a | Fixed by upgrade; no code change. Keep closure form for any future user-scoped rule. |
| 4 | GHSA-h84h-g58v-xg2h / CVE-2026-142644 | medium / 5.3 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `decimal:` rule | USED - POTENTIALLY EXPLOITABLE | `POST /api/payments`: any authenticated outlet/finance/admin, and outlet registration is public, so effectively anyone after one register call. Others: admin/platform_owner (POS checkout also behind `pos.writes`, `POS_WRITES_ENABLED`). | In-app: bound the value first (see section 2). Long-term: upgrade. |
| 5 | GHSA-h2hg-mfj4-rg7q / CVE-2026-142649 | medium / 5.3 | <12.67.0; 13.0.0-<13.26.0 | 12.67.0 / 13.26.0 | `in`, `Rule::in`, `not_in` | USED - POTENTIALLY EXPLOITABLE (low impact, admin only) | `PATCH /api/admin/settings`, `rbac:kasir_settings:edit` (admin/platform_owner) | Replace with strict check (section 2). Fixed by upgrade. |
| 6 | GHSA-wwq3-m3j5-wv66 / CVE-2026-142643 | medium / 5.3 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `exists`/`unique` on string columns | USED - NOT EXPLOITABLE (PostgreSQL) | n/a | None. Do not move to MySQL without upgrading. |
| 7 | GHSA-f3ph-5p6j-34xr / CVE-2026-142624 | medium / 6.5 | <12.72.0; 13.0.0-<13.43.0 | 12.72.0 / 13.43.0 | `sometimes` on a nested/wildcard attribute | USED - POTENTIALLY EXPLOITABLE (low impact) | `PATCH` delivery status: authenticated admin/sales/driver/finance-with-delivery (`UpdateDeliveryStatusRequest.php:12-15`, plus `canMutate`) | Drop the redundant `sometimes` (section 2). Fixed by upgrade. |
| 8 | GHSA-cgwv-q695-mj8g / CVE-2026-142623 | medium / 5.3 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `JsonSchema::fromArray` / `Deserializer` | NOT USED | none | None. |
| 9 | GHSA-hv67-wfqj-w9xv / CVE-2026-142642 | medium / 5.4 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `ComponentAttributeBag::merge/prepends` | NOT USED | none | None. |
| 10 | GHSA-hxc4-wvjf-r59p / CVE-2026-142641 | medium / 5.3 | <12.73.0; 13.0.0-<13.43.0 (description says 13.x behavior) | 12.73.0 / 13.43.0 | `Request::all()` precedence of text input vs file | USED - NOT EXPLOITABLE in 11.56.1 | Admin (logo), driver/admin (POD) | Re-verify with a regression test after any framework upgrade. |
| 11 | GHSA-9966-43cq-4mpr / CVE-2026-142638 | medium / 4.2 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `<x-dynamic-component>` | NOT USED | none | None. |
| 12 | GHSA-gvpq-g4gw-8p4x / CVE-2026-142648 | medium / 4.9 | <12.67.0; 13.0.0-<13.26.0 | 12.67.0 / 13.26.0 | local disk `serve` + temporary (upload) URLs | USED (disk `serve=true`) - NOT EXPLOITABLE | none | None. Consider `'serve' => false` on the private `local` disk if no one needs it. |
| 13 | GHSA-cvfq-f547-rv2g / CVE-2026-142625 | medium / 5.3 | <12.72.0; 13.0.0-<13.43.0 | 12.72.0 / 13.43.0 | `email` rule + PHP `intl` | USED - POTENTIALLY EXPLOITABLE | PUBLIC unauthenticated (`/auth/register`, `/auth/login`) | In-app `bail\/max:254\/email` (section 2); nginx body cap; long-term upgrade. |
| 14 | GHSA-hmj2-jgmw-v4m4 / CVE-2026-142650 | medium / 5.9 | <12.67.0; 13.0.0-<13.24.0 | 12.67.0 / 13.24.0 | user-influenced JSON path (`col->path`) in builder APIs | NOT USED | none | Keep the rule: never pass request data as a column name or JSON path. Fixed by upgrade. |
| 15 | GHSA-559m-v249-7qw2 / CVE-2026-142635 | medium / 6.5 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `TrustProxies` default (no proxies configured) | USED - NOT EXPLOITABLE (nginx overwrites forwarding headers) | would be public, but not controllable | Keep nginx as the only ingress. Risk returns if php-fpm is ever exposed directly or nginx config is bypassed (e.g. `php artisan serve` in a shared environment). |
| 16 | GHSA-5xc4-gpwg-p8wq / CVE-2026-142626 | low / 3.1 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `Markdown::withSecuredEncoding()` in mail | NOT USED | none | None. |
| 17 | GHSA-6pxv-c29g-cc5h / CVE-2026-142634 | medium / 5.3 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | `$guarded` blacklist + set-mutator + mass-assign of raw input | NOT USED | none | None; keep `$fillable`. |
| 18 | GHSA-vfxr-r8f8-gfmp / CVE-2026-142636 | medium / 6.8 | <12.73.0 | 12.73.0 | Sanctum guard evaluated in relation definition | NOT USED | none | Optional: remove `laravel/sanctum` (unused) to shrink surface. |
| 19 | GHSA-v5ch-g375-82r6 / CVE-2026-142645 | medium / 4.8 | <12.72.0; 13.0.0-<13.41.0 | 12.72.0 / 13.41.0 | `signed` middleware / temporary signed URLs | NOT USED | none | None. |
| 20 | GHSA-6rv8-qj5v-p8ch / CVE-2026-142647 | medium / 4.8 | <12.72.0; 13.0.0-<13.41.0 | 12.72.0 / 13.41.0 | `signedRoute`/`temporarySignedRoute` with request-derived array | NOT USED | none | None. |
| 21 | GHSA-cq3g-fj94-c8p3 / CVE-2026-142611 | medium / 5.4 | <12.73.0; 13.0.0-<13.43.0 | 12.73.0 / 13.43.0 | wildcard rules with `{"": {...}}` | USED - NOT EXPLOITABLE (static analysis; test recommended) | authenticated (outlet/sales/admin) | Add a feature test sending `{"items":{"":{...}}}`; fixed by upgrade. |
| 22 | GHSA-8h64-cpq2-9h2g / CVE-2026-142612 | high / 7.5 | <12.74.0; 13.0.0-<13.38.0 | 12.74.0 / 13.38.0 | JSON request parsing/handling (mechanism not disclosed) | USED - POTENTIALLY EXPLOITABLE (vector NOT VERIFIED) | PUBLIC unauthenticated | In-app size/depth guard + nginx limits (section 2); upgrade to >=12.74.0 is the real fix. |
| 23 | GHSA-63hm-g96r-2m2q / CVE-2026-128083 | low / n.a. | <12.71.0; 13.0.0-<13.40.0 | 12.71.0 / 13.40.0 | `Concurrency::run()` | NOT USED | none | None. |
| 24 | GHSA-jh5r-qr3c-85q8 / CVE-2026-102279 | low / 3.1 | <12.69.0; 13.0.0-<13.30.0 | 12.69.0 / 13.30.0 | debug exception page (`APP_DEBUG=true`) | USED (dev only) - NOT EXPLOITABLE with APP_DEBUG=false | none in prod/UAT compose | Guard: assert `APP_DEBUG=false` in the UAT/prod deploy check; never expose the dev compose. |
| 25 | GHSA-crmm-hgp2-wgrp / none | medium / 4.2 | <12.61.1; 13.0.0-<13.12.0 | 12.61.1 / 13.12.0 | local disk `temporaryUrl` | NOT USED | none | None. |
| 26 | GHSA-5vg9-5847-vvmq (= CVE-2026-48019 row) / CVE-2026-48019 | high / 8.9 | <12.60.0; 13.0.0-<=13.9.0 (CVE row also lists 9.x-11.x) | 12.60.0 / 13.10.0 | `email` rule feeding Symfony Mailer/Mime | USED (validation rule) - NOT EXPLOITABLE (no outbound email) | n/a | Do not introduce email sending (password reset, invoices by email) on 11.x without upgrading or without a strict `email:filter`+no-control-character check. |

Counts: **NOT USED 13; USED - NOT EXPLOITABLE 8; USED - POTENTIALLY EXPLOITABLE 5** (GHSA-8h64 JSON DoS, GHSA-cvfq email DoS, GHSA-h84h decimal DoS, GHSA-f3ph nested `sometimes`, GHSA-h2hg loose `in`); NOT VERIFIED as a class: 0. These are static-analysis verdicts (about 90% confidence where they rest on explicit vendor code or configuration; medium for the empty-array-key case, which was reasoned and not run).

## 4. Exposure notes that matter

- No integrity or confidentiality advisory is reachable in this code base (SQL injection in the PostgreSQL grammar needs user-influenced JSON paths, mass assignment needs `$guarded` while all 50 models use `$fillable`, signed URLs and Sanctum are unused, no Blade components, no outbound email).
- What remains is **availability**: GHSA-8h64 (JSON body, high 7.5, public and unauthenticated; the trigger is undisclosed), GHSA-cvfq (email validation with oversized Unicode domains, public), GHSA-h84h (`decimal` regex, reachable by self-registered outlet users because `/auth/register` creates an active outlet with payment rights).
- Compensating controls already present: API throttle (60/min per user or IP), login limiter, nginx body limit 25 MB, `memory_limit` 256M, `APP_DEBUG=false` in the compose files, nginx overwrites forwarding headers. Not present: nginx `limit_req`, an explicit php-fpm pool size (the image default applies; the effective value is NOT VERIFIED).
- Facts to re-check on any real host: `.env` overrides of `APP_DEBUG` and `TRUSTED_PROXIES`, any extra proxy in front of nginx.

## 5. Changes made in this checkpoint (repository, uncommitted until reviewed)

Compensating validation that keeps accepted values unchanged and bounds input **before** the vulnerable rule runs (test `tests/Feature/AdvisoryHardeningValidationTest.php`: RED 4/4 before, GREEN 4/4 after):

| Advisory | Change |
|---|---|
| GHSA-cvfq-f547-rv2g (email DoS) | `bail` and `max:255` before `email` in `RegisterOutletRequest`, `AuthController::login`, `UpdateProfileRequest` (login previously had no length bound) |
| GHSA-h84h-g58v-xg2h (decimal DoS) | `bail` plus a bounded linear `regex` before `decimal` in `StorePaymentRequest`, `PosCheckoutRequest` (amount received), `SetCreditLimitRequest`, `UpdateSettingsRequest` (fixed delivery fee); a 200,000-digit string is rejected in well under a second |
| GHSA-f3ph-5p6j-34xr (nested `sometimes`) | `sometimes` removed from `proof_of_delivery.photo_url` and `.signature_url` in `UpdateDeliveryStatusRequest` (absent keys are still skipped) |
| GHSA-h2hg-mfj4-rg7q (loose `in`) | strict closure rule for `receipt_default_paper` in `UpdateSettingsRequest` (`'080'` no longer passes as `'80'`) |

Not done (needs the owner or an infrastructure change): an early JSON size and depth guard, nginx `limit_req` for `/api/auth/*` and the webhook, a smaller `client_max_body_size` for `/api/` with larger limits only on upload routes, explicit php-fpm sizing. These are recommended compensating controls for GHSA-8h64 and are listed in the backlog; they change production configuration and must be tested under load first.

## 6. Node dependency remediation

- `npm audit --omit=dev`: 0 vulnerabilities (production dependencies are clean).
- Development-only advisories (13): `npm audit fix` without `--force` removed 11 (`cross-spawn`, `handlebars`, `minimatch`, `ws`, `zod`, the `@typescript-eslint` chain) by compatible lockfile updates; `eslint` was moved to `^9.39` because `eslint-config-next` 16 requires it (see `docs/quality/STATIC_ANALYSIS.md`). No `--force`, no constraint was loosened to hide a finding.
- **Remaining (2, dev-only): `@playwright/test` `~1.48` / `playwright` (high)**: the advisory concerns downloading browsers without verifying the TLS certificate during `playwright install`. It affects only developer and CI machines that install browsers, not the deployed application. Fix is `1.65.2` (a large minor jump that changes the browser binaries and may affect the E2E harness). Recommendation: upgrade in a dedicated change with a full E2E run; until then install browsers only on trusted networks. Classified: accepted dev-only risk, non-blocking, not silently ignored.
- After the change: `tsc` passes, ESLint 0 errors / 199 warnings (baseline), Jest and build are covered by the consolidated regression (section 8).

## 7. BD-10: upgrade impact analysis (Laravel 11.56.1 -> 12.x)

Not applied to the repository. Evidence from the scratch clone (base commit `aa6ca2c` plus nothing else):

- `composer require laravel/framework:^12.75 --with-all-dependencies` **resolved** with the current constraints (PHP ^8.2, `tymon/jwt-auth` 2.3, `spatie/*`, `barryvdh/laravel-dompdf`, `laravel/sanctum`): 16 package updates and 2 new polyfills; `laravel/framework` v12.75.0; `composer audit --locked` afterwards: **"No security vulnerability advisories found"** (all 26 cleared).
- Official guide (`laravel/docs` 12.x `upgrade.md`): estimated upgrade time 5 minutes; changes listed with likelihood of impact: dependency versions (high), Carbon 3 (low; already 3.x installed), Concurrency result index mapping (low), container default-value resolution (low), multi-schema database inspecting (low), models and UUIDv7 (medium), nested array request merging (low), route precedence (low), local filesystem default root (low), `image` validation excludes SVG (low). Mapping to this application: no `HasUuids` model, no `Schema::getTables/getColumns` calls, the local disk root is set explicitly, `image` is used only with `mimes:jpg,jpeg,png,webp` (no SVG), Concurrency is not used. Nested request merging, route precedence and container resolution were not individually assessed.
- Test evidence on Laravel 12.75.0 (scratch clone): see section 8. Impact on the repository is **not** established until the repository itself is upgraded and the full regression is run.
- Recommendation: schedule the upgrade as its own change set after the owner decides BD-10, then run the whole regression. If the owner prefers to defer, write the residual availability risk acceptance (section 4) and apply the compensating infrastructure controls.

## 8. Laravel 12 trial test evidence (scratch clone, not the repository)

Scratch clone of commit `aa6ca2c` (outside the repository), `laravel/framework` v12.75.0 via `composer require ... --with-all-dependencies`, PostgreSQL 16 (`ddp-pgtest`), `phpunit.pgsql.xml`. The repository itself was not changed. (The trial scripts printed a meaningless exit code because `$?` was read after a command substitution; the results below come from the PHPUnit summaries in the logs, not from those codes.)

| Phase | Result |
|---|---|
| `composer audit --locked` after the upgrade | "No security vulnerability advisories found" |
| PostgreSQL `Concurrency` suite | **OK: 32 tests, 198 assertions** (same counts as on Laravel 11) |
| PostgreSQL `Unit,Feature` parity, run 1 | 1075 tests: **2 errors, 34 failures** (one error was a scratch-clone artifact: the sparse clone lacked `docker/nginx/default.conf` for `TrustedProxyTest`; fixed by copying the file) |
| Same parity suite, run 2 (nothing else on the database) | 1075 tests: **1 error, 34 failures** (deterministic) |

Diagnosis (evidence, not yet confirmed by a clean full run): the failing classes (`PosNonCashCheckoutTest`, `PosTechnicalOutletBoundaryTest`, `PosTechnicalOutletTest`, `PosTechnicalOutletMessagingTest`, `PromotionBroadcastTest`, `RecommendationActionControllerTest`, `SalesOrderTest`, `WhatsAppTest`, `PrePilotCompatibilityTest`) all pass in isolation on 12.75.0, and fail only after `PosFoundationTest::test_pos_t01_boundary_1_legacy_rows_keep_b2b_semantics_after_migration` has run. That test runs `migrate:fresh` inside a manually opened transaction and relies on `rollBack()` undoing the PostgreSQL DDL and its fixtures. On 12.75.0 the fixtures survive: the database afterwards held committed rows (2 orders, 2 invoices, 2 outlets, 2 audit rows with the timestamp of that test) and a rerun of that single test failed with a duplicate `ORD-LEGACY`; on Laravel 11 the same test left the counts unchanged. The remaining failures are the leaked rows tripping later tests' "no rows exist" assertions. This points to a **test-harness incompatibility of one migration test**, not to application behavior, but that has **not** been proven by a full parity run with that test excluded. The Laravel 12 upgrade therefore needs: adapt or isolate that test (for example run it against its own throw-away database), then repeat the complete regression on the upgraded repository.

## 9. Remaining risks and release classification

| Item | Status | Class |
|---|---|---|
| 26 laravel/framework advisories | Open in the repository (11.56.1). Upgrade proven resolvable; 13 not used, 8 not exploitable, 5 potentially exploitable (availability or low impact), of which 4 have local compensating validation | UAT: **not blocking**. Production: **conditional** on the BD-10 decision (upgrade, or written acceptance plus nginx/php-fpm limits) |
| GHSA-8h64 JSON DoS (trigger undisclosed) | Cannot be fully closed without the upgrade; infrastructure limits recommended | Production release condition unless the upgrade is done |
| Playwright (dev only) | Open, accepted, dev tooling only | Non-blocking |
| Dynamic security scan / penetration test | NOT EXECUTED | Not claimed |
| Web CSP/HSTS/token storage (BD-11) | PENDING | Non-blocking with documented risk |

No advisory is declared resolved unless a command output shows it. The statement "27 advisories" in earlier documents is refined here to 26 distinct advisories (27 records).
