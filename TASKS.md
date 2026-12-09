# TASKS.md: who owns what

Only edit files inside your task's paths. Shared files (`composer.json`, `routes/*`, `config/*`, `bootstrap/*`, base layouts, `AGENTS.md`) belong to the lead, Claude. Each task: plan, then tests, then build, then cross-review, then lead merge after the owner's OK.

| # | Task | Owner | Reviewer | Paths | Status |
|---|------|-------|----------|-------|--------|
| 0 | Project setup: Laravel 13, rulebook, repository | Claude | Codex | repository root | Done |
| 1 | Release checks: Pest, Pint, Larastan, composer audit, gitleaks, arch tests, GitHub Actions | Claude | Codex | `.github/`, `phpstan.neon`, `pint.json`, `tests/`, `bin/check`, `.gitleaks.toml`, `composer.json`, `composer.lock`, `phpunit.xml` | In progress |
| 1b | Laravel Boost for both agents (dev only), pending owner package approval | Claude | Codex | `composer.json`, `composer.lock`, Boost guideline files | Planned |
| 2 | Lunar trial (2 days): contract prices, split payer cart, approval order states. A trial exception (see AGENTS.md); the owner approves any package before it enters `main`. | Codex | Claude | `trial/lunar` branch only, never merged; any path inside it | Next |
| 3 | Sign-in: Fortify, two-step codes, step-up one-time code, expiring invite links | Claude | Codex | `app/Actions/Fortify`, `app/Http/Middleware`, `tests/Feature/Auth` | Planned |
| 4 | Roles, levels, see-down-not-sideways, non-delegable permissions | Claude | Codex | `app/Policies`, `app/Models/Role*`, `tests/Feature/Access` | Planned |
| 5 | Audit trail (append-only, chained) and client separation scope with two-client tests | Claude | Codex | `app/Models/Concerns`, `app/Audit`, `tests/Feature/Isolation` | Planned |
