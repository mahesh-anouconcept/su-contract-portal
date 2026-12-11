# Task 8 build notes: the contract builder

Built on `claude/builder-build`, stacked on `claude/addresses-build` (12C versions, 12D addresses). The plan is `docs/plans/task-8-contract-builder.md` on `claude/contract-builder`, with Revisions 1 and 2 and the round-2 build notes.

## What was built

- **Screens (staff panel):** the contracts list (`/admin/contracts`) and the builder (`/admin/contracts/{contract}`), nine tabs in reading order, each a Filament Builder. "Check and publish" is the header action.
- **Data:** `contract_parts` (one row per contract and part, blocks as jsonb, unique `(contract_id, part)`, a database check on the part name and at most 20 blocks); `contracts.client_name`; indexes on `contracts.status` and `lower(contracts.name)`.
- **Block registry:** `App\ContractEngine\Blocks\BlockRegistry` and one class per block (`Blocks\*Block`). Each class has a type, label, plain description, part, Filament form, server-side `rules()` and `isComplete()`. Only keys named in `rules()` survive; integers and booleans are cast; strings lose control characters.
- **Writes:** `ContractParts::save()` is the only writer. It re-checks the permission (active staff with MFA, `Update:Contract`), locks the contract row, saves the part and, for Basic info, the contract columns it feeds, in one transaction. The block registry runs inside `ContractPart`'s `saving` event, so every path that saves the model is covered.
- **Reader:** `ContractSettings` (cached per contract, cleared after commit).
- **Publish:** `ContractPublisher::missing()` and `publish()`. `publish()` calls `ContractVersions::publish`, moves Draft to Live under the locked row (audited), and leaves the access ceiling inside the version's snapshot (see deviation 6). 12C's temporary publish form is removed; the Contract versions page links to the builder.
- **Permissions:** `ViewAny:Contract`, `Create:Contract`, `Update:Contract` (new) and `Publish:Contract` (12C). Run `php artisan staff:seed-roles` after deploying so `super_admin` holds them.

## Blocks

| Part | Blocks (type) |
| --- | --- |
| Basic info | Client details (`client_details`, required), Contract dates (`contract_dates`) |
| People and accounts | Staff details to collect (`staff_details`), Branches (`branches`) |
| What clients can do | Access ceiling (`access_ceiling`, required) |
| Products and prices | Product selection and prices (`products`, required), Embroidery and decoration (`decoration`) |
| Ordering | Who can order (`who_can_order`, required), Yearly allowance (`allowance`), Approval (`approval`) |
| Payments | Who pays (`who_pays`, required) |
| Delivery | Delivery (`delivery`, required), Freight (`freight`) |
| Returns | Returns window and reasons (`returns`, required) |
| Invoices | Invoice schedule and recipient (`invoice_schedule`, required) |
| Every part | Add your own fields (`custom_fields`) |

Every block except Add your own fields is one-only per part. Custom fields may repeat (at most 30 fields in a part, 20 blocks in a part).

## Deviations and decisions

1. **The product lock with a reason (Revision 1, item 5) is not built.** It needs a new `audits.reason` column in the hash chain and a guard on 6A's `contract_products`, `contract_product_variants` and prices. That touches the audit chain and the catalogue models, which belong to other tasks. **Owner to confirm** whether it goes into 6A's catalogue screens or a small follow-up task. Until then the Products block only holds the price display setting and shows how many products the contract has.
2. **Decoration sits inside Products and prices** (the plan allowed either), so the nine parts of 12C's snapshot are unchanged. The **artwork is a text reference** until task 18's audited media exists.
3. **Freight sits in the Delivery part** beside the Delivery block. The Delivery block gained a **default destination** field, because the first destination is the default and a tick list has no order. The block stores `destinations` with the default first, exactly as 12C reads it.
4. **Every part is required**, and each has at least one required block (listed above). "Complete" means: at least one block, every required block present, every block's `isComplete()` true. The plan did not say which blocks are required; these are the simplest rule.
5. **Time windows come from blocks.** `order_edit_hours` (Who can order), `return_days` (Returns), `approval_expiry_days` (Approval, `expiry_days`) and `cover_days` (Allowance). A missing block takes 12C's default. There is no windows form any more.
6. **Where blocks write other tables:** Client details writes `contracts.client_name` and Contract dates writes `contracts.ends_on` (empty means the contract continues), both on the tab save, in the same transaction. The Access ceiling is **not** written to the contract row at all. It lives in the version's snapshot, and `ClientAccess::ceiling()` reads it from `ContractVersions::live()` (memoised per request and contract). A new ceiling therefore applies when its version **starts**, not when it is published: a version with a future start date leaves the old ceiling in force until then. With no version in force the ceiling is empty (deny by default). The `contracts.client_ceiling` column is dropped by a new migration. Branches and Products are settings only: accounts and products stay in their own tables and are shown as counts.
7. **Unknown settings are stripped; unknown stable keys are refused.** The plan said both "unknown key refused" (task brief) and "extra keys stripped" (Revision 1). Extra data keys are dropped; a block or field `key` the part doesn't hold is refused.
8. **No `pg_trgm` index.** A `lower(name)` index and a status index are enough for a staff list of contracts; `pg_trgm` needs an extension the cPanel host may not allow.
9. **`ContractSettings` is the working copy,** as the builder shows it, including edits nobody has published. It is for the builder and staff screens only. Anything that decides money or access for clients reads a published version: `ContractVersions::live()->snapshot` for new carts and orders, `ContractVersions::forOrder()->snapshot` for an order already placed. Never `ContractSettings`.
10. **A save validates the whole form.** Filament validates every tab's fields before a tab saves, so an unfinished new block on another tab blocks the save (an error says so). The server validates the saved tab on its own.
11. **Restore.** Saving a part snapshot back (a restore) goes through the model, so it is re-validated by the current block classes and refused if a live contract would lose a required block. The restore action and its step-up code belong to the restore task.
12. **The browser check** (each tab at laptop and narrow width) was not done in this build: the worktree has no served site. Do it on the owner's Mac before merging.
13. A sample test in `tests/Pest.php` creates products with `builderProduct()`; `ContractProductOptions` is scoped per request, so a test that adds products after the first lookup forgets it first.

