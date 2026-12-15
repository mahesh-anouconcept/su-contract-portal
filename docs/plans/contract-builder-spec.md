# Contract builder: specification (half A), and its effect on half B

**Status:** draft for the Fable gap review. After that come the Figma frames. Nothing is built until the owner approves the frames.
**Owner decisions, 15/12/2026:**
- The app has two halves. Half A is contract building. Half B is everything else: a full ecommerce platform.
- The builder has 9 groups. Each group holds only the mechanism blocks that apply to it.
- Design (UI) comes first. Every scenario is covered before the build.

**Facts:** every "today" statement is from a code read of `main` on 15/12/2026, with file:line evidence in the review notes on this PR.

## 1. Principles
1. **One place per setting.** Every setting lives in exactly one group. Today the client name, dates, branches, limits, help contact and prices each appear in two places; that ends.
2. **No setting without an effect.** A block shows only settings that half B really uses. Today about 20 are stored and never read (section 6). Each one is either wired up (this work, or a named later task) or hidden until it is.
3. **The builder never sends you away.** Groups stay visible on the left. A block opens in place. The catalogue grid, the accounts tree, allowances and branding open inside their group.
4. **Required blocks start filled in.** A new contract starts with sensible defaults (section 4), so staff adjust settings rather than build from empty.
5. **One save model.**
   - **Rule drafts** autosave per block whenever the block is valid. A block that is not valid shows "Not saved".
   - **Live data** never autosaves. Each change needs an explicit **Apply**, with a before-and-after view and a reason. A mistyped price can never go live by accident.
6. **Every edit is clearly either "on publish" or "now".** See section 3. The builder labels every item with which one applies, so staff are never surprised.

## 2. Groups and blocks
Storage stays as it is (9 parts and their blocks). A group is the screen arrangement: each block is given to one group. Versions and snapshots are unchanged, so old versions stay readable.

| Group | Blocks | Kind |
|---|---|---|
| 1. Client | Client details (single name, ABN, contact), Contract dates, Help contact | Rule |
| 2. Accounts and access | Head office, Branches (client may add, maximum), Branch manager, Sub-agent, Levels and limits, Access ceiling | Rule (switches) + Live data (the tree) |
| | Client roles | Live data |
| 3. People | Staff details to collect | Rule |
| | Invite or import people, User limits (from Levels and limits), Leaver rule | Live data |
| 4. Catalogue and pricing | Products and contract prices, Decoration | Live data (prices), Rule (decoration) |
| | Quantity rules, Starter kits | New, later task G10 |
| 5. Ordering | Who can order, Approvals, Allowance terms, Checkout fields | Rule |
| | Allowance groups and amounts | Live data |
| 6. Payment | Who pays, Card for extras | Rule |
| 7. Delivery | Delivery choices and default | Rule |
| | Account and branch addresses | Live data |
| | Freight | Hidden until B4c |
| 8. Returns | Window and reasons | Rule |
| | Size exchanges | Hidden until G8 |
| 9. Invoicing | Cycle, recipient, payment terms | Rule |
| Branding | Logo, colours, sign-in page | Live data. Shown inside group 1 as its own tab |
| Review and publish | Checklist, a plain-English summary, the effective date, Publish | — |

**Removed from the block list,** because they now live in their group's own screen:
- Products block: the catalogue grid is group 4.
- The separate Branches entry: the tree is group 2.
- InvoiceSchedule `frequency`: unused.
- Contract name versus client name: Client details holds the client's legal name, and clients see only that. `contracts.name` becomes a unique **internal label** that only staff see, because one client may hold two contracts. The slug never changes.

**Accounts, the owner's model:** one account module whose switches decide its behaviour.
- **People under it** on means a branch or manager account. People are linked to it and sign in under it.
- **People under it** off means a sub-agent.
  - It has exactly one login, its own membership. That login is the wearer and holds any allowance.
  - It orders for itself and delivers to its own business address, which staff or an admin enters.
  - The switch cannot be turned off while people are linked to the account.
  - The current code treats a sub-agent as a delivery point that nobody can sign in to (`AccountTree::allowsSignIn`). L2 changes that to match this model.
- **Manager:** an optional login that may approve and order for the people in that account's subtree.
- Accounts link as a tree (a flow chart). The levels and limits block caps the depth and the counts.
- This is limits L2. It needs per-account switch columns, audited.

## 3. Rule (versioned) versus Live data: the core behaviour
- **Rule.** Saved to the draft. Nothing changes for anyone until **Publish**.
  - Publish freezes a version with an effective date, today or later, in Sydney time.
  - Orders are pinned to the version that was live when they were placed.
  - Rollback copies an old version forward as a new version, and also resets the draft to it. Today the draft is not reset; that is fixed here.
