# Task BP2: Contract canvas (plan)

Status: plan, for review. Owner approved the screen on 16/12/2026.

- **Mock (the source of truth for the screen):** `/Users/mahesh/Public/www/blueprint-mock/contract-canvas.html`. It is a local file and is not in the repo.
- **Replaces:** the BP1b page in PR #85. The owner rejected BP1b's nine fixed parts.
- **Keeps:** the BP1a backend, with the named changes in section 3.
- **Renumbering:** Fill was called "BP2" in `task-bp1-blueprint-builder.md`. Fill is now **BP3**.
- **PR #84 (CB1, old builder tabs):** not touched.

## 1. What

One Blueprint screen per contract, at the existing route `pages.contract-blueprint` (`/admin/contracts/{slug}/blueprint`). It has two tabs.

| Tab | What staff do |
|---|---|
| **This contract** (opens first) | A free canvas. Drag components on, move them, remove them. "+ New component" makes a card for this contract only; nothing is added to the library. Drag a field type onto a card to add a field for this contract only. Click a field to change it. A ready-made card also has **Settings**: its engine block's existing form (section 4). Undo. |
| **Components** | The shared library. A list of components on the left. The chosen component's fields show as a table, with "+ Add another field" and a type grid. Strapi style. |

**Words on screen:**
- A **component** is a named set of typed fields.
- The field types are Text, Pick list, Number, Money, Date, and Yes or no.
- **Laymen never draw a connection.** Connections come from plain questions in the field dialog:

| Field type | Question | Answers |
|---|---|---|
| Pick list | Where do the choices come from? | I'll type them · From another component › field |
| Number, Money, Yes or no | Is this the same for everyone? | Same for everyone · Different for each… › a pick list field |
| All types | Who fills this in? (new, see 3.3) | Southern Uniforms · The client admin · The person ordering |

- Dashed lines draw themselves from these answers. A click on a line opens its field.
- A card with fields added on this contract shows **Changed** and **Save to components**.
- **Help sits only behind ⓘ tooltips.** No helper notes, badges or jargon. The words "relation", "part", "block" and "engine" never show.

**Starting a new contract (owner, 16/12/2026). There are exactly two ways, and both open the same canvas:**
1. **Guided:** about five plain questions. The system then places most of the canvas: components, fields and connections.
2. **Custom:** a blank canvas, for experts.

Anything the questions do not cover is always done on the canvas. **"Like another contract"** is a shortcut under Guided, in an optional later slice (BP2e).

**Fill sits on top of the blueprint (BP3):** data, shop, checkout values, allowance amounts and approvers.

## 2. Who may use it

| Action | Permission (server checks it on every call) |
|---|---|
| Open the Blueprint screen (both tabs) | `ViewAny:Contract`, plus staff access to that contract, after MFA |
| Change the canvas: cards, "+ New component" (a contract-only card), fields, answers, card Settings, positions, Undo | `Update:Contract` |
| Change a shared component, or press Save to components | `Manage:BlockLibrary` plus `ViewAny:Contract`. Without them, the controls are hidden and the server refuses. |
| Create a contract (Guided or Custom) | `Create:Contract` (existing) |
| Like another contract (BP2e) | `Create:Contract`, plus staff access to the source contract |
| Client users, and staff without contract access | Refused (403 or 404) |

The page and each Livewire method check the permission again. Rule 1 applies: deny by default.

## 3. Data model

### 3.1 Mapping: canvas to the existing structures

| On screen | Stored as | Keep, extend or drop |
|---|---|---|
| A card | One `blueprint_block` entry in `contract_parts.blocks` | **Keep.** The store, versions, publish, rollback and audit stay as they are. |
| A ready-made card's behaviour | The engine block in the same part, for example `allowance` | **Keep.** The card binds to it by `data.component` (new). |
| A card's fields | `data.fields[]` | **Extend:** `engine`, `own`, `from` and `vary_by` (3.3) |
| "Changed" marker | `fields[].own = true` | **New** |
| "From another component › field" | `fields[].from = {block, field}` on a Pick list | **Replaces** the `relation` field type |
| "Different for each… › field" | `fields[].vary_by = {block, field}` on Number, Money, Yes or no | **Replaces** the `relation` field type |
| Dashed lines | Computed from `from` and `vary_by`. Not stored. | n/a |
| Card positions | New table `contract_canvas_layouts` (3.4) | **New** |
| Components tab, saved components | `library_blocks` and `library_block_versions` | **Keep.** One nullable column is added (3.5). |
| Components tab, ready-made components | `ComponentCatalogue` in code (section 4) | **New.** It is not stored as rows, as in BP1. |
| The nine fixed parts | `contract_parts.part` | **Kept as an internal grouping only.** They never show on screen. |
| The `relation` type, its kinds (1→1, 1→∞, ∞↔∞) and the relation dialog | n/a | **Dropped.** BP1a is not merged, so no live data uses them. |

### 3.2 Why the parts stay (hidden)

- `ContractVersions`, `ContractSnapshot`, `ContractPublisher`, `CheckoutFields` and the stale token all read parts. Removing them would rewrite working code (reuse rule).
- **Part of a ready-made card:** its engine block's `part()`.
- **Part of a custom card:** always Ordering, one hidden group (Fable, KISS). The part is internal, and `customFields()` reads every part. Revisit this only if a real contract hits the limit.
- **The limits stay:** 20 blocks and 30 own fields in each part. The canvas shows the refusal in plain words.

