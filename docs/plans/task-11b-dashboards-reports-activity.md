# Task 11B: Dashboards, reports and the activity log

**Goal:** admins see how every contract is doing at a glance. They can produce the reports they need and see who did what, with the tiered visibility the owner set: super admin sees all; SU admins see client-side actions; client admins see their own people; users see none.

**Packages:**
- Filament 4 widgets (stats and charts, built in) for dashboards.
- Filament 4's built-in export for reports. `pxlrbt/filament-excel` is used only if Excel formatting is needed.
- `tapp/filament-auditing` (approved) shows our existing owen-it audit rows.

## Dashboards

- **Staff home:**
  - orders today and this week;
  - awaiting approval (SU step);
  - stuck payments;
  - failed refunds;
  - back orders;
  - low stock (Lunar);
  - contracts ending within 60 days.
  - **Each tile links to the filtered orders desk.**
- **Per contract (contract page tab):**
  - spend this month and year, employer against employee;
  - top items;
  - orders by branch;
  - allowance use.
- **Client home (client panel):**
  - for admins: their team's orders awaiting approval, spend, allowance use;
  - for users: their own orders and allowance.
- **Speed:** every figure is a single indexed query, with its query budget in tests. Figures are cached for 5 minutes per contract and cleared when an order changes.

## Reports (staff, and client admins for their own subtree)

| Report | Columns | Who |
| --- | --- | --- |
| Spend | Contract, branch, person, month, employer cents, employee cents, GST | Staff; client admins (own subtree) |
| Allowance use | Person, group, granted, used, reserved, left, period | Staff; client admins |
| Orders | All order fields, filterable like the desk | Staff; client admins (13B) |
| Refunds and covers | Line, cause, amount, status, who | Staff |
| People | Contract, branch, role, status, has address, last sign-in | Staff; client admins |

- **Exports** go through Filament's export: queued from cron, downloadable only by the person who ran it, and carrying `contract_id` for client exports.
- **Dates** are in Australia/Sydney time.

## Activity log (tiered)

- **Staff panel:** a log of audit rows with who, what, when, before and after, and the record.
  - **Super admin:** everything.
  - **SU admins:** client-side and contract actions only, not other staff's account actions.
- **Client panel:** client admins see actions by people below them in their subtree (4B's see-down rule). Users see none.
- **Display only:** rows can't be edited or deleted. The audit table is append-only at the database.

## Tests

- Each tier sees exactly its rows, both ways.
- Client admins never see a peer branch's or another contract's activity or report rows.
- Report totals match the ledger and order lines to the cent.
- Query budgets.

## Revision 1 (interim plan review, accepted)

- **Every staff query uses 11A's staff reader** and respects `staff_contract_access`: dashboards, reports, activity log, global search and exports.
  - Audit rows with no contract (staff account actions) go to super admins only.
  - Dashboard cache keys include the staff member's access set.
  - The cache expires after 5 minutes. Nothing clears it on order changes.
- **Exports:** Filament's export jobs are extended to carry and set the contract context (client exports) or the staff access set (staff exports). Both are tested.
- Each model shown to client admins excludes secrets from its audits (owen-it `$auditExclude`). A test covers it.
