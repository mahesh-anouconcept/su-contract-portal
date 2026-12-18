# Task BP1: Blueprint builder (plan)

Status: plan, for review. Owner decisions 16/12/2026. Mock: `/Users/mahesh/Public/www/blueprint-mock/index.html` (local file, not in the repo).

## 1. What

The contract builder is split into two steps:

1. **Blueprint:** the structure of a contract.
2. **Fill:** its data. Fill is task BP2, planned after BP1.

The Blueprint works like Strapi's Content-Type Builder, but for **blocks**:

- **A block is a named set of fields.** Each field has a type, such as text, pick list, number, money, date, yes or no, or relation.
- **Ready-made blocks** also carry the engine's behaviour for their part. Examples are Allowance, Approval, Who pays and Delivery.
- **The block library is global.** It holds ready-made blocks and saved blocks, and staff reuse them on any contract.
- **"+ Create block"** makes a new block. **"+ Add another field"** opens a dialog: pick a type first, then set the name, settings and Required.
- **A relation links one block to another block's field.** It is one of three kinds: one to one, one to many, or many to many. Any block may link to any other.
- **The contract's blueprint is grouped by the engine's 9 parts:** Basic info, People and accounts, Client access, Products and prices, Ordering, Payments, Delivery, Returns, Invoices.
- **Sizes are not in the Blueprint.** Size ranges belong under Products only (owner, 16/12/2026).
- **The ready-made blocks are the existing engine blocks** (`BlockRegistry`), each in its own part. That includes Decoration (Products and prices) and Freight (Delivery).
- **The blueprint tells Fill what to ask for:**
  - the people import columns (from the staff fields);
  - the product categories;
  - the allowance method (items or money);
  - the checkout fields.

**Build approach (owner):**
- Build this flow new, from scratch, as one clean screen.
- Do not link old builder screens into it.
- Reuse existing engine code only where the new flow needs it, behind the new screen.

### Packages checked first (16/12/2026, Packagist API)

No package fits our stack: Filament 4, PHP 8.3 (cPanel), a free licence, well known and maintained.

| Package | What it is | Why not |
|---|---|---|
| serhii-f8/filament-studio (MIT) | The closest to Strapi: collections, custom fields, EAV, versions | Needs Filament 5. About 900 downloads, one maintainer. Stores data in its own EAV tables, outside the contract scope. |
| relaticle/custom-fields | Custom fields on any model | AGPL-3.0 with a licence key. Filament 5. PHP 8.4. |
| filament-admin/custom-fields, xoshbin/filament-custom-fields | Forks and early copies | PHP 8.4. Version 0.0.x or beta. |
| backstage/fields (MIT, Filament 4) | Custom fields | Beta 65, 456 downloads, no monthly use |
| lara-zeus/bolt, tapp/filament-form-builder | Form builders (forms and submissions), not structure builders | Bolt needs Filament 5. |

**What we use instead: tools we already have.**
- **Filament 4's built-in `Builder` field** (core, already installed) is the field list in the block editor.
- **Each field type is a Builder block**, with the type's settings as its schema. Builder's block picker is the "pick a type" step of "+ Add another field". Reordering, removing and validation come with it.
- **New code:** only the three-column canvas, the relation dialog and the server checks.
- filament-studio's MIT source is a design reference only. We copy no code.

### Reuse list (owner, 16/12/2026: never redo working logic, never interlink old screens)

**Backend, reused unchanged:**

| Reused | What for |
|---|---|
| `ContractParts::save()` | Locking, permission re-check, stale token, audit |
| `ContractVersions` | Frozen versions |
| `CheckoutFields` | Checkout fields; it reads `ContractSnapshot::customFields()` (edited below) |
| `BlockRegistry::missing()` | The Blueprint check: what publishing still needs. Reused, not rebuilt. |
| `ContractContext` and the contract scope | Client separation |
| The existing engine `Block` classes | Each one's settings form and rules, shown as is in the editor |

