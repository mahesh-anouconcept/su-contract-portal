# Task 12A: Allowance ledger and funding rules

**Goal:** each person's uniform allowance is counted exactly, can never be overspent, and every change can be traced. This follows the approved design ("Allocation ledger entries and lifecycle", "Built in-house" items 2 and 3).

**Allowances are counted in items, not dollars.** For example, "3 tops and 2 pants a year". Money lives on the order lines (12B).

## Who uses it

| Who | What |
| --- | --- |
| SU staff (`Update:Contract`) | Set up allowance groups and rules for a contract. Post an individual adjustment, with a reason. |
| Client admins (client permission `allowances.view` / `allowances.request`) | See balances for people below them in their own account subtree. Request an adjustment, which SU approves. |
| Employees | See their own balance ("2 tops left until 1 March"). |
| System | Reserve when an order is submitted, release when it is undone, grant and expire at each reset. |

## Data (all `BelongsToContract`, audited, composite same-contract foreign keys)

- **`allowance_groups`:** what is counted, for example "Tops", "Pants", "Outerwear". Each has a name.
  - **`allowance_group_products`:** which catalogue products count against the group. Composite foreign key to 6A's `contract_products`, so only this contract's products can be linked.
- **`allowance_rules`:** who gets how many.
  - **Fields:**
    - The group.
    - Matching dimensions: department, employment type, job role, account (site). Each is nullable, meaning "any".
    - Quantity.
    - Kind: starter or replacement.
  - **Priority:** the individual adjustment first, then the most specific matching rule (most dimensions set), then the contract default. If two rules have the same specificity and both match, **publishing is refused**. One `AllowanceRules` service resolves this, and every screen uses it.
- **`allowance_settings`** (one per contract):
  - reset basis: the person's start-date anniversary, or a fixed date;
  - period: 6, 12, 18, 24 or 36 months;
  - retroactive policy: forward-only by default, or cover;
  - the cover window, 60 days by default.
- **`allowance_accounts`:** one row per (membership, group). It holds the current period's start and end dates.
  - **The row is the lock target:** checking the balance and posting a reserve happen in one transaction with `SELECT … FOR UPDATE` on this row.
  - No balance column. The balance is always the sum of the entries, so it can't drift.
- **`allowance_entries`:** add-only. Fields:
  - the account;
  - the type: `grant`, `expire`, `adjust`, `reserve`, `release`, `return` or `cover`;
  - a signed quantity;
  - the order line ID (nullable; for `reserve`, `release`, `return` and `cover`);
  - a reason, and the person who requested it (for `adjust`);
  - the effective date;
  - the contract version;
  - the actor;
  - `created_at`.
  - **Enforced by the database:**
    - The app's database user has no UPDATE or DELETE on the table, like the audit table.
    - A check constraint requires the sign to match the type (for example, `reserve` must be negative).
    - A unique index on (order line, type) for `reserve`, and on (reserved entry) for `release`. A line can't be reserved twice, or released twice.
- **Balance per account:**
  - **Available** is the sum of all entries.
  - **Reserved** is reserves without a release, on lines not yet dispatched.
  - **Used** is reserves on dispatched lines.
  - One indexed query returns all three, with no N+1.

## Actions (one `Allowances` service, every method in a transaction)

- **`reserve(membership, group, qty, orderLine)`:**
  1. Lock the account row.
  2. Refuse if available < qty.
  3. Post the reserve.
  4. Return the entries.

  Called by checkout (13A) and order edits (16).
- **`release(orderLine, reason)`:** posts the opposite of the line's open reserve. Calling it a second time does nothing (idempotent).
- **`adjust(...)`:** SU staff only, with a reason and the requester. It can be time-limited, via an "effective until" date that posts an `expire` when it ends.
- **`cover(paidLine)`:** SU staff only. It needs the client's approval recorded and must be within the cover window. It posts `cover −1` and asks 14 to refund the card line. 14 does the refunding.
- **`returnUnit(orderLine)`:** posts `return +1`. Exchanges post nothing (16 calls it).
- **The reset job runs daily at 02:00 Australia/Sydney.**
  - For accounts whose period ended, it posts `expire` (the remaining balance), then a `grant` under the current rules.
  - It is per contract, with `contract_id` carried and set on the job, as the rulebook requires.
  - It is idempotent: a unique index on (account, period start, type) for `grant` and `expire`.
  - It runs from cron in batches of 500 accounts, so it fits a cPanel cron run.
- **Starting an allowance:** when a membership is activated (4B), its accounts are created and the starter `grant` is posted.

## Screens