## Engines must read

How to read: for a placed order use `ContractVersions::forOrder($orderId)->snapshot['parts'][<part>]` (blocks `{type, key, data}`) and `snapshot['windows']`. For anything not tied to an order yet (a cart, a price shown to a client, checkout) use `ContractVersions::live()->snapshot` the same way. **Never read `ContractSettings` for money or access:** it is the unpublished working copy and may hold edits that are not live. All money is integer cents (excluding GST).

Every row below reads the **published version's snapshot**, never the working copy (13A freight, decoration and price display included).

| Engine | Block (type) | Keys it must read |
| --- | --- | --- |
| 12A allowances | `allowance` | The one source for periods and the cover window (B4a). `period_months` (6, 12, 18, 24, 36), `reset_basis` (`anniversary`, `fixed_date`) and `fixed_reset_date` (Y-m-d) are read from the **live** version by `AllowanceTerms`. `cover_days` (also `windows.cover_days`) is read from the **order's pinned** version by `Allowances::cover`. A damaged value is refused. `retroactive_policy` and the old per-contract settings table were removed: a cover always needs the client's recorded approval. Groups, quantities and rules stay in 12A's tables. |
| 12A | `staff_details` | `departments`, `job_titles`, `employment_types`: the per-contract lists rules match on. **Not active yet:** people don't pick from these lists (pick lists come in B4c); allowance rules still match on the values a person holds. The builder says so. |
| 12B payer and approvals | `who_pays` | `payer_model` and `card_extras_allowed`, read by `OrderRules::whoPays`. `allowance`: the company pays the allowance, the rest goes on a card only if `card_extras_allowed` (otherwise the order is refused). `employer`: the company pays everything, no card. `person`: the person pays everything by card, the allowance is not used (a request or staff cover that names a card item is refused, judged by the order's pinned version), and `card_extras_allowed` is ignored (the builder hides it and stores `true`). `employer` still takes the allowance first for the products it covers; the builder explains this. An unknown model is refused. No block: nothing beyond an allowance can be bought. |
| 12B | `approval` | **Required to publish.** `mode` (`none`, `su`, `client_admin`, `both`, `over_allocation_only`; the builder form defaults to `over_allocation_only`), `over_allocation_approver` (`su` or `client_admin`, only for `over_allocation_only`), `expiry_days` (also `windows.approval_expiry_days`). Read by `OrderRules::approvalMode` and `OrderApprovals`. There is no manager approver. A version with no block (it cannot be published any more) means Southern Uniforms approves every order. An unknown value is refused. Per-person and per-rule overrides have no form and are not read (see `docs/plans/review-follow-ups.md`). |
| 12B | `who_can_order` | `who_orders` (`people`, `others`, `both`), read by `OrderRules::whoOrders` and enforced by `WhoMayOrder` at cart add, checkout, submission, bulk orders and recipients (block first, then the ceiling and role). It is the only source: `accounts.who_orders` was dropped (B4a). A missing or unknown value is refused. `order_edit_hours` (also `windows.order_edit_hours`) |
| 12B | `decoration` | `employer_always_pays`: **not active yet** (B4c) |
| 13A checkout | `delivery` (12C reads it) | `destinations` in order, `default_destination` |
| 13A | `freight` | **Not active yet (B4c):** checkout writes no freight line, so the publisher refuses `mode` `employer` or `employee`; `free` and `included` publish. Keys: `mode` (`free`, `employer`, `employee`, `included`: no freight line at all), `charge_basis` (`flat_per_order`, `flat_per_address`, `weight_band`), `flat_cents`, `weight_bands` (`up_to_grams`, `price_cents`, sorted by weight; a parcel pays the first band it fits), `free_over_cents` (order total at or over it pays no freight), `price_includes_shipping` (product ids that add no freight) |
| 13A | `decoration` | **Not active yet (B4c):** checkout writes no decoration line, so the publisher refuses any `price_cents` above 0 (0.00 means included in the item price). Keys: `decorations` (`key`, `name`, `position`, `method`, `artwork_ref`), `applies` (`product_id`, `decoration` name, `mandatory`, `price_cents`), `lead_time_days` (business days, Sydney calendar) |
| 13A | `products` | No settings: `price_display` was removed in B4a because nothing read it. The block stays (a contract is not complete without it) |
| 13B shop footer | `help_contact` (Basic info, optional) | `email`, `phone`, `hours`, `note`, read by `ContractSnapshot::helpContact`. Needs an email or a phone number |
| 13A and 12C | `custom_fields` (any part) | `fields` with `filled_by` `orderer` (12C's `CheckoutFields` already reads them) |
| 16B returns | `returns` | `return_days` (also `windows.return_days`) and `reasons`, read by `ReturnRules` from the **order's pinned version**, never today's contract. Plus `decoration.no_change_of_mind_returns` (default true: decorated items can't be returned for a change of mind; faulty items always can). Proven end to end by `DemoContractsJourneyTest` (a return inside the window, refunds and allowance units to the cent) |
| 15 invoices | `invoice_schedule` | `billing_cycle_days` (14 or 30; the old `frequency` key was retired before B4a), read by `BillableFrom` from the order's pinned version; `recipient_name`, `recipient_email` and `payment_terms_days`, read by `Billables::termsIn` from the newest version among an invoice's orders. Also `custom_fields` with `shows_on` containing `invoice`. Proven by `DemoContractsJourneyTest` (14 and 30 day contracts bill on the right Sydney day) and `OnboardingJourneyTest` (a builder-made contract is invoiced and the recipient reaches the invoice) |
| 16 ShipStation | `delivery`, `custom_fields` | delivery destinations and the fields that show on `packing_slip`. Not read yet, because freight and decoration are not active (B4c): weight bands for freight and `decoration.lead_time_days` for dispatch dates |
| Client access (task 4) | `access_ceiling` | `permissions`, inside the version snapshot. `ClientAccess::ceiling()` already reads it from `ContractVersions::live()`; it applies from the version's start date |

**Journey proof (B4b).** `tests/Feature/Journeys/DemoContractsJourneyTest.php` runs the three demo contracts (employer pays with client-admin approval, allowance with card extras, person pays) from order to return on real paths, and `OnboardingJourneyTest.php` runs a builder-made contract through sign-in, order, approval and invoice. A row above that no journey touches is not proven end to end: `staff_details`, `help_contact`, `custom_fields` on invoices, and every not-yet-active freight and decoration key.

## Revision 2 money-line rule: for 12B, 13A, 15 and 16

Not built here. It is recorded for the tasks that build it.

- **12B (payer split) and 13A (checkout):** every charge is its own typed order line: `product`, `decoration`, `freight` or `adjustment`. Each line carries its payer (employer or employee), cents excluding GST, GST cents and the contract version. Freight comes from the `freight` block (no line when the mode is `free` or `included`, or the product's price includes shipping); decoration comes from the `decoration` block.
- **13A and 15:** every line links forward to exactly one employer invoice line or one card receipt line. No money moves without a link.
- **12B, 13A and 15:** every refund, cover or credit links back to the line it reverses.
- **15:** the nightly reconciliation report lists every order, invoice or payment that doesn't balance to the cent (order total equals the sum of its lines; employer invoices plus card payments equal paid order totals; refunds and credits equal what they reverse) and alerts staff. Accounting codes per line type are set on Business details and carried in exports.
- **16:** ShipStation exports use the typed lines, so freight and decoration reconcile with what was charged.
- **Tests for those tasks:** every money line is linked, and reconciles to the cent.

## Rules for later tasks

- **Contract ending (the task that ends contracts):** the Contract dates tab writes `contracts.ends_on` when the tab is saved, not when a version is published. That is a known gap. Dates and access must change at the moment of publish or at the version's start, never on a tab save. The ending task must decide where the end date is read from (the live version) and stop treating the column as authoritative.
- **Concurrent edits:** each tab and the publish dialog carry a fingerprint of what they loaded (`ContractParts::token()`, `stateToken()`). A save or publish is refused if the parts changed since. Any new writer of parts must lock the contract row before it writes, and must pass the fingerprint.

## Open points

- Run `php artisan staff:seed-roles` after deploying (new permissions).
- Owner decisions: item 1 (product lock with a reason) and the "every part is required" rule.
- Browser check of every tab at laptop and narrow width (deviation 12).