- **Live data.** Takes effect when saved, with audit and a reason where money is involved:
  - accounts, people, roles, addresses and branding
  - catalogue and prices
  - allowance groups and amounts
- **Why the split stays:** live data is operational. People join every day and stock changes. Gating each change behind publish would block daily work. Rules are the agreement, so they change deliberately.
- **Before the first publish,** live data is held: invites are not sent and the shop is not open. This already happens for invites, and here it is extended to everything.
- **Price change on a live contract:**
  - It applies to new checkouts at once.
  - It needs a reason, and it is audited. This was asked for on 09/12/2026 ("every change must attach proof/reason").
  - Open checkouts are protected by the G1 preview fingerprint: the buyer sees "Prices changed".
  - Orders already placed keep their stored price.

## 4. Defaults for a new contract (all editable)
| Block | Default |
|---|---|
| Client details | Name from "New contract". ABN and contact are empty and required |
| Contract dates | Starts on publish, no end date |
| Help contact | Southern Uniforms' own help details from Business details |
| Levels and limits | 2 levels (Head office, Branch). Clients may not add branches. No limits |
| Access ceiling | Template "Standard client admin": people, approvals, reports. No roles, no restore |
| Staff details to collect | Department, Job title, Employment type (all three lists) |
| Who can order | People order for themselves. Order edits are off |
| Approvals | None |
| Allowance terms | 12 months, anniversary, 0 cover days. Used by the allowance model **and** the employer model |
| Checkout fields | One optional "PO or reference" text field, shown on the order form, packing slip and invoice |
| Who pays | **Empty and required.** The engine does not choose who pays |
| Delivery | To the person's branch, which is the default. Home delivery is off (a switch) |
| Returns | 30 days. Reasons: wrong size, faulty, not as described |
| Invoicing | Every 30 days, invoice grouping per contract. The recipient and the payment terms are **empty and required** |

A **client role template** is seeded on contract creation, with a "Standard staff" and a "Branch manager" role. This closes the gap where staff import failed because no role existed.

## 5. What happens in half B after publish (per group)
| Group | Client portal | Staff admin | Emails, jobs, money |
|---|---|---|---|
| Client | Name and help contact in the menu and on the sign-in page. Dates gate ordering (G2) | Hub header, lists, search, invoices' buyer name | The name is on every email and invoice. Dates drive Ending and Ended (G2) |
| Accounts and access | Admins see and manage only their subtree, within the ceiling. Branch managers approve their subtree. A sub-agent orders for itself | The hub accounts tree. Limits banners | Delivery to the account address. Invoices per contract, with an account column on lines |
| People | Profile fields on invite, import and people lists. Leaver flow | People directory and person record show the profile fields | Invites are held until the first publish. Leaver cancels open orders and releases allowance |
| Catalogue and pricing | Shop shows only contract products at contract prices. Decoration notes and lead time on the product page | Price grid, with a reason on change | Checkout fingerprint. Decoration on the packing slip (position, artwork) |
| Ordering | Who may order for whom. Approvals inbox. Allowance balance. Checkout fields | Approvals desk. Orders desk filters by field | Approval emails, expiry job, allowance reserve and release |
| Payment | Payer split at checkout. Card step for extras | Order shows who paid | Stripe for card lines. Employer lines are invoiced |
| Delivery | Choices at checkout, with the default preselected (wired here). When home delivery is on: profile nudges, and add an address at checkout | Packing slip, ShipStation address | A home address only where the contract allows it |
| Returns | Return window and reasons on the order | Returns desk | Refund, restock (G1), allowance release |
| Invoicing | Invoices list and statement (G7) | Invoices page | Billing job per cycle, email to recipient, terms |

