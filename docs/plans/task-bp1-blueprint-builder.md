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
- **The contract's blueprint is grouped by part:** Client, People, Products, Ordering, Payment, Delivery, Returns and Invoicing.
- **The blueprint tells Fill what to ask for:**
  - the people import columns (from the staff fields);
  - the product categories;
  - the allowance method (items or money);
  - the checkout fields.

**Build approach (owner):**
- Build this flow new, from scratch, as one clean screen.
- Do not link old builder screens into it.
- Reuse existing engine code only where the new flow needs it, behind the new screen.

### Reuse list (owner, 16/12/2026: never redo working logic, never interlink old screens)

**Backend, reused as is:**

| Reused | What for |
|---|---|
| `ContractParts::save()` | Locking, permission re-check, stale token, audit |
| `BlockRegistry` and the existing `Block` classes | Engine settings and validation |
| `ContractPublisher`, `ContractVersions` and `ContractSnapshot` | Publish and frozen versions |
| `ContractSetupProgress` | Input to the Blueprint check |
| `CheckoutFields` | Reads custom fields |
| `StructureLimits` | Levels |
| `Allowances` | Items and money |
| `ContractContext` and the contract scope | Client separation |

**Front end, reused:**
- Filament page shell, header, tabs and back link: the same contract area as today.
- Existing modal and confirm components, and the existing ⓘ tooltip pattern.
- Existing Tailwind tokens (navy `#242256`).
- Each ready-made block's settings form: the existing Filament schema for that block, placed in the new editor's panel. It is not rewritten.

**Not reused:**
- The old builder tab pages and their navigation. They are not linked from the new screen and do not link to it.
- **One rule:** each reused piece is called from the new page only through its existing public method. No edits to old pages to make them aware of the new one.

**New code is only:**
- the `blueprint_block` type;
- relations and guards;
- the library tables;
- the three-column page;
- the add-field and relation dialogs.

## 2. Who may use it

| Action | Who |
|---|---|
| Open a contract's Blueprint | Staff with `View:Contract` for that contract, after MFA |
| Change a contract's Blueprint (draft) | Staff with `Update:Contract` |
| Publish | Unchanged: the existing publish permission and dialog |
| Manage the block library (create, edit, retire blocks) | New permission, `Manage:BlockLibrary`. Super admin by default; it can be granted to others. |
| Client users | No access. The Blueprint is staff-only. |

## 3. Data model

### 3.1 Block library (global, not client-owned)

| Table | Columns | Notes |
|---|---|---|
| `library_blocks` | `id`, `key` (unique slug), `name`, `icon`, `engine_type` (nullable), `retired_at`, timestamps | `engine_type` names a BlockRegistry type (for example `allowance`). When it is null, the block is a plain custom block. |
| `library_block_versions` | `id`, `library_block_id`, `number`, `fields` (jsonb), `created_by`, `created_at` | **Append-only:** triggers and revoked grants, like `contract_versions`. Editing a library block adds a version. |

Ready-made blocks are seeded rows whose `engine_type` is set. Their engine settings are defined in the code of the matching `Block` class. Their extra fields are data.

### 3.2 A contract's blueprint: reuse `contract_parts`

**Decision for review: store it in the existing `contract_parts` draft**, not in new tables. The reasons:

- **One source of truth.** The engine, publish, versions, snapshots, the stale-edit check and auditing already work through `contract_parts`.
- **New tables would mean a second draft model.** It would have to be kept in step with the engine.

**What changes:**
1. **A new BlockRegistry type, `blueprint_block`**, available in every part. Its data:

   ```json
   { "name": "Cost centre", "icon": "tag", "source": {"block": "cost-centre", "version": 3},
     "fields": [ {"key": "cost_centre", "label": "Cost centre", "type": "pick_list", "required": true, "choices": ["A", "B"]},
                 {"key": "per_site", "label": "Per site", "type": "relation", "relation": {"block": "<contract block key>", "field": "level_names", "kind": "many"}} ] }
   ```

2. **Ready-made engine blocks gain an optional `fields` list and `links`.** `links` are their "uses values from" slots, for example Allowance → Staff details › Employment type.
3. **Copy on add.** Adding a library block copies its fields into the contract.
   - Later library edits never change a contract silently.
   - The contract remembers its source block and version.
   - "An update is available" is a later feature, shown as a "Coming later" placeholder.
4. **"Keep in my library" saves the contract's copy back.** It adds a new library version, or a new library block. This needs `Manage:BlockLibrary`.

`CustomFieldsBlock` ("Add your own fields") becomes a `blueprint_block`. Its existing checkout-field shape stays readable, so `CheckoutFields` keeps working. **Migration:** existing `custom_fields` blocks are converted in a data migration, and the migration writes the audit entries explicitly.

### 3.3 Relations: what they do

| Relation from | Effect |
|---|---|
| A ready-made block's link slot | The engine uses the linked values. Allowance per Employment type: Fill asks for an amount for each employment type. Approval by Level: approvers are set per level. |
| A custom block's relation field | In Fill and at checkout, the value is picked from the linked block's values. "One" gives a single choice. "Many" and "many to many" give multiple choice. |

## 4. Rules and guarded changes

