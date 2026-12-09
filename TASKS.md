# TASKS.md: who owns what

Only edit files inside your task's paths. Shared files (`composer.json`, `routes/*`, `config/*`, `bootstrap/*`, base layouts, `AGENTS.md`) belong to the lead, Claude. Each task: plan, then tests, then build, then cross-review, then lead merge after the owner's OK.

**Keep the Next step column current.** If an agent runs out of limits, the other continues from here (see the handoff rules in AGENTS.md). The last commit is `git log -1 origin/<branch>`.

| # | Task | Owner | Reviewer | Status | Next step |
|---|------|-------|----------|--------|-----------|
| 0 | Project setup | Claude | Codex | Done | |
| 1 | Release checks (CI, tests, Larastan, audit, gitleaks, arch) | Claude | Codex | Done (PR #1) | |
| 1b | Laravel Boost, model/effort and handoff rules | Claude | Codex | Done (PR #3) | |
| 2 | Lunar trial | Codex | Claude | Done (PR #2, never merged) | |
| 5 | Contracts, contract scope, audit trail | Claude | Codex | Done (PR #5) | |
| 6A | Lunar 1.5 install, panel locked, contract customer group, `contract_products`, guarded price service | Codex | Claude | Plan in review (PR #6) | Branch `codex/lunar-adopt`: Codex revises plan per lead review, then tests first |
| 3 | Sign-in on Filament 4 for both guards (`staff`: Lunar panel; `web`: client panel), app-code MFA, step-up one-time code, expiring invites | Claude | Codex | Planned | After 6A lands (needs the panel) |
| 4 | Roles and levels (spatie per guard), see-down-not-sideways, non-delegable restore permission | Claude | Codex | Planned | After 3 |
| 7 | Contract branding: client logo, colours, `/c/{slug}` sign-in page, branded emails | Claude | Codex | Planned (plan in `docs/plans/task-7-contract-branding.md`) | After 3; needs memberships from 4 for sign-in |
| 6B | Cart pricing stage and cart guards | Codex | Claude | Planned | After 6A |

Paths per task are listed in each task's pull request plan.
