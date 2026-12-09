# TASKS.md: who owns what

Only edit files inside your task's paths. Shared files (`composer.json`, `routes/*`, `config/*`, `bootstrap/*`, base layouts, `AGENTS.md`) belong to the lead, Claude. Each task: plan, then tests, then build, then cross-review, then lead merge after the owner's OK.

**Keep the Next step column current.** If an agent runs out of limits, the other continues from here (see the handoff rules in AGENTS.md).

| # | Task | Owner | Reviewer | Paths | Status | Next step |
|---|------|-------|----------|-------|--------|-----------|
| 0 | Project setup: Laravel 13, rulebook, repository | Claude | Codex | repository root | Done | |
| 1 | Release checks: Pest, Pint, Larastan, composer audit, gitleaks, arch tests, GitHub Actions | Claude | Codex | `.github/`, `phpstan.neon`, `tests/`, `bin/check`, `.gitleaks.toml`, `composer.*`, `phpunit.xml` | Done (PR #1) | |
| 1b | Laravel Boost (dev only), model/effort rules, handoff rules | Claude | Codex | `composer.*`, `boost.json`, `.mcp.json`, `.codex/config.toml`, `.gitignore`, `.env.example`, `.claude/skills`, `.agents/skills`, `AGENTS.md`, `CLAUDE.md`, `TASKS.md` | In review (PR #3) | Branch `claude/boost-and-handoff`: Codex re-reviews round 2 fixes, then the lead merges |
| 2 | Lunar trial | Codex | Claude | `trial/lunar` only, never merged | Done (PR #2, draft) | Owner chose to adopt Lunar; see task 6 |
| 3 | Sign-in: Fortify, two-step codes, step-up one-time code, expiring invite links | Claude | Codex | `app/Actions/Fortify`, `app/Http/Middleware`, `tests/Feature/Auth` | Planned | After 5 |
| 4 | Roles, levels, see-down-not-sideways, non-delegable permissions | Claude | Codex | `app/Policies`, `app/Models/Role*`, `tests/Feature/Access` | Planned | After 3 |
| 5 | Contracts table, contract scope with two-client tests, audit trail (append-only, chained) | Claude | Codex | `app/Models`, `app/Enums`, `app/Exceptions`, `app/Jobs`, `app/Audit`, `app/Providers/AppServiceProvider.php`, `database/factories`, `.github/workflows` (CI role step), `phpunit.xml`, `.env.example`, `app/Models/Concerns`, `app/Support`, `app/Jobs/Middleware`, `app/Rules`, `app/Console/Commands`, `config/audit.php` (lead), `database/migrations`, `tests/Feature/Isolation`, `tests/Feature/Audit`, `tests/Arch` (incl. raw SQL allowlist) | Code in review (PR #5) | Branch `claude/contract-scope`: Codex code review, then fixes, then merge |
| 6 | Adopt Lunar 1.5: install properly, Filament panel, contract-scoped prices and catalogue access | Codex | Claude | `app/Lunar`, `config/lunar*` (lead OK), `tests/Feature/Catalogue` | Planned | After 5 (needs the contract scope) |
