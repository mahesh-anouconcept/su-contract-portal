# BP2e: The Contracts area (option A)

Owner-approved navigation (16/12/2026). It replaces the "Contract builder" menu item and its left panel. The pages of BP2b are kept and moved under it. Class names, routes of the contract page and permissions are unchanged; user-facing words are Contracts, Field group and Relationships.

Menu: **Contracts** with child items (shown while you are in the area) **All contracts**, and for whoever holds "Manage block library" **Templates**, **Field groups**, **Relationships**. Every inner page has a breadcrumb that ends at the current page and a **Back** button to its parent page.

| Address | Page | Who |
| --- | --- | --- |
| `/admin/contracts` | Contracts list: Contract, Template ("Custom" until BP2d), Status, Last day of ordering. Search and status filter. | See contracts |
| `/admin/contract-builder/{slug}` | Contract page. Tabs: Details and People and sites (placeholders, BP3), Structure (the builder), History. | See contracts and access to that contract |
| `/admin/contract-settings` | Contract settings: Templates, Field groups, Relationships. | Manage:BlockLibrary |
| `/admin/contract-settings/templates` | Placeholder (BP2d). | Manage:BlockLibrary |
| `/admin/contract-settings/field-groups` and `/{slug}` | The library list (fields and "Used in (n)") and one field group (fields, read-only "Used in" table). | Manage:BlockLibrary |
| `/admin/contract-settings/relationships` | Every connection, as a sentence, with a contract filter and a New or Change dialog. | Manage:BlockLibrary; saving also needs Update:Contract |

`/admin/contract-builder` redirects to the list. The old hub screens (`/admin/contracts/{slug}`, `/setup`, `/hub`) are unchanged.

| Button or action | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| Contract settings (list header) | Opens the settings hub. | One place for what every contract shares. | Manage:BlockLibrary | Back | `ContractsAreaTest` |
| + New contract | Opens Guided (disabled, Coming later) and Custom. Custom asks for a name and creates a draft, its head office and the creator's grant, the same code as before. | The only place a contract is added. | Create:Contract | Archive or delete the draft from the old hub | `ContractsAreaTest`, `ContractSetupTest` |
| Setup guide (draft only) | Steps Structure, Details, People and sites, Go live. Structure is ticked when the publisher finds no incomplete part. People and sites is ticked when a main admin exists. Details has no check yet, so it is never ticked. | See what is left. | See contracts | n/a | `ContractsAreaTest` |
| Go live | Rechecks with the publisher. Blocked: an "Actions required" panel lists its real reasons. Clear: the existing Check and publish dialog opens. | Nobody goes live with an incomplete contract. | Publish:Contract, draft only | Roll back from the hub | `ContractsAreaTest`, `ContractPublishTest` |
| History tab | This contract's audit rows, newest 50, through `ActivityLog::forStaff()` limited to the contract. | See who changed what. | See contracts and `ViewAny:Audit` | n/a | `ContractsAreaTest` |
| New field group (Field groups) | Makes a library field group. | Share a group between contracts. | Manage:BlockLibrary | n/a (a library item is never deleted here) | `ComponentPageTest` |
| New relationship, Change (Relationships) | Three selects (This field, How, That field) with a live sentence. Saved through `CanvasEdits::saveField` and `ContractParts::saveMany` for one contract: all builder rules and refusals apply, the write is audited. | Link fields without opening each contract. | Manage:BlockLibrary and Update:Contract, and the contract must be one the person may see | Change it again, or edit the field on the contract | `ContractsAreaTest` |
| Diagram, Templates | Disabled placeholders. | BP2d | n/a | n/a | `ContractsAreaTest` |

## Required field groups