- **Staff:** an allowance groups and rules tab on the contract (task 8's block feeds the same tables). A per-person "Allowance" panel in the people directory (11A), showing the ledger history and an Adjust action.
- **Client:** "My allowance" on the shop home page (13A). The client admin's view of balances for their subtree, with a "Request adjustment" action that SU staff approve.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| Two orders at once overspend | A row lock on the account, then check and post in one transaction. A race test uses two real database connections (the same pattern as 4A's `FloorRaceTest`). |
| A balance edited by hand | No balance column. The entries are add-only at database level. |
| Double release (a webhook retry, a double click) | The unique index on the release, plus the idempotent action. |
| One contract's rule or account touches another's | `BelongsToContract`, composite foreign keys, two-client tests. |
| A reset runs twice or misses a day | Unique (account, period, type). The job catches up on all accounts whose period ended. |
| Time zones | All period dates are Australia/Sydney dates. Tests cover a reset across daylight-saving changes and on 29 February. |
| A client admin raising their own allowance | Client admins can only request. Only SU staff post `adjust`. Tested both ways. |

## Tests

- **Ledger maths:** grant, reserve, release, return, cover and expire, then the available, reserved and used figures.
- **Permissions, both ways:**
  - Only SU staff with `Update:Contract` can adjust.
  - Client admins see their subtree only, and are refused for peers and for higher levels.
  - Employees see only themselves.
- **Two-client tests** for every table and action.
- **Concurrency:** two submits racing for the last unit, where exactly one succeeds.
- **Reset:** anniversary and fixed date, the 6–36 month periods, idempotency, daylight saving.
- **Rule priority:** the individual adjustment, then the most specific rule, then the default. An ambiguous tie is refused at publish.

## Depends on

- 4B (memberships, client permissions).
- 6A (`contract_products`).
- **Orders:** the order line ID is a foreign key added when 13A creates order lines. Until then, the tests use a stub line table.

## Open questions for the owner (defaults used until answered)

1. Does an allowance follow a person if they move branch? **Default: yes.** The allowance belongs to the person within the contract.
2. Department and employment type come from the "Staff details to collect" block (8). **Default:** stored on the membership as values from per-contract lists.

## Revision 1 (interim plan review: 6 blocking, 8 non-blocking; all accepted)

1. **One lock order, shared with 12B:**
   1. (SU actions only) the staff actor is re-read, **without** 4A's global staff-access lock;
   2. the order row;
   3. every allowance account the order touches, in ascending id, taken up front by `lockAccounts(ids)`.

   `reserve`, `release`, `cover`, `returnUnit` and the reset job all follow it. The reset job locks each account row before it works out the `expire` amount. A test submits two carts with the same groups in opposite order, and both must finish without a deadlock.
2. **A release or return after a reset:** if the reserve's period has already ended, the `release` (or `return`) is posted together with a matching `expire` for the same amount, so the new period never gains units. A test crosses a reset: reserve on 28 Feb, reset on 1 Mar, reject on 3 Mar, and the balance is unchanged.
3. **`expire` entries are defined:**
   - Entries get a `source` (`reset`, `adjust_end`, `release_after_reset`) and `reverses_entry_id`.
   - The unique (account, period start, type) index is partial: reset entries only.
   - Zero-quantity expiries are skipped, and a negative balance is never expired.
   - When an adjust ends, it expires min(the adjusted amount still unused, available). The daily job posts these, after the resets.
