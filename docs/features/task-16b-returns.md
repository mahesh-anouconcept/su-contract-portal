# Returns (Task 16B-1)

A person can ask to send shipped items back. Southern Uniforms approves the request, receives the items, records their condition and finishes the return. Money and allowance move only at the last step. Exchanges (16B-2) and order edits (16B-3) are separate pull requests. An exchange is not a return: `returned` counts only units that were credited or refunded.

## How a return works

1. **Requested.** The buyer, a client admin, or Southern Uniforms staff asks for a return. Each return gets an RMA number, `RMA-{order}-{n}`.
2. **Approved or rejected** by staff who hold `Approve:OrderReturn`. A rejection needs a reason.
3. **Received** by staff who hold `Receive:OrderReturn`. For each line, staff record how many units arrived and their condition: as new, faulty, or damaged by the wearer.
4. **Completed** by staff who hold `Approve:OrderReturn` (the step that moves money). It runs only from received, in one transaction.

A return moves only forward. The database refuses any other move (trigger `order_returns_status_moves`), and the services refuse a repeat.

## What can be returned

- Units that have **shipped**, less units already returned, less units in other open returns (requested, approved or received). Rejected returns free their units. Exchanged units count as 0 until 16B-2.
- The count is read again under the order row lock, so a request racing a shipment sees the new `shipped` count. The database also refuses `returned > shipped` on a product line.
- **Window.** It is open before delivery. It closes at the end of the Sydney day, `return_days` days after the portal recorded delivery, so daylight saving never moves it by an hour. `return_days = 0` means no change-of-mind returns at all. A faulty item can then be requested by the client only on the delivery day (the window closes at the end of that Sydney day). From the next day only staff can take it, with a note.
- **Faulty items after the window** can be taken only on a staff request, with a note, and with no cap on the window. The client screen says "Contact Southern Uniforms".
- **Change of mind** needs a reason from the contract's list. If the contract's Decoration block says decorated items cannot come back for a change of mind, a decorated item is refused (it can still come back faulty).
- The terms are read from the contract version the order was placed under.

## Who may ask

| Who | Rule |
| --- | --- |
| The buyer | Their own order. Active, re-read under a row lock. A deactivated buyer (a leaver) is refused, so a leaver's return is staff only. |
| A client admin | Needs `orders.request-returns` (inside the contract's access ceiling) and may see the buyer or the wearer (`ClientAccess::canSee`: see down, never sideways). |
| Staff | `Create:OrderReturn`, and the order's contract must be one they may see. Another contract's order is "not found" (404). |

## Money (completion)

Every amount is integer cents and goes only through `RefundRequests` and `Allowances`. The lock order is: staff actor, order row, return row, audit chain head, allowance accounts (ascending id), refund rows. Completing moves the return to `completed` first (the first audited write, which takes the audit chain head), then locks the accounts: the same order `OrderExits` and Leavers use. Any refusal later rolls the move back. A return never locks an invoice and never runs the billing.

For each line, the units staff accepted (received, not wearer-damaged) are added to `returned`, then:

| Line | What happens |
| --- | --- |
| Employer line, no allowance | Nothing is refunded. The next `invoices:bill` run shrinks the draft or issues an adjustment note. |
| Employer line funded by an allowance | Each unit goes back to the allowance (`returnUnit`). Billing credits it the same way. |
| Card line | Card units first, `max(0, min(n, (shipped - returned_before) - (employer_units - covered_returned)))` (one rule, `CoveredUnits`; `covered_returned` is the line's allowance RETURN entries, so a cover made before shipping still splits correctly), are refunded at the unit price, cause `return:{RMA}:{line}`. The rest were covered by the allowance, so each gives its allowance unit back, with no money. |
| Decoration | Credited **only for units received as faulty**. A card-paid decoration line is refunded its share. An employer-paid one counts the units as returned, and billing credits them. A decoration that does not link to one product line raises a staff alert. |
| Freight | Never refunded. |

**One refund cap.** A card refund is limited to the line's shipped value, less the refunds that count: `staff:`, `return:` and `cover:` (pending, sent, done, or failed and repaid another way). `cancel_rest`, `exit:` and `edit:` refunds are for units that never shipped and do not count. If the cap cuts a return refund, staff get an alert. The same cap now stops a staff refund (`StaffRefunds`) after return refunds.

**Spend reports** and the orders desk (the "Employer pays" column and the export, through `BillableFrom`) subtract the employer-paid units that were returned, so they match the invoices. Billing uses the same `CoveredUnits` rule, so a covered unit that came back is never billed.

## Screens and buttons

| Button or screen | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Return items (My orders, Team orders, order page) | Asks for a return of shipped items: why, a reason, a note and how many of each item. A one-time form token stops a double click. | A person wants to send items back | Buyer; client admin with `orders.request-returns`; staff with `Create:OrderReturn` | A staff member rejects the return | `ReturnRequestTest`, `ReturnScreensTest` |
| Returns (client) | Lists my returns and my team's, with a link to the printable slip | See where a return is | Any active person; the team part needs `orders.view-team` or `orders.request-returns` | | `ReturnScreensTest` |
| Returns slip | A plain HTML page to print: RMA, items, reason, how to send them back | The person packs the items with the slip | The person who may see the return | | `ReturnScreensTest` |
| Returns (staff desk) | Lists returns in the contracts the staff member may see | Work through requests | `ViewAny:OrderReturn` | | `ReturnScreensTest` |
| Approve return / Reject return | Moves a requested return on, or ends it with a reason | Decide if it is accepted | `Approve:OrderReturn` | A rejected return's units can be requested again | `ReturnMoneyTest` |
| Record items received | Counts units and condition for each line | The goods arrived | `Receive:OrderReturn` | None. Check before saving | `ReturnMoneyTest` |
| Finish return (refund and allowance) | Refunds, gives allowance back, and raises the employer credit for the next billing run | Pay back what is owed | `Approve:OrderReturn` | None. A mistake is fixed with a staff refund or an allowance adjustment | `ReturnMoneyTest` |

Return freight is not charged in the portal. The slip says Southern Uniforms will tell the person where to send the items, and who pays the postage is agreed outside the portal.

## Emails

Sent to the order's buyer after the commit. Return requested, return approved or rejected, and return received follow the contract's email switch. Return completed (with the card refund and the number of items accepted) is required and cannot be switched off, because it is a money record.

## Data and audit

- `order_returns` and `order_return_lines` carry `contract_id`, composite same-contract foreign keys, a unique RMA, a unique form token, and a unique line per return. Both are money records: never deleted. Every model is audited, and each action writes an explicit audit row (`return_requested`, `return_approved`, `return_rejected`, `return_received`, `return_completed`).
- Staff read returns across contracts only through `StaffReturnReader`, limited to the contracts the person may see.

## Follow-ups

- **16B-2 (exchanges)** adds `exchanged` to the units formula (it is 0 now) and the replacement order.
- **Lock order in `OrderExits::cancelRest` (on `main`, not changed here).** It locks the allowance accounts before its first audited write (the state move), so it takes the audit chain head after the accounts. `leave`, Leavers and returns take the head first. Align `cancelRest` in a separate task.
- **Database cap.** The database cap trigger on returned units is left as it is; Task 16B-3 changes it.

## Leavers

An open return (requested, approved or received) blocks removing a leaver's personal data (`PersonalData::blockers()`). A leaver's own return can only be requested by staff: a deactivated buyer is refused.
