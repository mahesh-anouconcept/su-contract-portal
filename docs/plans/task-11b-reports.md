# Task 11B: dashboards, reports and activity log (refreshed plan)

**Owner:** Claude. **Reviewer:** Codex (Fable stands in). **Date:** 11/12/2026. **Base:** main db7cfc9. **Replaces:** the 11B plan in PR #20.

## Facts that change the old plan

- `tapp/filament-auditing` is not approved, so 11B builds its own read-only activity pages.
- The staff dashboard (`app/Lunar/LockedDashboard.php`) has no widgets. The lead owns that file.
- The client permissions `reports.view` and `activity.view` already exist. `activity.view` is not used yet.

## What 11B builds

1. **Staff home tiles.** The lead adds them through `LockedDashboard::getWidgets`. The tiles are:
   - orders waiting for Southern Uniforms approval
   - orders waiting for payment for more than 24 hours
   - failed refunds not yet repaid
   - orders today and this week
   - contracts ending within 60 days

   Counts come from `StaffContracts::ids()`. A tile shows only to someone who holds the permission for the page it links to (the orders desk, with a filter).
2. **Contract overview** (staff). Shows:
   - spend this month and this year, employer against card
   - the top 10 items
   - orders by branch
   - allowance use
3. **Client overview.** Admins see approvals waiting for them, spend this year and the team allowance. Users see their own open orders and their own allowance.
4. **Staff reports, each with a CSV export:** Spend (reuses `SpendReport`), Allowance use, Refunds and People. The People report has no last-sign-in column, because the portal does not record one.
5. **Activity log.** One staff page and one client page.
6. **Waiting for other tasks:**
   - Invoice and aged-debt reports wait for Task 15.
   - In-transit and dispatch tiles wait for 16A.
   - Low stock comes later.

## Permissions (`app/Features/reports.php`)

**Staff pages.** Each has `shield_exclude: true` and its own `canAccess()`:
- `StaffReports` and `ContractOverview` need `View:Reports`.
- `StaffActivityLog` needs `ViewAny:Audit`.

**Client pages:**
- `ClientOverview` is open to any active member.
- `ClientActivityLog` needs `activity.view`.

**Area:** "Reports and activity", sort 40. Its permissions are `View:Reports`, `Export:Reports` and `ViewAny:Audit`, all action-only.

**Activity rows:**
- The super admin sees every row, including rows with no contract.
- Other staff see only rows from the contracts they may see. They never see rows with no contract.
- Client admins see rows by people below them (`visibleTo`). They never see staff or system rows, IP addresses, browser details or URLs.
- Client users see no activity rows.

## Data and money

- **No new tables.** Add one index on `audits (contract_id, created_at)` (migration `2026_12_14_100000`).
- **Readers that may lift the contract scope:** only `app/Reports/StaffReportReader.php` and `app/Audit/ActivityLog.php`. Both are added to the allow-list.
- **One spend rule.** Extract `SpendReport::rowsFrom(Builder)` so staff and client reports share it: the counted states, net of refunds, by Sydney month.
- **Money** is integer cents.
- **CSV** follows the 11A `OrdersExport` pattern:
  - streamed
  - refused above 5,000 rows
  - 5 exports a minute, counted with `hit()` before each export
  - formula cells escaped
  - an audit row written before streaming
- **No cache.** Each widget has a query budget instead.

## Risks and tests

- **Permissions:** both directions for every page and widget. Refused cases include staff without MFA and client users.
- **Limited staff:**
  - They see only their own contracts.
  - A hidden contract returns 404.
  - Rows with no contract are hidden.
  - Access revoked mid-session ends the page.
- **Two clients:**
  - Contract A never sees contract B's rows, whether by filter or by ID.
  - Peer branches and higher levels stay hidden.
- **Money:** report totals match the order lines and refunds to the cent. Test month edges and the daylight-saving change in Sydney.
- **Secrets** (`User::SECRETS` and the integration keys) never appear in an activity row.
- **Audit rows** cannot be changed from the screens.
- **Speed:** each widget has a query budget.

## Order of work

1. Migration.
2. Extract `SpendReport::rowsFrom`. 16A also changes `SpendReport` (it leaves out cancelled units), so whichever task merges second rebases.
3. The readers.
4. Staff reports and CSV.
5. Contract overview.
6. Activity pages.
7. Client overview.
8. Widgets (the lead gives OK for the `LockedDashboard` edit).
9. `docs/features/task-11b.md`.

## Open question (Fable decides for the owner)

Do client admins see the before and after values in activity rows, or only who, what and when? **Default:** before and after values, with secrets left out.

## Checklist

- [ ] Plan review (Fable)
- [ ] Build
- [ ] Interim review (Opus)
- [ ] Final review (Fable), CI green, merge

## Changes from the Fable plan review (11/12/2026)

**Decision (Fable, for the owner; the owner may override):** client admins see who did it, what, when, and the record's label. They see no before and after values at launch. Those values would get round per-permission visibility: home addresses, allowances, checkout fields and Stripe ids. Staff with `ViewAny:Audit` see the values.

**Required changes:**
1. The client activity page uses the scoped `Audit` query. Only the staff path lifts the scope.
2. **Client filter:** the actor is a `User` whose membership is in `visibleTo`, and `contract_id` equals the current contract.
3. **The money bug in `SpendReport::rowsFrom`:** `RefundRequest` and `wearer.account` still carry the contract scope inside it. `StaffReportReader` lifts both explicitly. A test checks the totals across two contracts.
4. **Staff values:** Stripe session and payment ids are masked. Test this.
5. **Rows with no contract:** only the super admin sees them. `User` audit rows carry no `contract_id`, so contract staff never see a client's password or MFA events. Say this in the docs.
6. **Extra tests:** a person who moved branch or level, and an activity CSV, if one is offered.

**Shared files with other tasks:**
- `SpendReport` is also changed by 16A.
- The `ContractScopeRulesTest` allow-list is also changed by 15 and 16A.

Whichever task merges later rebases onto main.
