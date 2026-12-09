# AGENTS.md: Southern Uniforms Contract Portal

The shared rulebook for every AI agent working in this repository: Claude Code (lead and integrator) and OpenAI Codex. Read this whole file before every task. Where a task brief conflicts with this file, this file wins. Stop and ask the owner.

**Precedence:** the project rules above the `<laravel-boost-guidelines>` block win over Boost's generic guidelines below it, and over every Boost skill in `.claude/skills` and `.agents/skills`. For example, a skill's inline validation or bulk-update example never overrides Form Requests or the audit rules. In particular:
- **Deployment** is cPanel, never Laravel Cloud.
- **Testing:** our full test requirements apply (both directions of every permission, two-client tests), not "minimal tests".
- **Documentation:** the feature reference is always updated.
- **PHP commands:** always `herd php`, never plain `php`.

## What we are building

One private B2B platform that runs every Southern Uniforms contract portal.

- **The contract engine is the product.** It decides what each person sees, the price, who pays for each line, approvals, delivery address and checkout fields.
- **Everything else is existing open-source Laravel software** that asks the contract engine for its decisions.
- **References:**
  - Build and security plan: https://claude.ai/artifact/SqoEASa1Jkt3secoHbjs6Z
  - Interactive demo, the behaviour and design reference: https://claude.ai/artifact/2jPzkMC6ziN56wBwfZiTB5