## 6. Stored settings that do nothing today: decision for each
| Setting | Decision |
|---|---|
| Staff details lists | **Wire:** profile fields on invite, import and people lists, and a reports filter |
| Branches `label` | **Wire:** the client-facing word for "branch" (for example "Store" or "Site") across the portal |
| Levels `level_names`, `clients_add_branches` | **Wire** in L2: names in the tree, the client "Add branch" button, server enforcement |
| Default delivery destination | **Wire:** keep it in the snapshot and preselect it at checkout |
| ClientDetails `contact_*` | **Wire:** contact card in the hub; the default invoice recipient |
| HelpContact `note` | **Wire:** shown in the help menu |
| ContractDates `starts_on` | **Wire** in G2 |
| `order_edit_hours` | **Hide** until G8 order edits |
| `allowance_mode` (when changed terms apply) | **Wire:** "at next reset" (the default) or "now", which re-terms open accounts in the publish transaction, audited |
| Freight block | **Hide** until B4c |
| Decoration `position`, `artwork_ref` | **Wire:** packing slip and order desk |
| Decoration `mandatory` | **Wire:** a product cannot be ordered without its decoration |
| Decoration `employer_always_pays` | **Wire:** the payer split puts decoration on the employer line |
| Decoration `price_cents` | **Hide** until B4c (publish already refuses it) |
| Checkout field "shows on Invoice" | **Wire:** invoice PDF line detail |
| Checkout field "filled by Southern Uniforms / client admin" | **Wire:** SU fills it on the order desk; client admin fills it in approvals. Required ones block dispatch or approval |
| InvoiceSchedule `frequency` | **Remove** |

## 7. Scenarios the build must handle and test
**Draft and publish**
1. Two staff edit the same draft: per-part state tokens refuse the second save with "Someone changed this; reload". Fix `ContractSetup::saveClient`, which reads the token at save time.
2. Publish while another staff member is editing: the whole-contract token refuses the publish.
3. Publish with missing required items: blocked, with each item linked into its group.
4. A future effective date: the current live version stays until that date. The builder shows "Scheduled for DD/MM/YYYY", and a scheduled version can be cancelled before its date.
5. Rollback: a new version copies the old one, the draft is reset to it, and the action is audited.
6. Leaving and returning: the draft is kept, and the builder reopens at the last group.

**Live contract changes (half B effects)**
7. Rules change while carts are open: carts reprice and replan at the next view. Checkout refuses if the preview differs (G1).
8. Rules change while orders await approval: those orders keep their pinned rules, including their approver and expiry.
9. Who pays changes from employer to person: the next checkout needs a card. Invoices keep billing earlier orders by their pinned version.
10. Approvals turned on: only new orders need approval. Approvals turned off: pending orders still follow their pinned rule.
11. Allowance terms change: applied at the next reset, or now if staff choose "now". Reserves never move.
12. Delivery choices narrowed: open carts must choose again. Placed orders keep their address.
13. Returns window shortened: orders keep their pinned window.
14. Ceiling lowered: client roles lose permissions above the ceiling at once, and the portal hides the matching actions on the next request.
15. A branch with people or open orders is removed (deactivated): refused while it has active people. Staff must move them first.
16. A limit is lowered below current use: nobody is removed. New additions are refused (L1).
17. A product is withdrawn or its price changed: carts flag it, checkout refuses or shows "prices changed", and placed orders are unchanged.
18. The contract is suspended or ended: see G2.

**Concurrency**
19. Two staff edit the accounts tree at once: contract lock order, as in L1.
20. Publishing a version while checkouts run: a checkout pins the version it read inside its transaction, and the preview fingerprint catches a change.
21. Price change against a checkout: G1 lock order (product, then head, then variants) and the fingerprint.

**Permissions** (tested both ways)
22. Who may edit rules, live data, publish, roll back and roles. Restore and roll back need step-up. A client admin never sees the builder.

## 7b. Decisions from the Fable gap review (15/12/2026)
These decisions are binding and take precedence over earlier lines.
1. **Scheduled versions:**
   - Only one scheduled version may exist at a time.
   - While one is scheduled, publish and roll back are refused until staff cancel it.
   - Cancel sets an audited `cancelled_at` field, and `live()` skips any cancelled version.
   - An urgent fix starts from the live version.
2. **Invoices:** the recipient, buyer name, ABN and contact are read from the **live** version when the invoice is made. The billing cycle and payment terms stay pinned to the order.
3. **Spend safety:** Review and publish shows a plain warning when the employer pays, no approval applies and no allowance exists.
4. **Entitlements:**
   - Group 5 shows the allowance entitlement table: who, group, starter and replacement.
   - A publish that removes a staff-details value still used by an allowance rule is refused. The refusal lists the rules and people affected.
5. **Lifecycle:**
   - **Copy from a contract.** Copied: rules, products, prices, allowance groups and rules, and role templates. Never copied: people, accounts, addresses and orders. The copy is audited, and staff need access to both contracts.
   - **Move a person to another branch.** The allowance balance stays until the next reset. Open orders keep their address, with a warning. A pending approval goes to the new branch's manager.
   - **Merge branches.** A single audited action, "Move everyone to…", moves the people, the allowance rules and the addresses, then deactivates the branch.
   - **Move a part of the tree.** The depth and the limits are checked again.
   - **Branch manager leaves.** Approvals go up to the parent manager, then the main admin, then Southern Uniforms.
   - **Main admin leaves.** The last main admin needs a named successor. Staff can override this, and the hub shows a banner.
