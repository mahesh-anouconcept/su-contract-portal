# Redesign R2b: staff shell and dashboard (Figma 13:2)

## What changed

| Control | What it does | Why | Who | How to reverse | Tested in |
| --- | --- | --- | --- | --- | --- |
| Sidebar (Home, Work, Manage, Admin) | Ten items exactly as in Figma. An item shows only when the person may open its page. | One short menu. | Any staff member, for the pages they may open. | Edit `App\Filament\Staff\Navigation\StaffNavigation`. | `ShellNavigationTest`, `StaffShellTest` |
| Approvals and Returns counts | Grey badge with the work waiting. Counts come from the dashboard readers, so only contracts the person may see. | Show work waiting without opening the list. | Anyone who may open that page. | Remove the `badge` call. | `StaffShellTest` |
| Settings | A hub with one card for each page the sidebar no longer lists: Dispatch, People directory, Allowance requests, Contract catalogue, Sizes and options, Recycle bin, Business details, Integrations, Staff, Roles. A card shows only when that page's own `canAccess()` passes. The hub is refused (403) when no card would show. | Keep every page reachable without a long menu. | Anyone who may open at least one of the pages. | Add the page back to the sidebar in `StaffNavigation`. | `StaffShellTest` |
| Pin or Unpin (contract hub header) | Adds or removes the open contract from the person's Pinned contracts list in the sidebar. A pin is a shortcut, never access: a contract the person may no longer see leaves their list. Up to 8 pins. | One-click return to the contracts they work in. | A staff member, for contracts in their own contract list. | Press Unpin. Rows are audited (`staff_contract_pins`). | `StaffShellTest` |
| Preview a client portal | A picker of the contracts the person may see. Each link is the contract's own signed sign-in address, in a new tab. It never skips the client sign-in, and acting for a person still needs the act-on-behalf step-up. | See a contract's portal as its people do. | Anyone who may open the contract hub. | Remove the footer hook. | `StaffShellTest` |
| Top bar search (⌘K) | Searches orders, people, contracts and products. Orders, people and contracts read through the staff readers (the contract limit); each kind shows only when the person may open its page. At least two characters, five results for each kind. | Find a record from any screen. | Staff, per the page permissions above. | Turn `globalSearch` off in the panel provider. | `StaffShellTest`, `LockedLunarPanelTest` |
| Help icon | Opens an email to the business details address. Hidden until business details exist. | A way to ask for help. | All staff. | Remove the render hook. | Manual |
| Dashboard | Greeting with the count of things needing someone, filters and Export (links to Reports), four KPI cards (net sales, orders, average order, returns rate), Needs attention (six rows), sales chart, contract health, recent activity, orders by contract, who paid, top products. Every part shows only to someone who may open the page it links to. | Match Figma 13:2. | Staff, per part. | Edit the widgets in `app/Filament/Staff/Widgets`. | `StaffDashboardTest` |

## Left out of the old dashboard (not in Figma)

The tiles "Stuck with client approvers", "Failed refunds not repaid", "Invoices overdue" and "ShipStation errors", the Open receivables card and the Latest orders list. The pages they linked to are unchanged.
