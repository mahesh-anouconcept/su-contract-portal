# R2: staff dashboard and cross-contract inboxes

Every staff list now shows all contracts the signed-in staff member may see (`StaffContracts`), with a Contract column and filter. Nothing here changes the contract engine. Nothing writes except the existing approve, reject and allowance services.

## Dashboard (`/admin`)

| Part | What it shows | Who sees it | Tested by |
| --- | --- | --- | --- |
| Header and filters | Greeting, period (today, 7 days, 30 days, this month, last month, financial year from 01/07, custom) and contract. The form reloads the page. Values are checked by `DashboardPeriod` before any query. | Anyone who may open one of the pages below | `StaffDashboardTest` |
| Needs attention | Waiting for our approval, stuck with client approvers, to ship, payment failed, returns to inspect, invoices overdue, ShipStation errors. Each line opens its page and saved view with the contract carried over. Counts are kept 60 seconds for each person. | Each line only to someone who may open its page | tile-equals-list tests |
| KPI cards | Sales ex GST (orders placed, not ended), orders, average order value, with the change against the period before; open receivables. | Orders desk holders; receivables for invoice holders | two-client tests |
| Sales over time | Smooth area line of daily net sales ex GST for the chosen period, with the period before as a dashed line, and payer totals (company account, allowance, staff card, refunds) underneath. | Orders desk holders | two-client tests |
| Contract health | Live, ending and draft contracts, soonest ending first, with approvals waiting and overdue invoices. | Contract list holders | two-client tests |
| Latest orders | Newest 5 orders. | Orders desk holders | two-client tests |

Avatars: staff avatars are initials drawn on the server (`App\Lunar\InitialsAvatarProvider`). No staff email or hash goes to an outside service such as Gravatar.

Reverse: nothing to reverse; it only reads.

## Inboxes

| Page | Saved views (tabs) | Bulk actions |
| --- | --- | --- |
| Orders desk | All, Awaiting approval, To ship, Payment failed, Returns, Cancelled | Approve selected (needs `Approve:Order`); Export CSV follows the tab, filters and search |
| Approvals | Waiting for us, Waiting for client approvers, link to Allowance requests | Approve selected, Reject selected (reason needed), only on Waiting for us |
| Returns desk | All, To decide, To inspect, To finish, Done; a 5-day target column | none |
| Invoices | All, Draft, Issued, Overdue, Paid, Adjustment notes, Not invoiced; an ageing strip | none |
| Allowance requests | Waiting, All | none (approve and decline per row) |

Tabs are kept in the address as `?tab=`. Filters, search and sort persist for the session. Each order or request is decided inside its own contract, and the existing service checks the person again under its lock. A bulk action goes one record at a time and names any it skipped. Reverse an approval: use the order's own page (cancel). Reject needs a reason.
