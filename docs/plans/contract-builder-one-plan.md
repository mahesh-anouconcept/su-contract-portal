# Contract builder: the one plan

Status: **LOCKED by the owner (17/12/2026).** No more changes to scope or flow. From here, only UI and UX feedback is taken; any other change request is pushed back with a pointer to this plan.

Approved by the owner (17/12/2026), with the balance decisions in section 1a. Once approved, this is the only plan for the contract builder. Work outside it is not started. A change to it is written here first and approved before any build.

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
| **A new contract starts with guided questions** | The assistant in section 1c asks 3 to 7 questions. The system builds Structure from the answers: the right field groups, unused built-in fields hidden, and defaults filled in. You can then change anything. "Copy another contract" and "Blank" stay as other choices. |
| **Three ways to start, one result** (owner, 17/12/2026) | **Answer a few questions** (recommended), **Copy another contract**, or **Start blank (full control)**. All three end in the same Structure and Details, so nothing is lost by choosing one. |
| **Questions adapt to the answers** (owner, 17/12/2026) | See section 1c. |
| **Fields can be added in two places** | On the Structure tab, Strapi style, and with "+ Add a field" at the bottom of each Details step. A field added in a step goes into that field group in Structure. |
| **Every field shows where it is used** | One plain line per field, for example "Asked on the order form", "Filled in for each person" or "Stored only: nothing uses it yet". Saving is allowed. Nothing is hidden or silently ignored. |
| **Two levels** | Everyone who may edit a contract fills in Details. Only staff with the contract-structure permission, plus a fresh one-time code (decided 16/12), see the Structure tab and can add field groups and connections or unlock fields. |

## 1c. The guided start: a smart assistant (owner OK 17/12/2026, checked against both real contracts)

**How it feels:** one question at a time. After each answer, a short reply says what it understood and which questions that answer makes unnecessary, for example "One place, so every order goes there. I won't ask about delivery." Earlier answers stay visible with "Change": changing one clears only the answers after it. A "Set up so far" panel builds beside it. At the end: "That's all I need. You answered N questions", then Create contract, then "Ready to go live" (Go live, or Review details first), then Create contract.

**Rules:**
- Ask only what changes the contract's shape. Every value (dates, prices, freight, invoice days, returns, late payment) starts with the usual default in Details.
- Ask the deciding questions first; later questions depend on them.
- Never ask what is already known. A choice an earlier answer rules out is removed; a question left with one choice is not asked.
- Combinable answers are tick boxes, never "A and B" options.

**The tree:**

| # | Question | Choices | Asked when |
|---|---|---|---|
| 1 | Who is the contract for? | client name | always |
| 2 | How is the client organised? | One place · Several sites · A head office with branches | always |
| 3 | Who signs in and orders? | Everyone orders for themselves · Only managers, for their staff · Both | always (asked only here) |
| 4 | Who pays for orders? | The company, for everything · The company, up to a limit · Each person (removed when only managers sign in) | always |
| 5 | What is the limit counted in? | tick: Items, Money. Both ticked means both limits apply | up to a limit |
| 6 | What happens when someone goes over the limit? | They pay the extra by card (removed when only managers sign in) · The main admin approves it · Southern Uniforms approves it · It isn't allowed | up to a limit |
| 7 | Is the limit the same for everyone? | Same for everyone · Differs by job title / department / employment type · *Differs by something else (disabled, Coming later)* | up to a limit |
| 8 | Do orders need approval? | No · The main admin approves every order · Southern Uniforms approves every order | the company pays for everything (no limit) |
| 9 | Who gets the invoice? | Head office, one invoice · *Each branch, itemised by site (disabled, Coming later)* | branches, and the company pays |
| 10 | Where do orders go? | tick, at least one: Each person's site · The sub-agent's own address · Each person's home (removed when only managers sign in) · *Each site on set dates (disabled, Coming later)* · *Head office (disabled, Coming later)* | more than one address |
| 11 | Which is offered first at checkout? | the places ticked in 10 | two or more places ticked |
| 12 | How much is each person's limit? | an amount: dollars (money) and/or a whole number (items), the same for everyone to start with | up to a limit |
| 13 | Who is the main contact? | name and email | always |
| 14 | Which products do they get? | tick from the active catalogue, with search; each starts at its catalogue price | always |

**One source of choices (owner decision 17/12/2026):** the choices and their words for questions 2 to 11 live in one place (`SetupChoices`). The questionnaire, the Details cards, Structure, the contract summaries and the client screens all read it, so Details offers exactly the questionnaire's choices. Values stay free: numbers, days, names, prices and levels. What the engine cannot do yet (a limit differing by something else, separate branch invoices, set dates, head office delivery) is shown as a disabled choice with an (i) "Coming later: ..." and refused by the server. It is never accepted and parked in a Notes field group as if it worked (listed in 5b). Dollar limits are real: a money limit is an amount in cents per person for each period (reserved at order, given back on cancel, rejection, expiry or return), it can differ by the same staff lists as an items limit, and ticking both means both limits apply (GST included).

