# Task 2: Lunar trial (Codex), branch `trial/lunar`, never merged

Read AGENTS.md first. This is a trial: you may install packages here for evaluation only. Nothing from this branch is merged.

## Environment
- Working folder: this worktree only. Do not touch `../su-contract-portal`.
- PHP 8.3: run `"$HOME/Library/Application Support/Herd/bin/php83" artisan …` and `"$HOME/Library/Application Support/Herd/bin/php83" "$HOME/Library/Application Support/Herd/bin/composer.phar" …` (or `herd composer` if it resolves to 8.3). composer.json pins platform PHP 8.3; keep it.
- Database: PostgreSQL `su_portal_lunar` (already in `.env`). Use only this database.
- Packages: install only `lunarphp/lunar` (and what it pulls in). Verify the version supports Laravel 13 and PHP 8.3 on Packagist first. Prefer a stable release; if only a beta supports Laravel 13, say so clearly.

## Questions to answer, each proven by a Pest or PHPUnit test in `tests/Trial/`
1. **Contract prices:** can the same product have a different price per contract (Lunar customer groups or price lists), with no client seeing another's price?
2. **Split payer cart:** can one cart hold lines paid by the employer (allowance, invoiced) and lines paid by card, computed server-side, totals in integer cents?
3. **Approval states:** can an order sit in "awaiting approval" before payment or fulfilment, then be approved or rejected, using Lunar's order statuses or extension points?
4. **Fit:** does Lunar's admin panel (Filament) install alongside Laravel 13 cleanly? Any conflicts, abandoned dependencies, or `composer audit` findings?
5. **Cost of leaving:** if we drop Lunar later, how tangled would our contract engine be with it?

## Output
- Commit to `trial/lunar` with clear messages. Push the branch and open a **draft** pull request titled "Trial: Lunar evaluation (never merge)".
- PR description = findings: a table (question · works? · how · evidence test), `composer audit` output, the exact Lunar version, and a recommendation: **adopt Lunar** or **build a light catalogue ourselves**, with reasons.
- Be honest: if something only works with hacks, say so.
