# Contract scenario checklist

- **Status:** draft, for owner review. Written 16/12/2026 on branch `claude/blueprint-builder`.
- **Goal:** by launch (10/01/2027), the Contract builder expresses every normal contract scenario, with no developer.
- **Out of scope:** coupons and new kinds of action. They come after launch (TASKS row AC).
- **Sources:** AGENTS.md, TASKS.md, the plans `task-bp2-contract-canvas.md` (§14.y), `task-b-journey-gaps.md`, `task-b4-engine-gaps.md` and `task-bp1-blueprint-builder.md`, `docs/features/*`, the engine code in `app/`, `database/seeders/DemoSeeder.php`, and the owner decisions in memory (allowances, billing cycle, stock and freight, structure and limits, blueprint model).
- **Not used:** the live Aeralife portal. It is read-only and off limits for this check.

## How to read this

| Mark | Meaning |
|---|---|
| ✅ | The builder has the component, and the engine enforces the rule today. |
| 🟡 | Part of it works. The row says what is missing. |
| ❌ | Not possible today. The row says what is needed, where (builder or engine) and the size. |

- **Sizes (estimate):** S is up to 1 day. M is 2 to 5 days. L is more than 1 week.
- **Launch-critical (LC):** **Yes** means launch needs it. **Ask** means the owner's 2 paper contracts decide. **No** means after launch.
- **Names:** "Component › Field" is the builder name. The engine block and service follow in brackets.

**Important limit for every ✅ row.** The Contract builder holds structure only. It takes no values ("No data entry in the builder", BP2b). The values come from the Fill step (BP3), which is not built. Today the old rules screen answers 404 and the old Contracts screens are hidden. So a ✅ row means "the structure and the engine are ready". Staff can set the value only through a component's starting defaults, the guided set-up's Client step, or the Allowance set-up page. See row X1.

## 0. Builder work that every area needs

| # | Need | Status | What is missing | Where, size | LC |
|---|---|---|---|---|---|
| X1 | Enter each component's values (Fill) | ❌ | BP3: generate the contract tabs from the blueprint, and reuse the existing block forms and screens as their renderers. Without it, staff cannot change approval mode, who pays, delivery, returns or invoice settings in the UI. | Builder, L | Yes |
| X2 | Start a new contract (Guided or Custom) | ❌ | BP2d. "+ New contract" in the Contract builder is disabled. The guided questions are specified in BP2 plan §5. | Builder, M | Yes |
| X3 | "Where used" and component locks (per contract, per staff user) | ❌ | Owner TODO in BP2 plan §14.y. Super admin only, audited, checked on every write. | Builder, M | Yes |
| X4 | Blueprint edits need `Edit:ContractBlueprint` and an MFA code (15 minutes per contract) | ❌ | BP2 plan §14.x. WIP is parked on `claude/blueprint-mfa`. | Builder, S to M | Yes |
| X5 | Components tab (shared library editing) | 🟡 | The library page exists. BP2c (the Components tab) is the next slice. | Builder, M | Yes |

