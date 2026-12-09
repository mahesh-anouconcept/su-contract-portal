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
