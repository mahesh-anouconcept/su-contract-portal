# Orders desk and people directory (Task 11A)

Southern Uniforms staff see orders and people across contracts in one place. A staff member sees only the contracts they are allowed to see. The contract engine decides billing: each contract has a billing cycle of 14 or 30 days, counted from each order's delivery date. Task 15 builds the invoices. This task shows each order's payer split, delivery date and "billable from" date.

## Which contracts a staff member sees

- A staff member is **limited by default** (deny by default). They see only the contracts the super admin picks. A limited person with no contracts sees nothing.
- An **active super admin** always sees every contract. The super admin can also set a person to "all contracts".
- The limit applies everywhere a staff member can name a contract: the contract list, the contract page by id, every contract picker, every `?contract=` link, the orders desk, the people directory, the recycle bin and every staff action inside a contract. It is checked again on every request, so access taken away mid-session ends the page.
- A contract the person may not see is "not found" (404), the same as a contract that does not exist.
- A staff member who creates a contract is given that contract, so they can open it (audited).

## Buttons and rules

| Button or rule | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Billing cycle (contract builder, Invoice schedule block) | Sets the cycle to 14 or 30 days. The old "send invoices" setting is retired: nothing reads it | The owner decided employer-paid orders are billed 14 or 30 days after delivery | Staff who may edit contracts | Publish a new version. A new cycle applies only to new orders: each order keeps the version it was placed under. Old versions show "Cycle not set" | `BlockValidationTest`, `StaffOrderReaderTest` (cycle read from the order's pinned version) |
| Staff contract access (page, Staff menu) | Sets which contracts one staff member sees, or "all contracts" | Account managers share one role but hold different contracts | Super admin only (role and `Update:StaffContractAccess`) | Set it again. Every change is audited with the before and after sets | `StaffContractAccessTest` (super admin allowed; every other role, including one holding the permission, refused; own access can't be changed) |
| Orders desk (page, Orders menu) | Lists every order in every state in the contracts you may see: contract, order number, person, status, employer total, card total, delivery date, billable from. Filter by contract and by status (built from every order state, grouped, for example "In transit"). Search by order number, name or email, 20 a page | One place for the back office to answer "where is that order" | Staff with `ViewAny:OrderDetail` and an authenticator app | Read only | `OrdersDeskTest` (holder allowed; no-MFA, other roles and client users refused; limited, empty and super admin views; each filter; search; query budget), `StaffContractLeakTest` |
| Delivery date | The time the portal recorded the move to delivered (the earliest such log row), in Sydney time. It is not the carrier's time | Task 16 writes that log row | Read only | n/a | `StaffOrderReaderTest` |
| Billable from | Delivery date plus the billing cycle of the order's contract version, for the employer-paid amount only. Shows "Cycle not set" when the version has no cycle, "Nothing to bill" when the employer pays nothing, and nothing before delivery. Card-paid items are never billed to the employer | The employer is billed 14 or 30 days after delivery | Read only | n/a | `StaffOrderReaderTest` (plus 14, plus 30, not set, before delivery, card excluded, Sydney time) |
| Order page | One order inside its own contract: people, lines, who pays each line, totals, delivery and billing dates, refunds and history | Answer any question about an order | Staff who may open the desk, for orders in contracts they may see | Read only | `OrdersDeskTest` (404 for another contract's order; locked order id; access revoked mid-session) |
| Approve, Reject | Decides an order that waits for Southern Uniforms. Reject asks why, gives the allowance back and refunds the card in full | Orders on approval wait for staff | Staff with `Approve:Order` who may see the contract | An approved order can still be cancelled. A rejected order is final | `OrderDeskActionsTest`, `StaffContractLeakTest`, plus the existing approval tests |
| Cancel order | Cancels the order with a reason, releases the allowance, refunds the card for unshipped items | The client asks, or stock fails | Staff with `Cancel:Order` who may see the contract | Not reversible. The client orders again | `OrderDeskActionsTest`, plus the existing exit tests |
| Refund an item | Asks Stripe to refund part of one card-paid item that has shipped, with a reason. Capped at the shipped value of the item, less earlier staff refunds. Each form has a one-time token, so a double click refunds once. Recorded in the audit log with who, why, which item and how many cents | A shipped item was faulty or goodwill | Staff with `Refund:Order` who may see the contract | A refund can't be undone. A refund that failed is recorded as repaid another way (next row) | `StaffRefundsTest` (reason required; cap; unshipped refused; repeat refused; every other role refused; audit row), `OrderDeskActionsTest` |
| Record another way of repaying | For a failed refund, records the bank transfer reference. It then counts against the cap | Card refunds sometimes fail and are repaid by bank transfer | Same as Refund | Not reversible. The record is audited | `StaffRefundsTest` |
| Export CSV | Downloads the orders you can see with the desk's filters and search. Refused above 5,000 orders (narrow first). Limited to five a minute. Cells starting `= + - @` get a leading apostrophe. The audit row (who, filters, rows) is written before the file streams | Reports and reconciliation | Staff with `Export:OrderDetail` | n/a | `OrdersExportTest` (limit to your contracts; cap; rate limit; formula cells; audit before streaming) |
| People directory (page, Orders menu) | Lists people across the contracts you may see: name, email, contract, branch, role, status. Filter by contract. Search by name or email. There is no last-sign-in column because the portal does not record one | Find a person | Staff with `ViewAny:Membership` | Read only | `PeopleDirectoryTest` |
| Person page | One person inside their contract: details, their orders, and links to their addresses (12D) and allowance (12A) pages, shown only to staff who may open them | One place per person | Same as the directory, for people in contracts you may see | Read only | `PeopleDirectoryTest` |

## Rules

- **Reading across contracts:** only `StaffOrderReader` lifts the contract scope. It limits the query to the contracts the person may see, then loads related records relation by relation. A relation that is not listed still carries the scope and fails closed. An architecture test bans the scope lift elsewhere, and bans raw `Contract::query()` calls in the staff screens.
- **Actions inside a contract:** both staff actor checks (`App\Allowances\StaffActor` and `App\ContractEngine\StaffActor`) also refuse a staff member who may not see the current contract.
- **Refund locks:** the staff member is re-read first, then the order row is locked, then the refund is requested, all in one transaction inside the order's contract.
- **Known exception:** `ContractBrandPage` still reads contracts by the id that `WorksInOneContract` already checked (on every request). It is the one file named in the architecture test's allow-list. Switch it to `StaffContracts` when it is next edited.
- **Notices to staff:** `StaffContracts::recipientsFor()` lists staff to tell about an order in a contract: active, with an authenticator app, holding the permission and allowed to see the contract. The approval email sender must use it (no sender exists yet).
- **Not built here:** leavers (people who left a contract) are Task 11C.
- **For Tasks 15 and 16:** an order that goes from partly shipped to cancelled never reaches delivered, so its shipped employer-paid goods never become billable. Tasks 15 and 16 must handle this.

## Deployment note

The migration limits every existing staff member who is not a super admin to **no contracts**. After the release, a super admin grants each staff member their contracts on the staff contract access screen.
