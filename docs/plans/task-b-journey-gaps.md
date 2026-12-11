# Tasks B1 to B4: gaps in whole journeys, found by the demo seeder (plan)

- **Owner:** Claude. **Reviewer:** Codex (Fable stands in).
- **Date:** 11/12/2026. **Base:** main 7a81e58.
- **Source:** building the demo seeder (PR #50) found these gaps. An Opus trace confirmed each one by reading the code.

**Lesson.** Tests built orders and contract versions with helpers that skipped the real paths. That hid these bugs. From now on:
- a test that moves an order after checkout starts from the real checkout (`realOrder()`)
- contract tests publish through `ContractPublisher`

## B1: shipping and every later order change crash on orders placed through checkout (this PR)

**Cause**
- `OrderWriter.php:85` writes each `tax_breakdown` entry as `{description, identifier, percentage, total}`.
- Lunar's base `OrderLine` gets the Spatie activity `updating` hook through `HasModelExtending`. That hook runs the `TaxBreakdown` cast, which needs `value` and `currency_code`. Turning logging off does not stop it.
- So every update to a line placed through checkout throws:
  - ShipmentRecorder
  - OrderExits cancelRest (on the desk)
  - SavedOrderLines cover
  - ReturnCompletion
- Tests passed because `StubOrderLines` writes `[]`.

**Fix**
1. `OrderWriter::breakdown` writes Lunar's shape: `{description, identifier, percentage, value, currency_code: 'AUD'}`. Drop `total`, which nothing reads.
2. Update `CheckoutTest.php:401`.
3. `StubOrderLines` uses the same shared builder, so the two cannot drift.

**Tests**
- New `tests/Helpers/Journeys.php` with `realOrder()`. It uses services only: a real cart, `Checkout::place`, then `OrderSubmission`.
- New `tests/Feature/Journeys/RealOrderJourneyTest.php`. A real order goes through:
  1. approve
  2. send with `fakeShipStation`
  3. `ShipmentSync`
  4. `DeliveredSweep`
  5. `InvoiceGenerator::run`

  It checks the invoice amounts to the cent. It also covers cancelling the rest of a part-shipped order, and allowance cover with a refund. A returns step is added once 16B-1 merges.
- Regression test: `tax_breakdown` read through `Lunar\Models\OrderLine` gives an AUD price.
- **Data:** no production data exists, so no repair is needed. Local databases are seeded again.

## B2: the builder and the order engine use different keys (next)

The builder's keys are canonical, because they are validated and published through `ContractPublisher`. Published versions are immutable, and no production data exists.

| Block | Fix |
|---|---|
| who_pays | `OrderRules::whoPays` works out `card_extras` and `employer_pays_all` from `payer_model` and `card_extras_allowed`. |
| approval | Extend `ApprovalBlock` (type stays `approval`) with `mode` and `over_allocation_approver`. `OrderRules` reads `approval`. |
| who_can_order | Enforce `who_orders` (B4). |
| allowance, decoration, freight, invoice frequency, price_display, staff_details | Unused, or two sources of truth. B4 handles these, or they are removed from the builder. |

- Remove the test bypass (the `orderParts`, `approvals` and `publishVersion` helpers). Tests publish through `ContractPublisher`.
- End-to-end test: save the parts, publish, place an order, then check the payer split and the approval mode for each payer model and approver.

## B3: missing screens (parallel with B2)

1. **Accounts** (head office and branches).
   - Staff page showing the tree: create, rename, move, deactivate. Moves are refused if they would make a loop, or if the parent is in another contract.
   - Service `App\ContractEngine\AccountTree`.
   - New permission `Create:Account` in `app/Features/contracts.php`.
2. **Sizes and options.**
   - Define the `write-lunar-catalogue` gate in `LunarPanelServiceProvider::registerPermissionManifest`: active staff, with MFA, holding `Update:ProductOption`.
   - Add an options page with an `OptionWrites` service.
3. **First client admin.** A staff "Invite main admin" action that calls `inviteMainAdmin`. It needs a head office account (from item 1).

## B4: smaller engine gaps (after B2)

- **`delivered_on`.** Nothing writes it, so the cover window never applies. Write it when an order moves to Delivered.
- **Who may order.** Enforce `who_orders` from `who_can_order`.
- **Allowance settings.** Keep one source: the `allowance` block or `AllowanceSettings`.

## Open questions (Fable decides for the owner)

1. What does the builder's approver `manager` mean? The engine has no such approver.
2. When a contract has no approval block, what happens? The builder refuses over-allowance orders, but the engine sends every order to Southern Uniforms.
3. Do the per-person and per-rule approval overrides need a builder form at launch?
4. Accounts and the main admin invite: staff only at launch, or client admins too?

## Checklist

- [ ] Plan review (Fable), with decisions
- [ ] B1 build, review, merge
- [x] B2 built (PR #54); review and merge pending
- [ ] B3 build, review, merge
- [ ] B4 build, review, merge

## Changes from the Fable plan review (11/12/2026)

- **B1 gains:**
  - A regression test that reads the order header's `tax_breakdown` through Lunar as an AUD price (the header uses the same builder).
  - `realOrder()` takes its currency from `App\Lunar\ReferenceData`, not a factory.
  - `delivered_on` is written when an order is delivered (moved here from B4), in `OrderStates::apply`, with a test that the cover window closes N days after it.
- **B2 decisions:**
  - The builder keys are canonical.
  - Remove the `manager` approver. Approvers are client admin, Southern Uniforms, or both.
  - The approval block is required, with an explicit `mode` that includes `none`. The default is `over_allocation_only`. In the engine, a missing block means Southern Uniforms approves (deny by default). The block's "refused instead" text and the Task 8 notes are updated.
  - No form for per-person or per-rule overrides at launch. Remove the unreachable `people` and `rules` paths and log them as a follow-up.
- **B2 adds two journey tests:** a card-paid journey (employee pays, with the Stripe fake) and a client-admin approval journey.
- **B3 changes:**
  - The `write-lunar-catalogue` gate uses an action-only permission, not `ViewAny:ProductOption`. A test shows the Lunar `settings` screens stay refused. The ability stays in `RESERVED_ABILITIES`, and the gate closure accepts the record.
  - `RestoreAndLockdownTest.php:104` changes on purpose, with tests in both directions.
  - Contract creation makes the head-office account in the same transaction.
  - The invite is `App\Auth\ClientInvitations::inviteMainAdmin`. It is staff only at launch.
  - Add an onboarding journey test: staff create and publish a contract, invite the main admin, that admin invites an employee, and the employee accepts.
- **B4:** name the single source for who may order. Choose between `Account.who_orders` and the `who_can_order` block.
- **Order:**
  1. B1 merges after #48, and adds the returns step to the journey.
  2. B2 follows #48.
  3. B3 runs in parallel with B2, but goes after S2a, because both touch `LunarPanelServiceProvider`.
  4. B4 follows B2.