## 1. Client and contract

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| C1 | Client name and main contact | ✅ | Client details › Client name, Main contact, Contact email, Contact phone (`ClientDetailsBlock`). The name shows on the list and on invoices. | | |
| C2 | Start on a set date (also a future date) | ✅ | The start is the first version's start, chosen in the publish dialog. `ContractVersion::liveAt` changes at Sydney midnight. Ordering before the start shows "Ordering opens on DD/MM/YYYY" (`OrderingWindow`). | | |
| C3 | Fixed end date | ✅ | Contract period › Last day of ordering (`ContractDatesBlock.ends_on`). `contracts:advance` sets Ending 30 days before and Ended after. Ended cancels orders that wait for approval or payment (`OrderExits::leave`). | | |
| C4 | No end date (runs until ended) | ✅ | Leave Contract period › Last day of ordering empty, or leave the component off. | | |
| C5 | Extend or renew on the same terms | ✅ | Publish a version with a later end date. Reopening a contract that staff ended needs `End:Contract` and a fresh code (`ContractVersions::guardEndDate`). | | |
| C6 | Renew with new terms from a future date | ✅ | Publish a scheduled version. The publisher chooses when allowance changes apply: "From the next reset" or "Apply now" (`AllowanceMode`). Orders keep their own version. | | |
| C7 | End early | ✅ | Contract hub › End contract now (`End:Contract` and a fresh code). An earlier end date needs the same. | | |
| C8 | Pause ordering | ✅ | Contract hub › Suspend and Resume (`Suspend:Contract`). Outside the builder. | | |
| C9 | Reminder before the contract ends | 🟡 | Status Ending and a client banner start 30 days before the end (`ContractLifecycle::ENDING_DAYS`, fixed). No email goes to staff or the client admin. | Engine, S | No |
| C10 | Help contact in the shop footer | 🟡 | `HelpContactBlock` works, and the footer reads it. It is not a library component, so the builder cannot add or show it. | Builder, S | Yes (with X1) |
| C11 | Contract branding (logo, colours) | ✅ | Contract brand page (Task 7). It sits outside the builder. | | |
| C12 | Contract-specific terms of use, FAQ or static pages | ❌ | Terms are global (`TermsAcceptance::VERSION`). FAQ pages are planned after contracts (owner, 16/12/2026). | Engine and builder, M | Ask |
| C13 | One client with several contracts | ✅ | Each contract stands alone, with its own people, prices and invoices. One invoice across contracts is not possible (see I8). | | |

## 2. Admin account and structure

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| A1 | One main admin per contract | ✅ | Main admin component (`AccessCeilingBlock`). Staff use Invite main admin (`ClientInvitations::inviteMainAdmin`). The database allows one active main admin. The first publish needs one. | | |
| A2 | Limit what client admins can do | ✅ | Main admin › What they can do (the ceiling, `ClientPermissions`). No client role can go above it. | | |
| A3 | The client builds its own roles and levels | ✅ | Client Roles page (main admin only), inside the ceiling (Task 4B). Outside the builder. | | |
| A4 | 1 to 5 account levels, with names | ✅ | Account structure › Levels, plus level names in its settings (`StructureLimitsBlock`). `AccountTree` refuses an account below the last level. | | |
| A5 | Single site (head office only) | ✅ | A head office is made with the contract. Set Account structure › Levels to 1. | | |
| A6 | Head office and branches, set up by staff | ✅ | Accounts page: add, rename, move, deactivate (`AccountTree`, `Create:Account`). | | |
| A7 | Client admins add their own branches | ❌ | Account structure › Clients can add branches is stored, but no client screen or path exists (stage L2). | Engine and client UI, M | Yes (approved L2) |
| A8 | Most branches | ✅ | Account structure › Most branches. Checked under the contract lock. | | |
| A9 | Most users, per contract and per branch | ✅ | Account structure › Most users, Most users per branch. Invite, import, move and reactivate are refused at the limit. | | |
| A10 | A named manager for each branch | ❌ | Stage L2: per-account switches and a manager. Not built. | Engine and builder, M | Yes (approved L2) |
| A11 | Managers see and approve their own branch only | ✅ | See down, never sideways (`ClientAccess::canSee`). Approval needs "Approve their team's orders". | | |
| A12 | Sub-agents who order for and receive for people below them | ✅ | Delivery addresses page › mark as sub-agent. Delivery › Deliver to › sub-agent (`DeliveryDestination::SubAgent`). | | |
| A13 | The client's own word for a branch (Store, Site) | ✅ | Sites settings › label (`BranchesBlock`). | | |
| A14 | The main admin leaves | ✅ | Leavers flow, a super admin alert, then Invite main admin again (B4a). | | |