6. **Price changes:**
   - Each change carries an **effective date** (today or later) and a reason, and is kept in the price history.
   - Exchanges and order edits use the price stored on the order.
   - A file as proof is a later option.
7. **"Restore rules from version N" replaces "Roll back":**
   - It needs a one-time code.
   - It lists what it does not restore: prices, roles, allowance amounts and the account tree.
   - It asks for confirmation to discard draft changes when the draft differs.
   - It asks again how the allowance terms should apply.
8. **Allowance changes:**
   - A change of allowance terms applies once, when its version starts.
   - A change to an allowance amount (live data) asks "next reset or now", with a reason.
9. **Lowered ceiling:** permissions are masked when they are read, and roles are never rewritten. The role editor shows "blocked by the ceiling". Adding restore to a ceiling or a role needs a one-time code.
10. **Precedence:** a table states which switch takes priority over which rule. The builder shows "no effect because…" next to any switch that has no effect.
11. **Dates:**
    - There is one start date: the first version's effective date.
    - The end date is a rule. The G2 job reads it from the live version.
    - `contracts.ends_on` is retired.
12. **Hidden or kept:**
    - `employer_always_pays` is hidden until B4c.
    - The `products` block type stays registered, because old snapshots hold it.
13. **User limits:** set in group 2 and shown read-only in group 3.
14. **Who pays changes:** allowance balances stay, and refunds follow the payer pinned to the order.
15. **Space reserved in the frames for later work:**
    - range visibility by job role or branch
    - a replacement period per allowance group
    - name embroidery
    - seasonal dates
    - cost centre or PO per branch
    - a notifications block
    - fixed return-reason types with editable labels
    - opening allowance accounts for existing people when a group is added to a live contract

## Owner answers (15/12/2026)
1. **Home delivery is a per-contract option** (owner, corrected 15/12/2026). It replaces the older "never home" rule from 09/12.
   - The Delivery group has a switch, "Home delivery allowed", off by default.
   - **On:** the person's profile shows soft nudges to add a home address. The existing address reminder email and `PersonAddresses` already do this. The person can also add or choose a home address at checkout.
   - **Off:** orders go to the default address set in the contract: the person's office or branch, or a sub-agent's business address. A home address cannot be entered.
2. **One client can hold two contracts: yes.**
   - Each contract keeps a unique internal label that only staff see.
   - Clients see their legal name.
   - People and orders never cross between contracts.
3. **Invoice and PO split: every way, chosen per contract.** The Invoicing group has an **invoice grouping** setting:
   - **per contract** (one invoice per cycle)
   - **per branch or account**
   - **per cost centre** (a cost-centre field on the person or the account)
   - **per person, per order** (each order invoiced on its own)

   The PO number can be set at the same levels:
   - fixed per contract
   - fixed per branch or cost centre
   - entered per order (a checkout field)

   The billing job groups billable lines by the chosen key. The invoice shows the grouping, and the PO for each line or each invoice.
4. **Payment terms and name embroidery differ from contract to contract.**
   - Payment terms are **required, with no default**.
   - Name personalisation is a per-contract block. It includes "may personalised items be returned" (reserved in the frames, built in G10).
## 7c. Precedence table (Fable review, 15/12/2026; binding)
The "What overrides what" panel (Figma B-23) shows these rows. Each row needs a test that proves the winning setting and its "No effect because…" hint.