**Backend, small named edits (reuse with a change, not a rewrite):**
- **`BlockRegistry`:**
  - Register `blueprint_block`.
  - The 30-fields-per-part limit counts `custom_fields` and `blueprint_block` fields together.
  - The registry always holds `blueprint_block`, for `find()`, `normalise()`, `missing()` and the publisher.
  - A new method, `pickerFor($part)`, returns the same list without `blueprint_block`.
- **`ContractSnapshot`:**
  - A new strict arm, `blueprintBlock()`, with its own field rules (3.2). It does not reuse `field()`, which refuses `relation` and drops `unit`.
  - `assertFieldLimit` counts both types.
  - `customFields()` also returns `blueprint_block` fields, skipping `relation` fields. They come out in the exact `Field` shape that `CheckoutFields` already expects:
    - `unit` and `relation` are removed;
    - a field that is not a pick list gets `choices: []`.

    This is how blueprint fields reach checkout.
  - Blueprint block and field keys go through the shared `self::key($…, $keys)`, so they stay unique across the snapshot.
- **`ContractParts::save()`:**
  - After saving a part, it checks relations across the whole contract under the same contract lock. This is the only save path, so the old builder cannot break a relation either.
  - A new argument, `blueprint: bool = false`, controls who may change `blueprint_block` entries:
    - **`false` (the default, used by the old page, `ContractSetup::saveClient()` and `DemoSeeder`):**
      - Any `blueprint_block` in the payload is ignored.
      - After the stale-token check, the stored `blueprint_block` entries of the locked part are put back unchanged.
      - Each goes to its stored index, capped at the end of the list.
      - The block limit (20) and field limit (30) count them. When a limit refuses the save, the message names the blueprint blocks the old page cannot see.
    - **`true`:** only the new page passes it.

    So the old page can neither change nor delete blueprint blocks.
- **The old `ContractBuilder` page gets one small, unavoidable edit:**
  - its three picker lists (lines 209, 286 and 546) call `pickerFor()`;
  - lines 510 (the "Required" badge) and 569 (`isLocked`) stay on `forPart()`;
  - `stateFrom()` leaves out `blueprint_block`, so the old form never loads one.

  Nothing links the two pages. This is the only change to old screens.
- **`ContractPublisher`:**
  - `recheckAcrossBlocks()` runs the same contract-wide relation check at publish.
  - `recheckFrozen()` runs it on rollback.

**Front end, reused:**
- The Filament page shell, header, tabs and back link: the same contract area as today.
- Filament `Builder`, `Repeater` and modal actions.
- The existing ⓘ tooltip pattern and the Tailwind tokens (navy `#242256`).

**Not linked:**
- The old builder tab pages, apart from the small filter edit above.
- `custom_fields`: it stays as it is, because published versions keep it forever. `blueprint_block` sits beside it.
- The old pages are not made aware of the new one: they only filter it out.

## 2. Who may use it

| Action | Permission |
|---|---|
| Open a contract's Blueprint | `ViewAny:Contract`, plus staff access to that contract, after MFA |
| Change it (the draft) | `Update:Contract`, re-checked on the server on every save |
| Publish | Unchanged: the existing publish permission and dialog |
| "Keep in my library" on the Blueprint page | `Manage:BlockLibrary`. Without it the button is hidden and the server refuses. |
| Block library | New permission, `Manage:BlockLibrary`, declared in `app/Features/contracts.php`. Super admin by default; it can be granted to others. Both pages define `canAccess()`. |
| Client users | Refused (403 or 404) |

## 3. Data model

### 3.1 Block library (global, staff-only)

| Table | Columns | Notes |
|---|---|---|
| `library_blocks` | `id`, `name`, `icon`, `retired_at`, timestamps (no part: a custom block fits any part) | **Audited** with owen-it. Retire, never delete. |
| `library_block_versions` | `id`, `library_block_id`, `number`, `fields` (jsonb), `created_by`, `created_at` | **Append-only:** triggers and revoked grants, like `contract_versions`. Editing a library block adds a version. |

**Ready-made blocks are not stored as rows.** They come from `BlockRegistry` in code, and the library column lists them first.

