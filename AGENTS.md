# AGENTS.md: Southern Uniforms Contract Portal

The shared rulebook for every AI agent working in this repository: Claude Code (lead and integrator) and OpenAI Codex. Read this whole file before every task. Where a task brief conflicts with this file, this file wins. Stop and ask the owner.

## What we are building

One private B2B platform that runs every Southern Uniforms contract portal.

- **The contract engine is the product.** It decides what each person sees, the price, who pays for each line, approvals, delivery address and checkout fields.
- **Everything else is existing open-source Laravel software** that asks the contract engine for its decisions.
- **References:**
  - Build and security plan: https://claude.ai/artifact/SqoEASa1Jkt3secoHbjs6Z
  - Interactive demo, the behaviour and design reference: https://claude.ai/artifact/2jPzkMC6ziN56wBwfZiTB5
- **Deadline:** live by 10 January 2027.
- **Stack:** Laravel 13, PHP 8.3+, Filament (admin panels), Livewire (staff shop), Lunar (catalogue and cart, pending trial), Fortify, spatie/laravel-permission, Filament Shield, owen-it/laravel-auditing, Laravel Pennant, Stripe.
- **Database:** Neon PostgreSQL. Fallback is MySQL.
- **Hosting:** cPanel. There are no long-running workers: queues run from cron.
- **Budget:** free and open source only. No paid packages, plugins or services without the owner's written approval.

## Non-negotiable rules

1. **Security first.**
   - Deny by default. Every route, action, Livewire method, Filament resource and job checks a policy.
   - No record is reachable without an ownership check.
2. **Client separation.**
   - Every client-owned model has `contract_id` (NOT NULL, foreign key) and a global scope.
   - Every update or delete checks ownership again.
   - Never chain `orWhere` outside a grouped closure.
   - Every new model gets a two-client test (see Testing).
3. **Use Laravel's tools; never write your own security.**
   - Escaped Blade output only. `{!! !!}` needs lead approval and a sanitiser.
   - Eloquent or the query builder with bindings. No raw SQL without lead review.
   - Form Requests validate every input.
   - Signed URLs for links, Fortify for sign-in, hashing for passwords, encryption for secrets.
4. **Money is computed on the server only.** Never trust amounts from the browser. Verify Stripe webhook signatures. Store money as integer cents.
5. **Every change is audited.** owen-it/laravel-auditing on every model, recording before and after values. The audit table is append-only.
6. **Serious actions need a fresh one-time code (TOTP step-up):** restore, contract deletion, archive restore, granting the restore permission.
7. **No new package** without:
   - checking it on its official Packagist and GitHub pages
   - confirming it is well known and maintained
   - the owner's approval

   Never install a package name you have not verified. AI-invented package names are an attack route.
8. **Secrets:**
   - Never commit `.env`, keys, tokens or real customer data.
   - Use `.env.example` with placeholders.
9. **Live systems are read-only:** the current Aeralife portal, ShipStation, Australia Post, Shopify, Stripe live mode. Use test or sandbox modes only.
10. **Engineering principles:**
    - KISS and YAGNI: write only code that is needed now.
    - Separation of concerns, and composition over inheritance.
    - AHA / rule of three: no abstraction before the third duplicate.
    - SOLID, and no copy-paste.

## How we work together

- **One task, one branch, one worktree.**
  - Branch names: `claude/<task>` or `codex/<task>`.
  - Codex works in its own git worktree, so files never clash.
- **Ownership is in TASKS.md.**
  - Only edit files inside your task's listed paths.
  - Shared files (`composer.json`, `routes/*`, `config/*`, `bootstrap/*`, base layouts, `AGENTS.md`) are changed only by the lead, or with the lead's written OK in the task.
- **Workflow:**
  1. Write the plan in the PR description: what, who may use it, what could go wrong, the tests.
  2. The other agent reviews the plan.
  3. Write tests first, including "must be refused" tests.
  4. Build.
  5. Run all checks.
  6. Open the pull request.
  7. The other agent reviews.
  8. Fix and re-review.
  9. The lead merges after CI is green, the cross-review is done and the owner gives OK.
- **Never:**
  - push to `main`
  - merge your own pull request
  - force-push someone else's branch
  - skip or weaken a failing test
- **Staying current:** rebase on `main` before asking for review. Migrations are timestamped. Never edit a migration that is already merged; add a new one.

## Testing (definition of done)

A task is done only when all of these pass locally and in CI:

- `php artisan test`: Pest feature and unit tests, including:
  - **Both directions of every permission:** an allowed user succeeds and every other role is refused (403 or 404).
  - **Two-client tests:** a user of contract A tries every record of contract B by ID, for read, update, delete and related records, and is refused.
  - **Money tests:** payer split, allowance reserve and release, refunds.
- `vendor/bin/pint --test`: code style.
- `vendor/bin/phpstan analyse`: Larastan at the agreed level.
- `composer audit`: no known vulnerable packages.
- A secret scan with no findings.
- Docs updated: the feature reference entry for every button (what, why, who, how to reverse, how it is tested).

## Review checklist (the other agent must answer each)

- Access check on every entry point? Ownership checked on update and delete?
- Contract scope cannot be bypassed (raw queries, `orWhere`, `withoutGlobalScopes`)?
- Input validated? Output escaped? No mass-assignment holes (`$fillable` explicit)?
- Money on the server, in integer cents? Webhooks verified?
- Audited? Reversible, or with a compensating action?
- Tests prove refusals, not just successes?
- Any duplication, unused code, speculative abstraction or new package?
- Any loose ends: TODOs, swallowed exceptions, missing failure paths, unhandled time zones (Australia/Sydney)?

## Commits

- Write clear messages that say what changed and why.
- End commit messages with the attribution line the agent's harness specifies, if any.