## 3. People

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| P1 | Staff import the client's list (CSV) | ✅ | Import people: name, email, account, role (`PeopleCsvImport`, 200 rows). Invitations wait until the first publish. User limits apply. | | |
| P2 | Staff or client admins invite one person | ✅ | Invite person (`ClientInvitations`), inside the ceiling. | | |
| P3 | People who never sign in (recipients) | ✅ | Admins add recipients and order for them (`Recipients`, `is_recipient`). | | |
| P4 | Contract lists of department, job title, employment type | 🟡 | Staff details › Department, Job title, Employment type (pick lists, synced to `StaffDetailsBlock`). The block still says "not active yet". | Engine, S | Yes |
| P5 | Each person's department, job title, employment type | ❌ | No screen, CSV column or client form writes `department`, `job_role` or `employment_type` on a person. Only the demo seeder does. So allowance rules by these values never match real people. Needs B4c pick lists, CSV columns, and an edit field on the person (staff and client admin). | Engine and UI, M | Yes |
| P6 | Contract-specific people fields (employee number, garment size, home site) | ❌ | Staff can add own fields to the Staff details component, but nothing stores a value per person. Needs BP3 Fill people data. | Builder and engine, L (part of X1) | Yes |
| P7 | Real employment start date, for anniversary resets | ❌ | `started_on` is set to the day the person accepts the invitation (`Allowances`). Nobody can enter the real start date. | Engine and UI, S | Yes |
| P8 | Move a person to another branch | ✅ | Main admin › Move. The allowance moves with the person. | | |
| P9 | Leaver: sign out, end open orders, remove personal data later | ✅ | Mark as leaver (`Leavers`, `PersonalData`, `leavers:purge`). Warehouse orders stay for staff to decide. | | |
| P10 | Leaver must return uniforms or repay their cost | ❌ | Not tracked. | Engine, M | Ask |
| P11 | Undo a leaver (rehired, mistake) | ✅ | Staff › Undo leaving, before personal data is removed. | | |

## 4. Products and prices

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| PR1 | A catalogue chosen for each contract | ✅ | Contract catalogue page (`contract_products`). The first publish needs a product. Products stay behind the scenes, not a builder component. | | |
| PR2 | Only some sizes or colours for a contract | ✅ | Variant selections per contract (`ContractCatalogue`). | | |
| PR3 | Contract price for each variant | ✅ | Contract price grid (R4b), the contract's customer group. Prices are server-side, GST inclusive, in cents. | | |
| PR4 | Same item, different prices in different contracts | ✅ | Each contract has its own customer group and price. Tested in `ContractCatalogueTest`. | | |
| PR5 | New size or option values | ✅ | Sizes and options page (`Manage:ProductOptionValues`). | | |
| PR6 | Warehouse holds stock; portal hides counts; staff mark a size unavailable | ✅ | Stock decision 15/12/2026. Optional per-variant "portal tracks stock" (`VariantWrites`). | | |
| PR7 | Some items only for some people (by role, site, employment type) | ❌ | The catalogue is the same for everyone in a contract. Needs a "Visible to" rule per product, and a builder answer "Different for each…". | Engine M, builder S | Ask |
| PR8 | Logo always applied, included in the price | 🟡 | Embroidery is a disabled placeholder (not placeable). `DecorationBlock` data exists, but checkout writes no decoration line. Prices must be 0.00 to publish. | Builder S, engine M (B4c) | Ask |
| PR9 | Logo charged per item | ❌ | The publisher refuses a decoration price above 0.00. Needs decoration lines at checkout (B4c). | Engine, M | Ask |
| PR10 | Optional decoration the person chooses | ❌ | Not at checkout. | Engine, M | No |
| PR11 | Name or text personalisation on each garment | ❌ | No per-line text. | Engine and builder, M to L | Ask |
| PR12 | A different logo per branch | ❌ | Decoration is per contract and product only. | Engine, M | No |
| PR13 | Extra lead time for decorated items | ❌ | `lead_time_days` is stored. Nothing reads it. | Engine, S | No |
| PR14 | Packs or kits (a starter kit as one item) | ❌ | No bundles. | Engine, M | Ask |
| PR15 | A price change from a future date | 🟡 | Prices change at once and are not versioned with the contract. Orders keep the price they were placed at. | Engine, S | No |

