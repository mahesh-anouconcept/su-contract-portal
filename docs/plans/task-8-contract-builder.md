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
