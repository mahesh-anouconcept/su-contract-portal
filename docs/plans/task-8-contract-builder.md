# Task 8: Contract builder (in the app, Filament)

**Goal:** a Southern Uniforms admin who understands the real contract can set it up alone, in plain language, by assembling parts and blocks. This follows the owner's chosen model: **Contract → Parts → Blocks → Fields**, with no wires or ports. It is built as real Filament screens and shown to the owner on the working app.

## Screens (staff panel, `/admin/contracts`)
- **The contracts list:** name, client, status badge (Draft / Live / Ending / Ended), end date and a "needs attention" count. Search and status filter. Empty state: "No contracts yet. Create the first one".
- **The contract page** (`/admin/contracts/{contract}`) has one tab per part, in this order:
  1. **Basic info**
  2. **People and accounts**
  3. **What clients can do** (the access ceiling)
  4. **Products and prices**
  5. **Ordering**
  6. **Payments**
  7. **Delivery**
  8. **Returns**
  9. **Invoices**

  Each tab shows the blocks in that part, using **Filament's Builder component**:
  - premade blocks are picked from a list with a short plain-language description of each;
  - blocks are reordered by drag and drop;
  - blocks collapse and expand;
  - each block's settings are a small form with helper text.

  Required parts show a "Required" badge, and an empty one shows a warning with a one-line reason ("A contract can't go live without a returns rule").
- **A custom fields block, available in every part:** "Add your own fields". Each field has:
  - a label;
  - a type (text, number, date, list of choices, yes/no);
  - who fills it in (Southern Uniforms, client admin, or the person ordering);
  - where it shows (order form, invoice, packing slip);
  - required or not.

  For example, a "Cost centre" field on Invoices for one contract.
- **"Check and publish":** a modal that lists what is missing, in plain words, each linking to its tab. Publishing (Draft → Live) is refused until every required part has a block. The confirmation says who will be able to sign in.
- **UI standard throughout:**
  - Southern Uniforms brand, notifications that slide in at the right, confirmation before removing a block;
  - helper text that says *why* each setting is asked (the boss found the old wizard unclear);
  - works on a laptop screen;
  - the tab order matches how the real contract is read.

