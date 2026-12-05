# Release governance: CI/CD, deployment control and rollback

Status: **repository-level controls IMPLEMENTED LOCALLY (not pushed); GitHub-side controls NOT APPLIED and NOT VERIFIED.** Decision BD-12 stays **PENDING** until the repository owner approves and applies the settings in section 5. Nothing here was deployed, pushed, or changed on GitHub.

## 1. Verified facts (read-only GitHub queries and workflow history, 2026-12-04)

| Fact | Evidence | Consequence |
|---|---|---|
| `main` had **no branch protection** and there are **no rulesets**. | `GET branches/main/protection` returned "Branch not protected"; `GET rulesets` returned `[]`. | Anyone with write access can push to `main` directly; no check or review is required. |
| The `production` environment has **no protection rules** (no reviewers, no wait timer, no branch policy). | `GET environments`: one environment, `protection_rules: []`, `deployment_branch_policy: null`. | The environment gave no approval step. |
| The four VPS secrets are **repository-level**, not environment-level. | `GET actions/secrets` lists `VPS_DEPLOY_PATH`, `VPS_HOST`, `VPS_SSH_PRIVATE_KEY`, `VPS_USER` (names only). | Any workflow in the repository can use them. |
| `deploy-vps.yml` ran on **every push to `main`** and used the `production` environment by default. | Workflow file at `fa051ed`/`aa6ca2c` and run history. | A push was a production deployment attempt. |
| The repository is **public**. | `GET repos/...`: `private:false`. | Workflow files, run logs and docs are world-readable; secrets must never reach logs. |
| Deployment history: 24 runs, **5 succeeded** (2 and 22-23 October 2026), 19 failed. The last four runs (pushes of `9bc02a9`, `f9cb18d`, `fa051ed`, `aa6ca2c`) failed at the step "Add VPS to known hosts", i.e. **before any SSH deploy**. | Run history and job steps. | No deployment reached the VPS in those runs. The cause of the `ssh-keyscan` failure was not investigated; do not rely on it as a safety control. |
| `ci.yml` **has now run on GitHub** (pushes of `fa051ed`, `aa6ca2c`) and **failed** in both. | Run `47304237769` and `47290197654`. | Earlier documents said "never run on GitHub"; that is superseded. |
| Root causes of the CI failures (from the job logs): (a) both backend jobs: `composer install` failed because `apps/api/bootstrap/cache` is git-ignored and absent on a clean checkout ("directory must be present and writable"); (b) frontend: Jest `order-flow.test.js` (6 tests) needs PHP and the API vendor directory, which the Node-only job did not have; (c) the advisory report job failed as expected (`continue-on-error`). | Job logs; (a) reproduced on a clean local checkout and fixed by creating the directories before `composer install`. | Fixed in `.github/workflows/ci.yml` (locally; not yet run on GitHub). |
| `main` on GitHub was at `aa6ca2c`: the local commits made in this session had been pushed **by someone other than this agent**. | `GET branches/main` equals local HEAD. | An earlier statement "nothing was pushed" no longer holds; it describes the agent's own actions only. |

## 2. Target process

1. Feature branch -> 2. Pull Request -> 3. Mandatory CI (`CI gate`) -> 4. Review -> 5. Controlled merge to `main` (no direct push) -> 6. Deployment to **staging** (or the isolated UAT stack) by manual dispatch -> 7. Explicit **production approval** by a required reviewer on the `production` Environment -> 8. Health verification -> 9. Rollback when needed.

A push or merge to `main` **does not deploy**. Deployment is only ever a deliberate `workflow_dispatch` naming a commit SHA.

## 3. What the repository now enforces (local, unpushed)

`.github/workflows/deploy-vps.yml` (rewritten):
- Trigger is **`workflow_dispatch` only**. No `push`, no tag, no schedule.
- Inputs: `environment` (staging or production, default staging), `ref` (full 40-character SHA), `confirm` (must repeat the environment name), `backup_confirmed` (production only; an attestation that a fresh verified backup exists).
- Job `preflight`: validates inputs; the commit must be an ancestor of `origin/main`; the **CI workflow must have a successful run for that exact SHA** (checked through the Actions API). A failed or missing CI run refuses the deployment.
- Job `deploy` runs in the named **Environment**, so required reviewers configured there must approve first (GitHub setting, section 5).
- The previous deployed commit is recorded; the VPS is moved to the exact SHA (`git checkout --detach`), never `git pull main`; `scripts/deploy.sh` requires `DEPLOY_REF`.
- Verification: `/api/health` (liveness) and `/api/health/ready` (database round trip) must both return 200 within 5 minutes; otherwise the step fails and the **code is rolled back automatically** to the previous commit. `scripts/deploy.sh` now exits non-zero on a health timeout (previously it only warned).
- Serialized per environment (`concurrency`), least-privilege token permissions, inputs passed through environment variables (no expression injection), `StrictHostKeyChecking=no` removed.