**"Keep in my library" needs `Manage:BlockLibrary`, and it removes client data before saving.**
- It keeps field names, types and Required.
- It drops pick-list choices (cost centres, site names) and relations, because the library is global and visible across clients.
- Block names and field labels are kept. An ⓘ warns that they must not name the client.
- Tests: the strip, and refusal without the permission.

### 3.2 A contract's blueprint lives in `contract_parts`, as a new `blueprint_block` type

Each part's `blocks` list may hold `blueprint_block` entries. Their data:

```json
{ "name": "Cost centre", "icon": "tag", "source": {"library_block_id": 7, "version": 3},
  "fields": [
    {"key": "01J…", "label": "Cost centre", "type": "choice", "required": true, "choices": ["A","B"],
     "filled_by": "staff", "shows_on": ["checkout","invoice"]},
    {"key": "01J…", "label": "Site", "type": "relation", "relation": {"block": "<block key>", "field": "<field key>", "kind": "many"}} ] }
```

**Keys:**
- The server issues block keys and field keys as ULIDs. Copying a library block issues new keys, so the existing `BlockRegistry::claim()` rule still holds.
- Blocks never move between parts: `Block::part()` is fixed. To "move" one, remove it and add it again.

**Field types:**

| Blueprint type | Stored as | Checkout type (`CheckoutFieldType`) |
|---|---|---|
| Text | `text` | text |
| Pick list | `choice` | choice |
| Number | `number` | number |
| Money | `number`, with `"unit": "cents"` | number, shown as dollars |
| Date | `date` | date |
| Yes or no | `yes_no` | yes or no |
| Relation | `relation` | Not a checkout field in BP1: stored only |

**Field shape, checked by `blueprintBlock()`:**
- **Block:** `name` (required, 60 characters at most), `icon` (one of a fixed list), `source` (optional: `library_block_id` and `version`, both integers) and `fields`.
- **Every field:** `key` (a server ULID), `label` (60 characters at most), `type`, `required`.
- **Fields that are not relations also need** `filled_by` and `shows_on`, with the same values as in `custom_fields`. A pick list also needs `choices`, at most 50.
- **Money:** `unit` is `cents`. Number fields may carry it.
- **Relation:** `relation.block`, `relation.field` and `relation.kind` (`one`, `many` or `many_to_many`). It has no `filled_by` or `shows_on`, and never reaches checkout in BP1.
- **Anything else is refused:** unknown keys or types.

**What `unit: cents` changes:** only the definition. At checkout, a Money field uses the existing Number input (2 decimal places). The value handling (cents in, dollars out) is defined and tested in BP2. BP1 tests only that the definition is stored and validated.

**Engine blocks are unchanged in BP1.** They do not gain `fields` or `links`; `Block::validate()` keeps only the keys in `rules()`.

### 3.3 Relations in BP1: stored and checked only

| Kind | Meaning |
|---|---|
| One | A value in this block picks one value from the other block |
| Many | It picks several values |
| Many ↔ many | Same as "many" in BP1. Fill (BP2) defines whether the other side also lists its users. |

- **Checks, run under the contract lock on save and again at publish:**
  - the target block and field exist in the same contract;
  - no self-relation;
  - no cycle;
  - removing a block or field that a relation targets is refused, with the list of what uses it.
- **Engine behaviour from relations moves to BP2.** That covers allowance per employment type and approval per level. Today `StaffDetailsBlock` lists are "not active yet", and allowance rules live in Allowance set-up.

## 4. Rules and guarded changes (BP1)

- **Limits:**
  - 20 blocks per part (existing);
  - 30 own fields per part across `custom_fields` and `blueprint_block`;
  - 50 choices per pick list;
  - plain text, escaped, 60 characters.
- **Relation guards:** as in 3.3.
- **The Blueprint check** reuses `BlockRegistry::missing()`, which publish already uses. It lists the ready-made blocks still needed, such as Who pays.
- **Autosave:**
  - Saves when a field loses focus and after each add, move or remove. It does not save on every key press, because each save writes one row to the append-only audit table.
  - Saves one part at a time through `ContractParts::save()`, with the stale token.
  - A refused save shows "Someone else changed this part. Reload to see their change."
