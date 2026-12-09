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
| 3 | Sign-in on Filament 4 for both guards (`staff`: Lunar panel; `web`: client panel), app-code MFA, step-up one-time code, expiring invites | Claude | Codex | Built, in review (PR #8, stacked on 6A) | Branch `claude/sign-in`: Codex reviews the build (see plan Build notes); rebase on `main` after 6A merges |
| 4 | Roles and levels (spatie per guard), see-down-not-sideways, non-delegable restore permission | Claude | Codex | 4A built; interim finding fixed; 298 tests green. Review order (owner, 2026-12-10): fresh Claude subagent reviews until APPROVE, then ONE final Codex review. Claude re-review of the latest head running | Branch `claude/roles`: read the Claude re-review (posted on PR #11); fix and re-review with a NEW subagent until APPROVE; then one Codex read-only review when it has credits (workspace out of credits since 2026-12-10); then the owner's OK on PR #11 |
| R1 | Rulebook: Claude subagent reviews first, then one final Codex review | Claude | Codex | Open (PR #13) | Branch `claude/review-order`: Codex review when it has credits, then owner OK, then merge |
| 6B | Cart pricing stage and cart guards | Codex | Claude | Planned | After 6A |

Paths per task are listed in each task's pull request plan.
