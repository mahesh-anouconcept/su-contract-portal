# Task B4: remaining engine gaps and review follow-ups (plan)

- **Owner:** Claude. **Reviewer:** Codex (Fable stands in).
- **Date:** 11/12/2026. **Base:** main a106318.
- **Source:**
  - B4 in `docs/plans/task-b-journey-gaps.md`
  - the B1, B2, B3 and S2a follow-ups in `docs/plans/review-follow-ups.md`
- **Owner guidance (11/12/2026):** "do not rush, goal is to build it solid". B4 and the medium follow-ups finish before the demo.

B4 is split into two pull requests, so each stays reviewable:
1. **B4a:** engine rules and data safety
2. **B4b:** journeys and test quality

## B4a: engine rules and data safety

### 1. Who may order (one source)
The rule is defined in three places today:
- the builder's `who_can_order` block
- the `who_orders` column on `Account`
- nothing in the engine reads either

Proposal:
- The published `who_can_order` block is the contract-wide rule. The engine enforces it at add-to-cart and at submit.
- `Account.who_orders` is either a per-account narrowing or removed.
- Fable decides which.

### 2. Allowance settings (one source)
The `allowance` block holds period, reset basis, retroactive policy and `cover_days`. `Allowances.php` (about line 346) reads `AllowanceSettings` instead.

Proposal:
- Pick one source and make the other read from it, or remove it from the builder.
- Fable decides which.

### 3. Builder keys that nothing reads
The builder writes these, but nothing uses them:
- decoration config
- freight config
- `invoice_schedule.frequency`
- `products.price_display`
- `staff_details`

Checkout writes product lines only, so decoration and freight are never charged.

For each key, Fable decides one of:
- implement it now (charges at checkout, with tests)
- keep it with a visible "not active yet" note
- remove it from the builder until it is built

**Business question:** do launch contracts charge freight or decoration?

### 4. Account and people safety (B3 review)
- **`ClientAccess::setActive`:** reactivating a person checks that their account is active.
- **Account locks:** `Recipients.php:57` and `AllowanceRules.php:261` attach to accounts under the contract-then-account lock.
- **`ClientInvitations::inviteMainAdmin`:** the service itself checks `StaffContracts::allows`, not only the page.
- **`RecycleBin` account restore:** takes the contract lock.
- **Deadlock risk:** `AuditChain` against a contract `FOR UPDATE`. Consider `FOR NO KEY UPDATE`. Fable decides whether to change it now or log it.
- **A main admin who has left:** the leavers flow must replace the main admin. A contract must never run without one. Or allow a new main admin invite once the old one has left.

### 5. Payer-model edges (B2 review)
- **`person` contracts:** block the staff allowance cover.
- **`AllowanceRequests` on person contracts:** decide whether to keep them. Today they are deliberate.
- **`pastAllowance`:** ignore fully cancelled lines.
- **`recheck`:** freeze the normalised block output, not the raw stored data.
- **`allowanceSummary`:** on a damaged version it shows a clear refusal, not a 500.
- **`employer` model:** decide whether it skips the allowance, as `person` does.
- **`card_extras_allowed`:** hide the toggle when `person` is chosen.
- **`help_contact`:** add it as a small optional builder block.

## B4b: journeys and test quality

1. **Real-path journeys** for the `employer` and `person` payer models through ship, deliver, invoice and return, with money checked to the cent. Employee-paid lines stay off invoices.
2. **The onboarding journey continues** past the employee accepting: sign in, order, approval by the configured approver, then ship, deliver and invoice.
3. **Fix the search flakes:**
   - `StaffScreensTest.php:83` ("Ivy" matches faker emails)
   - `OrdersDeskTest.php:130` (order number digits match a faker email)
   - Sweep for others of the same kind.
4. **A two-connection race test** for the account lock, if practical.
5. **Freight checks** in the who-pays split, if freight is implemented in B4a.

