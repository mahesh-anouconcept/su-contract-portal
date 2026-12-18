# BP2b: The Contract builder (Strapi-style)

> Navigation, names and addresses of the screens were changed by BP2e (`task-bp2e-contracts-area.md`): the menu item is Contracts, a component is a field group, the library pages are under `/admin/contract-settings`, and the left panel is gone. The rules below about saving still hold.

The Contract builder is at `/admin/contract-builder` (owner decision 16/12/2026; design: `blueprint-mock/contract-builder-strapi.html`). It has three screens:

- `/admin/contract-builder`: the secondary left panel (Search, CONTRACTS +, COMPONENTS + grouped by stage) and the list of contracts.
- `/admin/contract-builder/{contract}`: one contract's components, in order.
- `/admin/contract-builder/components/{component}`: one shared library component (field table).

A person needs "See contracts" (and staff access to that contract) after MFA. Client users are refused. The builder takes no data: values are entered in the Fill step (BP3). The plan is `docs/plans/task-bp2-contract-canvas.md`; the backend is in `task-bp2a-canvas-backend.md`.

The browser sends ids and plain answers only. Each change is worked out on the server (`CanvasEdits`, `ComponentLibrary`) and saved through `ContractParts::saveMany()` (contract) or as a new immutable library version (library). Both re-read the permission and refuse a stale screen. Everything on screen is set as text, never as HTML. Help sits behind ⓘ icons.

## Contract screen

| Button or action | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| Open the page | Lists the contract's components in order, with field tags. A contract saved before the builder shows one library component per engine block (derived on read, stored on the first change). | See the structure at a glance. | See contracts and access to that contract. | n/a | `ContractBuilderPageTest` (who can open, saved before the builder) |
| ✎ next to the title | Renames the contract. The address does not change. | Plain names. | Update:Contract | Rename again. | `ContractBuilderPageTest` (edit the name) |
| + Add a component | Lists the library components this contract does not have yet. The choice goes at the end. A second copy is refused; so are placeholders (Embroidery) and a component that needs set-up first. | Build the structure without code. | Update:Contract | Trash icon. | `ContractBuilderPageTest` (add a component) |
| Drag handle (or keyboard) | Reorders the components. Only the order is stored (`contract_canvas_layouts`); a part's token does not change. | Order is not contract behaviour. | Update:Contract | Drag back. | `ContractBuilderPageTest` (drag to reorder) |
| ✎ on a row | Opens the editor: name, drag-reorderable fields, "+ Add field", Finish. | One place to edit a component. | Update:Contract | Edit again. | `ContractBuilderPageTest` (add a field, remove) |
| + Add field | Type grid (Text, Long text, Number, Money, Date, Yes or no, Email, Phone, Pick list, File upload, Colour, Relation, Component; never Password), then a BASIC / ADVANCED settings modal. | Add a question to a component. | Update:Contract | Trash on the field. | `ContractBuilderPageTest`, `FieldTypesTest` |
| Trash on a field | Removes a field you added. A built-in field is refused with the reason. A field that others took choices from goes with them. | Keep built-in rules safe. | Update:Contract | Add it again. | `ContractBuilderPageTest` |
| Trash on a row | Takes the component off the contract. A ready-made component goes with its settings. A component every contract needs is refused. | Keep required settings. | Update:Contract | Add it again. | `ContractBuilderPageTest` |
| Saved or stale | If someone else changed the contract, the screen says so and offers Reload. Nothing is saved. | Nobody overwrites another person. | n/a | Reload. | `ContractBuilderPageTest` (two people at once) |

## Field settings

- **Pick list:** choices source, "Allow more than one choice", "Show as" (dropdown, buttons, tick boxes).
- **Number, Money, Yes or no:** "Is this the same for everyone?" (same value, or one for each choice of a pick list in another component).
- **File upload:** accepted kinds from a safe list (PDF, image jpg/jpeg/png/webp, spreadsheet csv/xls/xlsx, Word doc/docx), never SVG, HTML, scripts or programs; maximum 2, 5 or 10 MB (capped at 10); one file or many. The server refuses anything else.
- **Relation:** has one, has many, many to many, to a library component. **Component:** a library component, optionally repeatable.
- **ADVANCED:** Required, Unique (refused for Yes or no, File, Long text, Colour), Private (staff only).
- Only non-default settings are stored; the frozen contract snapshot checks every key strictly (`FieldSettings`, `ContractSnapshot`).

### What checkout asks (`customFields()`)

Checkout can only render and check text, number, date, pick list and yes or no. `ContractSnapshot::customFields()` therefore leaves out, with `FieldSettings::askedAtCheckout()`:

- the new types (Long text, Email, Phone, File upload, Colour, Relation, Component),
- any field marked Private,
- a pick list that allows more than one choice.

They stay in the frozen contract and show in the Fill step later. When checkout learns a new type, add it to `FieldSettings::CHECKOUT_TYPES`. Tested by `FieldTypesTest` (checkout never meets a type it cannot ask).

## Library component screen

| Button or action | What | Who | Tested by |
| --- | --- | --- | --- |
| Open | Field table. A ready-made component's built-in fields show a lock. | See contracts | `ComponentPageTest` |
| Name | Rename a component of the library's own. A ready-made one keeps its name. | Manage:BlockLibrary | `ComponentPageTest` |
| Add another field | Same type grid and settings as above. Each save is a new immutable version, checked against the version the screen loaded. | Manage:BlockLibrary | `ComponentPageTest` |
| COMPONENTS + | Creates a component. A name that a ready-made component already has is refused. | Manage:BlockLibrary | `ComponentPageTest` |

A library change never changes a contract that already copied the component.

## One component set

The library holds the ready-made components and the ones staff make. Four ready-made components wrap existing engine blocks, so every existing contract maps onto library components: Client details (`client_details`), Contract period (`contract_dates`), Main admin (`access_ceiling`) and Account structure (`structure_limits`). Client details and Main admin cannot be added to a contract that does not hold their block yet (no safe default).

## Not in this task

- "Where used" and component locks (TODO in the plan).
- MFA §14.x (deferred by the owner).
- "+ New contract" stays disabled until BP2d.

## The old contract builder

Every link goes to the Contract builder. The old builder address `/admin/contracts/{slug}/rules` answers 404. Its page class stays for its own tests; BP3 deletes it.

## Contract hub: End on a later date

Unchanged for staff: it needs End:Contract and See contracts. It opens a small form with the last day of ordering and saves it to the draft Contract dates block through `ContractParts::save()` (which needs Update:Contract). It takes effect when a version is published. Tested by `OldBuilderLinksTest` and `ContractLifecycleActionsTest`.
