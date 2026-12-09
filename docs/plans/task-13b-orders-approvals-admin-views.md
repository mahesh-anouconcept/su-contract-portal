# Task 13B: My orders, ordering for others, approvals inbox, client admin views

**Goal:** the client side of everything after checkout:
- people see and track their own orders;
- admins and sub-agents order for others;
- approvers approve;
- client admins see their team's orders, spend and allowances. They see down, never sideways.

**Packages:** none new. Filament 4 tables, filters and its built-in CSV export in the client panel. Lunar orders underneath.

## Screens (client portal)

1. **My orders:**
   - list: number, date, status, total I paid, items;
   - order page: lines with payer, status per line (back order, shipped), tracking links (16), the delivery address copy, the approval trail;
   - actions: "Cancel" (while allowed, 16) and "Reorder".
2. **Order for someone else** (permission `orders.place-for-others`):
   - choose the wearer(s) from people you can see, or recipients without a login for sub-agent contracts (stored as wearer name only);
   - the same catalogue and checkout as 13A, with the wearer's allowance and address applied;
   - **bulk order:** one product list, quantities per wearer, which creates one order per wearer, so allowances and approvals stay per person;
   - sub-agents are separated from each other: a sub-agent sees only their own orders and recipients.
3. **Approvals inbox** (permission `orders.approve`):
   - orders waiting for your step (12B rules: subtree, a higher level, never your own);
   - for each order: buyer, wearer, lines with payer, allowance effect, Approve, or Reject with a required reason;
   - bulk approve with confirmation;
   - a badge count in the menu.
4. **Team orders** (permission `orders.view-team`): orders of the people you can see, with filters (person, branch, status, date) and CSV export.
5. **Team allowances** (permission `allowances.view`): balances per person and group; "Request adjustment" (12A requests table).
6. **Spend summary** (permission `reports.view`): totals by branch and month, employer against employee paid; CSV export. Deeper reports are 11B.

## Rules

- **Every list query starts from `ClientAccess::visibleTo`** (4B) plus the actor's own orders. Nothing is fetched by ID without the same check, policies included.
- **Approve and Reject** go through 12B's service, which re-checks under the order lock.
- **Exports** apply the same scope as the list, run on the server and include no other contract's rows. Large exports are queued (cron) and emailed as a signed download link that expires in 24 hours.

## Tests

- Each screen, for each permission, both ways.
- A peer branch, a higher level and another contract are refused, by list, by ID and by export.
- Sub-agent isolation.
- Bulk orders: per-wearer allowances and approvals.
- Approving your own order is refused.
- Exports contain only rows the user can see.

## Depends on

- 4B, 12A to 12C, 13A, 16 (tracking and cancel), 17 (emails).

## Revision 1 (interim plan review, accepted)

- **Exports use Filament 4's built-in export.** Its download is authorised for the person who ran it. This replaces the custom signed email link, which worked for anyone holding it. The export job carries `contract_id` and sets the contract context.
- **Kept for launch** (the owner decided everything ships on 10 January): bulk orders for several wearers, bulk approve and the spend summary.
