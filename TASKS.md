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
| 6A | Lunar 1.5 install, panel locked, contract customer group, `contract_products`, guarded price service | Codex (lead fixed review findings while Codex was out) | Claude | Built; interim review APPROVE; CI green (PR #6) | Codex re-review of PR #6, then owner OK, then merge |
| 3 | Sign-in on Filament 4 for both guards (staff at `/admin`, clients at the site root), app-code MFA, step-up one-time code, staff invitations, Southern Uniforms branding | Claude | Codex | Built; interim review APPROVE; CI green (PR #8, stacked on #6) | Codex re-review after #6, then owner OK, then merge |
| 4 | Roles and levels (spatie per guard), see-down-not-sideways, non-delegable restore permission, client memberships and invitations, audited permission seed, cached-boot panel test | Claude | Codex | Planned | After 3 |
| 6B | Cart pricing stage and cart guards | Codex | Claude | Planned | After 6A |
| 10 | Speed rules and R2 storage rules | Claude | Codex | Interim review APPROVE (PR #10) | Codex re-review, then owner OK, then merge |
| 7 | Contract branding (client logo, colours, signed sign-in link) | Claude | Codex | Plan approved (PR #9) | After 3 and 4 |
| 8 | Contract builder: **design first**. A clickable mock-up of Contract → Parts → Blocks → Fields (no wires), approved by the owner, then the build on Filament | Claude | Codex | Planned | Mock-up after task 4; owner sign-off before any code |

Paths per task are listed in each task's pull request plan.

**Codex is out of credits (from 9 December 2026).** Interim reviews are done by fresh Claude subagents and recorded on each pull request. Nothing merges until Codex re-reviews, oldest pull request first: #6, then #10.