## 5. Ordering rules

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| O1 | People order for themselves only | ✅ | Who can order › Who places orders = "People order for themselves" (`WhoCanOrderBlock`, `WhoMayOrder`). Bulk orders are refused. | | |
| O2 | Admins order for others only | ✅ | Who places orders = "Admins order for other people". | | |
| O3 | Both, narrowed per role | ✅ | Who places orders = "Both". Client roles decide per person. | | |
| O4 | One order for many people at once | ✅ | Bulk orders (`BulkOrders`), one order per wearer. | | |
| O5 | People can change an order for N hours | 🟡 | `order_edit_hours` is stored in the Who can order settings. Order edits (16B-3) are not built. | Engine, M | Yes |
| O6 | Allowance in items, per product group | ✅ | Allowance › Items per year. Groups and amounts on Allowance set-up (`AllowanceRules`). Ledger reserve, release, return (`Allowances`). | | |
| O7 | Allowance in money | ❌ | Allowance › Money per year is a reserved "Coming later" field. Needs task MA: money ledger, payer split, reserve, release, refund. Money review (Opus). | Engine and builder, L | Yes |
| O8 | Items for some groups and money for others, on one contract | ❌ | Part of MA. | Engine, with O7 | Yes |
| O9 | Same allowance for everyone | ✅ | Allowance › Items per year › "Same for everyone" (a rule with no dimension). | | |
| O10 | Different by employment type, department or job title | 🟡 | Items per year › "Different for each…" › a Staff details field (`vary_by`, rule dimensions). Blocked in real use by P5. | See P5 | Yes |
| O11 | Different by site | ✅ | "Different for each…" › Sites › Site name (dimension `account_id`). | | |
| O12 | Different by two things at once (site and employment type) | 🟡 | Stored as "set in Allowance set-up" (`set_in: allowance_setup`). Most specific rule wins. Blocked by P5 for the staff detail part. | See P5 | Yes |
| O13 | Exceptions for one person | ✅ | Staff › Adjust (`Adjust:Allowance`), with an optional end date. Client admins send requests. | | |
| O14 | A starter allowance, then a periodic one | ✅ | Rule kind: starter or each period (`AllowanceRules::quantityFor`). | | |
| O15 | Reset every 6, 12, 18, 24 or 36 months | ✅ | Allowance settings › period (`AllowanceBlock.period_months`). Daily reset at 03:30 Sydney. | | |
| O16 | Reset on each person's anniversary, or one fixed date | ✅ | Allowance settings › reset basis. Anniversary depends on P7. | | |
| O17 | Unused allowance carries over | ❌ | What is left always expires at reset. | Engine and builder, S | Ask |
| O18 | Part allowance for people who start mid-period | ❌ | No pro-rata. A new person gets the full starter or period amount. | Engine and builder, S to M | Ask |
| O19 | Past the allowance, the person pays by card | ✅ | Who pays = allowance, card extras on (`PayerSplit`). | | |
| O20 | Past the allowance, the order is refused | ✅ | Card extras off. | | |
| O21 | Cover a card item later from new allowance | ✅ | Allowance settings › cover window (`cover_days`). Staff cover with the client's approval. | | |
| O22 | Most of an item per order or per period (no allowance) | ❌ | No quantity limit apart from the allowance (12C follow-up). | Engine and builder, S | Ask |
| O23 | No approval | ✅ | Approval › Who approves = "No approval" (`ApprovalBlock.mode = none`). | | |
| O24 | Southern Uniforms approves every order | ✅ | mode = su (also the default when the block is missing). | | |
| O25 | A client admin approves every order | ✅ | mode = client_admin. Any admin above the buyer in their branch, with the permission. Nobody approves their own order. | | |
| O26 | Client admin, then Southern Uniforms | ✅ | mode = both. | | |
| O27 | Approval only past the allowance | ✅ | mode = over_allocation_only, with the approver Southern Uniforms or client admin. Refused for person-pays contracts. | | |
| O28 | A chain of client approvers (supervisor, then head office) | ❌ | One client step only. | Engine and builder, M | Ask |
| O29 | Approval only above a dollar amount | ❌ | No value threshold. | Engine and builder, M | Ask |
| O30 | Different approval for each site, group or person | ❌ | One mode per contract. Per-person and per-rule overrides were removed (B2 decision). | Engine and builder, M | Ask |
| O31 | Approval requests expire after N days | ✅ | Approval settings › expiry days (1 to 90). | | |
| O32 | Cost centre typed at checkout | ✅ | Cost centre › Code (text, filled by the person ordering). Checked by `CheckoutFields`. "Where it shows" can add invoice and packing slip. | | |
| O33 | Cost centre picked from a fixed list | ✅ | Change Code to a Pick list with typed choices, one choice only. A multi-choice list is not asked at checkout. | | |
| O34 | Cost centre fixed per site, filled in for the person | ❌ | Needs a per-site value (Fill) and the engine to fill it. | Engine and builder, M | Ask |
| O35 | Purchase order number required | ✅ | Add a required Text field to a component, shown on the invoice. | | |
| O36 | Ordering open only in set months | ❌ | Only the contract's start, end and pause control ordering. | Engine and builder, S | No |