Every contract holds the required field groups (`required` in `ComponentCatalogue`): Client details, Contract period, Main admin, Who pays, Delivery, Returns, Invoices, Approval, Who can order and Staff details. This equals what the publisher needs (a required block per part, and "what we collect about people"), plus Contract period (the owner's choice). The publisher's product requirement is not a field group: it is the contract catalogue. They show a "Required" badge and no trash icon; `CanvasEdits::removeCard` refuses on the server. They can be renamed, reordered and given extra fields. "Add a field group" lists only the optional ones and custom field groups.

New Custom contracts get them through `RequiredFieldGroups::ensure()` (same save path as the builder, so audited). Existing contracts: `herd php artisan contracts:ensure-required-groups` (reports only) and `herd php artisan contracts:ensure-required-groups --apply --as=<staff email> [--contract=slug]`, saved and audited as that staff member, safe to repeat. A staff member with edit permission who opens an older contract also gets the missing groups added (draft side only, audited as them). Groups whose engine block holds values only a person can give (Client details, Contract period, Main admin, Invoices) are added as structure only: the card is there, no engine block and no made-up values. `BlueprintConnections` allows a required card without its block. Go live's "Actions required" (`GoLiveChecklist`) is a bulleted list in the form "<Field group>: <what is missing>" with a link: values missing go to Details, an absent field group to Structure, the main admin to People and sites, products to the contract catalogue. It uses no engine words. The Setup guide ticks Structure when every required field group is present.

The Structure tab shows a "Required" badge beside the name. The right side keeps edit, then trash, or an empty slot of the same width.

Tested by `RequiredFieldGroupsTest`.

## Used in (n)

`FieldGroupUsage` reads each contract the person may see in its own contract context and counts the contracts whose cards name the field group (ready-made by component, library by source). A person limited to some contracts counts only those.

## Built-in links

The ready-made field groups link to each other inside the engine. They are declared as data next to the fields (`links` in `ComponentCatalogue`, read with `builtInLinks()`), shown once, in their own "Built in (every contract)" section of Relationships (read only, no Change button; your own links are grouped by contract above), and as lines on the field and in the field's settings. They cannot be changed. Each was read from the engine code.

| Field | Link | Engine basis |
| --- | --- | --- |
| Allowance › Items per year | can be different for each Staff details › Department, Job title, Employment type, and Sites › Site name | `ALLOWANCE_DIMENSIONS`, `BlueprintConnections::checkEngineVaryBy` |
| Who pays › Who pays | spends what the company pays against Allowance › Items per year | `WhoPaysBlock` and `OrderRules::whoPays` (allowance funded) |
| Approval › Who approves | needs a client admin who may approve orders, as set in Main admin › What they can do | `ClientPermissions::APPROVE_ORDERS` |
| Delivery › Deliver to | uses the address of the person's branch or site, from Sites › Address | `DeliveryRules` (nearest account with an address) |
| Invoices › Send to | receives the invoices for what the company pays, as set in Who pays › Who pays | `InvoiceScheduleBlock` |
| Account structure › Levels | limits how many levels deep Sites › Site name | `StructureLimits` |
| Account structure › Most branches | limits how many Sites › Site name | `StructureLimits` |

`BuiltInLinksTest` checks that every link names existing components and built-in fields and that Allowance's list equals what the engine supports.

## Not in this task

Locks, Templates, Guided start, the Relationships diagram, Details and People and sites (BP3), and an engine-level test that proves each sentence by behaviour (they are checked against the catalogue only).

## Piece 2: People and places (17/12/2026)

| Button or setting | What and why | Who | How to reverse | Tested in |
|---|---|---|---|---|
| People and places section (Structure, Details) | One built-in section: organisation shape (levels, limits), Sites inside it, and "Who signs in and orders?" (Everyone orders for themselves / Only managers, for their staff / Both), asked only here. Older contracts are mapped when an editor opens them (draft side, audited, once): "Account structure" is renamed, the question takes the old Who can order answer, and Who can order gives up its "Who places orders" field. No answer to carry: the step stays To do. | Staff with Update contracts | Change the answer and publish; the card name and fields are draft changes, visible in History | `tests/Feature/Blueprint/PeopleAndPlacesTest.php` |
| Only managers, for their staff | Staff have no sign-in. Staff add them with "Add a person without a sign-in" or an import row with no email; managers order for them. The publish copies the answer into the version's Who can order (people / others / both). | Staff with Create memberships; client admins who may order for others | Choose another answer and publish; people already added stay | same |
| Main admin: Order for other people | No longer ticked. The publish sets it from the answer (only managers or both: allowed). Published versions keep their ceiling until the next publish. | Staff who publish | Change the answer and publish | same, `tests/Feature/Builder/PublishTest.php` |
| People import: columns this contract doesn't have | Listed with how many rows hold a value before anything is saved. Add it makes a per-person text field in Staff details (needs Update contracts); Ignore it imports the rest. The import refuses until every column is answered. | Staff with Create memberships (Add it: also Update contracts) | Remove the added field on Structure | `PeopleAndPlacesTest.php` |
| People record: Edit details (Department, Job title, Employment type) | Picked from the contract's Staff details lists (as saved on Details). An empty list is not asked. The import checks the same lists. | Staff with Update contracts | Edit again or clear | `PeopleAndPlacesTest.php` |