- **Guards against Fill data and live orders move to BP2,** because there is no Fill data before then. Live versions are frozen, and orders keep a copy of each label.
- **Validation:** Livewire has no Form Request, so the same rules class is used by the registry and the screen: `BlueprintBlock::rules()`, the block's own `rules()`.

## 5. Screen

One Filament page under the contract: `/staff/contracts/{slug}/blueprint`. It is declared in `app/Features/contracts.php`.

**Three columns** (as in the mock):
1. **Block library:** search, "+ Create block", "Ready-made" (from the registry) and "Your blocks". There is no "used in N contracts" count: it would read across contracts.
2. **The contract's blueprint:** the 9 parts. Each part's drop zone accepts only blocks of that part; a custom block can go in any part. Each card shows its relations.
3. **Block editor:**
   - for custom blocks: the name and the field list (Filament `Builder` with `blockPreviews()`, so its add action opens a dialog: pick a type, then fill the settings. That is "+ Add another field".), the relation dialog, "Keep in my library" and "Remove from this contract";
   - for ready-made blocks: their existing settings form.

**Interaction rules:**
- **Drag and drop:** with what Livewire, Filament and Alpine ship. Check the installed version; no new package.
- **Keyboard route:** "Add to this part" from the library, and Move up / Move down inside a part.
- **Help:** ⓘ tooltips only. No helper notes and no decorative badges.
- **"An update is available"** for a library block is a disabled "Coming later" placeholder.

**Block library page:** under Settings, for `Manage:BlockLibrary`. It uses the same editor and adds Retire.