- **Limits:**
  - 20 blocks per part (existing);
  - 30 fields per block;
  - 50 choices per pick list;
  - plain-text labels, up to 80 characters, always shown escaped.
- **Relations:**
  - The target must be a block and field in the same contract's blueprint. The check runs on every save and again on publish.
  - No relation to the block itself.
  - Cycles are refused.
- **Refused while in use:**
  - removing a block, or a field another block links to;
  - changing a field's type once Fill data or live orders use it.
  - The refusal shows the counts, for example "76 people use Casual".
- **Allowed with care:**
  - Renaming a field is allowed, because keys never change.
  - Removing a pick-list choice that data uses is refused, with counts.
- **Removing a ready-made block that the engine needs to publish**, such as Who pays: the Blueprint check lists it, and publishing is refused.
- **Autosave** goes to the draft, through `ContractParts::save()`. It keeps:
  - the stale token, so two editors never overwrite each other silently;
  - the "Saved" indicator in the header.
- **A published contract is unchanged until the next publish.** The existing versioning rules apply.

## 5. Screen

One Filament page under the contract: `/staff/contracts/{slug}/blueprint`. It is declared in `app/Features/contracts.php`.

**Three columns** (as in the mock):
1. **Block library:** search, "+ Create block", Ready-made, Your blocks, and a "used in N contracts" count.
2. **The contract's blueprint:** the parts with drop zones. Each block card shows its links.
3. **Block editor:** the name, a field table, "+ Add another field" (a two-step dialog), relations, "Keep in my library" and "Remove from this contract".

**Interaction rules:**
- **Drag and drop:** use what Livewire, Filament and Alpine already ship. Check the installed version first. No new package.
- **Keyboard and screen-reader route:** on every block, an "Add to part…" menu and Move up / Move down.
- **Help:** ⓘ tooltips only. No helper notes and no decorative badges (owner rule).
- **Blueprint check at the bottom:** a checklist of what still blocks publishing.

**Block library page:** a global page under Settings, for `Manage:BlockLibrary`. It reuses the same block editor.

**The old builder tabs (PR #84, CB1)** are not linked from the new screen. When Fill (BP2) replaces them, they are removed.

## 6. What could go wrong

| Risk | Guard |
|---|---|
| A relation points into another contract | Targets are resolved only inside the current contract's parts. Test: a crafted key from contract B is refused. |
| A library edit changes live contracts | Copy on add. Library versions are append-only. Test: a library edit leaves the contract's blocks unchanged. |
| Two staff edit the same blueprint | The existing stale token. Test: the second save is refused with a clear message. |
| A field is deleted while data uses it | Refused with counts. Tests for each guarded case. |
| Stored labels contain script (XSS) | Plain text, stripped and escaped. Test: `<script>` in a label is shown as text. |
| Mass assignment or unvalidated JSON | A Form Request and registry validation of each field shape. Unknown keys are refused. |
| Existing `custom_fields` data is lost | A data migration that writes audit entries explicitly. Test: the before and after values match, and the checkout fields still render. |

## 7. Tests (written first)

- **Permissions, both directions:**
  - view, edit and library management for each role;
  - client users refused (403 or 404).
- **Two-client tests:** contract A staff cannot read or save contract B's blueprint by ID or slug. Relations cannot target B's blocks.
- **Library:**
  - an edit adds a version;
  - versions are append-only at the database level;
  - copy on add keeps the contract unchanged after a library edit.
- **Guarded changes:** remove or retype a field in use, remove a choice in use, a relation cycle, a self-relation.
- **Publish:** the Blueprint check blocks a missing required block; the snapshot holds the blueprint.
- **Data migration:** `custom_fields` becomes `blueprint_block`, the checkout fields are unchanged, and audit rows are written.
- **Browser walk** (Pest browser), with screenshots compared to the mock:
  - add a block by drag and by keyboard;
  - add each field type;
  - add a relation;
  - a guarded refusal;
  - autosave;
  - two tabs editing at once.

## 8. Slices (one at a time)

| Slice | Content |
|---|---|
| **BP1a** | `blueprint_block` registry type, field shape validation, relations, guards, the data migration, the library tables and permission. Backend and tests. |
| **BP1b** | The Blueprint page: three columns, drag and keyboard, the add-field dialog, the relation dialog, autosave. |
| **BP1c** | The Block library page, "Keep in my library", the Blueprint check, the publish link. |
| **BP2** | Fill, planned separately: accounts, people import from the staff fields, catalogue bulk-tick with price override, quick-add product, categories, allowances in items or money, contacts. |

## 9. Questions for the review

1. Is reusing `contract_parts` as the blueprint store right, rather than new tables?
2. Is "copy on add, with an optional save back" right for reuse, rather than live-linked library blocks?
3. Are the relation effects in 3.3 complete for a B2B uniform business? Are any slots missing, such as size range, decoration or freight?
4. Is anything in the whole contract journey missing from the blueprint parts?
5. PR #84 (CB1) holds security fixes:
   - `SecurityHeaders`: an exact nonce allow-list;
   - `StructureLimits::settings()`: one resolver for levels.

   Should these move into a small separate PR to `main` now, so BP1 does not depend on CB1?