| # | This wins | Over this | What staff and clients see |
|---|---|---|---|
| 1 | Contract not yet published | All live data | Invites are held and the shop is closed. The builder labels live data "Held until first publish". |
| 2 | Contract suspended | Who can order, allowances, carts | "Ordering is paused for this contract. Contact Southern Uniforms." Sign-in still works. Billing, approval expiry and allowance resets carry on. |
| 3 | Contract ended (end date or End now) | Everything on the client side, including orders awaiting approval or payment | Sign-in is refused. Orders awaiting approval or payment are cancelled: allowance released, card refunded. Approved and later orders carry on to delivery, invoice and returns. |
| 4 | Start date not reached (the first version's effective date) | Who can order | "Ordering opens on DD/MM/YYYY". |
| 5 | A scheduled version | Publish and Restore rules | Both are refused until staff cancel the scheduled version. |
| 6 | Rules pinned to a placed order | Later rule changes | The order keeps its approval rule and expiry, who pays, refund payer, return window, delivery address, stored price, billing cycle and payment terms. |
| 7 | Live version at invoice time | The order's pinned version, for invoice recipient, buyer name, ABN and contact | The invoice uses the current recipient and legal name. |
| 8 | Today's account tree | The approver at the time the order was placed | After a move, a pending approval goes to the new branch's manager. If a manager leaves, it goes to the parent manager, then the main admin, then Southern Uniforms. |
| 9 | Leaver rule | The leaver's open orders and allowance | Open orders are cancelled and the allowance is released. |
| 10 | Approvals: None | Manager "approves orders" | "No effect on approvals because approvals are off." The manager can still order for the subtree. |
| 11 | People under it: off (sub-agent) | Manager switch and people limits on that account | "No effect because nobody is under this account." |
| 12 | People linked to an account | Turning "People under it" off, or removing the branch | Refused until the people are moved. |
| 13 | Access ceiling | Any client role permission above it | "Blocked by the ceiling". The portal hides the action. Roles are not rewritten, so raising the ceiling brings the permission back. |
| 14 | Levels and limits | Adding or moving accounts or people; "Clients may add branches" | Refused above a limit or depth. Nobody is removed. "Add branch" hides at the maximum. |
| 15 | Last main admin rule | Removing or deactivating that admin | Refused without a named successor. Staff may override; the hub shows a banner. |
| 16 | Contract catalogue | Allowance entitlements and open carts | Only contract products at contract prices. A withdrawn product is flagged in the cart and refused at checkout. |
| 17 | A price change at its effective date | Open carts and checkouts | "Prices changed", and the buyer confirms. Placed orders use the stored price. |
| 18 | Mandatory decoration | The buyer's choice | The product cannot be ordered without it. |
| 19 | An allowance rule in use | Removing a staff-details value it depends on | Publish is refused, with the rules and people affected. |
| 20 | Allowance reserves on placed orders | Allowance terms, amount or who-pays changes | Reserves never move. A terms change applies once when its version starts. An amount change asks "next reset or now". |
| 21 | Home delivery: off | A home address on a profile | Only the contract's delivery choices, with the default preselected. No home option and no nudge. A sub-agent's order goes to its business address. |
| 22 | Narrowed delivery choices | The choice in an open cart | The buyer chooses again. Placed orders keep their address. |
| 23 | Return window of 0 days | Return reasons | No change-of-mind returns. A faulty item may be reported on the delivery day only; after that, "Contact Southern Uniforms". |
| 24 | Restore rules from version N | The current draft | The draft is discarded after confirmation. Prices, roles, allowance amounts and the tree are not restored. |

**Rows reserved until their feature is built (not shown):**
- Decoration "employer always pays" over Who pays (B4c).
- "Personalised items may not be returned" over the return window (G10).
- Range visibility by job role or branch over entitlement.
- The order edit window (G8).

**Open: decide before B3 (Ordering, Payment and Delivery groups):**
1. Who pays set to "person" while an allowance exists.
2. "People order for themselves" versus a manager ordering for the subtree.
3. A fixed PO per contract or branch versus a PO entered per order.
4. Per-person prices (none in scope now).
5. Staff overriding client admin settings beyond the ceiling and the successor rule.

**Other decisions:**
- **A client admin opening a staff builder URL** is redirected to the staff sign-in at `/admin`, the same response whether the contract exists or not. No builder or refusal page is shown. B-25's "You can't open this page" is for signed-in staff without the permission (403, decided before any record loads). Staff limited to other contracts get 404. Scenario 22 tests the client admin case.
- **Merge reversal:** a deactivated branch can be reactivated by staff. The merge audit entry lists every person, allowance rule and address it moved. B-21 copy: "A merge can't be undone in one step. To reverse it, reactivate the branch, then move people, allowance rules and addresses back. The audit log lists everything that moved."

## 8. Build order (one lane, after G2)
1. Figma frames: group shell, each group screen, block open, drag and drop, review and publish, the live-contract editing state, and the scheduled version banner.
2. Owner approval.
3. **B1:** the shell (groups, navigation, autosave, Review and publish) plus groups 1 and 9. This includes the single name and contact wiring.
4. **B2:** group 2 (L2 switches, manager, sub-agent, roles template) and group 3 (profile fields, client import).
5. **B3:** groups 4 to 8 inside the shell (the catalogue grid embedded, decoration wiring, default destination, checkout field targets, allowance mode).
6. **B4:** remove the old wizard and the duplicate entry points. The hub gets one "Edit contract" button.

Each step is reviewed, passes CI, is merged and gets a browser check before the next one starts.