**Settings that are not a choice.** A contract made before this (for example Southern Uniforms approving every order together with a limit, the old "both approve" mode, or a card for extras together with approval past the limit) is never changed silently. Its Details step shows a To do reason "Choose one of: ..." and the field shows the stored value as "(not a current choice)" and not selectable. Go live stays blocked until someone chooses. A "company pays up to a limit" contract with no allowance saved, or no quantity in any allowance rule, shows "Set the limit, or change who pays".

**Value questions and go live (owner, 17/12/2026: "once you answer questions you go live, no extra info needed unless it's custom"):** questions 12 to 14 are the only values with no safe default, so they are the only values asked. The main contact (13) is the client contact, the help contact, the invoice recipient (Main contact) and the main admin, invited the normal way (held until go live). The products (14) go on the contract at their catalogue price. Every other step the publisher needs takes the value its block already offers: invoice cycle 30 days and payment terms 14 days (Invoices card), returns 30 days with reasons "Wrong size" and "Faulty item" (Returns card), free freight (Freight card), no end date (Contract period), the starting levels and names, and what clients may do (every permission the access ceiling offers, ordering for others following question 3). A guided contract's go-live list is empty right after Create; Go live starts it today (Sydney). Differences by job title, department or employment type, and anything custom, are changed afterwards in Details or Allowance set-up.

**Checked (re-simulated 17/12/2026 after the new questions; questions 12 to 14 add a limit amount, the contact and the products, validated on the server):** all 35,344 answer paths (every tick combination counted) were simulated by script. Every path validates, maps to engine settings that are each a current choice, and the over-the-limit answer reads back from the settings unchanged. No question is asked with one possible answer and there are no contradictions. Each path takes 3 to 9 questions after the client name (average 8.5, because most paths tick more than one place). Profile A (one place, everyone, company up to a money limit, card past it, differs by job title) takes 6. Profile B (head office with branches, managers only, company pays everything, no approval, each branch itemised, each site on set dates) takes 6. Staff details a contract does not need for its limit are not asked; they can be added later in Structure.

**Over the limit (built, 17/12/2026):** with "up to a limit" and the card off, "It isn't allowed" refuses the order at checkout. "The main admin approves it" and "Southern Uniforms approves it" plan what goes past the limit as an over-the-limit line the company pays, and the order waits in the approval queue of the named approver (the usual expiry and audit). On approval the company pays the whole order and the over-the-limit part is stamped approved; on rejection or expiry the order is released with no charge.

**Gap seen while checking:** head-office reporting across all branches (orders and spend per branch) is not in this plan yet; to agree.

## 1d. Add anything: three questions, one mechanism (owner OK 17/12/2026)

New information can arrive from anywhere at any time (a staff list, a site list, an email), before or after go-live. There is one way to add it, not special cases.

| Ask | Choices now | Sets in Structure |
|---|---|---|
| What is it about? | Each person · Each branch or site · Each order · The contract (once). *Each product: "Coming later" (piece 13).* | the field group |
| Who provides it? | Southern Uniforms · The client admin · The person ordering | who fills it in |
| What does it do? | Kept on record · Asked on the order form · Printed on the invoice · Printed on the delivery label. *Only for certain products, needs approval above a value: "Coming later".* | the behaviour |

Plus a name and the kind of answer (text, number, date, yes or no, pick from a list). Whatever is already known is pre-filled (for example "about" in a Details step or an import).

**Where it appears:** the assistant's last question "Anything else this contract needs?", "+ Add a field" in each Details step, Structure's "+ Add another field", and any import with an unknown column.

**Imports never drop a column silently:** unknown columns are listed with "Add it" (Structure permission and one-time code) or "Ignore it". Holding values while a field is waited for comes later.

**Live contracts:** "Kept on record" fields apply straight away, recorded in History; fields that change ordering, invoices or labels go through draft and publish.

**Today vs this:** each person, the contract and each order work today; each branch or site, printing on the invoice and on the delivery label are small builds; the import today drops unknown columns.

## 1b. The foundation (owner OK 17/12/2026, after a second opinion)

Real contracts share one skeleton and differ in a few switches and in values. So the foundation is **a fixed set of built-in sections, shown and handled as Strapi components**, never as "fixed parts":
- one builder list, with "Create field group" always visible
- built-in sections marked only by a lock icon and a tooltip
- every section can be renamed, reordered and extended with your own fields