- **Deadline:** live by 10 January 2027.
- **Stack:** Laravel 13, PHP 8.3+, Filament (admin panels), Livewire (staff shop), Lunar 1.5 (products, variants, media, stock, tax, cart and orders; adopted after the trial in PR #2), Filament 4's built-in sign-in and app-code MFA (not Fortify: one sign-in system), spatie/laravel-permission, Filament Shield, owen-it/laravel-auditing, Laravel Pennant, Stripe.
- **Reuse first.** Before building anything, look for a maintained, free-licensed (MIT or similar) package that does it. Build only the missing part on top. Anything larger than a small piece of code goes to the owner as a choice between an existing package and building it.
- **Database:** Neon PostgreSQL. Fallback is MySQL.
- **Hosting:** cPanel. There are no long-running workers: queues run from cron.
- **Budget:** free and open source only. No paid packages, plugins or services without the owner's written approval.

## Local setup (owner's Mac)

- **Laravel Herd** serves the site at https://su-contract-portal.test, with this project pinned to PHP 8.3 (the cPanel version).
- **Always run PHP through Herd:** `herd php artisan …` and `herd composer …`. A plain `php` command uses Herd's global version (8.5), not 8.3.
- **Database:** local PostgreSQL 17. `su_portal` for development, `su_portal_test` for tests.
- **Laravel Boost MCP** (docs search, schema, logs):
  - Configured for Claude in `.mcp.json` and for Codex in `.codex/config.toml`. Both run `herd php artisan boost:mcp`.
  - **Its database tools bypass contract scopes,** so Boost only ever points at local databases holding synthetic data. Never at Neon, staging or anything with real customer data.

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
   - Signed URLs for links, Filament's built-in sign-in and MFA, hashing for passwords, encryption for secrets.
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

## Speed at scale (built in from the start)

The app must stay fast with years of data: many contracts, tens of thousands of people, millions of audit rows.

- **No N+1 queries.**
  - Outside production, lazy loading of our own models throws (`AppServiceProvider`). Eager-load with `with()`.
  - Vendor models only log a warning. In production the guard is off.
  - Laravel's guard does not catch loops of single-record lookups (`find()` in a loop). The query-count budget tests do.
- **Every list is paginated.** No unbounded `->get()` or `->all()` on any contract-owned, catalogue, order or log table. Long logs and exports use cursor or `lazyById` paging.
- **Indexes:**
  - Every foreign key and every column used in a filter or sort is indexed.
  - Contract-owned tables lead with `contract_id`, for example `(contract_id, status, created_at)`.
  - A migration that adds a filter adds its index.
- **Search** uses PostgreSQL full-text or `pg_trgm` indexes, never `LIKE '%term%'` on large tables.
- **Heavy work goes to the queue** (exports, emails, image conversions, PDFs). It runs from cron, and pages never wait for it.
- **Caching:**
  - Read-heavy contract settings, the contract engine's decisions, are cached per contract and cleared on change, with tests.
  - **A cache key includes every input that changes the answer:** always `contract_id`, plus the person or role when the decision depends on them.
  - A cache hit never skips the policy or ownership checks. Those run on every request; only the computed decision is cached.
- **Slow queries** (300 ms or more) are logged with the line of our code that ran them, never the SQL or its values. The planned alerts task emails a daily summary.
- **Tests:**
  - Each list page gets a query-count budget test, so the number of queries does not grow with the number of rows. A list page without one is not done.
  - Before go-live, a load test runs on a synthetic seed (50 contracts, 20,000 people, 1 million audit rows, 200,000 orders).
- **Database:** use Neon's Sydney region (closest to our users) through its pooled connection.

## URLs (production standard, owner decision 9 December 2026)

Every address a person sees is readable, stable and safe:

- **Structure:**
  - Clients use the site root (`/login`, `/orders`, `/orders/{order}`).
  - Southern Uniforms staff use `/admin/...`.
  - A client's branded entry is `/c/{key}` (task 7).
  - The API, if one is ever added, lives at `/api/v1/...`.
  - **No vendor or tool names** (lunar, filament, livewire) in addresses people use.
    - Background paths people never type or see are fine: `/livewire/update`, `/livewire/livewire.js`, published asset paths and `/storage`.
  - The staff panel's path is `admin`, and its resource slugs follow the style below. Filament's default slugs already do.
  - **Reserved root words:** `admin`, `api`, `c`, `login`, `livewire`, `storage`. No client route may use them.
- **Style:**
  - Lowercase, words joined with hyphens (`/delivery-addresses`), plural nouns for collections.
  - No file extensions, no verbs in the path except for a named action (`/orders/{order}/approve`), and no trailing slash.
- **Record IDs in client URLs are ULIDs, not counting numbers,** so nobody can guess the next record.
  - **Pattern:** keep the bigint primary key for foreign keys, composite contract keys and joins.
  - Add a separate unique, indexed `ulid` column and return it from `getRouteKeyName()`.
  - **Never** switch primary keys to ULIDs: that widens every key and index (see "Speed at scale").
  - Staff URLs under `/admin` may show numeric IDs. A numeric ID must never appear in anything a client sees: links, emails, PDFs or exports.
  - An unguessable ID is never the only protection: policies and contract scopes still run on every request.
- **Filters, sorting, search and paging use query parameters** (`?status=open&sort=-created&page=2`). Every list view is a shareable link.
- **No secrets or personal data in addresses.**
  - Tokens appear only in signed, expiring links (invitations, resets, step-up), and audits store those URLs masked.
  - No email addresses, names or prices.
- **Links are generated from named routes** (`route()`), never typed out by hand. Route names are stable and dotted (`orders.show`).
- **Addresses don't break.** If a public URL changes after go-live, the old one gets a permanent redirect (301) to the new one.
  - Exception: signed and token links are never redirected, because that breaks the signature.
  - A rotated `/c/{key}` is meant to stop working. Keys are never reused.
- **HTTPS only.**
  - **HSTS is set on the production host only,** never on `.test` or local domains, because browsers remember it per host.
  - Start with `max-age=31536000` (one year). Add `includeSubDomains` or `preload` only with the owner's approval, because preload is hard to undo.
  - **Behind cPanel:** configure trusted proxies and force the `https` scheme in production (`URL::forceScheme('https')`). Otherwise `route()` and signed URLs generate `http` links and fail their signature checks.

## UI standard (owner decision 9 December 2026: UI matters as much as function)

- **Design reference:**
  - The interactive demo (https://claude.ai/artifact/2jPzkMC6ziN56wBwfZiTB5) shows behaviour and layout. The owner's later decisions override it.
  - The brand is in `docs/brand.md` (navy `#242256`, Scada for client-facing pages).
  - Staff screens use Filament's components, kept consistent: no one-off styling.
- **Plain language, written for a layman who understands the contract** (owner's words):
  - Never show internal names (permission keys, class names, IDs, "lunar").
  - Every field has a label and short helper text that explains *why* it is asked.
  - Every refusal explains the reason in plain words.
- **Every screen has:** an empty state with a next step, a loading state, a confirmation for anything destructive, and success or failure feedback.
  - Feedback uses Filament's notifications, which slide in small at the right (boss feedback). No raw alerts or "what just happened" drawers.
- **Lists:** search, sensible filters, paginated, and readable on a laptop. Status shows as a badge with text, never colour alone.
- **Accessible and responsive:**
  - WCAG AA contrast, keyboard-usable, labels on every input.
  - Client pages work on a phone, because staff order on the go.
- **Definition of done includes a UI check.**
  - The builder opens every new or changed screen in the browser: signed in, at desktop and narrow widths.
  - The pull request carries screenshots or a short description of each screen.
  - The reviewer checks the UI as well as the code.
- **The contract builder is built in the app and reviewed by the owner on the real screens** (see TASKS.md):
  - Follow the CMS model the owner chose: Contract → Parts (required parts can't be empty) → Blocks (premade or custom, reusable) → Fields.
  - No wires or ports.
  - Reorder by drag and drop within a part.
  - It is designed in the app itself, not in separate mock-ups (owner, 9 December 2026). The first working version is shown to the owner, and their feedback shapes the next round.

## File storage (Cloudflare R2, owner approved 9 December 2026)

- **The office Cloudflare account:** an R2 bucket holds the second copy of archives and backups, and later large files (product images, PDFs) if the server gets tight.
  - R2's free tier is 10 GB, with no download fees.
  - Set a usage alert in Cloudflare so it never quietly becomes paid.
- **Laravel's `s3` disk** works with R2. It needs `league/flysystem-aws-s3-v3`, the package Laravel documents for this, which must be verified and approved under rule 7 when the archive task starts.
- **Buckets are private.** Files are served through signed, expiring URLs or through our own controllers that run the policy and contract checks. Never through a public bucket URL.
- **R2 keys** live only in `.env`, with placeholders in `.env.example`. They are separate keys per environment, each limited to its own bucket.

## How we work together

- **One task, one branch, one worktree.**
  - Branch names: `claude/<task>` or `codex/<task>`.
  - Codex works in its own git worktree, so files never clash.
- **Ownership:** `TASKS.md` says who owns each task. The task's approved pull request plan lists its file paths.
  - Only edit files inside those paths.
  - Before the plan is approved, an agent may only write the plan document itself.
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

## Model and effort (save tokens)

Match the model to the work:

| Work | Claude | Codex |
| --- | --- | --- |
| Lookups, searches, summaries, read-only checks | Haiku subagent | `-c model_reasoning_effort=low` |
| Routine building: screens, forms, docs, small fixes, trials | Sonnet subagent | `medium` |
| Plans, architecture, security-critical code (contract scope, permissions, money, restore), security reviews | Opus (lead) | `high` |

## When an agent runs out of limits (handoff)

Work must never depend on one agent being available. All state lives in the repository, never only in a chat.

- **Keep state current.**
  - `TASKS.md` shows each task's status and **Next step**: the branch and the exact next action.
  - The last commit is always whatever is pushed on that branch (`git log -1 origin/<branch>`). A SHA written into a file goes stale with the next commit.
  - Each pull request description carries a checklist of what is done and what remains.
  - **Push work in progress often,** at least every checklist step and before any long run. `WIP:` commits are fine on task branches, and are squashed on merge. Nothing important lives only on one machine's working copy.
- **If Claude is out:**
  - The owner runs `codex` in the project folder and says: "Read AGENTS.md and TASKS.md and continue the next task."
  - Codex takes over the lead's building tasks except merging. In interactive mode it may commit and push after the owner approves.
- **If Codex is out:**
  - Claude builds Codex's tasks too.
  - Reviews are done by a fresh Claude subagent that has not seen the code, marked on the pull request as **"Interim review (Claude subagent); Codex re-review pending"**.
- **Merging waits for the real cross-review.**
  - Work continues on new branches based on the unmerged branch (stacked pull requests), so nobody waits.
  - When the missing agent is back, it reviews the pending pull requests oldest first. Then they merge in order.
  - **When a parent pull request merges, the child is rebased onto `main`.** Its approval, green CI and owner OK must all be on the final rebased head, not on an earlier one.
- **Running Codex non-interactively from Claude:**
  - Pass `< /dev/null`, wrap it in `timeout`, and use `--sandbox read-only` for reviews.
  - For builds in a worktree, use `--sandbox workspace-write -c sandbox_workspace_write.network_access=true`.
  - The Codex sandbox always keeps `.git` read-only and cannot use the GitHub login. So Codex leaves its changes uncommitted, and Claude commits them (crediting Codex), pushes and opens the pull request.
  - Each agent's worktree has its own dev and test databases. Codex runs tests with `-c phpunit.codex.xml` (`su_portal_codex_test`), which is local and never committed.

## Deployment (cPanel)

- **Document root:** the domain points at `public/`. Code, `.env` and `storage/` stay outside the web root.
- **Production release script only:**
  1. Take a backup or Neon branch first.
  2. `composer install --no-dev --optimize-autoloader`
  3. `php artisan migrate --force`
  4. `php artisan config:cache route:cache view:cache event:cache`
  5. `php artisan queue:restart`
- **Never in production:** `composer setup`, `key:generate` or migrations run by hand.
- **Dev tools never in production:** `--no-dev` keeps Boost, Pest and Larastan off the server.
  - Production and any shared host also set `BOOST_ENABLED=false` and `APP_DEBUG=false`. If dev packages ever slipped in, debug mode would expose Boost's browser-log endpoint.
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
- Fast at scale? No N+1, lists paginated, filters indexed, heavy work queued?
- Screens follow the UI standard (plain language, empty, loading and error states, accessible, checked in the browser)?
- URLs follow the URL rules (readable, ULID route keys in client URLs, no secrets, named routes)?
- Any loose ends: TODOs, swallowed exceptions, missing failure paths, unhandled time zones (Australia/Sydney)?

## Commits

- Write clear messages that say what changed and why.
- End commit messages with the attribution line the agent's harness specifies, if any.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.3. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== herd rules ===

# Laravel Herd

- The application is served by Laravel Herd at `https?://[kebab-case-project-dir].test`. Use the `get-absolute-url` tool to generate valid URLs. Never run commands to serve the site. It is always available.
- Use the `herd` CLI to manage services, PHP versions, and sites (e.g. `herd sites`, `herd services:start <service>`, `herd php:list`). Run `herd list` to discover all available commands.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
