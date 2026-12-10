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
| 6A | Lunar 1.5 install, panel locked, contract customer group, `contract_products`, guarded price service | Codex | Claude | Built (`codex/lunar-adopt`, PR #6; interim blockers closed by the lead); in the 4A/4B stack | Codex review when back, then owner OK |
| 3 | Sign-in on Filament 4 for both guards (`staff`: Lunar panel; `web`: client panel), app-code MFA, step-up one-time code, expiring invites | Claude | Codex | Built, in review (PR #8, stacked on 6A) | Branch `claude/sign-in`: Codex reviews the build (see plan Build notes); rebase on `main` after 6A merges |
| 4 | Roles and levels (spatie per guard), see-down-not-sideways, non-delegable restore permission | Claude | Codex | 4A built; Claude interim review APPROVE (its one non-blocking fix done); 298 tests green. Waiting for ONE final Codex review (workspace out of credits since 2026-12-10) | Branch `claude/roles`: when Codex has credits, run one Codex read-only review (effort high) of `git diff origin/claude/sign-in...HEAD`, with the plan's review sections as context; fix only what it raises; then the owner's OK on PR #11. Then plan 4B stacked on `claude/roles` |
| 4B | Client memberships, client roles, invitations, client panel access | Claude | Codex | Built (PR #17); Claude interim review APPROVE (round 2); 333 tests green. Waiting for one Codex review | One Codex read-only review when back, then owner OK. Next task: 6A (Lunar adoption), per milestones |
| 7 | Contract branding (logo, colours, help contact) | Claude | Codex | Building (Sonnet, `claude/brand-build`, plan PR #9) | Opus interim review |
| 8 | Contract builder: parts, blocks (incl. decoration and freight, owner rev 2), check and publish wired to 12C versions | Claude | Codex | Building (Sonnet, `claude/builder-build`, plan PR #12 rev 2) | Opus interim review; then engines read the block settings |
| 12A | Allowance ledger and funding rules | Claude | Codex | Built (PR #24); interim findings fixed (484 tests on 8.3; whole-line reserves, one-request cover limit) | Codex review when back; 13A/16 items in build notes |
| 12B | Who pays each line, order states, approvals | Claude | Codex | Built (PR #27); Opus interim CHANGES, all 4 fixed (693 tests) | Merge refund records with 14 (plan in 14 build notes); Codex review |
| 12C | Delivery rules, checkout fields, contract versions | Claude | Codex | Built (PR #23); interim APPROVE; findings fixed (470 tests) | Codex review when back, then owner OK |
| 12D | People's addresses, add-your-address prompt, G-NAF address suggestions | Claude | Codex | Built (PR #25); Opus interim APPROVE; all findings fixed (534 tests) | Codex review when back, then owner OK |
| 13A, 13B, 14 | Storefront and checkout; my orders, ordering for others, approvals inbox; Stripe (stripe/stripe-php) and refunds | Claude | Codex | Plans reviewed (PR #19). 14 foundation built (PR #30), Opus findings being fixed. 13A building (`claude/storefront-build`) | Merge 12B+14 refunds, wire 14 into 13A |
| 11A, 11B, 15, 16 | Orders desk and people; dashboards, reports, activity log; invoices and receipts (Xero in version 2); order changes and ShipStation | Claude | Codex | Plans reviewed (PR #20) | Build per milestones (weeks 2–4) |
| 17–20 | Emails; staff catalogue screens; recycle bin and restore; deploy and operations | Claude | Codex | Plans reviewed (PR #21). 17 built (PR #29), Opus findings fixed. 18 built (PR #31), in Opus review. 19 building. 20 built (PR #28), Opus findings fixed; R2 package install waits for the owner | Codex reviews when back |
| R1 | Rulebook: Claude subagent reviews first, then one final Codex review | Claude | Codex | Open (PR #13) | Branch `claude/review-order`: Codex review when it has credits, then owner OK, then merge |
| 11 | Back office for Southern Uniforms staff: 11A orders desk (all contracts, who ordered, payer, approvals), people directory, global search; 11B dashboards, reports, activity log; fulfilment later | Claude | Codex | Not planned yet (gap found by the owner, 2026-12-10) | Write the launch scope map first (every user type's day-one journeys mapped to tasks); owner picks launch-day scope; see the launch scope map (PR #14); plan 11A after 4B |
| 6B | Cart pricing stage and cart guards | Claude (Codex out) | Codex | Built (`claude/cart-pricing`, PR #22); interim review APPROVE, findings fixed | Codex review when back; GST mode becomes a super-admin setting with audited price conversion (task 18 plan, owner decision 10 Dec); `config/lunar/pricing.php` stays `false` until then. |

Paths per task are listed in each task's pull request plan.
