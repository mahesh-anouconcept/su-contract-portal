# Task 11A: orders desk and people directory (refreshed plan)

**Owner:** Claude. **Reviewer:** Codex; Fable stands in while Codex is out. **Date:** 11/12/2026. **Replaces:** the 11A part of plan PR #20, checked against main at 6121099.

## Owner decisions this plan follows (11/12/2026)

- The super admin sees every order in every status, including in transit.
- Each contract has a billing cycle of 14 or 30 days. It is counted from each order's delivery date.
- Employer-paid orders are billed to the employer 14 or 30 days after delivery.
- Employee-paid (card) lines are excluded from the employer's bill.
- Task 15 builds the invoices. 11A shows each order's payer split, delivery date and "billable from" date.

## What 11A builds

1. **Billing cycle setting** (a Task 8 follow-up).
   - Add `billing_cycle_days` (14 or 30) to `InvoiceScheduleBlock`. The block is already audited and versioned through publish.
   - Rework the block's `frequency` setting, which conflicts with the owner's decision.
   - Task 15 will read the cycle from the order's pinned contract version.
2. **Which contracts a staff member may see.**
   - A `staff_contract_access` table and a `contracts_limited` flag on staff. Both are audited, and only the super admin can edit them.
   - The super admin always sees every contract.
   - A limited staff member with no rows sees nothing.
   - `App\Auth\StaffContracts` answers "which contracts may this staff member see?".
3. **Staff order reader.** `App\Orders\StaffOrderReader` reads across contracts, but only the visible ones.
   - It uses `withoutGlobalScope` and is on the `ContractScopeRulesTest` allow-list.
   - Eager loads lift the scope relation by relation, by name, so a missed relation fails closed.
4. **Orders desk.**
   - **Columns:** contract, order number, person, state, employer total, card total, delivery date, billable from.
   - **Delivery date:** read from the `order_state_changes` row that moved the order to delivered. Task 16 writes that row.
   - **Billable from:** the delivery date plus the cycle from the order's pinned version. It applies to employer-paid amounts only. It shows "Cycle not set" when the version has no cycle, and nothing before delivery.
   - **Status filter:** built from `OrderState::cases()`, with a new `group()` method such as "In transit". Task 16 adds its states to the enum, never to 11A's files. There is no default filter, so every state shows.
5. **Order page and actions.**
   - Approve and reject reuse `OrderScreens`. Cancel reuses `OrderExits::cancel`.
   - A refund goes through a new `StaffRefunds` wrapper. It checks the permission, requires a reason, locks the order, then calls `RefundRequests::request`.
   - A failed refund is recorded with `recordAlternativeRefund`.
6. **People directory and person page.**
   - Memberships across the visible contracts.
   - The person page shows 12D addresses and 12A allowances.
   - There is no last-sign-in column, because none exists.
7. **CSV export.**
   - It is synchronous and streamed, capped at 5,000 rows, and uses the same reader query.
   - It is audited with `AuditRow::write`.
   - Filament's queued export is not used, because its exports table belongs to client users.
8. **Search.** Table search by order number, name or email, in a grouped `where`. The contract limit is applied first, and results are capped at 20. Global search stays off.

## Permissions (manifest `app/Features/orders-desk.php`)

- **Area:** "Orders desk and people".
- **Permissions:** `ViewAny:OrderDetail`, `Export:OrderDetail`, `Refund:Order`, `ViewAny:Membership`, `Update:StaffContractAccess`. All five are action-only.
- **Existing permissions reused for actions:** `Approve:Order`, `Cancel:Order`.
- **Never use `ViewAny:Order`.** Lunar's permission map reserves it for its own order screens.
- **Pages:** `OrdersDesk`, `OrderDeskRecord`, `PeopleDirectory`, `PersonRecord`. Each is excluded from Shield.

## Files outside 11A (written OK from the lead)

The staff-contract check must also be applied in:
- the 5 places named in `docs/plans/task-19-build-notes.md`
- `InStaffContract`, `WorksInOneContract`, `ContractCatalogue`, `ContractEmailsPage` and `ContractList`
- both `StaffActor` classes, when a contract context is set
- `OrderState`, which gains `group()`
- `InvoiceScheduleBlock`
- `ContractScopeRulesTest`, for the allow-list

**Lead's written OK:** 11A may change exactly these files, for the reasons stated, and no others. F1 (PR #42) also touches `RecycleBin`. Whichever merges second rebases onto main.

## What could go wrong

