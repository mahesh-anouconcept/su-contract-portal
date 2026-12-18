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
| 6A | Lunar 1.5 install, panel locked, contract customer group, `contract_products`, guarded price service | Codex | Claude | Merged (PR #6) 10/12/2026 | Codex reviews merged work after the fact when back |
| 3 | Sign-in on Filament 4 for both guards, app-code MFA, step-up one-time code, expiring invites | Claude | Codex | Merged (PR #8) 10/12/2026 | Codex reviews merged work after the fact when back |
| 4 | Roles and levels (spatie per guard), see-down-not-sideways, non-delegable restore permission | Claude | Codex | Merged (PR #11) 10/12/2026 | Codex reviews merged work after the fact when back |
| 4B | Client memberships, client roles, invitations, client panel access | Claude | Codex | Merged (PR #17) 10/12/2026 | Codex reviews merged work after the fact when back |
| 7, 7B | Contract branding (logo, colours, help contact); branded sign-in page | Claude | Codex | Merged (PR #33, PR #36) 10/12/2026 | Follow-ups in `docs/plans/review-follow-ups.md` |
| 8 | Contract builder: parts, blocks, check and publish wired to 12C versions | Claude | Codex | Merged (PR #35) 10/12/2026 | Follow-ups in `docs/plans/review-follow-ups.md` |
| 12A | Allowance ledger and funding rules | Claude | Codex | Merged (PR #24) 10/12/2026 | Codex reviews merged work after the fact when back |
| 12B | Who pays each line, order states, approvals | Claude | Codex | Merged (PR #27; refunds merged with 14 in PR #34) 10/12/2026 | Wire the approval emails (Task 17 follow-up) |
| 12C | Delivery rules, checkout fields, contract versions | Claude | Codex | Merged (PR #23) 10/12/2026 | Follow-up: freight and quantity limits |
| 12D | People's addresses, add-your-address prompt, G-NAF address suggestions | Claude | Codex | Merged (PR #25) 10/12/2026 | Route its address email through Task 17's AddressReminder |
| 13A, 13B, 14 | Storefront and checkout; my orders, ordering for others, approvals inbox; Stripe and refunds | Claude | Codex | Merged (PR #37, #38, #34) 10/12/2026. PR #30 closed (superseded by #34) | Wire order, receipt and refund emails |
| 21 | Integration settings for the super admin (Stripe, ShipStation keys) | Claude | Codex | Merged (PR #40) 10/12/2026 | Codex reviews merged work after the fact when back |
| 11A, 11B, 15, 16A | Orders desk and people; dashboards, reports, activity log; employer invoices (Xero in version 2); ShipStation dispatch, shipments and delivered | Claude | Codex | Merged (PR #43, #46, #44, #45) 11/12/2026 | Codex reviews merged work after the fact when back. Follow-ups in `docs/plans/review-follow-ups.md` |
| 16B | Returns (16B-1), exchanges (16B-2), order edits (16B-3) | Claude | Codex | 16B-1 merged (PR #48) 11/12/2026. Plan: `docs/plans/task-16b-returns-exchanges-edits.md` | 16B-3 order edits, then 16B-2 exchanges |
| 11C | Leavers: people who left a contract (deferred from 11A) | Claude | Codex | Merged (PR #47) 11/12/2026 | Codex reviews merged work after the fact when back |
| 17–20 | Emails; staff catalogue screens; recycle bin and restore; deploy and operations | Claude | Codex | Merged (PR #29, #31, #32, #28) 10/12/2026 and 11/12/2026 | Follow-ups: email triggers, recycle bin gap |
| R1 | Rulebook: Claude subagent reviews first, then one final Codex review | Claude | Codex | Merged (PR #13) 10/12/2026 | Done |
| Redesign R1 | Theme and shell (plan: `docs/plans/task-r-redesign.md`, PR #61) | Claude | Codex | Plan amended 12/12/2026 | Redesign R1 building on branch claude/redesign-r1-theme |
| Redesign R2 | Staff dashboard and inboxes | Claude | Codex | Not started | After Redesign R1 |
| Redesign R3a, R3b | Contract hub, accounts tree, CSV import of people; guided setup and builder | Claude | Codex | Not started | R3a after R2; R3b after R4b |
| Redesign R4b, R4a | Contract price grid; product editor | Claude | Codex | Not started | R4b after R3a (parallel with R5); R4a late |
| Redesign R5 | Orders, comments, packing slip | Claude | Codex | Not started | After R3a (parallel with R4b) |
| Redesign R7, R9 | Act on behalf (own build, no package); auth screens | Claude | Codex | Not started | After R5 (in parallel) |
| Redesign R8a, R6a, R8b | Client shop and checkout; Trash, Stripe key sets, super admin profile; client admin screens | Claude | Codex | Not started | R8a with R6a; R8b last |
| Redesign R6b, R10 | Settings hub and timeline (if time allows); reports | Claude | Codex | After launch | Feature freeze 03/01/2027 |
| B3 | Journey gap: accounts tree (head office, branches), sizes and options, invite the first client admin, onboarding journey test | Claude | Codex | Merged (PR #53) 11/12/2026 | Codex reviews merged work after the fact when back |
| S2a | OWASP hardening: headers, Host pinning, sessions, security events, alerts | Claude | Codex | Merged (PR #51) 11/12/2026 | Enforce CSP before 01/01/2027 (see S2a progress note) |
| S2b, S2c | Stripe test and live key sets; AES-256-GCM, `security:reencrypt`, Argon2id | Claude | Codex | Not started | Plan, Fable plan review, build |
| B1, B2 | Journey gaps: shipping and later changes on checkout orders; builder and engine share contract keys | Claude | Codex | Merged (PR #52, #54) 11/12/2026 | Codex reviews merged work after the fact when back |
| B4a, B4b | Engine rules and data safety (who may order, allowance single source, row locks); real-path journeys and race test | Claude | Codex | Merged (PR #56, #57) 11/12/2026 | Follow-ups in `docs/plans/review-follow-ups.md` |
| B4c | Flat freight per order, mandatory decoration per line, `staff_details` pick lists | Claude | Codex | Not started. Plan: `docs/plans/task-b4-engine-gaps.md` | After the demo, before launch. Owner question: do real contracts charge freight or decoration? |
| D1 | Demo data and owner testing guide | Claude | Codex | Merged (PR #50) 11/12/2026 and (PR #58) 12/12/2026. Loaded on local `su_portal` | Owner tests with `docs/demo/testing-guide.md` |
| 11 | Back office for Southern Uniforms staff (scope: launch scope map, PR #14) | Claude | Codex | Split into 11A and 11B (see above) | See 11A, 11B |
| 6B | Cart pricing stage and cart guards | Claude | Codex | Merged (PR #22) 10/12/2026 | GST mode becomes a super-admin setting with audited price conversion (Task 15) |
| LR | Late return exception (owner, 16/12/2026): staff accept one return past its window, for that one order line only. Needs the permission `Override:ReturnWindow`, which only a super admin grants, on a role or when creating a staff account. Each use needs a fresh MFA code (existing `StepUp`) and a written reason. Audited. Shown on the return and in Activity. The window itself never changes. | Claude | Codex | Not started. Reuses `ReturnRules::window()`, `StepUp` and the returns desk | Plan and Fable review after BP2b. Tests: refused without the permission, refused without a fresh code, refused for another contract's order, works once only. |
| MA | Money allowances (ledger and payer split): allowances in dollars as well as items, with reserve, release and refund (owner, 16/12/2026) | Claude | Codex | Not started. Money-reviewed (Opus). Reserved by the BP2 plan (`docs/plans/task-bp2-contract-canvas.md` §4) | Plan and Fable review. Must be done before BP3 Fill completes. |
| CV | Contract view for staff (owner, 16/12/2026): each contract page has an Overview tab (key numbers and recent activity) plus its own Orders, People, Products, Approvals, Returns and Invoices tabs, scoped to that contract. The global Orders, People, Returns and Invoices pages list all contracts, with a contract filter and a link back into the contract. One flow both ways. | Claude | Codex | Not started. **Before launch.** Reuses the existing desks and the old contract hub overview | Research (Shopify B2B company page, Stripe customer page), then plan, then build after option A. Tests: contract-scoped staff see only their contracts on both paths. |
| IM | Act as a client user (owner, 16/12/2026): permitted admin staff sign in as a client user to order or check things for them. Payments are never allowed while acting as someone else. | Claude | Codex | Not started. After the contract module | Research (a maintained impersonation package versus building it; Fable package review), then plan. Security: permission plus fresh MFA, a "Signed in as…" banner with Exit, every action audited as staff-acting-as-user, payment and card routes refused, a time limit, the same contract scope. Tests in both directions. |
| AC | Actions and coupons, after launch (owner, 16/12/2026): ready-made behaviours you attach in plain words (for example, a coupon "adds Amount to allowance"), plus approved-coupon lists. Research behaviour patterns first (Shopify Flow, HubSpot workflows). | Claude | Codex | Not started. **After 10/01/2027** | Research, then plan, then Fable review. Not needed for launch. |
| CF | Values for fields people add to a field group (owner, 17/12/2026, Grace Care demo): a field added in Structure must show where it is filled in. "Filled in by Southern Uniforms" on the Details step; "the client admin" on each person (People record, Import column, client portal); "the person ordering" on the order form. Needs where values are stored and their audit. | Claude | Codex | Phase 1 built on `claude/blueprint-builder`: Details inputs for contract-level added fields, per-person values on the People record and import column, orderer line; custom-only field groups are Details steps. 795 tests pass. **Before launch** | Phase 2: client portal person form (client admin fills per-person fields); file fields; pick lists that take choices from another field. Fable/Opus review of the diff. |
| LK | Super admin controls on field groups (owner, 17/12/2026): unlock a locked field with a fresh one-time code (rename, remove, edit choices; never change the type of a field an action reads); delete a field group, kept in the recycle bin for restore; "Created by" and "Changed by" on every field group, field, relationship and contract. | Claude | Codex | Phase 1 built on `claude/blueprint-builder`: Details inputs for contract-level added fields, per-person values on the People record and import column, orderer line; custom-only field groups are Details steps. 795 tests pass. **Before launch** | Phase 2: client portal person form (client admin fills per-person fields); file fields; pick lists that take choices from another field. Fable/Opus review of the diff. |
| DG | Relationships diagram, phase 2 (owner, 17/12/2026): a picture of how fields link, as a second view of the Relationships list. The disabled "Diagram" button is removed until then. | Claude | Codex | Not started. **After 10/01/2027** | Research diagram views (Strapi, Directus, Airtable). A drawing library needs a package review first. |
| P1 | Honest status (contract-builder one plan, piece 1): reasons under To do, wrong rules dropped, required groups added to older contracts | Claude | Fresh review | Built, tests pass; pushed on `claude/blueprint-builder` | Owner checks Grace Care (dry run: `herd php artisan contracts:ensure-required-groups`; apply with `--apply --as=<email>`), then piece 2 |
| P2 | People and places (contract-builder one plan, piece 2): one section for organisation shape, sites and who logs in (managers only adds staff without a login, ordered for); "who orders" asked only in Who can order (Main admin no longer ticks it; the publish sets it); Staff details lists picked on the People record and checked in the import | Claude | Fresh review | Built, tests pass; pushed on `claude/blueprint-builder` | Owner checks Grace Care (opening it maps Account structure and Sites onto People and places; dry run `herd php artisan contracts:ensure-required-groups`). Owner to decide the 2 demo contracts whose ticks disagree with Who can order (see PR). Then piece 3 |
| P3 | Built-in fields like Strapi's User fields (contract-builder one plan, piece 3): rename, hide, require and help tip on a built-in field, stored on the card's field (`label`, `hidden`, `required`, `tip`) and carried by the snapshot; type and delete stay locked; only fields the engine can run without are hideable (Contact phone, the three Staff details lists) | Claude | Fresh review | Built, tests pass; pushed on `claude/blueprint-builder` | Owner checks Grace Care: Structure > Staff details > a built-in field (Basic: name and help tip; Advanced: Required, Hide). Then piece 4 |
| P4 | Every step finished inside the step (contract-builder one plan, piece 4): Main admin (choose a person already in the contract or invite by email, placed in the head office, ticks in the same step), Sites (add, rename, address, remove inside People and places), Products and prices (pick from the catalogue, price in integer cents) and Embroidery (addable from Structure, set up in its own step); the decoration payer answer moves to Who pays on open (idempotent, audited) | Claude | Fresh review | Built; tests in `tests/Feature/Blueprint/StepsFinishedInsideTest.php`; pushed on `claude/blueprint-builder` | Owner checks Grace Care: Details > Main admin, People and places, Products and prices. Then piece 5 |
| P5a | Guided new-contract assistant (contract-builder one plan, piece 5, first half): New contract screen with three starts (Copy disabled, Coming later), one question at a time with replies, Change, Set up so far and per-option (i); Create builds the draft through the engine's own audited save paths. Gaps go to a Notes field group: money limits, limit by something else, itemised branch invoices, set-date and head-office delivery | Claude | Fresh review | Built, tests pass. Pushed on `claude/blueprint-builder` | `docs/features/task-p5a-guided-start.md`. Next: piece 7 adds "Anything else this contract needs?" |

Paths per task are listed in each task's pull request plan.

## Handoff for the next session (written 10 December 2026, updated as agents finish)


**OWNER DECISION, 10 December 2026: merge the stack now, with Fable replacing Codex.**
- **Final cross-review:** a fresh **Fable** review, done once per PR, replaces Codex. It runs after the Opus interim review that every PR already has.
- **The owner's OK is given once, for the whole stack.** It is recorded here and should be quoted on each PR as "Owner OK: blanket approval 10 Dec 2026".
- **Merge order** (oldest parent first): #11 (4A) → #8 (3) → #17 (4B) → #6 (6A) → #22 (6B) → #24 (12A) → #23 (12C) → #25 (12D) → #27 (12B) → #34 (refund merge) → #37 (13A) → #33 (7) → #36 (7B) → #35 (8) → #29 (17) → #31 (18) → #32 (19) → #28 (20). The AGENTS PRs #13 and #26 go first.
  - Check the real parent of each PR with `gh pr view N --json baseRefName`.
- **For each PR:**
  1. Rebase it onto `main` once its parent has merged.
  2. Wait for green CI.
  3. Run the Fable review. Read-only, Fable model, with the diff against `main` and AGENTS.md. Verdict APPROVE or CHANGES.
  4. If CHANGES, Sonnet fixes and Fable re-checks only the fixes.
  5. Record the approvals on the PR, then the lead merges.
  6. Delete the worktree once its PR has merged.
- **When Codex has credits again,** it reviews the merged PRs after the fact, oldest first. Anything it finds becomes a normal fix task.
- **13A is finished: PR #37, 923 tests, all checks pass.** It still needs its **Opus interim review first**. The review must look at:
  - `SavedPayableOrders` uses `withoutGlobalScope` for the cross-contract stale list (allow-listed; the lead must review it);
  - orders are written directly, not through Lunar's `CreateOrder`;
  - the payment intent is opened after commit, and the confirmation page retries it;
  - `CheckoutSessions` is still used by `OrderExits`.

  Not done yet: a browser test of the Stripe.js card form, which needs `STRIPE_KEY`.
- **No agents are running.** Every agent from this session has finished.

**Session of 10 December 2026 (later), progress:**
- **Fable final reviews:**
  - #13: APPROVE at 70d453a.
  - #26: APPROVE at 452fe0e, after one fix round.
  - #6: APPROVE at f70f2d7, with follow-ups listed below.
  - CI is green on #13 and #26.
- **Merge blocked:** the Claude Code permission check refused both `gh pr merge` and posting the approval comments. The owner must allow this in the session, or merge by hand. Order: #26, then #13, then #6.
- **Recycle bin gap:** PersonAddress, AllowanceGroup, AllowanceRule and AllowanceGroupProduct are hard-deleted (audited); add soft deletes, restore and tests.
- **#6 follow-ups** (one fix task after merge):
  - Should-fix:
    - The `Catalogue::products()` name search misses plain `Text` names.
    - The reserved-permission guard hooks only Spatie's base class; use `PermissionRegistrar::getPermissionClass()`.
    - Set `lunar.urls.generator` to null, so no unaudited `lunar_urls` rows are written.
  - Nits:
    - Guard `CatalogueBuilder::touch()`.
    - `Schema::hasColumn` runs on every Contract save.
    - The group name never syncs after the first copy.
    - Rolling back and re-migrating fails (add to the docs).
    - `validateCatalogueWrite` runs twice.
- **Opus interim reviews:**
  - #36 (7B): APPROVE. Sonnet is adding the MFA-step membership tests and the `SignInBrand` memo.
  - #37 (13A): CHANGES.
    - Card form never mounts (Livewire morph scripts).
    - False "Nothing was charged" message.
    - Cancel does not cancel the Stripe intent.
    - Plus nits.
    - The billing address now follows the buyer (decided by Fable for the owner).
    - Sonnet is fixing all of these. A manual Stripe test-mode browser check is still needed (`STRIPE_KEY`).
  - #35 (8): CHANGES.
    - The ceiling must apply from the version's start date: `ClientAccess` reads the live version.
    - The docs must say engines price from the published snapshot.
    - Stale-form overwrite guard.
    - Plus nits.
    - Sonnet is fixing all of these.
- **13B:** Sonnet is building it in worktree `su-orders`, branch `claude/orders-build`, stacked on 13A.
- **Removed worktrees:** 13 finished worktrees, all pushed. Kept: su-shop, su-builder, su-brand, su-orders, su-ops (pending composer require), su-contract-portal-codex.

**Session of 10 December 2026, evening: the merge chain is running (lead: Opus).**
- **Merged into main:** #26, #13, #6, #8, #11, #17, #22 and #24.
- **Merge method:** squash merge. Each child is synced with main without a force push, using a merge commit that keeps the child's tree plus main's own changes. Sibling PRs built on the same parent (for example #23 after #24) need a real merge that keeps both sides; a Sonnet agent does it.
- **Owner decisions this session:**
  - Merge everything that passes the checks, without asking.
  - Integration keys (Stripe, ShipStation) are set by the super admin in the panel: task 21, branch `claude/integration-settings`.
  - Never block on missing keys or on a manual Stripe check.
- **Fable decisions for the owner:**
  - The billing address follows the buyer.
  - 13B recipients are memberships with `is_recipient`.
  - Spend excludes orders awaiting approval or payment, and is net of refunds.
  - Packages approved: stripe/stripe-php, spatie/laravel-backup, spatie/laravel-health.
- **New PRs:** #38 (13B, on 13A); task 21 integration settings (on 13A).
- **Review follow-ups:** all non-blocking findings are in `docs/plans/review-follow-ups.md`. Items marked "before X" must land before X ships.
- **Next merges, in order:** #23 (merge with main in progress), #25, #27, #34, #37, #33, #36, #35, #29, #31, #32, #28, then #38 and task 21.
- **Owner open items:**
  - Choose a dead-man's-switch service.
  - Confirm the G-NAF product and licence.
  - ~~Invoice at approval or dispatch?~~ Answered 11/12/2026: each order is billed to the employer 14 or 30 days (set per contract) after its delivery date. Employee-paid lines are excluded (see review-follow-ups.md).
  - Equal-peer staff rule (Fable to decide).
  - R2 package install.
  - cPanel details.
  - ShipStation access.

**Read first, in order:**
1. `AGENTS.md`.
2. This file.
3. `docs/plans/milestones.md` and `docs/plans/launch-scope-map.md`, both on branch `claude/launch-scope` (PR #14). The scope map now includes the Fable gap list and task A1.
4. The build notes for the task you pick up: `docs/plans/task-*-build-notes.md` on its branch.

**How we work (owner rules, also in memory):**
- **Model roles:**
  - Opus is the brain: plans, reviews, decisions.
  - Sonnet does all the building and fixing.
  - Fable stands in for the owner on package approvals and unclear questions (PR #26), and is the brain only if Opus can't run.
  - Codex builds when it has credits, and gives the final cross-review.
- **Never stop when ahead.** Run independent tasks in parallel, each in its own worktree with its own test database.
- **Flow per task:** Sonnet builds → Opus interim review → Sonnet fixes → Codex final review → owner OK → lead merges.
- **PHP 8.3 in worktrees:** use `"$HOME/Library/Application Support/Herd/bin/php83"`. Plain `herd php` there is 8.5.
- **Tests:** each worktree has a git-excluded `phpunit.<name>.xml` pointing at its own `su_portal_<name>_test` database. Run suites serially, because parallel runs hit Postgres `max_locks_per_transaction`.

**The branch stack (none merged to main yet; all wait for Codex review and owner OK):**

| Branch | PR | Task | State |
| --- | --- | --- | --- |
| `claude/cart-pricing` | #22 | 6B | done |
| `claude/allowances-build` | #24 | 12A | done |
| `claude/delivery-build` | #23 | 12C | done |
| `claude/addresses-build` | #25 | 12D | done |
| `claude/payer-build` | #27 | 12B | done |
| `claude/payments-merge` | #34 | 12B + 14, one refund model | done (783/783, verified by the lead) |
| `claude/storefront-build` | #37 | 13A | built (923 tests); needs an Opus review before Fable |
| `claude/stripe-build` | #30 | 14 | merged into #34 |
| `claude/emails-build` | #29 | 17 | done |
| `claude/catalogue-build` | #31 | 18 | done |
| `claude/restore-build` | #32 | 19 | done |
| `claude/ops-build` | #28 | 20 | done |
| `claude/brand-build` | #33 | 7 | done (572 tests) |
| `claude/brand-signin` | #36 | 7B | built (593 tests); needs Opus review |
| `claude/builder-build` | #35 | 8 | built (628 tests); needs Opus review |

- "Done" means built, reviewed by Opus, and every finding fixed.
- Earlier, still waiting for Codex: 4A (#11), 4B (#17), 6A (#6), 3 (#8), AGENTS review order (#13), AGENTS Fable rule (#26).
- Plans: #12 (task 8, revision 2), #14 (scope map), #15, #16, #18, #19, #20, #21.

**Status of the agents still running when this was written** (the lead updates this when each one finishes):
- 13A (`su-shop`): **built, PR #37.** Its open items are listed above.
- 8 (`su-builder`): **built, PR #35** (628 tests, all checks pass). The 12C temporary publish form is gone. Open items:
  - The product lock with a reason (rev 1 item 5) is not built. It needs `audits.reason` in the hash chain plus 6A catalogue guards. Ask Fable where it belongs.
  - The browser check (laptop and narrow widths) is not done.
  - Every part is currently required. Confirm this with Fable.
  - The decoration artwork is a text reference until 18's media is wired in.
- 7 (`su-brand`): **done**. Review fixes are in, and the fix also caught a real bug: Filament cached a stale palette, so `ClientTheme` now resets it on each request.
- 7B: **built, PR #36** (593 tests). Open item: the membership check is tested only at the password step. Add tests for the one-time code step and the final sign-in step.
- 12B+14 merge (`su-pay`): **done.** Review fixes are in: a bank-transfer cap, a single lock order (order first, then refund), a single stale-payment sweep (14's), and the database tests restored. The full suite passes 783/783, checked by the lead.

**Next steps for the new session, in order** (superseded: see Progress, 11/12/2026, below):
1. **Opus interim review** of #37 (13A), #35 (8) and #36 (7B), then Sonnet fixes. After that, the Fable final review and merge, following the decision above.
2. **13B: my orders, ordering for others, approvals inbox.** Then **11A** (orders desk and people; add the staff reader check in the 5 places listed in `docs/plans/task-19-build-notes.md`), **11B**, **15** (invoices, reconciliation, accounting codes, GST mode setting, logo on PDFs), and **16** (ShipStation, eParcel, typed freight and decoration lines). Build them in parallel once 13A exists.
3. **Follow-ups the reviews assigned:**
   - 12C: freight and quantity limits.
   - 4B or 13B: bulk CSV import of people.
   - 11A: leavers.
   - 15 and 19: contract end.
   - 13A: terms acceptance and the help footer.
   - 20: error tracking and the staff guide.
4. **Task A1:** rebuild every existing contract on staging and run its full journeys. This needs read-only Aeralife access from the owner.

**Waiting on the owner:**
- Codex workspace credits.
- Running `composer require league/flysystem-aws-s3-v3` in `su-ops` (it was blocked by the permission prompt).
- An R2 bucket lock rule in Cloudflare.
- cPanel details, plus whether `pg_dump` and `pcntl` are available, by 20 December.
- ShipStation test access by 21 December.
- The mail provider (Google Workspace).
- Read-only Aeralife access, for task A1.
- Answers on: first client and its headcount; whether items are embroidered (now a block, so this is just a confirmation); freight per contract (now a block, so this is just a confirmation).


### Progress, 10/12/2026, late evening

- **Merged to main:** #26, #13, #6, #8, #11, #17, #22, #24, #23, #25, #33 and #27.
- **Method change:** PRs now merge strictly one at a time, in the order sync, CI, merge. Parallel syncs kept undoing each other, because every task edits the same shared lists (StaffPermissions, StaffPanelAccess, LunarPanelServiceProvider, filament-shield, feature reference).
- **Follow-up task:** split those lists so each feature registers itself in its own file.
- **#40 (task 21, integration settings):** the owner approved squashing the branch. An earlier commit held literal fake Stripe keys that failed the full-history gitleaks scan for every PR. Tests now build fake keys at runtime with `fakeKey()`.
- **Fable approved, waiting for sync, CI and merge:** #34 (sync in progress), #35, #36, #37, #38, #40, #28, #29, #31 and #32.
- **Next merge order:** #34, #37, #38, #40, #35, #36, #28, #29, #31, #32. Then #30 (superseded by #34, close it) and #39 (this PR).

### Progress, 11/12/2026, early morning: Task S1 ready

- **S1 (PR #41, `claude/feature-manifests`)** is built. Opus interim review: APPROVE, with the Lows fixed. Fable final review: APPROVE.
- **CI:** the private repository ran out of Actions minutes. The owner made the repository public on 11/12/2026, and CI now runs free. CI also runs once per change now (pull requests, and main after merge).
- **`composer audit`:** one false positive is ignored by ID with its reason (laravel/mcp, dev only). See docs/plans/package-review.md.

### Progress, 11/12/2026: merge chain complete

- **Every build PR is merged to main:** Tasks 4B, 6B, 7, 7B, 8, 12A to 12D, 13A, 13B, 14, 17, 18, 19, 20 and 21.
- **Merge fixes caught by the final Fable reviews:**
  - #29: the staff emails page was refused to every staff member.
  - #32: re-adding a removed catalogue product failed.
  - #28: contract logos were missing from the backup.
  - All three were fixed and tested before merge.
- **Open PRs:**
  - Plan PRs: #9, #12, #15, #16, #18, #19, #20, #21, #10 and #14. Their tasks are built, so close them or keep them as records.
  - #2 is a trial and is never merged.
- **Next step:**
  1. Follow-up task: split the shared lists (StaffPermissions ACTION_ONLY, StaffPanelAccess WITH_MFA, the panel `pages()` lists, the filament-shield exclusions, AppServiceProvider bindings, raw-sql-allowlist, the Pest helpers) so each feature registers itself in its own file.
  2. Follow-up fixes from `docs/plans/review-follow-ups.md`: email triggers, the recycle bin gap, duplicate list entries.
  3. Build 11A (back office), 11B (reports), 15 (invoices), 16 (ShipStation) and A1, one task at a time, branched from main.
  4. **Last, after every build task (owner request, 11/12/2026):** a demo for the boss.
     - Update the local database with `migrate`, never `migrate:fresh`.
     - Add a `DemoSeeder`. It is idempotent and refuses to run in production. It builds three contracts, one of each type (employer pays with approval, allowance, employee pays), through the app's own services. It adds only a few users: one super admin, plus one contract admin and two employees per contract.
     - Do a browser check of sign-in, shop, checkout and approval.

### Progress, 11/12/2026: Task S2a (OWASP hardening, PR #51, `claude/security-hardening`)

- **S2a** is built: security headers, Host pinning, session limits, security-event audit rows, throttled alerts, account-change emails and the smaller audit fixes. See `docs/features/task-s2a-owasp.md`. S2b (Stripe test and live keys) and S2c (AES-256-GCM, Argon2id) are not started.
- **Next step (CSP enforcement, before 01/01/2027):** the Filament nonce must come first. Enforcement is blocked until Filament's inline `<script>` tags carry a nonce (`layout/base.blade.php`, `page/index.blade.php`, `sidebar.blade.php`). Only Livewire uses `Vite::cspNonce()` today. First add the nonce to those tags. Then read the `Content policy violation` log lines from real pages (staff panel, client portal, checkout with Stripe), and change `SecurityHeaders` to send `Content-Security-Policy` instead of `Content-Security-Policy-Report-Only`. Until then only `frame-ancestors` is enforced. The policy already allows `https://*.js.stripe.com`.

### Progress, 11/12/2026 (later): 11A, 11B, 11C, 15 and 16A merged

- **Merged to main:** 11A (#43), 16A ShipStation (#45), 11B reports (#46), 15 invoices (#44) and 11C leavers (#47).
  - Each one went through an Opus interim review and a Fable final review, and had green CI.
  - Owner OK: blanket approval.
- **Package added:** `barryvdh/laravel-dompdf` ^3.1.2 and `dompdf/dompdf` ^3.1.6, for invoice PDFs. Fable approved them for the owner. They are recorded in `docs/plans/package-review.md`.
- **Secret scan:** `.gitleaksignore` lists two exact findings, both a fake Stripe-style key in an old test commit from the 11B branch. Only checked fake values may be added there.
- **Owner checks before go-live:**
  - Does cPanel have the PHP `dom` and `mbstring` extensions? dompdf needs them.
  - ShipStation has no sandbox, so set up a test store before any live call.
  - Privacy notice wording: audit history cannot be edited.
  - Must records be kept 7 years or 5?
  - Each client contract's privacy terms.
- **Next step:**
  1. 16B-1 returns (PR #48): fix the interim review, then the final Fable review, then merge.
  2. 16B-3 order edits, then 16B-2 exchanges. Use the same plan file.
  3. A1 needs read-only Aeralife access from the owner.
  4. Last: the demo seeder and the browser check (see the step above).
- **CI time limit:** raised from 30 to 45 minutes on 11/12/2026. The suite has about 2,000 tests and takes 21 to 23 minutes, and runs on other branches went past 30. Speed it up before it reaches 40 minutes, for example by splitting it into parallel CI jobs.
- **Branch updates:** AGENTS.md says to rebase onto `main`. This session's permission settings block force-push, so on 11/12/2026 branches were brought up to date by merging `origin/main` into them instead. Squash-merge keeps main linear. Merging `main` in is acceptable when force-push is not available.

### Progress, 11/12/2026 to 12/12/2026: B4 and the demo merged

- **Merged to main:** CI runs in 4 parallel processes (#55), B2 (#54), B4a (#56), B4b (#57), the demo (#50) and the demo real-run fix (#58).
  - Each went through an Opus interim review and a fresh Fable final review, with re-checks after every fix round. Each had green CI on its final head. Owner OK: blanket approval.
- **Demo:** `DemoSeeder` ran on the local `su_portal` database on 12/12/2026: 3 contracts, 15 orders in every state, 2 invoices, 3 completed returns. A second run added nothing.
  - The first real run failed (`AuditRow::write` needs a transaction). Tests missed it because `RefreshDatabase` always supplies one. `tests/Unit/DemoSeederOutsideTransactionTest.php` now seeds outside a transaction.
  - `tests/Feature/Demo/DemoScreensTest.php` opens every manifest page per demo role and asserts exact opened, refused and skipped sets.
  - Not done: a click-through in a real browser. The Chrome extension was not connected.
- **Production fix in the demo work:** `StalePaymentSweep` skips an order whose PaymentIntent Stripe does not know, and alerts staff once a day per order (`sweep_unknown_payment_intent`).
- **Next step:**
  1. The owner tests the demo with `docs/demo/testing-guide.md`.
  2. S2b and S2c (Stripe key sets; GCM, re-encrypt, Argon2id).
  3. 16B-3 order edits, then 16B-2 exchanges.
  4. B4c (freight, decoration, pick lists), after the owner answers the freight and decoration question.
  5. CSP enforcement before 01/01/2027 (see the S2a note).
  6. A1 needs read-only Aeralife access from the owner.

## Progress, 12/12/2026 (redesign)

- Merged: #60 (picker modals, refund button), #63 (spend report net of refunds, Codex), #62 Redesign R1 (theme and shell), #65 Redesign R2 (dashboard and inboxes), #64 Redesign R4b (contract price grid, Codex).
- Codex workspace is out of credits (12/12/2026). Claude builds alone, one lane, until the owner refills it.
- Next: Redesign R3a (contract hub, people CSV import) on `claude/redesign-r3a-hub`; then R3b, R5, R7, R9, R8a, R6a, R4a, R8b (plan section 10).

### Progress, 16/12/2026: BP1 Blueprint builder (PR #85, `claude/blueprint-builder`)

- **Owner decisions 16/12/2026:**
  - The contract builder becomes Blueprint (structure) then Fill (data).
  - Blocks work like Strapi's Content-Type Builder: fields, the "+ Add another field" dialog, relations 1→1, 1→∞ and ∞↔∞, and a global block library.
  - Build it fresh. Reuse backend logic. Never interlink old screens.
  - Two real hard-copy contracts are to be modelled as a test once Blueprint is ready. Afterwards: per-contract FAQ and static pages, like Aeralife's.
- **Plan:** `docs/plans/task-bp1-blueprint-builder.md`, closed after 4 review rounds (2 Fable, 2 Opus). The decision record is in its section 9.
- **BP1a (backend):**
  - Done and pushed: the `blueprint_block` type, relations, the library tables and the `Manage:BlockLibrary` permission.
  - Opus code review fixes applied.
  - Full suite (parallel, 4 processes): 3037 of 3042 passed. RawSql and BuilderScreens were then fixed.
  - Environmental only: ShellNavigation and StaffInvitation fail while the owner's Vite dev server runs (`public/hot`).
  - The TOTP-step test is time-flaky.
- **BP1b (Blueprint page `/admin/contracts/{slug}/blueprint`):**
  - Built, and walked in a real browser on a live contract. Each of these works: create block, add fields, relation, refusal with the right reason, rename on blur, move, and drag from the library.
  - There is no browser-test package in the repo. Adding one needs a rule 7 review.
- **Next step:**
  1. Show the owner, and get a verdict.
  2. Show refusal messages in one place only (they appear 3 times today).
  3. A fresh Opus code review of BP1b. Its scope edits go beyond the plan: `ContractHub`, `StaffNavigation`, `BlockRegistry` messages.
  4. BP1c: the library page, save back, publish check.
  5. Then BP2 (Fill).

### Progress, 16/12/2026 (later): BP2 contract canvas (PR #85, `claude/blueprint-builder`)

- **Owner model:** Blueprint is the foundation, built in its own menu area, "Contract builder". The contract tabs that gather data are generated from the blueprint (BP3). The client dashboard is generated from blueprint plus data.
- **Plan:** `docs/plans/task-bp2-contract-canvas.md`, after 3 reviews. §14.x (MFA plus `Edit:ContractBlueprint`) is deferred by the owner; its WIP is on `claude/blueprint-mfa`.
- **BP2a backend:** built, and Opus review fixes applied. The fixes sit in commit 181732c by mistake; a fresh re-review is still due.
- **BP2b Contract builder (Strapi-style, replaces the canvas):**
  - `/admin/contract-builder` (left panel), `/admin/contract-builder/{slug}` (components in order), `/admin/contract-builder/components/{slug}` (library component). Docs: `docs/features/task-bp2b-contract-builder.md`.
  - Four new library components (Client details, Contract period, Main admin, Account structure); 13 field types; types checkout cannot ask are left out of `customFields()`.
  - Not built: "Where used", component locks. "End on a later date" is a disabled placeholder until BP3.
- **BP2e Contracts area (owner-approved option A, 16/12/2026):** one menu item, Contracts, with child items All contracts, Templates, Field groups, Relationships. List at `/admin/contracts`; contract page `/admin/contract-builder/{slug}` with tabs Details, People and sites (placeholders), Structure, History, and a Setup guide with Go live on drafts; settings under `/admin/contract-settings`. Built-in links of the ready-made field groups are declared in `ComponentCatalogue` and shown read only. Docs: `docs/features/task-bp2e-contracts-area.md`.
- **Next step:**
  0. Details and People and sites tabs are now real (17/12/2026, branch `claude/blueprint-builder`): Details edits each engine block through ContractParts::save, People and sites reuses the accounts view. Next: owner verdict and a fresh review of both tabs; custom (own) field groups still have no values to fill. Then BP2d (Templates, Guided start).
  1. Owner verdict on the canvas.
  2. One fresh Opus code review covering BP2a fixes plus BP2b.
  3. BP2c, the Components tab.
  4. BP2d, Guided or Custom start.
  5. BP3 plan: generated contract tabs.
  6. Later: LR (late return exception), MA (money allowances), MFA §14.x.
