# Dashboards, reports and the activity log (Task 11B)

Southern Uniforms staff get home tiles, reports and an activity log across the contracts they may see (the Task 11A limit applies everywhere). Client admins get an overview and a team activity page. Nothing here changes data except the audit row each CSV export writes.

## Who sees what

- **Staff pages** each check their own permission, again on every Livewire request: a permission taken away mid-session ends the page. All three sit in the "Reports and activity" menu group.
- **The people report** also needs `ViewAny:Membership`, as the people directory does. Without it the report is not offered and the export is refused.
- **Client pages:** the overview is open to every active member and shows only what their role holds. The activity page needs `activity.view`.
- **Permissions** (`View:Reports`, `Export:Reports`, `ViewAny:Audit`) are action-only: they appear in the role screen under "Reports and activity".

## Buttons and pages

| Button or page | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Home tiles (staff dashboard) | Counts: orders waiting for our approval, orders waiting for payment over 24 hours, failed refunds not repaid, orders today and this week (Sydney time), contracts ending within 60 days. Each tile links to its page (the approval and payment tiles open the orders desk with the status chosen) | The back office sees what needs action first | A tile shows only to staff holding the permission of the page it links to: `ViewAny:OrderDetail` for the five order tiles, `ViewAny:Contract` for contracts ending | Read only | `HomeTilesTest` (both directions of each tile, limited staff, counts, query budget) |
| Reports (staff) | Spend by contract, branch and month; allowance use; refunds; people. Filter by contract and dates | Reconciliation and account reviews | Staff with `View:Reports` | Read only | `StaffReportsTest` |
| Export CSV (Reports page) | Downloads the report on screen. Refused above 5,000 rows. Five a minute, counted before the work. Cells starting `= + - @` get a leading apostrophe. An audit row (who, report, filters, rows) is written before the file streams | Spreadsheets | Staff with `View:Reports` and `Export:Reports` | n/a | `StaffReportsTest` (permissions, limit to your contracts, cap, rate limit, formulas, audit before streaming) |
| Contract overview (staff) | One contract: spend this month and this year (employer against card), the top 10 items this year, orders by branch, allowance use | An account manager's one-page view | Staff with `View:Reports`, for contracts they may see (else 404) | Read only | `ContractOverviewTest` |
| Activity log (staff) | Who changed what and when, with the old and new values. Filter by contract and dates; search by what happened. Address and page are available as hidden columns | Answer "who changed this" | Staff with `ViewAny:Audit` | Read only. Audit rows are append-only (the database refuses changes) | `ActivityLogTest` |
| Overview (client) | Everyone: their own open orders and allowance. With `orders.approve`: approvals waiting. With `reports.view`: spend this year. With `allowances.view`: the team's allowance | A client's first page | Every active member, for what their role holds | Read only | `ClientOverviewTest` |
| Team activity (client) | Who, what, when and the record's label, for the people below you in your own contract | Admins see what their team did | People with `activity.view` | Read only | `ActivityLogTest` |

## Rules

- **Money:** one spend rule, `SpendReport::rowsFrom`, serves the client report and the staff reports: only orders that are going ahead (approved, in packing, shipped, delivered), card spend net of refunds that are done or repaid another way, grouped by the Sydney month the order was placed. Whole cents. The rule never lifts a contract scope itself: `StaffReportReader` lifts the wearer's branch and the refund requests explicitly, so staff totals include every contract they may see. Tests check the totals to the cent across two contracts, month edges and both daylight-saving changes.
- **Reading across contracts:** only `StaffReportReader` and `ActivityLog` lift the contract scope (both are in the architecture test's allow-list). Both limit the query to the contracts the person may see. Allowance use and the contract overview are worked out inside each contract in turn, with the scope on.
- **Who sees which audit rows:**
  - The super admin sees every row, including rows with no contract.
  - Other staff see only rows from the contracts they may see, never rows with no contract.
  - A user's own audit rows (password and sign-in changes, email events) carry no contract. So contract staff never see a client's password or MFA events.
  - A client admin sees rows from their own contract written by people below them. Never their own rows, staff rows or system rows.
  - Client users see none.
- **Client admins see no before and after values** (Fable decision, 11/12/2026, for the owner, who may override). Values would get round per-permission visibility: home addresses, allowances, checkout fields and Stripe ids. They also see no address, browser or page address. Staff with `ViewAny:Audit` see the values.
- **Failed refunds tile:** it links to the orders desk, because there is no separate refunds view yet.
- **Masking:** for staff, secrets and Stripe ids are hidden as `[hidden]`: any key naming a password, secret, token, API key, recovery code, Stripe value or session id, and any Stripe id inside a value, also when nested. Credentials are not stored in audit rows in the first place (`User::SECRETS` and integration secrets are excluded at the model), and a test checks that no password or integration key reaches any row. The refunds report shows no Stripe id, and the failure reason is masked.
- **Moving people:** the client activity page follows a person's current branch and level. A person who moves to another branch moves out of one admin's view and into another's, history included.
- **No cache:** every tile and page reads live. Each widget has a query budget in its test.
- **Not built here:** invoice and aged-debt reports (Task 15), in-transit and dispatch tiles (16A), low stock (later). The people report has no last-sign-in column, because the portal does not record one. There is no activity CSV.