4. **Returns are guarded:** under the account lock, a return is allowed only on a dispatched, employer-funded line, and only while the line's returns so far are fewer than its funded units. "Used" takes returns off.
5. **Partial release** (cancelling 1 of 3 back-ordered units): `release(orderLine, qty)`. A check by trigger keeps the total released at or below the reserved amount. Edits that add quantity create a new line in the revision.
6. `allowance_group_products` gets unique (contract_id, product): a product counts in one group only.
7. **Permissions:** SU actions use the dedicated `Adjust:Allowance` permission (adjust and cover), not `Update:Contract`. When the SU "assigned contracts" scope exists, these actions check it.
8. **Requests from client admins:** the `allowance_adjustment_requests` table (requester, person, group, quantity, reason, status). SU staff approve a request, which posts the `adjust`. The flow is small, and it keeps an audit trail instead of email.
9. **Reset time:** 03:30 Australia/Sydney (02:00 doesn't exist on the daylight-saving change day). The catch-up stays.
10. Entries store the contract version from 12C (the dependency is now listed).

## Revision 2 (interim re-review: 2 blocking, both accepted)

1. **One reserve entry per unit,** as the design says ("reserve −1 per unit"). A line of 3 funded units posts three `reserve −1` entries. This replaces Revision 1 point 5 and the quantity-based release:
   - **A release reverses one unit entry:** unique (`reverses_entry_id`) for `release`. A retry or a double click finds the unit already released and does nothing. Cancelling 1 of 3 releases exactly one chosen unit.
   - **A return reverses one unit entry,** under the same unique key for `return`. It is allowed only if that unit was dispatched and not released. "Returned ≤ dispatched − released" then holds by construction.
   - **A `cover` is one entry per unit too,** linked to the paid line's unit.
   - **A trigger checks** that every `release` or `return` points at a `reserve` of the same account. A partial unique index allows at most one reversal per reserve.
   - The old unique (order line, `reserve`) index is dropped.
2. **An adjustment that ends:**
   - **If a reset happened since the adjust was posted:** post nothing (the reset already expired it).
   - **Otherwise:** expire `unused = max(0, min(adjusted quantity, available))`, so units are taken from the adjustment first.
   - A test crosses a reset: adjust +2 until 30 Apr, reset on 1 Mar, then nothing is expired on 30 Apr.

## Revision 3 (third interim review: 4 precise rules, accepted; plan rounds end here, the build review checks them in code)

1. **One reversal per unit, of any type:**
   - A single partial unique index on `reverses_entry_id` where the type is `release` or `return`. A unit can't be both released and returned.
   - The after-reset `expire` references the **release** entry, not the reserve.
   - An adjustment's end expire has its own partial unique index on `reverses_entry_id` where `source = 'adjust_end'`, pointing at the adjust entry. A re-run posts nothing.
2. **Per-line counts, checked under the lock:**
   - release only while released < quantity − shipped;
   - return only while returned < shipped;
   - Used = shipped − returned.

   This replaces "returned ≤ dispatched − released".
3. **Cover is keyed:**
   - Unique (paid line, `unit_no`), with `unit_no` ≤ quantity.
   - The `cover` entry and its `refund_requests` row (the cause is the cover entry's id) are written in one transaction, under the order and account locks.
4. **The refund total** (≤ the amount paid on the line) is checked under the order-row lock and by a trigger. A CHECK constraint can't sum across rows.

## Owner decisions (10 December 2026)

1. **An allowance moves with the person** when they change branch. It belongs to the person within the contract.
2. **"I paid, then got more allowance": every scenario**, as follows.

### Paid by card, then given more allowance

**The rule (approved design):** by default, extra allowance is **forward-only**. It counts for future orders, and past card payments stay as they are. A refund happens only through **"Cover a paid order"**. Southern Uniforms staff do this, never the client or the employee, with the client's approval recorded.

| Scenario | What happens |
| --- | --- |
| **1. Paid, not yet shipped, and the admin adds allowance** | Forward-only by default. If the person or their admin asks, SU staff can cover the line now, with the same steps as scenario 2. Nothing has shipped, so nothing changes in the warehouse. |
| **2. Paid and delivered; extra allowance given; the person phones asking for a refund** | SU staff open the order (11A) and choose **"Cover this item"** on the paid line, picking how many units. The system checks: the line was paid by card; it is within the contract's cover window (60 days from delivery by default); the client's approval is recorded (the admin's adjustment request, or a note naming who approved it); the person has that many units available now. Then, in one transaction: a `cover −1` entry per unit, the line's payer changes from employee to employer for those units, and a refund request is written. The refund goes back to the **original card** for those units' price including GST, through Stripe (14). It appears on the employer's next invoice as an adjustment line (15). The person gets a refund email. Every step is audited. |
| **3. Outside the cover window** | Covering is refused, with a plain message. The extra allowance still counts for future orders. |
| **4. Paid for 3, given 1 more** | Only 1 unit is covered and refunded. The other 2 stay paid by the person. |
| **5. The same request clicked twice, or a second phone call** | Each unit can be covered only once (unique per paid line and unit, revision 3). The second attempt does nothing and says so. |
| **6. The allowance was added for the next period** | Covering uses units available **now**. If none are available yet, it is refused until the new period starts (and only if still within the window). |
| **7. The person returned the item** | A returned paid item gets a normal return refund (16), not a cover. A covered item that is later returned gives its unit back to the allowance, not money to the person. |
| **8. The card refund fails** (for example, the card was closed) | The refund request is marked failed. SU staff get an alert. Staff record the alternative refund (for example, a bank transfer) on the request, with a reference. The allowance entries stay, because the person was owed the refund. |
| **9. The admin says "only refund if the employer pays"** | That is what covering means: the employer pays for the covered units through its invoice. |

**Who can do what:**
- Only SU staff with `Adjust:Allowance` can cover.
- Client admins can **request** a cover through an allowance adjustment request, by ticking "apply to paid order".
- Employees can only ask (by phone or email).
- Both directions are tested.

**Tests:** scenarios 1 to 8, end to end, including the invoice adjustment line and the single refund.
