# Task 18: Staff catalogue screens

**Goal:** SU staff manage Lunar products, variants, images and stock from our own staff panel. Every write is audited. Today Lunar's admin is locked (task 6A); this task reopens it one screen at a time.

**Who uses it:** SU staff with catalogue permissions. Clients never reach these screens.

**Packages:** none new.

## The choice: thin Filament screens (picked)

- **Option A: wrap Lunar's own admin screens** with the `AuditedWrites` pattern. Lunar's screens save through many paths (relation managers, bulk actions, media uploads, its own actions). We would have to find and guard every one.
- **Option B: thin Filament screens in our staff panel,** on Lunar's models. We write only the screens we need, each saving through one audited path.

**We pick B.** It is less work to keep safe, because every write is ours. It needs only:
1. Replace Lunar's `Product`, `ProductVariant` and stock-bearing models with subclasses using `AuditedWrites` (Lunar's model replacement feature), so *any* write is audited, even one made outside our screens.
2. Screens for what staff actually need, opened one by one. Lunar's admin stays locked.

## Screens, reopened in this order

1. **Products** (name, description, status, collections). List, create, edit, archive (soft delete, task 19).
2. **Variants** (SKU, size, colour, options). Create, edit, archive.
3. **Images** (upload, order, delete). Uses Lunar's media (spatie media library). File type and size checked in the Form Request; stored on the private disk; served only through a signed route.
4. **Stock** (set quantity, with a required reason). Written as a stock movement row, not a silent overwrite.
5. **Contract product selection and prices** (a tab on the contract): which products a contract sees, from 6A's `contract_products`. Prices are read and written only through the guarded price service. A staff price change needs a reason and shows before and after.

Each step ships when its tests pass. Money is integer cents, AUD, GST included.

## Permissions (Shield names)

`catalogue.products.view|create|update|archive`, `catalogue.variants.*`, `catalogue.images.*`, `catalogue.stock.update`, `contract.products.update`, `contract.prices.update`. Super admin holds all. Nobody gets a price or stock permission by default.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| A write is not audited | Audited model subclasses; a test edits through each screen and through a raw model save and finds an audit row each time |
| Bulk or query-builder writes skip audit | None used; stock and price changes loop through models. A test fails the build on `update(` on these models in the screens |
| A contract is given another contract's product, or a price | Composite foreign key and a validation rule on attach (rule 2) |
| A price edited around the price service | Screens call only the service; clients never see list price |
| Bad upload (script, huge file) | Type and size rules, private disk, signed URLs |
| Stock goes negative or an allowance reservation breaks | Quantity validated; movements recorded; 12A reservations are read, not touched |

## Tests

- Each screen: create, edit, archive, and the audit row with before and after values.
- **Must be refused, both directions:** staff with the permission succeed; staff without it, every client role, and guests are refused (403 or 404). Each Shield permission is tested on its own.
- **Two-client:** contract A's client cannot see products, prices or images only attached to contract B, by ID, search or media URL. Attaching a product to the wrong contract is refused.
- Upload rules, stock movement with reason, price change needing a reason.
- Lunar's locked admin stays unreachable for every role.

## Depends on

- 6A (Lunar, `contract_products`, price service), 4A (Shield roles), 19 (archive uses soft delete).

## Owner actions

- Supply the real product list and images, or say who loads them, by 28 December.

## Revision 1 (interim plan review, accepted)

- **Link writes are audited explicitly,** as 4A does for role links: product-to-collection, `contract_products` attach and sync, and variant option values. The audit row (before and after sets) is written in the same transaction.
- **Images:** an audited media subclass. Reordering loops through the models (no query-builder bulk write), and deletes are audited. Tests cover each.
