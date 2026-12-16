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
| **This contract** (opens first) | A free canvas. Drag components on, move them, remove them. Drag a field type onto a card to add a field for this contract only. Click a field to change it. Undo. |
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
| Change the canvas: cards, fields, answers, positions, Undo | `Update:Contract` |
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
- **Part of a custom card:** Ordering, as in BP1b. The part is internal, and `customFields()` reads every part.
- **The limits stay:** 20 blocks and 30 own fields in each part. The canvas shows the refusal in plain words.

### 3.3 Field shape (`BlueprintBlock::rules()` and the snapshot's strict arm)

| Key | Rule |
|---|---|
| `key`, `label`, `type`, `required`, `choices`, `unit` | As BP1a. The type is `text`, `choice`, `number` (with `unit: cents` for Money), `date` or `yes_no`. `relation` is removed. |
| `filled_by` | Required. The dialog asks "Who fills this in?". The default comes from the component. |
| `shows_on` | The default comes from the component. It shows under an ⓘ "Where it shows" control. |
| `engine` | Nullable. A catalogue field key, for example `items_per_year`. Set only by the server. The browser cannot set or remove it. An engine field cannot be removed or change type. |
| `own` | Boolean. True when the field was added on this contract after the card came from the library. |
| `from` | Only on `choice`. `{block, field}`. The source is a Pick list with typed choices, or an engine-backed list (section 4). A Text source arrives with Fill (BP3). |
| `vary_by` | Only on `number`, `number` with cents, or `yes_no`. The target is a `choice` field, or an engine-backed list. |

**Block data:** `name`, `icon`, `source` (as BP1a), and `component` (nullable: a catalogue key). There is at most one card per singleton engine block.

### 3.4 `contract_canvas_layouts` (new)

| Column | Notes |
|---|---|
| `id`, `contract_id` (unique, foreign key, NOT NULL), `cards` (jsonb `{block_key: {x, y}}`), timestamps | Global contract scope. Audited (owen-it). |

- At most 200 entries. `x` and `y` are integers from 0 to 20 000.
- Keys that are not in the contract are dropped on read and on write.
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
| A card's engine block exists, and the engine block keeps its card | The old builder cannot remove an engine block that a card binds to. |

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
| Allowance | `AllowanceBlock`, `AllowanceRules` | Items per year (Number), Resets (Pick list) | n/a. `vary_by` maps to the existing rule dimensions `department`, `employment_type`, `job_role` and `account_id`. |
| Who pays | `WhoPaysBlock` | Who pays (Pick list, fixed choices from `MODELS`) | n/a |
| Approval | `ApprovalBlock` | Who approves (Pick list, fixed choices from `MODES`) | n/a |
| Who can order | `WhoCanOrderBlock` | Who places orders (Pick list) | n/a |
| Delivery | `DeliveryBlock`, `FreightBlock` | Deliver to (Pick list), Freight (Pick list) | n/a |
| Returns | `ReturnsBlock` | Days to return (Number), Reasons (Pick list) | Reasons |
| Invoices | `InvoiceScheduleBlock` | How often (Pick list), Send to (Text) | n/a |
| Embroidery | `DecorationBlock` | Logo position (Pick list), Price (Money) | n/a |
| Cost centre | None: a plain checkout field (`customFields()`) | Code (Pick list, filled by the person ordering) | Code |

**Rules:**
- **Engine settings are written only through the existing block `rules()`.** When a dialog changes an engine field, for example Staff details choices, the server writes the paired engine block in the same save, under the same lock.
- **Engine fields never reach checkout.** `customFields()` skips any field with `engine` set.
- **Money allowance:** the Allowance card shows "Money per year" as a disabled "Coming later" placeholder. Today `allowance_rules` holds `quantity` only. The owner wants money allowances too (16/12/2026), and they get their own task.
- **Behind the scenes, never on the canvas:** Client details, Contract dates, Help contact, Access ceiling and Products. These are created at contract creation as they are today, and are edited on their own screens: Overview, Catalogue and Access. Slice BP2a confirms where each one is created today.
- **Required engine blocks** (Who pays, Approval, Who can order, Delivery, Returns, Invoices) have a locked ✕, with the ⓘ "Every contract needs this."

## 5. Starting a contract

| Way | What happens |
|---|---|
| **Guided** (the default button) | About five questions (below). One server action, `CanvasStarter::guided($answers)`, places the cards with valid engine defaults, the fields, the connections and the positions. Then the canvas opens. |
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

Delivery, Returns, Invoices and Who can order are always placed, with defaults. The publisher's existing rule (a person who pays for everything cannot have "only past the allowance") is checked on the answers too.

## 6. Live-contract safety

| Topic | Decision |
|---|---|
| Editing a published contract | Every change goes to the draft (`contract_parts`). The live version stays frozen until the existing publish dialog runs. |
| Completeness | The canvas shows a "Before it can go live" panel, using `ContractPublisher::missing()` and `blockers()` as they are today. Messages use component names. |
| Publish check | `recheckAcrossBlocks()` runs `BlueprintConnections` and the catalogue binding check. Rollback runs them on the frozen snapshot (`recheckFrozen`). |
| Two editors | Every card or field change saves through `ContractParts::save()`, with that part's stale token, under the contract lock. A refusal says: "Someone else changed this. Reload to see their change." Position saves merge per card (3.4). |
| Field data in use | Orders keep a copy of each label. Guards for Fill data in use arrive with BP3. Before Fill, there is nothing to guard. |
| Audit | `contract_parts` (existing), `contract_canvas_layouts` and `library_blocks` are audited. `library_block_versions` is append-only. A save happens on Save in the dialog, on drop and on remove. It never happens per key press. |
| Undo | Covers this screen's own actions in this session, up to 50 steps. Each Undo sends the opposite change as a normal save, with the current token, so it can be refused. Save to components cannot be undone: it adds a library version. Its step shows "Can't undo: saved to components". |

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

## 10. Slices (one at a time, each shippable)

| Slice | Content | Done when |
|---|---|---|
| **BP2a** | Backend: the field shape (3.3), `BlueprintConnections`, `ComponentCatalogue` with engine sync, `contract_canvas_layouts`, the `library_blocks.component` migration, snapshot and `customFields()` changes | Backend tests green |
| **BP2b** | The This contract tab: palette, cards, drag and keyboard, positions, field dialog with plain questions, lines, remove, Undo, the "Before it can go live" panel. Replaces BP1b. | Page tests plus a manual walk against the mock |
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
| Custom cards fill the Ordering part (30 fields) | A plain refusal. Fable can move custom cards to a less-used part later, if real contracts hit the limit. |
| `from` with a Text source has no values before Fill | It is not offered until BP3 (3.3) |
| Money allowance expected now | The placeholder is visible. It needs its own task (the owner's 16/12/2026 decision). |
| Rewriting BP1b loses working parts | Backend kept. Only the page and views are replaced, and the save path is unchanged. |
| Canvas performance with many cards | Bounded by the limits (at most about 180 cards). Lines are redrawn only on move. |

## 13. Open questions

**For the owner:** none. The screen, the two start ways and money allowances are already decided.

**For the Fable plan review to settle:**
1. The final list of guided questions (section 5) and their defaults.
2. The home part for custom cards: Ordering, or spread by who fills them in.
3. Whether Embroidery and Freight ship as ready-made components in BP2, or wait for Fill.

## 14. Review record

- 16/12/2026: plan written. A fresh Fable or Opus review is pending.