- A limited staff member sees another contract through:
  - the list
  - a record ID
  - a Livewire action
  - a related record
  - the export
  - search
  - filter options
  - a contract picker

  Every path goes through `StaffContracts`.
- **A refund:** it moves money. The cap and the lock order follow 12B. These commits get an Opus review.
- **An export:** it leaks personal data, or it is too large.
- **Performance:** N+1 queries. The delivery date is a subquery, and the version is eager-loaded.

## Tests

- **Every permission, both directions:**
  - The holder succeeds.
  - Refused with 403 or 404: the same holder without MFA, every other role, and a client user.
- **Limited staff:** a staff member limited to contract A gets 404 on contract B by every path listed above. This covers the 19 places and the pickers.
- **Super admin:** sees A and B, in every state.
- **Limited with no rows:** sees nothing.
- **Billable from:**
  - delivered plus 14 and plus 30
  - "not set"
  - nothing before delivery
  - card lines excluded
- **Status filter:** a test walks `OrderState::cases()`.
- **Refund:** a reason is required, the cap holds, and it is audited.
- **Search:** one query-budget test.

## Order of work

1. Billing cycle in the block.
2. Migration, `StaffContracts` and the super admin access screen.
3. The reader and the arch allow-list.
4. The check in the 19 places, the pickers and the staff actors.
5. Orders desk list, filters and `group()`.
6. Order page and actions.
7. `StaffRefunds`.
8. Export.
9. People directory and person page.
10. Search.
11. Docs.

## Checklist

- [x] Plan reviewed (Fable: CHANGES, folded in above)
- [x] Steps 1 to 11 (built on `claude/orders-desk`; step 10, search, is built with the desk (step 5) and the directory (step 9); step 11 is the docs)
- [ ] Interim review (Opus; money commits included)
- [ ] Final review (Fable), CI green, merge

## Changes from the Fable plan review (11/12/2026)

**Decisions (Fable, acting for the owner)**
- **The contract limit is set per staff member.** A role says what a person may do; the contract list says where. Account managers share one role but hold different contracts. `contracts_limited` defaults to **true** (deny by default). Only the super admin role is exempt.
- **`InvoiceScheduleBlock` owns the billing cycle.** It gains `billing_cycle_days`, which is required and must be 14 or 30. `frequency` is retired:
  - it is removed from the form
  - its rule becomes `sometimes`, with the same values
  - nothing reads it
  - it is never mapped to 14 or 30

  Old versions show "Cycle not set". A new cycle applies only to new orders, because each order is pinned to its contract version.

**Required changes**
1. **Leak paths.** Add `ContractBuilder` (its own `Contract::query()->find()`) and `app/Filament/Concerns/ListsRecycleBin.php` to the check and to the lead's file list. Add an arch test that bans `Contract::query()` in `app/Filament/Staff` outside `StaffContracts`.
2. **Access is re-checked on every Livewire request**, not only at mount, so that access revoked mid-session takes effect.
3. **Refund cause:** `staff:<server-minted token>`, held in a locked Livewire property, so a retry is idempotent through the unique `(order_line_id, cause)`.
4. **Staff refunds are capped at the shipped value of the line.** A refund on unshipped goods would block a later cancel.
5. **Refund mechanics.** Everything runs in one transaction, in this order:
   1. `Allowances\StaffActor::assert`
   2. `OrderStates::lock` (inside the order's `ContractContext`)
   3. the refund request

   `recordAlternativeRefund` follows the same pattern and needs `Refund:Order`.
6. **Refund audit.** `AuditRow::write` records staff, reason, line and cents, in the same transaction.
7. **Delivery date.** It is the **earliest** delivered row, plus the cycle in days, in Australia/Sydney time. The screen labels it as the time the portal recorded delivery, not the carrier's time.
8. **Export.**
   - Read lazily (`lazyById`).
   - **Refuse** above 5,000 rows, rather than truncating.
   - Escape formula cells (`= + - @`).
   - Write the audit row before streaming.
   - Rate-limit.
9. **Leavers are deferred to Task 11C** (recorded in TASKS.md). 11A does not handle leavers.

**Notes for other tasks**
- **Tasks 15 and 16:** an order that goes from `PartiallyShipped` to `Cancelled` never reaches delivered, so its shipped employer goods never become billable. Tasks 15 and 16 must handle this.
- **The person page links to** the existing `PeopleAddresses` and `PeopleAllowances` pages. It does not rebuild them.
- **Staff approval emails** go only to staff who can see the contract. Test this.
