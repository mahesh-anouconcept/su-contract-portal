# Task 11A: Orders desk, people directory and search (staff panel)

**Goal:** a Southern Uniforms admin can find any order, person or account across every contract in seconds and act on it, with full control. Every action is audited, and each staff member reaches only what their role allows.

**Packages:**
- Lunar 1.5's own staff screens for orders and customers are **not** reopened. They aren't contract-aware and write without our audit rules (they stay locked, as in 4A). We build contract-aware screens with Filament 4 tables, filters and infolists, which cost little.
- `stechstudio/filament-impersonate` (approved) gives read-only "view as this person".
- Filament 4's built-in CSV export.

## Staff are cross-contract, with an explicit context switch per record

- Staff screens list records **from every contract** through one sanctioned reader. It is a query on each scoped model, with `ContractScope` replaced by "contracts this staff member may see". It's allow-listed in the architecture test, the same way as `ClientMembership`.
- **Which contracts a staff member may see:** all of them by default. Super admins can limit a staff member to named contracts (`staff_contract_access`, audited). This is the approved design's "SU admins by assigned contracts".
- **Every write** (status change, cancel, refund, cover, address edit) opens that record's contract context first (`ContractContext::run`), then calls the same services the client side uses (12A, 12B, 14, 16). No staff-only write path skips the rules.

## Orders desk (`/admin/orders`)

- **Columns:** order number, contract, branch, person (buyer and wearer), state, payer split (employer $ / card $), placed, approval, shipping.
- **Filters:** contract, branch, person, payer type, state, date range, "needs attention" (stuck payment, failed refund, approval expiring, back order).
- **Order page:**
  - lines with payer, allowance effect, line status and tracking;
  - delivery address copy and checkout fields;
  - approval trail;
  - payments and refunds, with Stripe IDs;
  - contract version;
  - full activity (audit) timeline.
- **Actions,** each gated by a staff permission and audited:
  - approve or reject at the SU step (12B, `Approve:Order`);
  - cancel or edit lines (16);
  - refund a line (14, reason required, capped);
  - cover a paid item (12A, `Adjust:Allowance`);
  - add an internal note;
  - resend the confirmation email;
  - export CSV.

## People directory (`/admin/people`)

- **Every client person across contracts:** name, email, contract, branch, role, status, last sign-in, has-address, allowance summary.
- **Person page:** membership, address (12D), allowance ledger with Adjust (12A), orders, sign-in history.
- **Actions, by staff permission:**
  - invite a contract's main admin (4B);
  - deactivate or reactivate;
  - reset the authenticator app (fresh code, audited);
  - move branch;
  - edit address;
  - allow or stop client restore (super admin, fresh code);
  - **view as this person** (read-only impersonation, audited, with a banner and every write refused).

## Global search

- One box in the staff panel header, using Filament 4's global search. It finds orders by number, people by name or email, and accounts by name, within the staff member's visible contracts.
- **Speed:** indexed columns, at most 20 results per type (AGENTS.md speed rules).

## New staff permissions (Shield, in StaffPermissions)

| Area | Permissions |
| --- | --- |
| Orders | `ViewAny:Order`, `Update:Order`, `Approve:Order`, `Refund:Order` |
| People | `ViewAny:Membership`, `Update:Membership`, `Create:Membership` (moves here from action-only) |
| Allowances | `Adjust:Allowance` |
| Read-only view as a person | `Impersonate:Membership` |

## Tests

- Each action, for each permission, both ways.
- A staff member limited to contract A can't see or act on contract B, by list, ID, search or export.
- Writes run inside the record's contract and through the shared services.
- Impersonation is read-only (every write refused) and audited.
- Search speed within the query budget.

## Revision 1 (interim plan review, accepted)

1. **Record pages set the record's contract:**
   - Each staff record page resolves the record through the staff reader and checks the staff member's contract access.
   - It sets `ContractContext` from the record's stored `contract_id` **on mount and on every Livewire request** (a page middleware).
   - Lazy loads and action forms then run inside the contract, with no ad-hoc scope removal.
   - Tested on mount, on Livewire actions and on relation loads.
2. **"View as this person" is cut for launch,** and `stechstudio/filament-impersonate` is not installed. Switching the session can't be made safely read-only: Livewire reads are POSTs, payments and emails aren't model writes, and audits would name the client.
   - **Instead:** a staff-side **Preview** panel on the person page. It calls the same rules services (catalogue, prices, allowance, addresses, approval route) for that person, with no session switch, and shows what they would see.