### 3.2a Existing contracts (cards for blocks saved before BP2)

- Existing drafts and frozen snapshots hold engine blocks with no card. **They stay valid.**
- **On read, the page derives a card** for each engine block that the catalogue maps and that has no card yet. A derived card is shown only and is not stored, so a viewer without `Update:Contract` never writes.
- **The first change by an editor stores the derived cards** in the same outer save (6a), with their default positions.
- Frozen versions are never rewritten. Rollback restores them as they are, with no cards. The page derives the cards again.
- **Derived Allowance card, `vary_by`:**

  | Live rules use | Derived answer |
  |---|---|
  | No dimension | Same for everyone |
  | Exactly one dimension | Different for each of that dimension, copied from the live rules. It points at the matching Staff details list, or at Sites › Site name. |
  | Two or more dimensions | `vary_by: {"set_in": "allowance_setup"}`, the stored form of "Different for each… (set in Allowance set-up)". It is read-only on the card. The `set_in` value accepts only `allowance_setup`. |

- **Derived Staff details card:**
  - A list that is empty in `StaffDetailsBlock` (today it is "not active yet") becomes a Pick list with no choices.
  - The card shows the ⓘ "No choices yet".
  - The field still exists, so `vary_by` can point at it.

### 3.3 Field shape (`BlueprintBlock::rules()` and the snapshot's strict arm)

| Key | Rule |
|---|---|
| `key`, `label`, `type`, `required`, `choices`, `unit` | As BP1a. The type is `text`, `choice`, `number` (with `unit: cents` for Money), `date` or `yes_no`. `relation` is removed. |
| `filled_by` | Required. The dialog asks "Who fills this in?". The default comes from the component. |
| `shows_on` | The default comes from the component. It shows under an ⓘ "Where it shows" control. |
| `engine` | Nullable. A catalogue field key, for example `items_per_year`. Set only by the server. The browser cannot set or remove it. An engine field cannot be removed or change type. |
| `own` | Boolean. True when the field was added on this contract after the card came from the library. |
| `from` | Only on `choice`. `{block, field}`. The source is a Pick list with typed choices, or an engine-backed list (section 4). A Text source arrives with Fill (BP3). |
| `vary_by` | Only on `number`, `number` with cents, or `yes_no`. Either `{block, field}`, whose target is a `choice` field or an engine-backed list, or `{set_in: "allowance_setup"}`, only on the Allowance engine field (3.2a). |

**Block data:** `name`, `icon`, `source` (as BP1a), and `component` (nullable: a catalogue key). There is at most one card per singleton engine block.

### 3.4 `contract_canvas_layouts` (new)

| Column | Notes |
|---|---|
| `id`, `contract_id` (unique, foreign key, NOT NULL), `cards` (jsonb `{block_key: {x, y}}`), timestamps | Global contract scope. Audited (owen-it). |

- At most 200 entries. `x` and `y` are integers from 0 to 20 000.
- On read, keys that are not in the contract are dropped (a removed card).
- **On write, an unknown key is refused,** not dropped. A new card's position uses a `tmp:<n>` reference, which `saveMany()` remaps (6a).
- **A save changes only the card that moved,** under a row lock. Two editors who move different cards never overwrite each other.
- **It is not in the snapshot.** A layout is not contract behaviour, so moving a card never changes the stale token of a part.
- **A card with no position is placed in the next free slot,** for example after Guided or a keyboard add.

### 3.5 Library change

- New migration: `library_blocks.component` (nullable string, a catalogue key). Saving a changed ready-made card stores its extra fields as a version of the library row for that component.
- **Library fields store connections by name,** for example `from: {component: "Sites", field: "Site name"}`. They never store contract keys or choices.
- **On add, `BlockLibrary::entry()` resolves the names** to keys, but only for components already on this canvas. Otherwise the answer falls back to "I'll type them" or "Same for everyone".

### 3.6 Engine checks (contract-wide, under the contract lock)

`BlueprintRelations` becomes `BlueprintConnections`. It keeps the BP1a checks and runs in the same places: `ContractParts::save()` and the publisher's `recheckAcrossBlocks()`.

| Check | Refusal (plain words) |
|---|---|
| The `from` or `vary_by` target exists in **this** contract | "This answer points at a field that isn't in this contract." |
| The target type is allowed (3.3) | "Choices can come only from a pick list or a list like Sites." |
| No field points at its own card, and there is no circle | As BP1a |
| A field that another field uses cannot be removed | "“Employment type” is used by “Allowance › Items per year”. Change that answer first." |
| An engine `vary_by` is one the engine supports (section 4) | "Allowance can be different for each Department, Employment type, Job title or Site only." |
| **One way only, card to block:** a card with `component` needs its engine block in the same part | "“Allowance” has lost its settings. Undo, or remove the card." An engine block with no card is valid (3.2a). This check never refuses an existing draft, publish or rollback. |
| Allowance drift (4.1) | Runs at publish and in the "Before it can go live" panel. It is skipped on rollback: rules are live data, not part of a snapshot. |

