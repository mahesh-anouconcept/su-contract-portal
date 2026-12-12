# Task R3a: contract hub

One hub per contract at `/admin/contracts/{slug}` (page `ContractHub`). A row in the contract list opens it. Figma: hub `16:3`, accounts `14:468`.

The header shows the name, status and live version. "Invite people" is on every tab for staff who hold `Create:Membership`. "Preview portal" shows once the contract has a branded sign-in link. "Edit rules" opens the builder.

People's names and emails (the People table, the main admin card, the client admins card, "Main admin:" on a branch row) show only to a person who holds `ViewAny:Membership`, the same permission as the People directory. Without it the card or table is not drawn and its data is not read. Counts of people stay visible. Tested in `ContractHubTest` (names and emails).

Tabs show only to a person who may open the page they lead to. A staff member limited to some contracts gets a 404 for any other contract's hub, by id.

| Button | What | Why | Who | How to reverse | Tested in |
| --- | --- | --- | --- | --- | --- |
| People table, main admin and client admins cards | Names, emails, account, role, status of the contract's people | See who is in the contract | `ViewAny:Membership` (plus the tab permission) | Read only | `ContractHubTest` (names and emails) |
| Overview checklist | Seven steps counted from real data (client, main admin, address, products, rules, branding, live version) | Shows how far set-up has got | `ViewAny:Contract` | Read only | `ContractHubTest` (set-up checklist) |
| Add branch, Rename, Move to, Deactivate | The same `AccountTree` calls as the Accounts page | Build the accounts tree inside the hub | `Create:Account` / `Update:Account` | Move back, rename back, restore from the recycle bin | `ContractHubTest` (accounts tree) |
| People can sign in (switch) | Off makes the account a sub-agent (`is_sub_agent`); the address is kept | Decide whether people can have logins under an account | `Update:Account` | Switch back on | `ContractHubTest` |
| Invite people | Main admin (once) or a person in a contract role | Start a contract's people | `Create:Membership` | Deactivate the person | `ContractHubTest` (inviting people) |
| Send invitation | Sends a waiting person a fresh link | People added by CSV with invitations held back | `Create:Membership` | The old link stops working; nothing to undo | `ContractHubTest` |
| Import people | CSV of name, email, account, role. 256 KB, 200 rows. Each row checked alone; good rows go through `ClientInvitations::inviteNewByStaff` | Add many people at once | `Create:Membership`, contract visible to the person | Deactivate the people | `ContractHubTest` (importing people) |
| More menu (R3c) | Pin or unpin the contract in your sidebar, and Import people, grouped under "…" as in Figma 16:3 | Keep the header to three buttons | Pin: anyone who may open the hub, own pins only; Import people: `Create:Membership` | Unpin; imports as above | `ContractHubNextInvoiceTest`, `StaffShellTest` |
| Key figures (Spend, Orders, Allowance, Owed) | Spend and orders over the last 30 days (net of refunds, whole cents) with the change against the 30 days before; allowance used in units, or "No allowance" when the live version has no allowance block; what is owed on sent invoices and the earliest due date | See how the contract is going at a glance | Spend, orders, allowance: `View:Reports`. Owed: `ViewAny:Invoice` | Read only | `ContractHubOverviewTest` (the key figures) |
| Recent orders | The newest four orders and "All N orders" opening the orders desk filtered to this contract | Spot new orders | `ViewAny:OrderDetail` | Read only | `ContractHubOverviewTest` (recent orders) |
| Needs attention: Review | Orders waiting for approval, opening the approvals page filtered to this contract | Clear approvals | `Approve:Order` | Read only | `ContractHubOverviewTest` |
| How this contract works | Plain sentences from the live version: who pays, allowance, approval, delivery, invoicing. "Edit" opens the builder | Read the rules without opening the builder | Everyone who opens the hub; Edit needs the builder permission | Read only | `ContractHubOverviewTest` |
| Billing | Cycle, who invoices are sent to and payment terms from the live version. Next invoice (R3c): the earliest day a delivered order with units still to bill reaches the end of its cycle, by the same rule the invoice run uses (`Billables`); today once that day has passed; "Nothing delivered to bill yet" when nothing is left | Know when and where the client is billed | `ViewAny:Invoice` | Read only | `ContractHubOverviewTest`, `ContractHubNextInvoiceTest` |
| Set-up card | One card (tasks done, published date, bar) with a "View" link that opens the list; open from the start while set-up is incomplete | Keep the page short once finished | `ViewAny:Contract` | Read only | `ContractHubOverviewTest` (the set-up card) |
| Other tabs | Cards that open the existing page for this contract (catalogue, allowances, orders, invoices, addresses, branding, emails, versions) | One place to start from | The page's own permission | n/a | `ContractHubTest` (opening the hub) |

The ten pages that left the sidebar still work at their old addresses.

**Import design note:** Filament's `ImportAction` stores its records against client users and runs on queued jobs. Staff sign in on a different guard, and an import must never run outside its contract. The import therefore runs in the request, in the contract's context, with the limits above.
