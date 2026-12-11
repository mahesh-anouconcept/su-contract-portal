# Task R3a: contract hub

One hub per contract at `/admin/contracts/{contract}/hub` (page `ContractHub`). A row in the contract list opens it. Figma: hub `16:3`, accounts `14:468`.

The header shows the name, status and live version. "Invite people" is on every tab for staff who hold `Create:Membership`. "Preview portal" shows once the contract has a branded sign-in link. "Edit rules" opens the builder.

Tabs show only to a person who may open the page they lead to. A staff member limited to some contracts gets a 404 for any other contract's hub, by id.

| Button | What | Why | Who | How to reverse | Tested in |
| --- | --- | --- | --- | --- | --- |
| Overview checklist | Seven steps counted from real data (client, main admin, address, products, rules, branding, live version) | Shows how far set-up has got | `ViewAny:Contract` | Read only | `ContractHubTest` (set-up checklist) |
| Add branch, Rename, Move to, Deactivate | The same `AccountTree` calls as the Accounts page | Build the accounts tree inside the hub | `Create:Account` / `Update:Account` | Move back, rename back, restore from the recycle bin | `ContractHubTest` (accounts tree) |
| People can sign in (switch) | Off makes the account a sub-agent (`is_sub_agent`); the address is kept | Decide whether people can have logins under an account | `Update:Account` | Switch back on | `ContractHubTest` |
| Invite people | Main admin (once) or a person in a contract role | Start a contract's people | `Create:Membership` | Deactivate the person | `ContractHubTest` (inviting people) |
| Send invitation | Sends a waiting person a fresh link | People added by CSV with invitations held back | `Create:Membership` | The old link stops working; nothing to undo | `ContractHubTest` |
| Import people | CSV of name, email, account, role. 256 KB, 200 rows. Each row checked alone; good rows go through `ClientInvitations::inviteNewByStaff` | Add many people at once | `Create:Membership`, contract visible to the person | Deactivate the people | `ContractHubTest` (importing people) |
| Other tabs | Cards that open the existing page for this contract (catalogue, allowances, orders, invoices, addresses, branding, emails, versions) | One place to start from | The page's own permission | n/a | `ContractHubTest` (opening the hub) |

The ten pages that left the sidebar still work at their old addresses.

**Import design note:** Filament's `ImportAction` stores its records against client users and runs on queued jobs. Staff sign in on a different guard, and an import must never run outside its contract. The import therefore runs in the request, in the contract's context, with the limits above.
