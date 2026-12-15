# G2: contract life cycle

Every entry: what, why, who, how to reverse, how it is tested.

## Decisions (lead, 15/12/2026)

1. **Dates come from the live version, not from columns** (binding rules 11 in the builder spec, section 7b). `ContractDates` reads the end date from the Contract dates block of the live version's snapshot, through one shared definition of "live" (`ContractVersion::liveAt`, also used by `ContractVersions::live()` and the staff reader `StaffInboxReader::liveVersions`). A draft edit changes nothing, and a version scheduled for later changes nothing before its day. **There is one start date: the first version's effective date.** The Contract dates block has no start field (an old snapshot that still holds `starts_on` is read without error and the value is ignored). Before the first version is live the contract takes no orders ("Ordering opens on DD/MM/YYYY"). Dates are Australia/Sydney calendar dates. `ends_on` is the last day orders are taken, and the contract is closed from the next Sydney day, even before the daily command runs.
2. **Status follows the dates** (`ContractLifecycle::target`): Ended when the Sydney date is after `ends_on`; Ending when `ends_on` is within `ContractLifecycle::ENDING_DAYS` (30) days; otherwise Live. When the live version's end date moves later or is cleared, Ending goes back to Live.
3. **Suspended is a staff pause.** Approvals are refused while paused, and approval expiry keeps running (spec 7c row 2), so a waiting order may expire. The Suspend dialog says so. Dates never end a pause. A passed end date still ends the contract. Resume goes to Live, then straight to Ending or Ended if the dates say so.
4. **The end of a contract cancels only orders awaiting approval or payment** (through `OrderExits::leave`: allowance released, card refunded, Stripe session expired). Approved, sent, shipped and delivered orders carry on to fulfilment, invoicing and returns. The buyer is told only when an order-cancelled email exists (G3 adds it).
5. **The same daily command re-sweeps every run**, so an order committed at the moment of the status change is cancelled by the next run. No new lock.
6. **Extending an ended contract is a publish.** An Ended contract keeps its draft editable and can be published or rolled back (archived ones cannot). Two audited columns, `ended_at` and `ended_reason` (`staff` for End now, `date` for an end date that passed), are set when the status becomes Ended and cleared when it leaves Ended. The lifecycle brings the contract back (to Live or Ending) only when the live version was **created after `ended_at`** and has a later end date or none. When `ended_reason` is `date`, a version that was already scheduled and has now started (`effective_from` after `ended_at`) also counts. So a version scheduled before "End now" never undoes it, and an unrelated save of the contract (branding, name) changes nothing. `updated_at` is not used. A contract that ended before these columns existed has no `ended_at`, so any live version with a later end date counts. The earlier idea that a Basic info change revives an ended contract is removed.
7. **`contracts.ends_on` is dropped** (migration `2026_12_24_090100`), together with the never-merged `starts_on`. Nothing reads or writes them. The Basic info save copies only the client name to the contract. The list, hub, builder subline and dashboard show the end date from the live version (one query for a page of contracts).
8. **Dates can end a contract only on purpose.** A publish or roll back refuses an end date before the day its version starts (Sydney). It refuses an end date earlier than the **newest** version's (scheduled ones included), or one where there was none, unless the person holds `End:Contract` **and** confirms a fresh one-time code (`end-contract`, for this contract), as End now does. The publish dialog shows the code field only when the draft moves the end date earlier. A publish that makes the contract Ended at once runs the same open-order cancellation as End now (today this cannot happen, because an end date is never before the start day; the step is a guard).
9. **Billing runs for Live, Ending, Suspended and Ended contracts.** Archive is refused while orders are open, delivered orders are not invoiced, or a draft (unsent) invoice exists ("Send or discard its draft invoices first."). A Draft order cannot be left behind (checkout writes and submits it in one transaction), so the check does not need to skip it.
10. **An order cannot race the end.** The first statement in the order transactions (checkout, submission, bulk orders) and in an approval is a shared lock on the contract row. People changes and "End now" take the same row for write first, so the lock order is the same everywhere: contract, then people, audit head, allowance accounts, variants. Ordering is checked on that fresh row (`OrderingWindow::lockAndAssertOpen`). An approval is refused when the same window is closed (an end date that passed counts before the daily run) or the status is not Live or Ending. A rejection does not take the lock and still works after the end.
12. **Reopening an Ended contract by publish or roll back shows a warning.** When the new version would revive it (`ContractLifecycle::reopens`: contract Ended, new end date none or not before the start day), the dialog says "This contract has ended. Publishing reopens sign-in and ordering from DD/MM/YYYY." If `ended_reason` is `staff`, the reopen also needs `End:Contract` and a fresh `end-contract` code, enforced in `ContractVersions::guardEndDate` (the same guard as the earlier-end-date rule; one code is used once even if both apply). If `ended_reason` is `date`, `Publish:Contract` is enough, but the warning still shows.
13. **The open-order sweep isolates failures.** `sweepOpenOrders` catches each order's failure, reports it, and carries on with the next order. The next daily run tries the failed order again.
11. **The first publish needs a product and a main admin** (held or active). Later publishes do not check.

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
- **Dialog text:** "Ordering is paused. Orders waiting for approval can’t be approved while paused and may expire. Delivery, invoicing and returns of approved orders carry on."
- **Who:** Staff with `Suspend:Contract` who may see the contract. Confirmation dialog. No one-time code: both are reversible.
- **Reverse:** Resume, or Suspend.
- **Tests:** `tests/Feature/Lifecycle/ContractLifecycleActionsTest.php` (permission both ways, audit, scope refusal, bad states, dialog text mentions approvals).