## 6. Payment

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| PY1 | The employer pays everything, on invoice | ✅ | Who pays = "The company pays for everything". The allowance is used first, then the company pays the rest. No card. | | |
| PY2 | The person pays everything, by card | ✅ | Who pays = "The person pays for everything". Stripe. The allowance is not used. | | |
| PY3 | The employer pays up to the allowance; the person pays the rest | ✅ | Who pays = allowance, card extras on. Lines split to the cent (`PayerSplit`). | | |
| PY4 | The employer pays up to the allowance, and nothing more | ✅ | Card extras off. | | |
| PY5 | Items outside the allowance groups are paid differently (boots always by the person) | ✅ | An item in no allowance group goes to the card (allowance model) or to the employer (employer model). | | |
| PY6 | A different payer for each group (company pays for full time; casuals pay by card) | 🟡 | Who pays is one choice per contract. A work-around: an allowance of 0 for casuals, with card extras on. "The company pays everything for managers only" is not possible. | Engine M, builder S | Ask |
| PY7 | The employer always pays decoration | 🟡 | `employer_always_pays` is stored. Decoration is not charged yet (PR9). | With PR9 | Ask |
| PY8 | The employer pays by company card, not invoice | ❌ | Employer lines always go to the invoice. | Engine, M | Ask |
| PY9 | Payroll deduction | ❌ | Not in the portal. | Outside the portal | Ask |
| PY10 | Refund on cancel, reject, expiry or return | ✅ | Refund requests in the same transaction (`OrderExits`, `ReturnCompletion`, `RefundRequests`). | | |

## 7. Delivery

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| D1 | To the person's branch or site | ✅ | Delivery › Deliver to = branch (`DeliveryRules`: nearest account up the tree with an address). | | |
| D2 | To the person's home | ✅ | Deliver to = person's own address. Addresses, banner and G-NAF suggestions (12D). | | |
| D3 | Both, with a default | ✅ | Delivery settings › destinations and default destination. | | |
| D4 | To a sub-agent | ✅ | Deliver to = sub-agent (A12). | | |
| D5 | An admin orders for someone with no address | ✅ | The "needs address" path saves the address with the same checks. | | |
| D6 | A one-off address (event, temporary site) | 🟡 | Only through the person's address book. No one-off address on one order. | Engine, S | No |
| D7 | Different delivery for each site or group | ❌ | One delivery rule per contract. | Engine and builder, S to M | Ask |
| D8 | Free freight | ✅ | Delivery › Freight = "Free freight" (`FreightBlock.mode = free`). | | |
| D9 | Freight included in the item price | ✅ | Freight = "Included in the item price". | | |
| D10 | Flat freight per order, paid by the employer or the person | ❌ | The publisher refuses charged freight. Checkout writes product lines only. Needs B4c. Owner 15/12/2026: not needed for launch, but keep room. | Engine M, builder S | Ask |
| D11 | Free freight over an order value | ❌ | Stored (`free_over_cents`). Comes with D10. | Engine, S | Ask |
| D12 | Freight per address or by weight band | ❌ | After launch (B4 decision). | Engine, M | No |
| D13 | Pick up from the Southern Uniforms warehouse | ❌ | Not a delivery choice. | Engine and builder, S | Ask |
| D14 | Delivery instructions for a branch | ✅ | Delivery addresses page › Edit address (recipient, phone, instructions). | | |
| D15 | Ship from the warehouse; part shipments | ✅ | ShipStation dispatch, partly shipped and delivered states (16A). | | |