| # | Built-in section | Can be "same for all / different per branch or site" |
|---|---|---|
| 1 | Client and term (dates, extension option, price review date) | — |
| 2 | **People and places**: organisation shape (one organisation or head office + branches), branches and sites, who signs in and orders (everyone, only managers for their staff, or both; asked only here) | — |
| 3 | What they can buy (catalogue; product-only rules such as a name on name tags, price in parts and non-returnable items live under Products) | yes |
| 4 | Who pays | yes |
| 5 | Ordering rules (approval, changing an order; who orders is asked once, in People and places) | yes |
| 6 | Delivery and freight | yes |
| 7 | Invoicing | yes |
| 8 | **Late payment** (automatic) | yes |
| 9 | Returns | yes |
| — | Notes (one-off fees and the like, for now) | — |

**Known limit:** a very large contract (many people, orders or accounts) can make Go live slow, because publishing re-windows allowance accounts and re-routes approval steps inside one transaction. Accepted for now; watch it.

**Flexibility without risk:**
- **Built-in fields work like Strapi's built-in User fields.** You can rename, hide, require and add a help tip. You can't delete them or change their type.
- **Behaviours come from a menu.** Each field has "What does this field do?", with tested choices: asked on the order form, only for certain products, adds to the price, printed on the invoice, needs approval above a value. A developer builds a new behaviour once; after that anyone can use it. There is **no free-form rule engine**.
- **Connections keep the Strapi dialog look,** but the choices are plain results: "Pick one from Sites", "Pick several from Sites". A connection is saved only when it does something visible: a pick list, a filter or an invoice split.
- **Guidance:** a guided start or template, or copy a contract; then **preview as a staff member or branch manager**; then Go live, with a checklist you can trust.

## 2. Structure (the shape)

| Rule | What it means |
|---|---|
| Field groups | Required (always there), optional (add when needed) and your own. Drag to reorder. |
| Fields | Drag a field type from a side panel into a field group, or use "+ Add field". Every field has: name, type, who fills it in, required, private. |
| Built-in fields | Department, Who pays and so on. The type is locked, because the system acts on it. **A contract can hide a built-in field it does not use**, for example Employment type for Grace Care. Hidden means not asked, not checked and not shown. |
| Connections | **One way to connect: the Strapi dialog look, with plain choices** (section 1b). This field › "Pick one" or "Pick several" › from a list (Sites, Departments, Job titles, Products, your own lists), with a plain sentence under it. No "belongs to / has many / many to many" wording. |
| What a connection does | It always does something visible. "Site: pick one from Sites" in Staff details makes Site a pick list of this contract's sites, on Details, on each person and in the import. |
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
  - Who signs in and orders is decided only in **People and places**.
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
| **Before launch** | | |
| 1 | **Honest status:** reasons under To do; wrong rules dropped; missing built-in sections added to older contracts | "Still To do after I filled it" |
| 2 | **People and places:** organisation shape, sites, and "Who signs in and orders?" asked once; the import lists unknown columns (Add it / Ignore it) instead of dropping them | Duplicate questions; managers-only contracts; lost import data |
| 3 | **Built-in fields like Strapi's User fields:** rename, hide, require, help tip | Contracts without e.g. employment type |
| 4 | **Every step finished inside the step:** main admin, sites, products | Steps sending you to other tabs |
| 5 | **Guided start:** guided questions, templates, copy a contract | People not knowing what to do |
| 6 | **"Same for all / per branch or site"** on sections | Invoice per branch, delivery per site |
| 7 | **Connections that always do something:** pick one or several from a list; "where used" line on every field; the three "Add anything" questions (section 1d) with "each branch or site" | Weird link suggestions; adding any new information |
| 8 | **Preview as a staff member or branch manager** | Checking before Go live |
| 9 | **Building made easy:** drag field types in; "+ Add a field" in each Details step; "Printed on the invoice" and "Printed on the delivery label" actually print | Strapi-style building; settings that do nothing |
| 10 | **Two levels and LK:** Structure only with the permission and a one-time code; delete with restore; on every field group (library and contract): **"Created by" and when**, **Lock / Unlock** (locked: nobody else can change it), **Disable / Enable** (disabled: not offered to new contracts; contracts already using it keep working and show it as disabled), **Required on / off** (owner, 17/12/2026: whoever holds the field-group control permission can make a required group optional). A group the engine cannot run without (for example Who pays) can be made optional or disabled only where the engine has a safe default; otherwise the switch is greyed with an (i) saying why. Every change audited, with one-time code. No role names on screen: the permission hides the controls. | Control and history |
| **Next, order to agree** | | |
| 11 | Returns that fit real contracts | See 5a |
| 12 | Late payment, automatic | See 5a |
| 13 | Freight handling %; product-only fields; price in parts | See 5a |
| 14 | Per-contract emails: who gets which message, per branch | Gap found by the second opinion |
| 15 | Behaviour menu grows, one tested behaviour at a time; your own lists in rules | Fully dynamic, safely |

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

