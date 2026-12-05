# Static analysis and style gates

## Frontend (`apps/web`)

- **Before 2026-12-04**: `npm run lint` was `tsc --noEmit` only. ESLint was declared (`eslint@8`, `eslint-config-next@16`) but unusable: `eslint-config-next` 16 requires ESLint >= 9 and Next 16 removed `next lint`.
- **Now**: ESLint 9 with a flat config, `apps/web/eslint.config.mjs`, extending `eslint-config-next` (core-web-vitals and typescript) plus a short list of correctness and security rules (`no-eval`, `no-implied-eval`, `no-new-func`, `no-script-url`, `jsx-no-target-blank`, `no-debugger`, `rules-of-hooks`, `no-dupe-keys`, `eqeqeq`, `react/no-danger`). No formatting rules; no repository-wide reformat.
- Change to dependencies: `eslint` `^8.57` -> `^9.39` in `apps/web/package.json` (lockfile updated, `--legacy-peer-deps` like CI).
- **Baseline of pre-existing findings (not fixed here): 0 errors, 199 warnings** across 323 files: `react-hooks/set-state-in-effect` 54, `no-unused-vars` 47, `react-hooks/refs` 31, `no-explicit-any` 28, `no-require-imports` 21, `prefer-const` 5, others 13. They are code-quality signals (several come from the React Compiler rules of `eslint-plugin-react-hooks` 7), not defects proven by this review.
- **Ratchet**: `npm run lint:eslint` = `eslint . --max-warnings 199`. Any new error fails; any new warning beyond the baseline fails. When warnings are fixed, lower the number in `package.json` in the same change. CI runs it in the `frontend` job. `npm run lint` = `tsc --noEmit && npm run lint:eslint`.
- Verified locally: the command passes on the current tree; a probe file with `eval(...)` fails it; a probe with new violations raises the count past the limit. The probe was deleted.

## Backend (`apps/api`)

- Laravel Pint is installed. `pint --test` on the whole tree flags **296 files** (192 with `line_ending` only because of CRLF working copies on Windows; **243** have real style deviations such as import order, `new` parentheses, brace position). A repository-wide reformat is deliberately **not** done (large unrelated diff on financial code).
- **Gate for new work only**: in pull requests, CI runs `pint --test` on the PHP files that the pull request adds or changes (`ci.yml`, job `backend-sqlite`).
- No PHP static analyzer (PHPStan/Larastan) is configured. Introducing one is a tooling decision with a large baseline; it is recorded as a recommendation, not done.

## Not done / not verified

- The new CI steps have not run on GitHub (no push authorized).
- No accessibility or security linters beyond `eslint-plugin-jsx-a11y` rules that ship with `eslint-config-next`.