The old builder tabs (PR #84, CB1) are not linked from or to this screen. They are removed when Fill (BP2) replaces them.

## 6. What could go wrong

| Risk | Guard and test |
|---|---|
| A relation targets another contract | Resolved only inside the locked contract. Test: a key from contract B is refused. |
| A library edit changes contracts | Copy on add, and append-only versions. Test: a contract is unchanged after a library edit. |
| Client data leaks into the global library | Save back strips choices and relations. Test. |
| Two staff edit at once | Stale token per part. Test: two tabs on the same part (refused) and on different parts (both saved, relations re-checked). |
| A relation target is removed | Refused with the list of users. Test. |
| Script in labels | Plain text, escaped. Test: `<script>` shows as text. |
| Unvalidated JSON | `BlueprintBlockRules` and the snapshot's strict arm. Test: unknown keys and types are refused. |
| The field cap is bypassed | Count across both types in the registry and the snapshot. Test: field 31 is refused. |
| Audit gaps | The library tables are audited. Contract changes go through `ContractParts`, which already audits. |

## 7. Tests (written first)

- **Permissions, both directions:** Blueprint view and edit, the library page and save back. Client users and roles without the permission are refused.
- **Two-client tests:** contract A staff cannot read or save contract B's blueprint by slug or by forged keys. Relations cannot target B.
- **Library:**
  - versions are append-only at the database level;
  - copy on add issues new keys;
  - a library edit leaves contracts unchanged;
  - save back strips choices and relations;
  - library tables are audited.
- **Blueprint data:**
  - each field type's definition is validated, including Money's `unit: cents`;
  - the 30-field cap counts both block types;
  - labels are capped at 60;
  - unknown keys are refused.
- **Checkout:** non-relation blueprint fields appear through `customFields()`; relation fields never reach `CheckoutFieldType::from()`.
- **Old save path:** a save through the old builder that removes a relation target is refused.
- **The old picker:** does not list `blueprint_block`.
- **Old page save:**
  - a save from the old page, and from `saveClient()`, keeps the stored blueprint blocks at their indexes, even when the old page reorders or deletes blocks around them;
  - payload copies are ignored;
  - a limit refusal names the blueprint blocks.
- **Round trip:** a part holding a `blueprint_block` saves, publishes and rolls back.
- **Publish and rollback:** both re-check relations.
- **Relations:** valid, self, cycle, missing target, cross-contract, and removing a target.
- **Snapshot and publish:** `blueprint_block` is frozen strictly, and the Blueprint check blocks a missing required block. Existing `custom_fields` checkout is unchanged (regression test).
- **Browser walk** (Pest browser), with screenshots compared to the mock:
  - add a block by drag and by keyboard;
  - add each field type with the picker;
  - add a relation;
  - a refused removal;
  - autosave;
  - two tabs.

## 8. Slices (one at a time)

| Slice | Content |
|---|---|
| **BP1a** | `blueprint_block` type, the snapshot arm and `customFields()`, relation checks in `save()` and in publish and rollback, the library tables and permission. Backend and tests. |
| **BP1b** | The Blueprint page: three columns, drag and keyboard, the `Builder` field editor, the relation dialog, autosave. |
| **BP1c** | The block library page, save back, the Blueprint check and publish. |
| **BP2** | Fill, planned separately. It covers: accounts; dynamic staff fields and the people import template; catalogue bulk-tick with price override; quick-add product; per-contract categories; allowances in items or money, per linked values; approval by level and by spend; cost centre per level; contacts; guards on data in use. |

## 9. Review record

- **16/12/2026, Fable review 1:** CHANGES NEEDED. It confirmed `contract_parts` as the store and copy on add. Its fixes are applied above: no `custom_fields` migration, no engine block edits, a field-type mapping, a shared field cap, ULID keys, a contract-wide relation check, a strict snapshot arm, the correct permission names, library audit and the strip on save back, no cross-contract count, 9 parts, and engine relation behaviour and data guards moved to BP2.
- **16/12/2026, package search:** no package fits (see "Packages checked first"). We use Filament's built-in `Builder`.
- **16/12/2026, Fable review 2:** CHANGES NEEDED. Its five fixes are applied:
  1. `customFields()` returns blueprint fields without relations, as a named edit.
  2. The new snapshot arm has its own field shape.
  3. The relation check runs inside `save()`, and the registry hides the new type from the old picker.
  4. Publish and rollback both re-check relations.
  5. Money is a definition-only change in BP1.

  Optional notes, also applied: reuse `missing()`; no part column on library blocks; save on blur instead of every key press; save back needs `Manage:BlockLibrary` and shows an ⓘ warning; `blockPreviews()` is named in section 5.
- **16/12/2026, BP0 dropped.**
  - The CB1 nonce hole existed only on the CB1 branch: `main`'s `SecurityHeaders` never adds nonces to inline scripts.
  - The levels resolver serves CB1's own pickers.
  - Both stay with PR #84. BP1 does not depend on them.
- **16/12/2026, Opus check of review 2's fixes:** CHANGES NEEDED. Hiding the type in `forPart()` would break save, publish and rollback, and the old page could drop blueprint blocks. Both are fixed:
  - the registry always holds the type;
  - `pickerFor()` is used only by the old picker;
  - `save(blueprint: false)` keeps blueprint blocks untouched;
  - `stateFrom()` filters them out.

  Its minor wording fixes are applied too.
- **16/12/2026, Opus final check:** (a) and (c) are sound. Its (b) fixes are applied as stated:
  - payload blueprint entries are ignored, not refused, because `saveClient()` and `DemoSeeder` send stored blocks back;
  - the merge runs after the token check, from the locked part;
  - the index rule, with a test;
  - limit refusals name the blueprint blocks.

  No design changed. Plan closed; the code review covers the rest.
- **16/12/2026, BP1a code review (Opus):** CHANGES NEEDED, now being fixed:
  1. The cycle check could take exponential time on a contract lock. It moves to a single visited set.
  2. `addToPart` now takes the screen's stale token.
  3. An empty `relation` or `source` gave a 500 error; it is now refused.
  4. **Decision:** the save path keeps the engine's existing rule and silently drops unknown keys. `Block::validate()` is final, and no data is stored from them. The snapshot arm still refuses them, so publish is strict.
  5. Save back also needs `ViewAny:Contract`.

  Page-level tests (slug refusal, `canAccess()` both ways, client users refused, escaped labels in the rendered page) move to the BP1b and BP1c checklists.