They are pieces 11–13 in the build order (section 5).

## 5b. "Nothing coming later" list (owner, 17/12/2026: report only when none of these is left)

| Item | Where today | Removed by piece |
|---|---|---|
| Templates page says "Coming later" | Sidebar › Templates | 5 (done 17/12/2026: Templates is a real list) |
| "Copy another contract" start says "Coming later" | New contract | 5 (done 17/12/2026: Copy another contract and Start from a template) |
| Added fields "in a later step": file, relation, component, choices from another field | Details steps | 7 (relation, from-choices), 9 (file, component) |
| "Each branch, itemised by site" invoices | New contract questions (disabled, "Coming later") | 6 |
| "Each site on set dates" delivery | New contract questions (disabled, "Coming later") | 13 |
| "Head office" as a delivery place | New contract questions (disabled, "Coming later") | 13 |
| "Differs by something else" for the limit | New contract questions (disabled, "Coming later") | 7 |

## 5c. Questions asked twice, in the wrong place, or meaningless (owner, 17/12/2026)

| Problem | Fix | Piece |
|---|---|---|
| "Order for other people" in Main admin's ticks repeats Who orders | Asked only in Ordering rules; the ticks follow it | 2 |
| Invoice "Send to" repeats the client's main contact | "Send to: Main contact / Someone else" | Cleanup after 2 |
| "Employer always pays for decoration" sits in Embroidery | Moves to Who pays | 4 (done) |
| "Decorated items can't be returned" sits in Embroidery | Moves to Returns | 11 |
| Product things outside Products ("price includes shipping", "which products carry which decoration") | Moves to Products, linked to the contract | 13 |
| "Who approves past the allowance" shown with no allowance | Shown only with an allowance | Cleanup after 2 |
| "Offered first at checkout" with one place ticked | Shown only with two or more | Cleanup after 2 |
| Contract start only in the Go live dialog | Shown read-only in Client and term ("Chosen when you press Go live") | Cleanup after 2 |
| Old "custom fields" block: a second field builder | Removed; its fields move into their field groups | Cleanup after 2 |
| Explanations as text under titles and fields | Every one moves into an (i) tooltip | Cleanup after 2 |
| Choices with no explanation (owner UI request, 17/12/2026) | Every option gets an (i) tooltip: what it means and what happens when it is picked (also in the guided assistant) | Cleanup after 2 |

## 5d. Done means whole screens, not pieces (owner, 17/12/2026: "no stitching")

The pieces in section 5 are the build order only. Nothing is reported as done until **a whole screen** below has every row built, works on Grace Care, and a screenshot of the real app matches the approved mock (artifact "Contract builder – agreed design mock"). No patching old screens to look finished.

| Screen | Everything it must have (all of it, or it is not done) | Pieces |
|---|---|---|
| **New contract** | Three starts (questions, copy, blank); the assistant (1c): one question at a time, replies, Change, "Set up so far", end summary, Create builds the draft from the answers; per-option (i) | 5 |
| **Structure** | One list of field groups like Strapi components; built-in sections with lock icon only; rename, reorder, extend; "+ Create field group" always visible; built-in fields: rename, hide, require, tip (no delete or type change); "+ Add another field" with types, "Pick one / several from…", "What does this field do?" menu, and the "where it is used" line; the three "Add anything" questions (1d); drag field types in; no "belongs to / has many" wording | 3, 7, 9 |
| **Details** | One step per field group, same names and order as Structure; every field a box; per-person rows; (i) tooltips only, no text under titles or fields; (i) on each option; "To do" with its reason; Done only when true; main admin, sites, products and embroidery finished inside their steps; "Same for all / Per branch or site" on sections 3–9; questions hidden when meaningless; "+ Add a field" in each step; no "Coming later" left except the disabled behaviours listed in 1d | 1, 2, 4, 6, 7, 9 |
| **Preview** | Preview as a staff member or branch manager, from the contract's real settings | 8 |
| **Go live** | Start date; the same reasons as Details; button disabled until nothing is left | 1, 8 |
| **People and sites tab** | Full people list and import; import lists unknown columns (Add it / Ignore it); staff lists picked from the contract's lists | 2 |
| **Control** | Structure only with the permission and a one-time code; unlock; delete with restore; "created by" | 10 |

## 6. How each piece is accepted

1. It works on **Grace Care** (the owner's own data), not only on the demo.
2. Its tests pass, including refusals.
3. I show a screenshot of the real screen before saying it is done.
4. Nothing outside this plan is added on the way.
