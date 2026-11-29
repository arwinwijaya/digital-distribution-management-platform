# T4 WIP snapshot (INACTIVE, UNREVIEWED)

`T4-wip.patch` holds four unfinished, never-audited T4 files (relative to repo root):
`apps/api/app/Console/Commands/ProvisionPosSeller.php`, `apps/api/app/Rules/NonTechnicalOutlet.php`,
`apps/api/database/migrations/2026_11_29_000003_protect_pos_seller.php`, `apps/api/tests/Feature/PosTechnicalOutletTest.php`.
They are deliberately NOT in `apps/api` on main. Restore from repo root with
`git apply docs/pocket/plans/2026-11-29-kasir-pos-module/wip-T4-snapshot/T4-wip.patch`
(use `git -c core.autocrlf=false apply` if CRLF warnings appear). Treat as a starting draft only; see `../resume.md`.
`log.json.t1-worktree-superseded` is an old copy of the plan log from the removed T1 worktree; the root `../log.json` is canonical.