## 4. Ready-made components → engine blocks (`ComponentCatalogue`)

`App\ContractEngine\Components\ComponentCatalogue` is the mapping table. It holds one entry per ready-made component:
- the engine block type;
- its locked engine fields;
- default `filled_by` and `shows_on`;
- the engine-backed lists it offers as sources;
- valid default engine data.

Engine behaviour stays in the existing `Block` classes and services, unchanged.

| Component | Engine block / service | Engine fields on the card | Lists it offers as a source |
|---|---|---|---|
| Staff details | `StaffDetailsBlock` | Department, Job title, Employment type (Pick list) | Its three lists. The choices are stored only in the engine block's data. |
| Sites | `BranchesBlock`, `StructureLimitsBlock`, `accounts` | Site name (Text), Address (Text) | Site name (the contract's accounts) |
| Allowance | `AllowanceBlock`, `AllowanceRules` | Items per year (Number, a declaration only: see 4.1), Money per year (reserved, disabled "Coming later") | n/a. `vary_by` maps to the rule dimensions `department`, `employment_type`, `job_role` and `account_id`. |
| Who pays | `WhoPaysBlock` | Who pays (Pick list, fixed choices from `MODELS`) | n/a |
| Approval | `ApprovalBlock` | Who approves (Pick list, fixed choices from `MODES`) | n/a |
| Who can order | `WhoCanOrderBlock` | Who places orders (Pick list) | n/a |
| Delivery | `DeliveryBlock`, `FreightBlock` | Deliver to (Pick list), Freight (Pick list: "Free freight" and "Included in the item price". The charged choices show as disabled "Coming later", because the publisher refuses them today.) | n/a |
| Returns | `ReturnsBlock` | Days to return (Number), Reasons (Pick list) | Reasons |
| Invoices | `InvoiceScheduleBlock` | How often (Pick list), Send to (Text) | n/a |
| Embroidery | `DecorationBlock` | A disabled "Coming later" palette item in BP2 (Fable). It cannot be placed. | n/a |
| Cost centre | None: a plain checkout field (`customFields()`) | Code (Pick list, filled by the person ordering) | Code |

**Rules:**
- **Engine settings are written only through the existing block `rules()`.** When a dialog changes an engine field, for example Staff details choices, the server writes the paired engine block in the same save, under the same lock.
- **Engine fields never reach checkout.** `customFields()` skips any field with `engine` set.
- **Money allowance:**
  - The catalogue reserves the engine field `money_per_year`. The card shows it as a disabled "Coming later" placeholder.
  - Today `allowance_rules` holds `quantity` only. The owner wants money allowances too (16/12/2026).
  - They get their own money-reviewed task, "Money allowances (ledger and payer split)", in `TASKS.md`. It is scheduled before BP3 Fill completes.
- **Settings (the rest of each engine block):**
  - A card shows only some of its block's settings as fields. For example, AllowanceBlock also has `period_months`, `reset_basis`, `fixed_reset_date` and `cover_days`.
  - Until BP3, staff edit every setting through the card's **Settings** button. It opens that block's existing Filament form (`Block::schema()`) in a dialog on the canvas, and saves through `ContractParts::save()`, as today. No form is rebuilt.
  - The behind-the-scenes blocks (next point) use the same dialog, from a header button: **Contract basics**.
- **Behind the scenes, never on the canvas:** Client details, Contract dates, Help contact, Access ceiling and Products. These are created at contract creation as they are today. They are edited in **Contract basics** on the Blueprint screen, and products stay in the Catalogue. Slice BP2a confirms where each one is created today.
- **Required engine blocks** (Who pays, Approval, Who can order, Delivery, Returns, Invoices) have a locked ✕, with the ⓘ "Every contract needs this."

### 4.1 Allowance: what the card reads and writes

The amounts live in `allowance_rules`. Each rule holds a group, a kind (starter or replacement), a quantity and optional dimensions. These are live tables, not the draft, and they stay that way.

| Card part | Reads | Writes |
|---|---|---|
| Items per year (field) | Nothing. It is a declaration: "this contract counts items". It holds no number. | Nothing in `allowance_rules` |
| Its answer "Same for everyone" or "Different for each X" (`vary_by`) | The draft card | Only the draft card. X must be Staff details › Department, Job title or Employment type, or Sites › Site name. |
| "Set amounts" link on the card | n/a | Opens the existing Allowance set-up screen of this contract. Groups, kinds and quantities are saved there through `AllowanceRules::saveRules()`, unchanged, until Fill (BP3). |
| Settings | `AllowanceBlock` data | `period_months`, `reset_basis`, `fixed_reset_date` and `cover_days`, through the block's form |

**Drift between the card and the real rules is refused at publish.** The check also shows in the "Before it can go live" panel.

| Card says | Refused when |
|---|---|
| Same for everyone | Any rule sets a dimension: "Allowance is the same for everyone, but Allowance set-up has amounts for each employment type. Change one of them." |
| Different for each X | A rule sets a dimension other than X, or a rule's X value is not a choice of that list. A choice with no rule is allowed: the engine's existing default-rule behaviour is unchanged. |

- `saveRules()` is not changed. Live balances are therefore never blocked by a draft answer.
- **No stored Allowance card means no drift check.** A derived card is never checked, so existing contracts publish exactly as today.
- **An empty target list means no "value is a choice" check.** If the Staff details list for X has no choices, a rule's X value is not refused, so existing rule values stay valid. Only the "other dimension" check runs.
- **`set_in: allowance_setup`** (rules with two or more dimensions): no dimension check runs. Only the "value is a choice" check runs, for each dimension whose list has choices.

## 5. Starting a contract

| Way | What happens |
|---|---|
| **Guided** (the default button) | Up to five questions (below). One server action, `CanvasStarter::guided($answers)`, places the cards with valid engine defaults, the fields, the connections and the positions, in one all-or-nothing save (6a). Then the canvas opens. |
| **Custom** | A blank canvas. The publish check (section 6) lists what the contract still needs, for example "Add Who pays". |
| **Like another contract** (BP2e, optional, under Guided) | Copies the source's cards, fields, connections and positions, with new keys. `from` and `vary_by` keys are remapped. Typed choices and all data are left out, as in save back. |

**Guided questions:** plain words, each with an ⓘ.

| Question | Answers | Placed on the canvas |
|---|---|---|
| Who pays for uniforms? | The company · The person · The company up to an allowance, the person pays the rest | Who pays (+ Allowance) |
| Do people get a yearly allowance? | No · Yes, a number of items · Money (Coming later) | Allowance |
| Is the allowance the same for everyone? | Same · Different for each employment type, department, job title or site | Staff details, and Allowance › Items per year with `vary_by` |
| Does the client have more than one site? | One place · Several sites | Sites, and Staff details › Site with `from` Sites › Site name |
| Do orders need approval? | No · The client admin · Southern Uniforms · Both · Only past the allowance | Approval |

**Rules for the questions (Fable, acting for the owner):**
- Questions 2 and 3 show only when the answer to question 1 is "The company up to an allowance".
- "Only past the allowance" is offered only when there is an allowance. This matches the publisher's existing rule.
- **Defaults:** the company pays up to an allowance; items; same for everyone; one place; Southern Uniforms approves.
- Delivery, Returns, Invoices and Who can order are always placed, with defaults.

## 6. Live-contract safety

| Topic | Decision |
|---|---|
| Editing a published contract | Every change goes to the draft (`contract_parts`). The live version stays frozen until the existing publish dialog runs. |
| Completeness | The canvas shows a "Before it can go live" panel, using `ContractPublisher::missing()` and `blockers()` as they are today. Messages use component names. |
| Publish check | `recheckAcrossBlocks()` runs `BlueprintConnections` and the catalogue binding check. Rollback runs them on the frozen snapshot (`recheckFrozen`). |
| Two editors | A change to one part saves through `ContractParts::save()`, with that part's stale token, under the contract lock. A change to several parts uses 6a. A refusal says: "Someone else changed this. Reload to see their change." Position saves merge per card (3.4). |
| Existing contracts | Cards are derived on read and stored on the first change (3.2a). The binding check is one-way (3.6), so existing drafts, publish and rollback are never refused for a missing card. |
| Field data in use | Orders keep a copy of each label. Guards for Fill data in use arrive with BP3. Before Fill, there is nothing to guard. |
| Audit | `contract_parts` (existing), `contract_canvas_layouts` and `library_blocks` are audited. `library_block_versions` is append-only. A save happens on Save in the dialog, on drop and on remove. It never happens per key press. |
| Undo | Covers this screen's own actions in this session, up to 50 steps. Each Undo sends the opposite change as a normal save, with the current token, so it can be refused. Save to components cannot be undone: it adds a library version. Its step shows "Can't undo: saved to components". |

### 6a. One save for several parts

Guided, storing derived cards, Like another contract, and an Undo that spans parts all change several parts plus the layout. They use a new method, `ContractParts::saveMany(array $changes, array $layout, Staff $by)`:
- `$changes` is `part => [blocks, loaded token]`. There is one token for each part.
- **One outer `DB::transaction`:** the permission is re-read, the contract row is locked once, and each changed part is locked in part order.
- Every token is checked first. **One stale token refuses the whole save.**
- Each part is normalised by the registry, with the same `blueprint: true` rules as `save()`. The shared per-part code is extracted from `save()`, not copied.
- `BlueprintConnections` and the binding check run once, on the final state of all parts.
- The layout entries are written last, in the same transaction.

**Temporary references for new cards and fields.** `BlockRegistry::claim()` mints the keys inside `normalise()`, and it refuses any key that the part does not already hold. A caller therefore cannot name a new key before the save. So:
- A new card or field in `$changes` carries `ref: "tmp:<n>"` and no key. `<n>` is an integer from 1 to 500, unique within one call.
- `$layout` and every `from` or `vary_by` in the same call may name a `tmp:<n>` instead of a key.
- **Under the lock**, after `normalise()` mints the keys, the server builds a map from each `tmp:<n>` to its minted key. It then rewrites `from`, `vary_by` and the layout keys from that map. The connection checks run, and only then is anything written.
- **Refusals (the whole save rolls back):** a `tmp:<n>` that is used but never defined, one that is defined twice, or a `tmp:` reference in single-part `save()`.
- `ref` is removed before storage. It never reaches a snapshot or the audit.
- The single-card canvas path is the same: "+ New component" sends a ref together with its position.
- Guided, derived cards and Like another contract all use this.
- **All or nothing:** any refusal rolls back every part and the layout. Audit rows are written only for what commits.
- `save()` stays the path for a single part, and its behaviour is unchanged.

## 7. Security

| Risk | Guard | Test |
|---|---|---|
| A permission is missing on a method | Each Livewire method calls `requireUpdate()` or `requireLibrary()`. Each page has `canAccess()`. | Both directions, every method |
| Another contract's data | `ContractContext` middleware and global scopes. Keys are resolved only inside the locked contract. | Contract A staff with contract B's slug, block keys or field keys: refused |
| `from` or `vary_by` points at another contract | The target must exist in the same contract, under the lock (3.6) | A forged key from contract B: refused |
| Library leaks client data | Save back keeps names and types only. Connections are stored by name; choices are left out. | Strip test |
| Like another contract reads a contract without access | Staff access to the source is checked, and the source is read in its own context | Refused without access |
| Oversized input | Name and label 60 characters, 50 choices, 30 fields and 20 blocks per part, 200 positions, coordinates 0 to 20 000, control characters stripped (`Block::strip`) | Boundary tests |
| Script in labels | Blade `{{ }}`, Alpine `x-text`, SVG `textContent`. Never `innerHTML` (the mock uses it; the build must not). | `<script>` label shows as text in the canvas, a line label and the Components table |
| The browser sends `engine` or `component` | The server drops both, and sets them only from the catalogue | Forged `engine` ignored, an engine field cannot be removed |

## 8. Frontend approach

- **One Livewire page with two tabs.** The server sends one view model: cards, fields, positions, edges and permissions. Blade passes it with `@js()`, which escapes it.
- **Alpine canvas, built small, as in the mock:**
  - pointer events to drag cards and palette items;
  - an SVG layer for the dashed lines, computed from field row positions;
  - a drop on a card opens the field dialog.
- **Dialogs are Filament Actions** (Livewire modals): the type grid; the field dialog with Name and the plain questions (Radio, Select, Textarea); remove. Validation runs on the server through the block rules. Livewire has no Form Request, so the rules class is shared, as in BP1.
- **Components tab:** a list, the field table, "+ Add another field" (type grid, then the same field dialog), and remove a field.
- **Keyboard and accessibility:**
  - Every palette item has "Add to contract" (Enter), which places it in the next free slot.
  - Each card has "+ Add field" and a ✕ button.
  - A focused card moves with the arrow keys, 16 px a step. It saves when the key is released.
  - Each field row also shows its connection as text, for example "choices from Sites › Site name", so the lines are not the only cue.
  - Buttons and lines carry ARIA labels.
  - Focus moves into a dialog and back out again.
  - Motion is turned off when the user asks for reduced motion.

**Packages checked first (npm registry, 16/12/2026):**

| Package | Licence | Last release | Verdict |
|---|---|---|---|
| drawflow 0.0.60 | MIT | 03/09/2024 | No. More than 2 years old. It renders node HTML with `innerHTML`, and users draw the links. We want answer-driven lines. |
| @jsplumb/browser-ui 6.2.10 | MIT or GPL-2.0 | 14/07/2023 | No. Stale. |
| leader-line-new 1.1.9 | MIT | 28/07/2020 | No. Stale. |
| rete 2.0.6 | MIT | 30/06/2025 | No. It needs a React, Vue, Angular or Lit render plugin. Too heavy. |
| @xyflow/system 1.0.2 | MIT | 10/12/2026 | **Candidate, only if pan and zoom are needed later.** It is the framework-free core of React Flow and Svelte Flow, and it depends on d3-drag and d3-zoom. It needs a rule 7 review first. Not used in BP2 (YAGNI). |

**Decision:** build small, with Alpine, which Livewire already ships. No new package. A browser-test package (for screenshots against the mock) is also a rule 7 candidate. Until it is approved, the walk is done by hand with screenshots on the pull request.

## 9. What BP1b code goes

| Item | Fate |
|---|---|
| `app/Filament/Staff/Pages/ContractBlueprint.php` (970 lines) | Rewritten as the two-tab canvas page. The same class, route and manifest entry. |
| `resources/views/filament/staff/blueprint/*` (6 views) | Replaced by canvas, components, field-dialog and start views |
| `tests/Feature/Blueprint/BlueprintPageTest.php` | Rewritten for the canvas |
| `docs/features/task-bp1b-blueprint-page.md` | Replaced by `task-bp2-contract-canvas.md` |
| `BlueprintBlock`, `BlueprintRelations`, `BlockLibrary`, `ContractSnapshot` blueprint arm, `BlockRegistry` | Kept and changed as in section 3 |
| `ContractParts::save(blueprint:)`, the old picker filter, `keepStoredBlueprint` | Kept unchanged |
| BP1c (library page) | Dropped. The Components tab replaces it. |
| PR #84 | Not touched |

**The old builder (`ContractBuilder`) when BP2b ships.** The owner wants one contract area, so only one editor of the same blocks may be in the navigation.

| Every use of the old builder (a full grep of `app`, `resources` and `routes` on 16/12/2026; line numbers are approximate) | From BP2b |
|---|---|
| `ContractHub` line 151: an old numeric contract address redirects (301) to the builder | Redirects to the Blueprint |
| `ContractHub` lines 313 and 314: the header action, shown only to people who can open the builder | Opens the Blueprint. Visible with `ContractBlueprint::canAccess()`. |
| `ContractHub` line 375: the End action's `authorize` uses `ContractBuilder::canAccess()` | **Must keep working for the same people.** It uses `ContractBlueprint::canEditBasics()`. This new method makes exactly the check that `ContractBuilder::canAccess()` makes today, moved, not changed. A test in both directions proves that "End on a later date" still works and is still refused for the same roles. |
| `ContractHub` line 380: the End action redirects to the builder's `basic_info` tab | Redirects to the Blueprint with `?basics=dates`, which opens Contract basics at the contract dates |
| `ContractHub` line 549: `rulesUrl` | The Blueprint URL, or null without access |
| `ContractSetup` line 287: the "Open the builder" step | "Open the blueprint" goes to the Blueprint, or null without access |
| `ContractSetup` line 295: `builderUrl` | The Blueprint URL, or null without access |
| `ContractSetup` line 322: `partFixUrl($part)` | The Blueprint with `?focus=<part>`. This opens the card of the part's missing block, or Contract basics for a behind-the-scenes block. |
| `PublishesContract` line 169: `partFixUrl($part)`. It is **unguarded today**, so it would link to a 404. | The same Blueprint `?focus=<part>` URL, guarded by `ContractBlueprint::canAccess()`. Without access, the reason shows as plain text with no link. One shared helper serves `ContractSetup` and `PublishesContract`. |
| `ContractVersionHistory` lines 70 and 71: the header action to the builder | Opens the Blueprint. Visible with `ContractBlueprint::canAccess()`. |
| `ManagesContractAccounts` line 216: `limitsUrl` (Structure and limits) | The Blueprint with `?focus=people_accounts`, which opens the Sites card's Settings (`StructureLimitsBlock`) |
| `app/Features/contracts.php` line 18: the manifest entry | Kept until BP3 deletes the page |
| The old builder page itself | `ContractBuilder::canAccess()` returns false, so the route answers 404. Its file, its manifest entry and its own tests (for example `BuilderScreensTest` and `BuilderFocusTest`) are deleted in BP3, when Fill replaces its last uses. Each change is a lead-owned edit, with tests in both directions. |

**The grep is repeated in BP2b.** A test asserts that no route or view in `app` or `resources` links to `pages.contract-builder` any longer.
| `save(blueprint: false)`, `keepStoredBlueprint` and `pickerFor()` | Kept. `ContractSetup::saveClient()` and `DemoSeeder` still use the old path. |

- Every setting that the old builder edits stays editable: on the card's Settings, in Contract basics, or in Allowance set-up.
- BP2b's acceptance walk checks this, block by block.

## 10. Slices (one at a time, each shippable)

| Slice | Content | Done when |
|---|---|---|
| **BP2a** | Backend: the field shape (3.3); `BlueprintConnections` with the one-way binding check; `ComponentCatalogue` with engine sync and derived cards; the allowance drift check (4.1); `ContractParts::saveMany()`; `contract_canvas_layouts`; the `library_blocks.component` migration; snapshot and `customFields()` changes | Backend tests green |
| **BP2b** | The This contract tab: palette, cards, "+ New component", drag and keyboard, positions, field dialog with plain questions, lines, remove, Undo, card Settings, Contract basics, the "Before it can go live" panel. Replaces BP1b. Moves the hub links and closes the old builder (section 9). | Page tests plus a manual walk against the mock |
| **BP2c** | The Components tab: list, field table, add or remove a field, Save to components, versions, a "newer version" disabled placeholder | Library tests plus a walk |
| **BP2d** | New contract: the Guided or Custom choice, `CanvasStarter`, the real-path journey test | Journey test green |
| **BP2e** (optional, later) | Like another contract | Copy and two-client tests |
| **BP3** | Fill (planned separately) | n/a |

**Save to components and versions (BP2c):**
- Copy on add stays.
- Contracts already using a component never change when the library changes.
- A newer version shows as a disabled "Coming later" update placeholder, as in BP1.
- Save to components clears `own` and records the new `source.version`.

## 11. Tests (written first)

- **Permissions, both directions:**
  - open: staff with access pass; staff without access, staff without `ViewAny:Contract`, and client users are refused;
  - every canvas method: `Update:Contract` passes; without it, refused;
  - Components edits and Save to components: `Manage:BlockLibrary` passes; without it, refused and hidden;
  - Guided and Custom: `Create:Contract`.
- **Two-client tests:**
  - contract B's slug, block keys, field keys and layout entries are refused from contract A, for read, update and remove;
  - a `from` or `vary_by` pointing into contract B is refused;
  - Like another contract without access to the source is refused.
- **Connections:** valid `from` and `vary_by`; wrong type; self; circle; removing a used field (the refusal names the user); an engine `vary_by` outside the four dimensions.
- **Engine binding:** an engine field cannot be removed, retyped or forged; Staff details choices write the engine block; the old builder cannot remove a bound engine block; engine fields never reach checkout.
- **Existing contracts:**
  - a draft with engine blocks and no cards opens with derived cards and writes nothing for a viewer;
  - the editor's first change stores them;
  - publish, and rollback to a version with no cards, both succeed.
- **saveMany:**
  - one stale token among several parts refuses everything (no part, layout or audit row changes);
  - Guided is all or nothing;
  - `tmp:<n>` references in `from`, `vary_by` and the layout resolve to the minted keys;
  - a reference that is undefined or defined twice, or a `tmp:` reference in `save()`, is refused;
  - an unknown key in a layout write is refused;
  - `ref` is never stored.
- **Derived cards from existing data:**
  - rules with no dimension give Same for everyone;
  - rules with one dimension give that dimension, copied;
  - rules with two or more dimensions give `set_in`;
  - with no stored card, there is no drift check;
  - an empty Staff details list does not refuse existing rule values.
- **Old builder links:** every row in section 9; the End action works for, and is refused for, the same roles as before; `partFixUrl` has no link without access; a grep test finds no link to `pages.contract-builder`.
- **Allowance drift:**
  - "same for everyone" with an employment-type rule: publish refused;
  - "different for each employment type" with a department rule, or a value outside the list: refused;
  - matching rules: publish passes;
  - `saveRules()` behaviour is unchanged (regression).
- **Old builder (BP2b):** the hub links go to the Blueprint; the old builder route answers 404 for every role; every old setting can still be edited from the canvas, Contract basics or Allowance set-up.
- **Guided rules:** questions 2 and 3 are hidden unless there is an allowance; "only past the allowance" is refused without one.
- **Layout:** two editors move different cards and both moves stay; out-of-range coordinates and unknown keys are refused or dropped; audited.
- **Library:** copy on add issues new keys; a library change leaves contracts unchanged; save back strips choices and stores connections by name; resolve on add; append-only versions.
- **Concurrency:** two tabs on one part, so the second save is refused; Undo after someone else's change is refused.
- **Escaping:** a `<script>` label renders as text in the card, the line label and the Components table.
- **Publish and rollback** re-check connections and bindings.
- **Real-path journey (BP2d), with no helpers that skip the real path:**
  1. Create a contract with Guided: the company pays up to an allowance; items; different for each employment type; several sites; approval only past the allowance.
  2. Check the canvas: Staff details, Sites, Allowance (Items per year `vary_by` Employment type), Who pays and Approval.
  3. Set Employment type choices Full time and Casual through the field dialog.
  4. Set the allowance rules through `AllowanceRules`: Full time 5, Casual 2.
  5. Add products, a main admin and a site. Publish through `ContractPublisher`.
  6. A Casual person checks out 3 items. 2 are covered by the allowance, and the person pays for 1. A Full time person checks out 3 items, all covered.
  7. Remove "Employment type" on the canvas, and it is refused while the allowance uses it.
- Pint, Larastan, `composer audit`, the secret scan, and `docs/features/task-bp2-contract-canvas.md` for every button.

## 12. Risks

| Risk | Guard |
|---|---|
| Card and engine block drift apart | One save writes both, under the contract lock. The binding check runs on save and on publish. |
| Laymen still find it hard | Guided places most cards. Only plain questions, ⓘ help and the owner's mock. Walk against the mock before "done". |
| Custom cards fill the Ordering part (30 fields) | A plain refusal. Revisit only if a real contract hits the limit (Fable decision). |
| The canvas answer and the live allowance rules disagree | Drift check at publish (4.1) |
| Two editors of the same blocks | The old builder is closed when BP2b ships (section 9) |
| `from` with a Text source has no values before Fill | It is not offered until BP3 (3.3) |
| Money allowance expected now | The placeholder is visible. It needs its own task (the owner's 16/12/2026 decision). |
| Rewriting BP1b loses working parts | Backend kept. Only the page and views are replaced, and the save path is unchanged. |
| Canvas performance with many cards | Bounded by the limits (at most about 180 cards). Lines are redrawn only on move. |

## 13. Open questions

**For the owner:** none. The screen, the two start ways and money allowances are already decided.

**For Fable:** none left. The first review settled all three (section 14).

## 14. Review record

- **16/12/2026:** plan written.
- **16/12/2026, Fable review 1: CHANGES NEEDED.** All six fixes are applied:
  1. The binding check is one-way, card to block. Cards for existing contracts are derived on read and stored on the first change. Publish and rollback of drafts and snapshots with no cards are never refused (3.2a, 3.6, section 6).
  2. Allowance is defined exactly. Items per year is a declaration only. `vary_by` is a draft answer. The amounts stay in the live `allowance_rules` through Allowance set-up. Drift is refused at publish (4.1).
  3. The rest of each engine block is edited through the card's Settings, which reuses the block's own form, and through Contract basics, until BP3 (section 4).
  4. Saves across several parts use `ContractParts::saveMany()`: one outer transaction, one token for each part, all or nothing (6a).
  5. The old builder is closed when BP2b ships. The hub links move to the Blueprint, and the route answers 404. The file is deleted in BP3 (section 9).
  6. "+ New component" on the canvas makes a contract-only card under `Update:Contract` (sections 1 and 2).
- **Decisions by Fable, acting for the owner:**
  - **Guided:** keep the five questions. Questions 2 and 3 show only with an allowance. "Only past the allowance" is offered only with an allowance. Defaults: allowance, items, same for everyone, one place, Southern Uniforms approves.
  - **Custom components:** one hidden group, Ordering (KISS). Revisit only if a real contract hits the limit.
  - **Embroidery:** a disabled "Coming later" palette item. **Freight** stays inside Delivery with the two publishable choices. The charged choices are disabled.
  - **Money allowances:** a placeholder is acceptable in BP2. The Money field is reserved in the catalogue. The separate task "Money allowances (ledger and payer split)" is added to `TASKS.md`, before BP3 Fill completes (lead's OK for that row).
- **16/12/2026, Opus review 2: CHANGES NEEDED.** Fixes 3 and 6 of review 1 were confirmed, and no new security hole was found. Its three fixes are applied:
  1. **Temporary `tmp:<n>` references** let one `saveMany()` name new cards and fields in `from`, `vary_by` and the layout. They are remapped to the minted keys under the lock, before anything is written. A reference that is undefined or defined twice is refused. A layout write with an unknown key is refused, not dropped (3.4, 6a). The `ref` is stripped before `normalise()`, so `claim()` never sees it as a key. Third review (Sonnet, 16/12/2026): APPROVE.
  2. **Derived cards:**
     - The Allowance `vary_by` is copied from the live rules when they use one dimension.
     - With two or more dimensions, it is stored as `{set_in: "allowance_setup"}`.
     - There is no drift check while no card is stored.
     - An empty Staff details list does not refuse existing rule values (3.2a, 3.3, 4.1).
  3. **Every use of the old builder is listed with its replacement,** after a full grep. This adds ContractSetup, ContractVersionHistory, PublishesContract (now guarded), ManagesContractAccounts and ContractHub's old-address redirect. The End action's `authorize` moves unchanged to `ContractBlueprint::canEditBasics()`, with a test in both directions (section 9).

### 14.x Owner decision 16/12/2026: blueprint edits need a permission and MFA

- **Permission:** every write that touches a contract's blueprint needs a new permission, `Edit:ContractBlueprint`, which only a super admin grants. It covers card, field, connection and layout saves, `save()` and `saveMany()` with blueprint entries, Guided and Custom start, "+ New component", and remove. It comes in addition to `Update:Contract`. "Save to components" and Components-tab edits also need `Manage:BlockLibrary`. Reading the canvas needs only `View:Contract`.
- **MFA:** once per editing session. "Edit blueprint" asks for a fresh code through the existing `StepUp`, under a new action `blueprint.edit` bound to the contract. That grant is reusable for 15 minutes for that contract only, unlike the single-use grants. It is bound to the session, guard, principal and contract. It is never extended silently: when it expires, the canvas locks and asks again. The server checks the grant on every write, so an expired or missing grant is refused with a plain message. Grant and refusal are audited, as today.
- **Tests:** both directions for the permission. A write without a grant is refused. A grant for contract A refuses on contract B. An expired grant is refused. Another session's grant is refused.
- **Slice:** the backend check lands as a BP2a follow-up, before BP2b. The unlock button and the lock state land in BP2b.
- **Also recorded:** commit 181732c ("TASKS: LR…") also holds the BP2a review fixes. My `git commit -a` swept them in by mistake.

### 14.y Owner decisions, 16/12/2026 (late): Strapi layout, one component set, where-used and locks

- **Layout:** the canvas is replaced by the owner-approved Strapi Content-Type Builder layout, mock `/Users/mahesh/Public/www/blueprint-mock/contract-builder-strapi.html`.
  - **Left:** Contracts + and Components +, grouped by stage.
  - **Main:** the contract's components in flow order (Client and contract, Admin account, People, Products and prices, Ordering rules, Payment, Delivery, Returns, Invoicing). Each row has a drag handle, ✎ and trash. There is one "+ Add a component" (it appends at the end); you drag to reorder.
  - **✎** opens one editor: the name, the fields, and a single "+ Add field" that opens Strapi's type grid, then the Basic and Advanced settings.
  - **No data entry** in the builder.
  - **Next:** research, then Figma, then the owner's yes, then build.
- **Field types** must cover every form field the site uses: Text, Long text, Number, Money, Date, Yes or no, Email, Phone, Pick list (one or many; dropdown, buttons or tick boxes), File upload, Colour, Relation and Component (repeatable).
  - File upload: accepted types from a safe list, never SVG, HTML or programs; a server-capped maximum size; one file or many; private storage; the real content checked.
  - Never Password.
- **One component set:** the components on existing contracts must be exactly the library's components. Add the missing Client details, Contract period, Main admin and Account structure, backed by the existing client, contract-dates and accounts/structure engine blocks. Map every existing contract's blocks onto them.
- **Super admin:**
  - "Where used" for each component.
  - Lock a component for one contract or for one staff user, so it can't be edited there.
  - Locks are audited, super admin only, and checked on the server for every write. Tests cover both directions.

- **TODO (owner, 16/12/2026; not built in BP2b):** "Where used" for each component, and locks (per contract or per staff user), as described above. MFA §14.x stays deferred.
