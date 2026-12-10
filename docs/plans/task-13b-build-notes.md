# Task 13B build notes: client orders, approvals, team views

Built from `task-13b-orders-approvals-admin-views.md` with revision 1, on top of 13A (`claude/storefront-build`). No new packages.

## What is built

- **Permissions.** All five already existed in `ClientPermissions` (`orders.view-team`, `orders.approve`, `orders.place-for-others`, `allowances.view`, `reports.view`), so nothing was added to the seeding.
- **My orders** (`MyOrders`): the person's own orders (buyer or wearer), status filter, View (existing summary modal), Open (the 13A order page), Reorder (`App\Orders\Reorder`, through `ContractCart`).
- **Approvals inbox** (existed since 12B): added "Approve selected" with confirmation (`OrderScreens::bulkApproveAction`, one service call per order, failures listed) and a menu badge. The query now also leaves out orders the admin is the wearer of.
- **Team orders** (`TeamOrders`): person, branch, status and date filters, View, and Filament's built-in CSV export (`TeamOrderExporter`, `PrepareContractExport`, `WithExportContext`).
- **Team allowances and Request adjustment**: already built and tested in 12A. Not changed.
- **Order for others:** single orders were built in 13A (the "who is it for" picker). New here: **Order for several people** (`BulkOrder`, `App\Orders\BulkOrders`) and **recipients** (`App\Auth\Recipients`).
- **Spend summary** (`SpendSummary`, `App\Orders\SpendReport`): by branch and month, employer against card, date range, CSV download.
- **Shared reach:** `App\Orders\OrderViews` (`mine`, `team`, `forReports`, `visibleIds`).

## Decisions

- **Recipients (no-login people) are memberships.** A recipient is a user with a placeholder `@recipients.invalid` email, never activated, no invitation, plus `contract_user.is_recipient = true`. This reuses allowances, addresses, approvals and see-down-not-sideways with no change to the checkout. Rejected: a name column on the order (would lose per-person allowance) and a separate recipients table (would fork checkout). Their safety is explicit, not left to `activated_at`: `openContractOf()` returns null, approver routing skips them, role changes and address reminders refuse or skip them, and the People screen shows "Recipient (no login)" with no email and no Resend (decided by Fable for the owner, 10/12/2026). Approver routing also now requires the approver to be activated and to hold an MFA secret, like `ClientAccess::assertMayAct`. They get the lowest role the adder may give, and can only be added under a sub-agent account inside the adder's own subtree. `ClientInvitations` refuses to invite one.
- **Bulk order loops over the ordinary checkout.** For each person it fills the buyer's (empty) cart through `ContractCart`, then calls `Checkout::place` with a key derived from the page's batch key and the person. Each person is one transaction (their lines and `Checkout::place`, which nests as a savepoint) that first locks the buyer's membership row, as `ContractCart` does, then checks the cart is empty again. A concurrent cart write is refused for that person and never lands on another wearer. An unexpected `Throwable` is reported with `report()` and shown as a plain failure; the others still go through. Partial success is possible and reported. Stripe's payment intent is opened inside this transaction (it is caught and logged on failure). Checkout was not changed.
- **Bulk order asks the contract's checkout fields once** and sends the same values with every order.
- **Delivery for bulk orders** uses the first delivery choice that needs no new address. A person with none fails with a clear message.
- **Spend counts** orders in approved, sent to be packed, partly shipped, shipped and delivered. Card spend is the card total less refunds that are done (or failed and repaid another way); the CSV has a "Refunded" column. Cancelled, rejected and expired orders count zero (decided by Fable for the owner, 10/12/2026). The month is the placement month in Australia/Sydney. Aggregation runs in PHP over a chunked Eloquent query (no raw SQL).
- **Spend CSV is a server-built download**, not Filament's export (which needs a model). Nothing is stored.
- **Team orders = buyer or wearer visible.** Spend reports = wearer visible only.
- **Exports** need two new tables (`exports`, `notifications`), added in one migration, and `->databaseNotifications()` on the client panel so the download link reaches the person.

## Shared files touched

- `app/Providers/Filament/ClientPanelProvider.php`: five new pages, `databaseNotifications()`.
- `database/migrations/2026_12_12_090000_create_orders_client_views_tables.php`: `exports`, `notifications`, `contract_user.is_recipient`.
- `app/Auth/ClientInvitations.php`: refuses to invite a recipient (3 lines).
- `app/Models/OrderDetail.php`: a `lines()` relation. `app/Models/Membership.php`: the `is_recipient` cast.
- `app/Filament/OrderScreens.php`, `app/Filament/Client/Pages/OrderApprovalsInbox.php`: bulk approve, badge.
- `tests/Pest.php`: two helpers (`placeShopOrder`, `grantClientPermissions`).

## Open items

1. **Cancel and tracking links (task 16).** Not built: no cancel button on My orders, and no tracking links because no tracking data exists yet. Add both when task 16 lands.
2. **Notifications bell.** `databaseNotifications()` polls every 30 seconds. If the owner prefers no polling, set `->databaseNotificationsPolling(null)` and the notification shows on the next page load.
3. **Export storage.** Exports are written to the `local` (private) disk under `storage/app/private/filament_exports` and are never removed. Add a clean-up job (older than 7 days) before launch.
4. **`exports` and `notifications` tables are not contract-owned** (Filament's own models). Downloads go through `ExportPolicy` (Filament's `DownloadExport` calls it): the person's own export, an open contract, and the permission for the exporter type (`orders.view-team` for team orders). An unlisted exporter is refused. Rows are not audited.
5. **Large exports** run through the queue worker on cron. They finish within a few minutes after the next worker pass, not instantly.
6. **Recipient clean-up.** A recipient who is no longer needed is deactivated in People. There is no "convert to a real login" flow.
7. (Done 10/12/2026) People screen labels recipients "Recipient (no login)".
8. **Bulk order delivery to a person-level address** only works when the person already has one. Adding addresses for many people at once is not built.
9. (Done 10/12/2026) The order page title is now "Order #{number}".
10. **Not covered by tests:** the notification bell in a browser, and the real queue worker (the tests run the export synchronously).
11. **Task 16: cancelled part-shipped order.** A cancelled order that was part shipped should count its shipped lines only in the spend summary. Today it counts zero.

## Owner question

- Does Southern Uniforms invoice employers at approval or at dispatch? Approval is assumed. If it is dispatch, remove `Approved` and `SentToShipstation` from `SpendReport::COUNTED`.