`.github/workflows/ci.yml`:
- Fixed the clean-checkout failures (bootstrap/cache; PHP and API dependencies in the frontend job for `order-flow`).
- New aggregate job **`CI gate`** that requires `backend-sqlite`, `backend-postgres` and `frontend` to have succeeded. This is the single status check to require in branch protection. The dependency advisory report is excluded from the gate (see `docs/security/SECURITY_ADVISORY_REMEDIATION.md`).
- ESLint ratchet (`npm run lint:eslint`) and Pint on changed PHP files for pull requests (`docs/quality/STATIC_ANALYSIS.md`).

## 4. Local verification performed

| Check | Result |
|---|---|
| Both workflow files parse as YAML; deploy triggers = `workflow_dispatch` only; job lists as expected | PASSED |
| `scripts/deploy.sh` syntax (`bash -n`), refuses without `DEPLOY_REF`, refuses a non-SHA ref | PASSED (the script was not run against a real stack) |
| CI clean-checkout failure reproduced (`composer install` without `bootstrap/cache`) and cleared with the added `mkdir` | PASSED in a scratch clone |
| Workflow behavior on GitHub (preflight API call, environment approval, rollback step) | **NOT VERIFIED**: requires pushing and a dispatch; neither is authorized |
| `actionlint` / `shellcheck` | NOT RUN (not installed) |

## 5. GitHub settings the repository owner must apply (NOT APPLIED, NOT VERIFIED)

Do not apply any of this without the owner's decision on BD-12. Commands are provided for convenience only; replace `OWNER/REPO`.

1. **Branch protection on `main`** (Settings > Branches, or a ruleset):
   - Require a pull request before merging; require at least 1 approval; dismiss stale approvals; require conversation resolution. *A single-maintainer repository cannot approve its own PRs: either add a second reviewer or set 0 required approvals and rely on the CI gate (a conscious, documented exception).*
   - Require status checks: **`CI gate`**; require branches to be up to date.
   - Block force pushes and deletions; require linear history (squash or rebase merge); apply the rules to administrators.
   ```
   gh api -X PUT repos/OWNER/REPO/branches/main/protection --input protection.json   # NOT EXECUTED
   ```
   with `required_status_checks: {strict: true, contexts: ["CI gate"]}`, `enforce_admins: true`, `required_pull_request_reviews: {required_approving_review_count: 1, dismiss_stale_reviews: true}`, `required_linear_history: true`, `allow_force_pushes: false`, `allow_deletions: false`, `required_conversation_resolution: true`, `restrictions: null`.
2. **Environments**: `production` with **required reviewers** (at least one person other than the person who dispatches), optional wait timer, deployment branch policy limited to `main`; `staging` without reviewers. **Move the four VPS secrets from repository level to environment level** (separate staging and production values; a staging key must not open the production host) and delete the repository-level copies.
3. **Actions settings**: workflow permissions read-only (already `read`); require approval for workflows from first-time and outside contributors (public repository); restrict allowed actions or pin third-party actions (`webfactory/ssh-agent`, `shivammathur/setup-php`) to full commit SHAs.
4. **Secrets hygiene**: the deploy SSH key should be a dedicated, least-privilege key with a forced command or a deploy-only account; rotate it if it was ever used from a developer machine. Keep real hostnames and addresses out of documentation in this public repository (`docs/DEPLOY_VPS.md` contains an example address that should be confirmed as a placeholder).
5. **Run CI once on a pull request** to prove the fixed workflow passes before requiring `CI gate`; a required check that has never run blocks merging.

## 6. Deployment checklist (production; every step needs an authorized person)

1. Go/No-Go record exists; the target SHA is on `main`, `CI gate` is green for it, tree clean.
2. Fresh encrypted backup taken and verified (`BACKUP_DR_RUNBOOK.md`); record the restore point.
3. `.env` values exist on the host (APP_KEY, JWT_SECRET, DB_PASSWORD, rate limits). Container start runs `php artisan migrate --force` (`docker/api/entrypoint.sh`): list pending migrations and confirm they are additive.
4. Dispatch **Deploy to VPS** with `environment=production`, the SHA, `confirm=production`, `backup_confirmed=true`; a second person approves in GitHub.
5. Verify `/api/health`, `/api/health/ready`, response headers, log in as each role family, spot-check read-only pages, one controlled test order/cancel on a designated test outlet.

## 7. Rollback

- **Code**: automatic on failed verification; or dispatch the same workflow with the previous known-good SHA (it also needs a successful CI run, which it has by definition).
- **Database**: migrations are not reverted automatically. Current migrations are additive, so the previous code tolerates the new schema. If a future migration is not additive, plan a backward-compatible release first. Data recovery = restore the pre-deploy backup into a **new** database and repoint the application; never restore over the live database. A PostgreSQL `migrate:rollback` rehearsal has **not** been executed.

## 8. Residual risks

- Until the owner applies section 5, anyone with write access can still push to `main` (no longer a deployment, but unreviewed code can land there) and the `production` environment still has no reviewer: a person with write access could dispatch a production deployment of a green commit without a second approval.
- The preflight CI check proves the commit passed CI; it does not replace staging validation or UAT.
- Health verification over plain HTTP to port 8080 (existing behavior); TLS and proxy topology remain NOT VERIFIED.
