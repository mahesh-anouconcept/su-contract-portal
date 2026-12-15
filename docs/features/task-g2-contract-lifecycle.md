# G2: contract life cycle

Every entry: what, why, who, how to reverse, how it is tested.

## Decisions (lead, 15/12/2026)

1. **Dates are Australia/Sydney calendar dates.** `ends_on` is the last day orders are taken. The contract is closed from the next Sydney day, even before the daily command runs. "End contract today" therefore stops orders at midnight, not at once.
2. **Status follows the dates** (`ContractLifecycle::target`): Ended when the Sydney date is after `ends_on`; Ending when `ends_on` is within `ContractLifecycle::ENDING_DAYS` (30) days; otherwise Live. Moving `ends_on` later or clearing it brings Ending and Ended back to Live.
3. **Suspended is a staff pause.** Dates never end a pause. A passed end date still ends the contract. Resume goes to Live, then straight to Ending or Ended if the dates say so.
4. **The end of a contract cancels only orders awaiting approval or payment** (through `OrderExits::leave`: allowance released, card refunded, Stripe session expired). Approved, sent, shipped and delivered orders carry on to fulfilment, invoicing and returns. The buyer is told only when an order-cancelled email exists (G3 adds it).
5. **The same daily command re-sweeps every run**, so an order committed at the moment of the status change is cancelled by the next run. No new lock.
6. **Ended contracts accept one change: Basic info.** A new end date there brings the contract back to Live at once. Other parts stay refused.
7. **`starts_on` is a new column**, kept from the Contract dates block like `ends_on`. Contracts saved before this task have no `starts_on` until Basic info is saved again (no bulk back-fill: audited models are never bulk written).
8. **Billing runs for Live, Ending, Suspended and Ended contracts.** Archive is refused while orders are open or delivered orders are not invoiced.
9. **The first publish needs a product and a main admin** (held or active). Later publishes do not check.

## Daily command `contracts:advance`

- **What:** Settles every contract on its dates and cancels the open orders of every Ended contract. Idempotent. Scheduled 00:15 Sydney, `withoutOverlapping`.
- **Why:** Nothing set Ending or Ended, and the dates were never read.
- **Who:** The scheduler. No person runs it. Every status change is a save of the audited `Contract` model, never a bulk update.
- **Reverse:** Move the end date later or clear it (Basic info). Cancelled orders stay cancelled.
- **Tests:** `tests/Feature/Lifecycle/ContractLifecycleTest.php` (each transition, boundary days, Sydney zone, idempotence, audit, allowance release, the race sweep, another contract untouched).

## Ordering window (before start, paused, ended)

- **What:** `OrderingWindow` refuses new orders with "Ordering opens on DD/MM/YYYY", "Ordering is paused for this contract. Contact Southern Uniforms." or "This contract has ended, so new orders can’t be placed." It runs in `WhoMayOrder` (checkout, submission, bulk orders, recipients), in `ContractCart::add` and in the cart policy. Every client page shows the reason, or "This contract ends on DD/MM/YYYY" while Ending.
- **Who:** Everyone on the client side. People can still sign in before the start and while paused. Ended contracts refuse sign-in (`ClientMembership::OPEN` does not hold Ended).
- **Tests:** `ContractLifecycleTest.php` (ordering and banner groups).

## Suspend and Resume (contract hub, More actions)

- **What:** Suspend pauses ordering. Resume reopens it.
- **Why:** Archive was the only stop, and it stranded billing.
- **Who:** Staff with `Suspend:Contract` who may see the contract. Confirmation dialog. No one-time code: both are reversible.
- **Reverse:** Resume, or Suspend.
- **Tests:** `tests/Feature/Lifecycle/ContractLifecycleActionsTest.php` (permission both ways, audit, scope refusal, bad states).

## End contract (contract hub, More actions)

- **What:** Sets the last day of ordering (today or later) and settles the status. Also writes the date into the Basic info block, so a later save of that part does not undo it.
- **Who:** Staff with `End:Contract` who may see the contract, with a fresh one-time code (step-up action `end-contract`, per contract).
- **Reverse:** Move the end date later in Basic info before the contract has ended, or after (an Ended contract accepts Basic info).
- **Tests:** `ContractLifecycleActionsTest.php` (no permission, no code, wrong code, service without a code, dates refused, extend).

## Billing and archive

- **What:** `invoices:bill` queues Suspended contracts too (Ended and Ending already ran). `RecycleBin::archiveContract` refuses while an order is not finished or `Billables::hasUnbilled()` is true. The check runs before the code is used.
- **Who:** Super admins and staff with restore grants (unchanged).
- **Tests:** `tests/Feature/Lifecycle/ContractLifecycleBillingArchiveTest.php`.

## Publish gate

- **What:** `ContractPublisher::blockers()` lists a missing product or main admin before the first publish. The publish dialog shows them as things to fix and hides the Publish button. The server refuses the publish.
- **Who:** `Publish:Contract` (unchanged).
- **Tests:** `tests/Feature/Lifecycle/PublishGateTest.php`, `tests/Feature/Builder/PublishTest.php`.

## Status changes elsewhere

Suspended behaves like Live for editing, publishing, versions, parts, billing, the order expiry and allowance resets, and the staff lists and badges (new status filter). Ended still refuses publishing, versions and part saves, except Basic info.
