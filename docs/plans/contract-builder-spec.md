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
5. **One save model.** The draft saves on every change: autosave with a "Saved" status, and one undo. There is no Save button per part.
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
- Contract name versus client name: there is one name. `contracts.name` is set from Client details. A migration copies the current `name` into `client_name` where it is empty.

**Accounts, the owner's model:** one account module whose switches decide its behaviour.
- **People under it** on means a branch or manager account. People are linked to it and sign in under it.
- **People under it** off means a sub-agent: it orders for itself and delivers to its own address.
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
| Staff details to collect | Department, Job title |
| Who can order | People order for themselves. Order edits are off |
| Approvals | None |
| Allowance terms | 12 months, anniversary, 0 cover days. Used only if Who pays = allowance |
| Checkout fields | One optional "PO or reference" text field, shown on the order form, packing slip and invoice |
| Who pays | Employer |
| Delivery | To the person's branch. The default is that branch |
| Returns | 30 days. Reasons: wrong size, faulty, not as described |
| Invoicing | Every 30 days, to the client contact's email, 30-day terms |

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
| Delivery | Choices at checkout, default preselected (wired here) | Packing slip, ShipStation address | Never a home address |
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

## 8. Build order (one lane, after G2)
1. Figma frames: group shell, each group screen, block open, drag and drop, review and publish, the live-contract editing state, and the scheduled version banner.
2. Owner approval.
3. **B1:** the shell (groups, navigation, autosave, Review and publish) plus groups 1 and 9. This includes the single name and contact wiring.
4. **B2:** group 2 (L2 switches, manager, sub-agent, roles template) and group 3 (profile fields, client import).
5. **B3:** groups 4 to 8 inside the shell (the catalogue grid embedded, decoration wiring, default destination, checkout field targets, allowance mode).
6. **B4:** remove the old wizard and the duplicate entry points. The hub gets one "Edit contract" button.

Each step is reviewed, passes CI, is merged and gets a browser check before the next one starts.