## Not in B4
- S2b (Stripe test and live keys) and S2c (GCM and Argon2id) keep their own pull requests.
- 16B-2 (exchanges) and 16B-3 (edits) keep their own pull requests.
- The demo branch is updated after B4.

## Checklist
- [x] Plan review (Fable), with decisions
- [x] B4a build (decisions 1 to 9; see `docs/features/task-b4a-engine-rules.md`)
- [ ] B4a review, merge
- [x] B4b build (PR #57; see `docs/features/task-b4b-journeys.md`)
- [ ] B4b review, merge
- [ ] B4c build, review, merge (after the demo, before launch)

## Changes from the Fable plan review (11/12/2026)

Fable decided these points for the owner. They override the proposals above.

### B4a decisions
1. **Who may order.**
   - The `who_can_order` block is the single source. A new migration drops `Account.who_orders`. Roles already narrow this per person.
   - Enforcement is one server rule beside the gate at `OrderSubmission.php:101`. It checks the block, then the ceiling, then the role.
   - The rule applies to cart add, checkout, `BulkOrders` and `Recipients`. A missing or unknown value is refused.
2. **Allowance.**
   - The `allowance` block is the source. Remove the `AllowanceSettings` form, `saveSettings` and the table, through a new migration.
   - Allowance periods read the live version. The cover window reads the order's pinned version.
   - Merge the two cover windows (`windows.cover_days` and `cover_window_days`) into one.
   - Enforce `retroactive_policy` in `cover()`, or remove it.
3. **Unused builder keys.**
   - `invoice_schedule.frequency`: already retired. Fix the Task 8 notes only.
   - `price_display`: remove it from the builder.
   - `staff_details`: keep it, marked "not active yet". Pick lists come in B4c.
   - Decoration and freight: mark both "not active yet". The publisher refuses any charged value until B4c.
4. **Main admin who has left.**
   - Allow a new invite. The code already does this through `Leavers::mark` and `Leavers::undo`.
   - Add a staff alert when a contract has no active main admin.
   - Reactivating a deactivated old main admin is refused with a clear message when a new main admin exists.
5. **`employer` model.** It keeps using the allowance first ("entitlement, then approval, company pays"). Explain this in the builder help text.
6. **`AllowanceRequests` on `person` contracts.** Block them, judged by the order's pinned version.
7. **`AuditChain`.**
   - Change to `FOR NO KEY UPDATE` now, through one helper used by every call site.
   - PostgreSQL only.
   - Add a raw-SQL allowlist entry.
8. **The B3 and B2 safety items from section 4 and section 5 stay in B4a.** These are:
   - `setActive`
   - account locks
   - the invite allows check
   - the `RecycleBin` lock
   - person allowance cover blocked
   - cancelled lines ignored in `pastAllowance`
   - `recheck` freezes normalised output
   - `allowanceSummary` refusal
   - `card_extras` toggle hidden for `person`
   - `help_contact` block
9. **S2a follow-up 1 is in B4a.** The `.htaccess` HTTPS redirect must not be skipped when a client sends `X-Forwarded-Proto: https`. S2a follow-ups 2 and 3 stay logged.

### B4b, added or changed
- Required journeys for all three demo contracts, on real paths:
  - employer pays with client approval
  - allowance with card extras, including the part-card payment, return and refund split
  - person pays by card
- The two-connection race test is **required**. It also proves decision 7.
- Who may order, tested in both directions:
  - `people` refuses bulk orders
  - `others` refuses own orders
- Update the "Engines must read" table in the Task 8 notes.

### New: B4c, after the demo and before launch
- Flat freight per order: employer or employee payer, with `free_over_cents`.
- Mandatory decoration per line, with `employer_always_pays`.
- `staff_details` pick lists.

Weight bands and per-address freight wait until after launch.

**Owner question (not blocking):** do the real contracts charge freight or decoration?