## 8. Returns

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| R1 | Returns accepted for N days after delivery | ✅ | Returns › Days to return (`ReturnsBlock.return_days`, `ReturnRules::window`). Counted on the Sydney calendar. The order's own version applies. | | |
| R2 | No change-of-mind returns | ✅ | Days to return = 0. Faulty items can still come back. | | |
| R3 | The contract's own list of reasons | ✅ | Returns › Reasons (synced list, up to 20). | | |
| R4 | Faulty items after the window | ✅ | Staff request with a note, no time cap. | | |
| R5 | Decorated items cannot come back for a change of mind | 🟡 | Returns read the decoration rule. The Embroidery component cannot be placed (PR8), so the builder cannot set it. | Builder, S (with PR8) | Ask |
| R6 | Allowance back, card refunded, employer credited | ✅ | Finish return (`ReturnCompletion`, `CoveredUnits`, adjustment notes). | | |
| R7 | Client admins ask for returns for their team | ✅ | Permission `orders.request-returns`, inside the ceiling. | | |
| R8 | Exchange for another size | ❌ | 16B-2 is not built. An exchange is not a return. | Engine and UI, M | Yes |
| R9 | Late return exception (LR) | ❌ | Staff accept one line past its window. Needs `Override:ReturnWindow`, a fresh MFA code and a written reason. Audited. The window never changes. | Engine and UI, S to M | Yes |
| R10 | Who pays return postage | 🟡 | Agreed outside the portal. The slip says Southern Uniforms will advise. | Engine, S | Ask |
| R11 | The client approves a return before Southern Uniforms | ❌ | Only staff approve returns. | Engine, S | Ask |
| R12 | Restocking fee | ❌ | Not supported. | Engine, S to M | No |

## 9. Invoicing

| # | Variation | Status | How it works today, or what is missing | Where, size | LC |
|---|---|---|---|---|---|
| I1 | Bill every 14 days after delivery | ✅ | Invoices › How often = "Every 14 days" (`InvoiceScheduleBlock.billing_cycle_days`). `invoices:bill` runs daily at 04:00 Sydney. | | |
| I2 | Bill every 30 days after delivery | ✅ | How often = "Every 30 days". | | |
| I3 | Other cycles (weekly, calendar month end, each order) | ❌ | Only 14 and 30 (owner decision, 11/12/2026, "for now"). | Engine and builder, S | Ask |
| I4 | One recipient | ✅ | Invoices › Send to (`recipient_name`, `recipient_email`). The invoice email cannot be switched off. | | |
| I5 | Several recipients (accounts team and a copy to a manager) | ❌ | One email only. | Engine and builder, S | Ask |
| I6 | Payment terms | ✅ | Invoice settings › payment terms (0 to 120 days). | | |
| I7 | Purchase order or cost centre on the invoice | ✅ | A checkout field with "Where it shows" = invoice (O32, O35). | | |
| I8 | A separate invoice for each branch or cost centre | ❌ | One draft per contract per billing day. | Engine, M | Ask |
| I9 | Card-paid lines never billed to the employer | ✅ | Billing skips them, except units the allowance covered. | | |
| I10 | The client sees its invoices in the portal | ✅ | Permission `invoices.view`, inside the ceiling. | | |
| I11 | Credits for returns after invoicing | ✅ | Numbered adjustment notes. | | |
| I12 | Bill a different legal entity (parent company, own ABN) | 🟡 | The invoice uses the client name. There is no separate billing entity or ABN field. | Engine and builder, S | Ask |
| I13 | Xero | ❌ | Version 2. | Engine, M | No |