## Premade blocks for the first demo (block registry in code)
| Part | Blocks |
| --- | --- |
| Basic info | Client details · Contract dates (end date optional; with no end date the contract continues) |
| People and accounts | Staff details to collect (department, job title, employment type: each a per-contract list) · Branches (from the account tree) |
| What clients can do | Access ceiling (which client permissions this contract allows) |
| Products and prices | Product selection and prices (uses task 6A's `contract_products` and price service) |
| Ordering | Who can order (people for themselves / admins for others / both) · Yearly allowance per person · Approval over allowance |
| Payments | Who pays (company pays the allowance; the person pays the rest by card; one contract-level card choice, per the boss) |
| Delivery | Deliver to the person's branch, or to the sub-agent's own address. **Never a home address:** no block can be set up that way |
| Returns | Returns window and reasons |
| Invoices | Invoice schedule and recipient |

Each block type is a small PHP class with:
- a key, label, description and part;
- its Filament form schema;
- validation rules (server side);
- `isComplete()`.

Adding a new premade block means adding one class: reuse without changing the engine.

## Data
- **`contract_parts`:**
  - `contract_id` (NOT NULL, foreign key), `part` (enum), `blocks` (jsonb: an ordered list of `{type, key, data}`), unique `(contract_id, part)`.
  - Uses `BelongsToContract` and `AuditedWrites`: every save audits the before and after block list, so a single change can be restored later.
- **Validation:**
  - Block data is validated server-side by each block class on every save. Filament's forms are not trusted alone.
  - Unknown block types are refused.
  - The custom fields block is limited to 30 fields per part, and its labels and choices are escaped on display.
- **Who can edit:**
  - A policy permission `Update:Contract` (task 4A, Shield).
  - Publishing needs `Publish:Contract`.
  - Client roles never reach the builder.
- **Products and prices are locked once live:** only Southern Uniforms admins can change them, and a reason is required (boss feedback). The audit row records the reason.

## Tests
- Every part tab renders for a user with permission, and anyone else is refused (403).
- Contract A's parts can't be read, saved or attached from contract B: two-contract tests, by ID and by Livewire update.
- Blocks are reordered and saved, and the audit holds the before and after.
- An unknown block type, invalid block data or more than 30 custom fields is refused server-side.
- Publish is refused while a required part is empty and succeeds once all are complete. A "never home address" delivery can't be configured.
- Changing a live contract's products without a reason is refused.
- Query budget: the contract page runs a fixed number of queries whatever the number of blocks.
- A UI check in the browser: each tab at laptop and narrow width.

## Not now
- The engine that *acts* on the blocks: the shop applying allowances, payments and approvals. Each block's behaviour arrives with its feature task. This task stores, validates and shows the setup.
- Wiring blocks to each other (rejected by the owner).
- Client-built blocks.

## Revision 1 (interim plan review: 5 blocking and 3 non-blocking points, all accepted)

1. **Contract context on staff pages.**
   - The contract page authorises `Update:Contract` on the bound contract and sets `ContractContext` in `mount()` and in `boot()`, so it is set on every Livewire request. The contract ID is a `#[Locked]` property.
   - Parts are loaded only by (the contract in context, the part enum), never by an ID from the browser. The context is cleared at the end of the request.
   - Tests: a tampered snapshot or contract ID is refused; a payload naming contract B's part while working in A is refused; a missing context fails closed.
2. **Each block's storage is stated, and nothing is stored twice.**
   - Settings-only blocks live in `contract_parts.blocks` (jsonb).
   - Blocks that edit existing data write those tables through their audited models: Contract dates → `contracts.ends_on`; Branches → `Account` rows (same-contract parents); Products → `contract_products` and prices (task 6A).
   - Migration: `contracts.client_name`, an index on `status`, and a `pg_trgm` index on the name for search.
   - Engine reads go through one `ContractSettings` reader, cached per `contract_id` and cleared on save, with a test.
   - Money in block data is integer cents.
   - Restore works per part snapshot. A restored snapshot is re-validated against the current block classes and needs step-up.
3. **Strict block validation and stable keys.**
   - Each block class has `rules()` and a step that keeps only its declared keys. Enums come from the registry, and money is integer cents.
   - Limits:
     - at most 20 blocks per part;
     - singleton blocks (Who pays, Contract dates, Delivery, Access ceiling) allow one each (`maxItems(1)`, enforced on the server too);
     - the access ceiling accepts only task 4's client permission registry, which has no catalogue permissions.
   - The server gives every block and every custom field an unchanging ULID `key`, kept across saves. A browser key that doesn't already exist is refused.
   - Validation runs in `ContractPart`'s save path, so every path is covered.
   - Tests: extra keys stripped, a duplicate singleton refused, a forged key refused.
4. **Required parts stay complete while live.**
   - On a Live or Ending contract, any save or restore that leaves a required part incomplete is refused, with a plain reason.
   - Publishing (Draft → Live) is a guarded transition: the row is locked and the change audited, and it needs `Publish:Contract`, which is tested separately from `Update:Contract`.
5. **Product lock with a reason, enforced in the model layer.**
   - A migration adds a nullable `reason` text column to `audits`, included in the hash chain.
   - The action sets a scoped `ChangeReason`, and `transformAudit` writes it.
   - The model guard on `contract_products`, `contract_product_variants` and prices refuses writes for a Live or Ending contract when no reason is given, whatever path the write takes.
   - Tests in both directions, including a write that doesn't come through the builder.
   - "Set" is read as the contract being live. The owner will be told.
6. **Custom labels:** plain strings only, never `HtmlString` or Markdown, and never `allowHtml()`. Labels are limited to 60 characters and 50 choices, with control characters stripped. Tests check a `<script>` label is escaped in the block header and in the publish modal.
7. **UI:**
   - Filament's block picker can't show descriptions, so each block's form starts with a one-line plain description. The picker is `searchable()` with `blockPickerColumns(2)`.
   - Deleting a block asks for confirmation.
   - Each tab shows a "Required" badge as text.
   - `persistTabInQueryString()`, so links such as `?tab=delivery` work.
   - Every part has an empty state with a next step.
   - The publish confirmation lists who will be able to sign in.
8. **Smaller items:**
   - "Needs attention" is dropped for now (YAGNI).
   - Tests: a query budget for the contracts list, pagination and search, cache clearing, and an audit before and after a reorder.
   - The Returns and Invoices block shapes are minimal and marked provisional until the tasks that use them.
   - "Filled in by the client admin" is stored only, until a client screen exists.

## Build notes from the plan review (round 2, approved)
- The `ContractSettings` cache is cleared only after commit (`DB::afterCommit`). Tested with a save that rolls back.
- A tab save that writes the jsonb and other tables (`contracts`, `accounts`, `contract_products`) runs in one transaction. Tested with a forced failure in one table.

## Revision 2: owner additions (10 December 2026)

**1. Embroidery and decoration block** (a new **Decoration** part, or inside the Products part, whichever reads more simply):
- Lists the contract's logos and decorations: name, position (left chest, back, sleeve), method (embroidery or print), and an artwork reference. The artwork is an uploaded file, stored through task 18's audited media.
- **Per product:** which decorations apply, whether each is mandatory or optional, and the price per item in **integer cents** (0 if included).
- **Lead time:** extra time added to decorated items, in business days on the Sydney calendar.
- **Returns:** decorated items can't be returned for a change of mind. This is on by default, and staff can override it per contract. Faulty items are always returnable.
- **Who pays for decoration:** follows the "Who pays" block, unless the decoration block says "employer always pays decoration".

**2. Freight block** (Delivery part), decided at setup:
- **Mode:** free, employer pays, employee pays, or **included in the item price**. In that last mode the SKU price already carries the shipping, so no freight line is added.
- **Charge:** flat per order, flat per delivery address, or by weight band, all in integer cents. A free-freight threshold is optional.
- **Per-product override:** a product can be marked "price includes shipping", which removes its share of the freight.
- **Delivery destinations:** keep 12C's choices: branch, sub-agent, or the person's own address from 12D. This replaces the old "never a home address" rule: the owner later decided that person addresses are allowed when this block lists them.

**3. Clean, linked accounts for everything.** This rule covers 12B, 13A, 14, 15 and 16.
- **Every charge is its own typed order line:** `product`, `decoration`, `freight` or `adjustment`. Each line carries its payer (employer or employee), integer cents excluding GST, GST cents, and the contract version.
- **Every line links forward** to exactly one employer invoice line or one card receipt line. **Every refund, cover or credit links back** to the line it reverses. No money moves without a link.
- **Totals reconcile:**
  - an order's total equals the sum of its lines;
  - employer invoices plus card payments equal the paid order totals;
  - refunds and credits equal what they reverse.

  A **nightly reconciliation report** (task 15) lists every order, invoice or payment that doesn't balance to the cent, and alerts staff.
- **Accounting codes:** optional per line type, for example a sales account for products and a freight income account. They are set on Business details (task 15) and carried in exports, so the accounts team can post cleanly now and Xero can map them in version 2.

**Tests:**
- each block's validation;
- freight in every mode, including "included in item price";
- decoration price and lead time;
- the no-return rule;
- every money line is linked, and reconciles to the cent.