## End contract (contract hub, More actions)

- **What:** Two choices. "End contract now" sets the status to Ended at once, cancels the open orders (awaiting approval or payment) through `OrderExits::leave`, and is audited. It asks in a centred danger dialog ("End this contract now?") with the one-time code field, "Cancel" and "End contract". "End on a later date" shows "To end on a later date, or to extend, change the end date in the contract rules and publish." and opens the builder. There is no separate end-date store.
- **Who:** Staff with `End:Contract` who may see the contract. "End now" needs a fresh one-time code (step-up action `end-contract`, per contract).
- **Reverse:** Publish a new version with a later end date, or roll back. If staff ended it, that needs `End:Contract` and a fresh code, and the dialog warns that it reopens the contract. Cancelled orders stay cancelled.
- **Tests:** `ContractLifecycleActionsTest.php` (no permission, no code, wrong code, service without a code, bad state, audit, order cancellation, the later-date choice, scope refusal).

## Publish or roll back that reopens an ended contract

- **What:** Check and publish (builder, set-up) and Roll back (hub History) warn "This contract has ended. Publishing reopens sign-in and ordering from DD/MM/YYYY." (roll back says "Rolling back reopens ..." from today) when the version would revive an Ended contract. A contract ended with End now also asks for the code field.
- **Why:** Reopening sign-in and ordering is as serious as ending, so ending by staff and reopening by publish are held to the same rule.
- **Who:** `Publish:Contract` (and `RollBack:Contract` for roll back). Contract ended by staff: also `End:Contract` and a fresh one-time code. Contract ended by its date: no more than a normal publish.
- **Reverse:** End now, or publish an earlier end date (needs `End:Contract` and a code).
- **Tests:** `ContractDateRulesTest.php` ("reopening an ended contract": refused without permission, refused without code, allowed with both, roll back the same, date-ended allowed with publish only); `BuilderScreensTest.php` (warning shown for Ended, hidden for Live).

## Billing and archive

- **What:** `invoices:bill` queues Suspended contracts too (Ended and Ending already ran). `RecycleBin::archiveContract` refuses while an order is not finished, `Billables::hasUnbilled()` is true, or the contract has a draft invoice (`RestoreRefused`: "Send or discard its draft invoices first."). The check runs before the code is used.
- **Who:** Super admins and staff with restore grants (unchanged).
- **Tests:** `tests/Feature/Lifecycle/ContractLifecycleBillingArchiveTest.php` (both directions for open orders, unbilled orders and draft invoices). The sweep failure test is in `ContractLifecycleSafetyTest.php`.

## Publish gate

- **What:** `ContractPublisher::blockers()` lists a missing product or main admin before the first publish. The publish dialog shows them as things to fix and hides the Publish button. The server refuses the publish.
- **Who:** `Publish:Contract` (unchanged).
- **Tests:** `tests/Feature/Lifecycle/PublishGateTest.php`, `tests/Feature/Builder/PublishTest.php`.

## Status changes elsewhere

Suspended behaves like Live for editing, publishing, versions, parts, billing, the order expiry and allowance resets, and the staff lists and badges (new status filter). Ended can still be drafted and published, so staff can extend it. Archived refuses all three.

## Database time zone

The pgsql connection is set to UTC (`config/database.php`, lead's written OK), because timestamps are written as UTC wall-clock times. A server whose own zone differs would read `effective_from` an offset early. `ContractVersion::scopeLiveAt` normalises its time to UTC. Neon pooled connections may not keep the session time zone. Confirm the database default is UTC, or run `ALTER DATABASE <db> SET timezone = 'UTC'` once.

## End-date guard and the newest version

The end-date guard compares with the newest version. A publish replacing a scheduled newest version may end earlier than the live version without a code, but never earlier than a date already confirmed with a code. Roll back shows the one-time code field only when the chosen version ends the contract sooner than the newest version does.
