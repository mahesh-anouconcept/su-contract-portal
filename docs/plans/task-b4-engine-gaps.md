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
- [ ] Plan review (Fable), with decisions
- [ ] B4a build, review, merge
- [ ] B4b build, review, merge
