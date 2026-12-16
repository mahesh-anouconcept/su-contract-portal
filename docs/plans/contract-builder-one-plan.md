# Contract builder: the one plan

Status: **approved by the owner** (17/12/2026), with the balance decisions in section 1a. Once approved, this is the only plan for the contract builder. Work outside it is not started. A change to it is written here first and approved before any build.

## 1. The idea in one paragraph

A contract is built like a Strapi content type.

- **Structure** is the shape. It holds field groups (components) and their fields.
  - You drag field types into a field group.
  - You connect fields to other field groups with a **connection**.
- **Details** is made from Structure, never by hand. Every field group is a step, and every field is a box in its step.
- What the client's people see (portal, order form) is made from both.

Nothing about a contract lives anywhere else.

## 1a. Freedom with guidance (owner decisions, 17/12/2026)

Strapi is fully liberal. Our users need to be guided, so the package is: **guided by default, free at the edges.**

| Decision | What it means |
|---|---|
| **A new contract starts with guided questions** | Five plain questions: who pays, allowance, sites or branches, approval, and which staff details are used. The system builds Structure from the answers: the right field groups, unused built-in fields hidden, and defaults filled in. You can then change anything. "Copy another contract" and "Blank" stay as other choices. |
| **Fields can be added in two places** | On the Structure tab, Strapi style, and with "+ Add a field" at the bottom of each Details step. A field added in a step goes into that field group in Structure. |
| **Every field shows where it is used** | One plain line per field, for example "Asked on the order form", "Filled in for each person" or "Stored only: nothing uses it yet". Saving is allowed. Nothing is hidden or silently ignored. |
| **Two levels** | Everyone who may edit a contract fills in Details. Only staff with the contract-structure permission, plus a fresh one-time code (decided 16/12), see the Structure tab and can add field groups and connections or unlock fields. |

## 2. Structure (the shape)

| Rule | What it means |
|---|---|
| Field groups | Required (always there), optional (add when needed) and your own. Drag to reorder. |
| Fields | Drag a field type from a side panel into a field group, or use "+ Add field". Every field has: name, type, who fills it in, required, private. |
| Built-in fields | Department, Who pays and so on. The type is locked, because the system acts on it. **A contract can hide a built-in field it does not use**, for example Employment type for Grace Care. Hidden means not asked, not checked and not shown. |
| Connections | **One way to connect, the Strapi relation:** this group › kind › other group, with the sentence under it. The kinds are "belongs to one", "has many" and "many to many". |
| What a connection does | It always does something visible. "Staff details › Site belongs to one Sites" makes Site a pick list of this contract's sites, on Details, on each person and in the import. |
| "Different for each…" | For numbers, money and yes/no. It offers only lists people actually belong to: built-in lists that are not hidden, Sites, Levels, and any pick list you added to Staff details. Never "Who pays", "Deliver to" or similar. |
| Older contracts | A contract missing a required field group gets it added automatically, with its default values, recorded in History. |

## 3. Details (the data), all on the contract page

- **One step per field group,** with the same names and in the same order as Structure.
- **Every field is a box in its step:**
  - editable when Southern Uniforms fills it in
  - a row per person when it is per person
  - read-only with a note when it is asked on the order form
- **Steps that used to send you elsewhere are done inside the step:**
  - **Main admin:** choose or invite the main admin and tick what they can do, in the step.
  - **Sites:** add and edit sites in the step.
  - **Products and prices:** pick the contract's products and set prices in the step.
- **The People and sites tab stays** for the full list of people and the import. Details never sends you there to finish a step.
- **One question, one place:**
  - Who orders for whom is decided only in **Who can order**.
  - Main admin's ticks follow it and do not ask again.

## 4. Status you can trust

- **A step is Done only when its own checks pass.**
- **"To do" always shows the reason under it,** for example "Choose the main admin".
- **No step has a rule the contract does not need,** for example no "add a department" when Department is hidden.
- **Go live lists the same reasons.**
- **If something is not built yet,** it shows as a disabled "Coming later" item. It never shows as a box that does nothing.

## 5. Build order (each one finished and checked on Grace Care before the next)

| # | Piece | Fixes |
|---|---|---|
| 1 | **Honest status.** Reasons under To do; drop wrong rules; add missing required field groups to older contracts. | "Still To do after I filled it" |
| 2 | **One place for who orders.** Main admin follows Who can order. | Duplicate question |
| 3 | **Hide built-in fields per contract.** | Grace Care has no employment type |
| 4 | **Main admin, Sites, Products inside their steps.** | Steps sending you to other tabs |
| 5 | **Guided new contract.** Five questions build Structure; Copy and Blank stay. | People not knowing what to do |
| 6 | **Connections that work.** The Strapi relation dialog (icons in a row, name inside the box) becomes pick lists on Details, People and the import; "Different for each…" offers only real lists; every field shows where it is used. | "Linking suggests weird things" |
| 7 | **Building made easy.** Drag field types into a field group; "+ Add a field" inside each Details step. | Strapi-style building |
| 8 | **Two levels and LK.** Structure tab only with the contract-structure permission and a one-time code; unlock locked fields; delete a field group with restore; "created by" on everything. | Control and history |
| 9 | **Your own lists in rules:** allowance or approval different for each of your own pick lists. | Fully dynamic contracts |

## 5a. What real contracts need (owner decisions, 17/12/2026)

The two real test contracts are kept on the owner's Mac only and are never committed. These are their needs in general terms.

| Need | Decision |
|---|---|
| **First bulk order** (closing date, deposit) | **Out of scope here.** It is a separate element. |
| **One-off fees** (portal, set-up) | **A note only for now.** A proper field comes later. |
| **Returns** | **Must fit properly.** That means: <br>• the window to ask, counted from delivery or despatch <br>• approval by the client's admin <br>• the window to send the item back after approval <br>• who pays return freight <br>• items that can't be returned (for example branded items), and size swaps only for unworn items <br>• a return authorisation number <br>• a value cap. |
| **Late payment** | **A setting, run automatically.** It covers: <br>• interest on overdue invoices, at a set rate <br>• reminders and written notice <br>• pausing orders and portal access after notice until paid <br>• passing an unpaid branch invoice to the head account after a set number of days. |
| **Freight handling fee** | Actual freight **plus a % handling fee**. |
| **Fields for chosen products** | A field asked on the order form only for certain products, for example a name for name-tag products. |
| **Franchise-style contracts** | Head office plus branches. <br>• Only managers log in; staff have no login and are ordered for. <br>• **Each branch is invoiced separately, itemised per site.** <br>• Deliveries go to each site on set dates. <br>To check against what exists before building. |

These are added to the build order as pieces 10–13, after piece 9:

| # | Piece |
|---|---|
| 10 | Returns fit the rules above |
| 11 | Late payment setting, automated |
| 12 | Freight handling fee (%); fields on the order form for chosen products only |
| 13 | Franchise needs: people without logins, invoice per branch itemised by site, set delivery dates |

## 6. How each piece is accepted

1. It works on **Grace Care** (the owner's own data), not only on the demo.
2. Its tests pass, including refusals.
3. I show a screenshot of the real screen before saying it is done.
4. Nothing outside this plan is added on the way.
