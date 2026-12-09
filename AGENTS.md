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

## Local setup (owner's Mac)

- **Laravel Herd** serves the site at https://su-contract-portal.test, with this project pinned to PHP 8.3 (the cPanel version).
- **Always run PHP through Herd:** `herd php artisan …` and `herd composer …`. A plain `php` command uses Herd's global version (8.5), not 8.3.
- **Database:** local PostgreSQL 17. `su_portal` for development, `su_portal_test` for tests.

## Non-negotiable rules

1. **Security first.**
   - Deny by default. Every route, action, Livewire method, Filament resource and job checks a policy.
   - No record is reachable without an ownership check.
2. **Client separation.**
   - Every client-owned model has `contract_id` (NOT NULL, foreign key) and a global scope.
   - **Contract context:**
     - Middleware resolves it for web and Livewire requests, before any record loads.
     - Queued jobs carry `contract_id` explicitly, set the context on start and clear it on finish.
     - A request or job with missing or invalid context is refused.
   - **Related records must belong to the same contract.** Enforce this with a validation rule on every create and attach, and with composite foreign keys where practical.
   - Every update or delete checks ownership again.
   - Never chain `orWhere` outside a grouped closure.
   - Every new model gets a two-client test, covering both ID-based access and cross-contract create and attach (see Testing).
3. **Use Laravel's tools; never write your own security.**
   - Escaped Blade output only. `{!! !!}` needs lead approval and a sanitiser.
   - Eloquent or the query builder with bindings. No raw SQL without lead review.
   - Form Requests validate every input.
   - Signed URLs for links, Fortify for sign-in, hashing for passwords, encryption for secrets.
4. **Money is computed on the server only.**
   - Never trust amounts from the browser. Store money as integer cents.
   - Verify Stripe webhook signatures.
   - **Webhooks are idempotent.** Store each Stripe event ID under a unique constraint and process it inside a database transaction. Payment state only moves through allowed transitions, so a duplicate or out-of-order event changes nothing.
5. **Every change is audited.**
   - owen-it/laravel-auditing on every model, recording before and after values.
   - **The audit table is append-only at the database level:** the app's database user has no UPDATE or DELETE on it.
   - **Bulk and query-builder writes to audited models are forbidden,** unless the code writes the audit entries explicitly and a test proves it.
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
  1. Open a **draft** pull request whose description is the plan: what, who may use it, what could go wrong, the tests.
  2. The other agent reviews the plan.
  3. Write tests first, including "must be refused" tests.
  4. Build.
  5. Run all checks.
  6. Open the pull request.
  7. The other agent reviews.
  8. Fix and re-review.
  9. Merge only when CI is green, the other agent has approved and the owner has given OK, all recorded on the pull request.
     - The lead presses merge, including on Claude-authored pull requests, but only once all three are recorded.
     - Without the other agent's approval, nothing merges, whoever wrote it.
- **Trials (`trial/*` branches) are experiments and are never merged.**
  - They may install packages for evaluation only.
  - Their findings are written up on the pull request.
  - Anything adopted is rebuilt properly in a normal task, after the owner approves its packages.
- **Never:**
  - push to `main`
  - merge a pull request that lacks the other agent's approval
  - force-push someone else's branch
  - skip or weaken a failing test
- **Staying current:** rebase on `main` before asking for review. Migrations are timestamped. Never edit a migration that is already merged; add a new one.

## Deployment (cPanel)

- **Document root:** the domain points at `public/`. Code, `.env` and `storage/` stay outside the web root.
- **Production release script only:**
  1. Take a backup or Neon branch first.
  2. `composer install --no-dev --optimize-autoloader`
  3. `php artisan migrate --force`
  4. `php artisan config:cache route:cache view:cache event:cache`
  5. `php artisan queue:restart`
- **Never in production:** `composer setup`, `key:generate` or migrations run by hand.
- **Cron:**
  - `php artisan schedule:run` every minute.
  - Queue work is scheduled as `queue:work --stop-when-empty --max-time=50` with `withoutOverlapping()`.
  - The job timeout stays shorter than the queue's `retry_after`.
- **Alerts:** failed jobs and a growing queue backlog email the super admin. A daily health check confirms that cron ran.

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
