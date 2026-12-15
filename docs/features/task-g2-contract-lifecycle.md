# G2: contract life cycle

Every entry: what, why, who, how to reverse, how it is tested.

## Decisions (lead, 15/12/2026)

1. **Dates come from the live version, not from columns** (binding rule 11 in the builder spec, section 7b). `ContractDates` reads `starts_on` and `ends_on` from the Contract dates block of the live version's snapshot. A draft edit changes nothing. A version scheduled for later changes nothing before its effective day. Before the first publish there is no live version: the contract is Draft and no date applies. Dates are Australia/Sydney calendar dates. `ends_on` is the last day orders are taken, and the contract is closed from the next Sydney day, even before the daily command runs.
2. **Status follows the dates** (`ContractLifecycle::target`): Ended when the Sydney date is after `ends_on`; Ending when `ends_on` is within `ContractLifecycle::ENDING_DAYS` (30) days; otherwise Live. When the live version's end date moves later or is cleared, Ending goes back to Live.
3. **Suspended is a staff pause.** Dates never end a pause. A passed end date still ends the contract. Resume goes to Live, then straight to Ending or Ended if the dates say so.
4. **The end of a contract cancels only orders awaiting approval or payment** (through `OrderExits::leave`: allowance released, card refunded, Stripe session expired). Approved, sent, shipped and delivered orders carry on to fulfilment, invoicing and returns. The buyer is told only when an order-cancelled email exists (G3 adds it).
5. **The same daily command re-sweeps every run**, so an order committed at the moment of the status change is cancelled by the next run. No new lock.
6. **Extending an ended contract is a publish.** An Ended contract keeps its draft editable and can be published (archived ones cannot). When a version newer than the ending is live with an end date of today or later, the lifecycle moves the contract back to Live (or Ending). A version that clears the end date, or that is older than the ending, does not bring it back. Publishing applies the lifecycle at once; the daily command catches a scheduled version on its day. The earlier idea that a Basic info change revives an ended contract is removed.
7. **No `starts_on` column, and nothing reads `contracts.ends_on`.** The Basic info save no longer copies the dates to the contract row. The column stays only because its migration is merged and the factory and old test helpers still write it; the builder spec retires it, so a later task can drop it. The list, hub, builder subline and dashboard show the end date from the live version.
8. **Billing runs for Live, Ending, Suspended and Ended contracts.** Archive is refused while orders are open or delivered orders are not invoiced.
9. **The first publish needs a product and a main admin** (held or active). Later publishes do not check.

## Daily command `contracts:advance`

- **What:** Settles every contract on its dates and cancels the open orders of every Ended contract. Idempotent. Scheduled 00:15 Sydney, `withoutOverlapping`.
- **Why:** Nothing set Ending or Ended, and the dates were never read.
- **Who:** The scheduler. No person runs it. Every status change is a save of the audited `Contract` model, never a bulk update.
- **Reverse:** Publish a version with a later end date or none. Cancelled orders stay cancelled.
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

- **What:** Two choices. "End contract now" sets the status to Ended at once, cancels the open orders (awaiting approval or payment) through `OrderExits::leave`, and is audited. "End on a later date" shows "Change the end date in the contract rules and publish" and opens the builder. There is no separate end-date store.
- **Who:** Staff with `End:Contract` who may see the contract. "End now" needs a fresh one-time code (step-up action `end-contract`, per contract).
- **Reverse:** Publish a new version with a later end date. Cancelled orders stay cancelled.
- **Tests:** `ContractLifecycleActionsTest.php` (no permission, no code, wrong code, service without a code, bad state, audit, order cancellation, the later-date choice, scope refusal).

## Billing and archive

- **What:** `invoices:bill` queues Suspended contracts too (Ended and Ending already ran). `RecycleBin::archiveContract` refuses while an order is not finished or `Billables::hasUnbilled()` is true. The check runs before the code is used.
- **Who:** Super admins and staff with restore grants (unchanged).
- **Tests:** `tests/Feature/Lifecycle/ContractLifecycleBillingArchiveTest.php`.

## Publish gate

- **What:** `ContractPublisher::blockers()` lists a missing product or main admin before the first publish. The publish dialog shows them as things to fix and hides the Publish button. The server refuses the publish.
- **Who:** `Publish:Contract` (unchanged).
- **Tests:** `tests/Feature/Lifecycle/PublishGateTest.php`, `tests/Feature/Builder/PublishTest.php`.

## Status changes elsewhere

Suspended behaves like Live for editing, publishing, versions, parts, billing, the order expiry and allowance resets, and the staff lists and badges (new status filter). Ended can still be drafted and published, so staff can extend it. Archived refuses all three.