## 10. Totals

| Area | ✅ | 🟡 | ❌ |
|---|---|---|---|
| 0. Builder work | 0 | 1 | 4 |
| 1. Client and contract | 10 | 2 | 1 |
| 2. Admin account and structure | 12 | 0 | 2 |
| 3. People | 6 | 1 | 4 |
| 4. Products and prices | 6 | 2 | 7 |
| 5. Ordering rules | 23 | 3 | 10 |
| 6. Payment | 6 | 2 | 2 |
| 7. Delivery | 9 | 1 | 5 |
| 8. Returns | 6 | 2 | 4 |
| 9. Invoicing | 8 | 1 | 4 |
| **Total (144 rows)** | **86** | **15** | **43** |

## 11. Launch-critical gaps (LC = Yes)

| # | Gap | Where | Size |
|---|---|---|---|
| X1 | Fill (BP3): enter every component's values | Builder | L |
| O7, O8 | Money allowances (MA) | Engine and builder | L |
| P6 | Contract-specific people fields with values per person | Builder and engine (with X1) | L |
| X2 | New contract: Guided or Custom (BP2d) | Builder | M |
| X3 | "Where used" and component locks | Builder | M |
| X5 | Components tab (BP2c) | Builder | M |
| P5 (and O10, O12) | Set each person's department, job title, employment type (B4c pick lists, CSV columns, person edit) | Engine and UI | M |
| A7, A10 | Client admins add branches; branch managers (stage L2) | Engine, builder and client UI | M |
| O5 | Order edits (16B-3) | Engine and UI | M |
| R8 | Exchanges (16B-2) | Engine and UI | M |
| X4 | Blueprint permission and MFA (§14.x) | Builder | S to M |
| R9 | Late return exception (LR) | Engine and UI | S to M |
| P4 | Staff details lists made active | Engine | S |
| P7 | Real employment start date for anniversary resets | Engine and UI | S |
| C10 | Help contact as a library component | Builder | S |

**Recommendation.** P5 and P7 are the most hidden gaps. The builder and the allowance rules look complete, but no real person can carry an employment type or a real start date. Build them with B4c, before the paper-contract test.

## 12. Questions for the owner

Bring the 2 paper contracts. For each contract, please confirm these points.

1. **Allowance:** items, money, or both? Does unused allowance carry over (O17)? Do new starters get a part allowance (O18)?
2. **People fields:** which details does the contract use (employment type, department, job title, employee number, site)? Where does the start date for resets come from (P5, P6, P7)?
3. **Who pays:** is it one rule for everyone, or different by group (PY6)? Does the employer ever pay by card (PY8)? Is payroll deduction used (PY9)?
4. **Approval:** is there a chain of client approvers, a dollar limit, or different approval per site (O28 to O30)?
5. **Products:** do some items show only to some people (PR7)? Are there packs or kits (PR14)? Name personalisation (PR11)? Most of an item per order (O22)?
6. **Embroidery:** always applied and included in the price, or charged per item (PR8, PR9)? Does the employer always pay for it (PY7)?
7. **Freight:** free, included, or charged per order (D10, D11)? Does anyone pick up from the warehouse (D13)? Is delivery different per site or group (D7)?
8. **Returns:** what window and reasons? Are exchanges for size in the contract (R8)? Who pays return postage (R10)? Must the client approve returns (R11)?
9. **Invoices:** 14 or 30 days, or another cycle (I3)? How many recipients (I5)? One invoice, or one per branch or cost centre (I8)? Which legal entity and ABN is billed (I12)?
10. **Cost centres:** typed, picked from a list, or fixed per site (O32 to O34)?
11. **Leavers:** must leavers return uniforms or repay them (P10)?
12. **Terms and pages:** does the client need its own terms or FAQ pages at launch (C12)?
13. **End of contract:** does the contract need a reminder before it ends (C9)? Does it renew on its own?

**Rule for the paper contracts.** Real contract content is never committed. Tests and seeders use only a summarised, redacted scenario.
