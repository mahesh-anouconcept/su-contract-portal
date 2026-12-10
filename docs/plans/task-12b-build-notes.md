# Task 12B build notes

Built on `claude/payer-build` (12A with its review fixes, plus 12C). The plan is `docs/plans/task-12b-payer-approvals.md` on `claude/payer-approvals`, revisions 1 and 2, with Task 16's two transitions.

## Deviations, and a plan problem

1. **`spatie/laravel-model-states` could not be installed (plan problem for the owner).** The owner approved it, but every release that allows Laravel 13 (2.13.0 and later) requires PHP 8.4, and the releases that allow PHP 8.3 (up to 2.12.1) stop at Laravel 12. The project is Laravel 13 on PHP 8.3 (the cPanel version), so Composer refuses it. **Chosen:** the plan's own fallback, a transition table in our code: the `App\Enums\OrderState` enum holds the allowed-moves map, and `App\Orders\OrderStates` is the only writer. It is about 60 lines, tested over all 144 pairs, and replaceable by the package if the owner moves to PHP 8.4. **Owner to decide:** keep this, or move production to PHP 8.4.
2. **The "order row" is the order's `order_details` row** (one per order, always present after `pinOrder`), locked by `OrderStates::lock()`. Orders have no `contract_id` until 13A, so locking `lunar_orders` would not be scoped. 13A's `OrderLines::lockForLine()` must lock the same row first, so every path takes the locks in one order.
3. **State lives on `order_details`** (not on the Lunar order), together with buyer, wearer, the three money totals, the approval mode that applied, `submitted_at` and `card_paid_at`. Payer, unit price and line total per line belong to 13A's order lines: 12B defines them as `PlannedLine` (what the split decides) and `PlacedLine` (what 13A saves and 12B re-reads).
4. **Ports, like 12A.** `PlacedLines` (13A implements; `NoPlacedLines` until then) and `CheckoutSessions` (13A implements `expire()`; `NoCheckoutSessions` does nothing). Tests use `Tests\Support\StubPlacedLines` (over 12A's stub line table, which gained columns) and `FakeSessions`.
5. **Contract blocks.** Task 8 does not exist, so `OrderRules` reads two blocks from the version snapshot by agreed shape: `who_pays` (`card_extras`, `employer_pays_all`) and `approvals` (`mode`, `over_allocation_approver`, `people`, `rules`). Unknown values are refused. Missing `who_pays` means no card extras and no employer-pays-all; missing `approvals` means Southern Uniforms approval. `ContractSnapshot` does not check these blocks yet: **task 8's block registry must.** The per-person setting is a list of membership ids inside the version.
6. **Approval steps are created as they start.** Step 1 when approval starts (after submit, or after payment when there is a card line); step 2 of `both` when step 1 is approved, so each window counts from its own start. A new `round` column lets task 16 restart approval (`OrderApprovals::restart`).
7. **Eligible client approver is decided when approval starts.** If that person later loses the permission, nobody else can decide the client step, and the order waits for the expiry job. Southern Uniforms can't decide a client step. (Simplest safe option; a staff override would be a new rule.)
8. **Who may cancel** is staff with a new `Cancel:Order` permission, or the buyer. The plan did not say; the order pages (11A, 13B) may widen it.
9. **Staff permissions** `Approve:Order` and `Cancel:Order` are action-only (new "Orders" area in `StaffPermissions`). Run `php artisan staff:seed-roles` after deploying so `super_admin` holds them. The SU "assigned contracts" scope does not exist, so staff with the permission reach every contract; the check goes in `OrderApprovals` when it does.
10. **Races are tested by order, not by processes.** "Approval first, then expiry" and "expiry first, then approval" are both tested, which is what the row lock guarantees. The two-process race of 12A's `AllowanceRaceTest` was not repeated; the order row lock and the state check are the same pattern.
11. **The late-payment refund** assumes nothing shipped (payment precedes shipping), so it refunds the whole card line.
12. **Shared files touched** (each needed to register the work, like 12A): `routes/console.php` (hourly `orders:expire`), `AppServiceProvider` (two port bindings), `LunarPanelServiceProvider`, `ClientPanelProvider`, `StaffPanelAccess` and `config/filament-shield.php` (the two pages), `StaffPermissions`, `Outcome` (shows `OrderRefused`), and `tests/Arch/raw-sql-allowlist.php` (the migration's static DDL).
13. **Closed steps and the database state check.** An order that ends closes its open approval steps (decision `closed`, nobody decided it). A database trigger on `order_details` allows only the 20 moves in `OrderState`; a test keeps them in step. A group-less employer line is refused at submit unless the contract's `employer_pays_all` is on.
14. **Funded-by entry.** The plan's `funded_by_entry_id` is not stored: a line has one reserve entry per unit, so it is read from `allowance_entries.order_line_id`. 13A may add a column if it wants one.

## Required in 13A, 14 and 16

- **13A:**
  - Persist `PlannedLine`s from `PayerSplit::plan()` as order lines (payer, `allowanceGroupId`, unit and line total cents, GST), implement `PlacedLines`, and call `OrderSubmission::submit($orderId, $wearer)` inside the checkout transaction, as the signed-in buyer.
  - Price items from the cart's guarded unit price (`PricedItem`); never from the browser.
  - Add `contract_id` to orders and lines, the composite foreign key from `order_details`, the foreign keys for `refund_requests.order_line_id` and `allowance_entries.order_line_id`, and database checks that line totals equal price times quantity.
  - Make `OrderLines::lockForLine()` lock the `order_details` row first.
  - Show the buyer, wearer and payer on order pages (`OrderSummary` is ready to reuse).
- **13A, refunds:** `refund_requests.order_line_id` needs a foreign key to the order lines, and a composite foreign key tying the line to its order and contract. Until then `RefundRequests::request()` re-reads the line through `PlacedLines::ofOrder()` and refuses a line that isn't in the order.
- **14:**
  - Implement `CheckoutSessions` (`expire`: cancel the order's payment intent). Stale payments are swept by task 14's one-minute sweep, not by `orders:expire`.
  - On a verified, de-duplicated payment event call `OrderPayments::received()`; on an expiry event `OrderExits::expirePayment()`.
  - Run a cron job (every minute) that sends `refund_requests` with status `pending` to Stripe, using the row id as the idempotency key, and moves the status on.
  - Report a failed refund (alert) and keep the idempotent webhook store.
  - The checkout total is `order_details.card_total_cents`.
- **16:**
  - Report shipping moves with `OrderStates::move()` (system actor only): approved to sent to ShipStation, to partly shipped or shipped, back to approved after a ShipStation cancel, then shipped to delivered.
  - Send an order back for approval with `OrderApprovals::restart()`.
  - Write edit refunds with `RefundRequests::request()` (one cause per edit event).
  - A cancel after part shipped is handled (`OrderExits::cancel`); 16 must set each line's shipped count in `PlacedLines`.
- **11A / 13B:** the order page shows `OrderSummary`, the approval trail and payer; the "Cancel" button calls `OrderExits::cancel`.
