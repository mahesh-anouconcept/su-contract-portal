# BP2b: The Blueprint canvas ("This contract")

The canvas is at `/admin/contract-builder/{slug}`, in its own menu item, "Contract builder" (owner decision 16/12/2026). The list of contracts to build is at `/admin/contract-builder`, with a "Build" link on each row and a disabled "+ New contract" (Coming later, BP2d). The back arrow returns to that list. It needs "See contracts" and access to the contract; it is not a tab of the contract hub. It replaces the BP1b page, which had nine fixed parts. It follows the owner-approved mock (`blueprint-mock/contract-canvas.html`). The plan is `docs/plans/task-bp2-contract-canvas.md`. The backend it calls is in `task-bp2a-canvas-backend.md`.

The browser sends ids and plain answers only. Each change is worked out on the server (`CanvasEdits`) and saved through `ContractParts::saveMany()`, which re-reads the permission, checks the stale tokens and the rules, and saves all or nothing. Everything on screen is set as text, never as HTML. Help sits behind ⓘ icons.

| Button or action | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| Open the page | The canvas: a palette, a dotted canvas of cards, lines drawn from the answers, and the header. A contract saved before BP2 shows a card for each ready-made block that has none. A viewer writes nothing. | One free screen for a contract's structure. | See contracts and staff access to that contract, after MFA. Client users are refused. | n/a | `BlueprintPageTest` (who can open, saved before the canvas) |
| COMPONENTS (drag, or Enter) | Puts a ready-made component on the canvas, with its settings. Drag it, or press Enter on it to place it in the next free spot. A second card for one component is refused. | Build the structure without code. | Change how a contract is set up. | Remove the card, or Undo. | `BlueprintPageTest` (adding components and cards) |
| + New component | Makes a card for this contract only. Nothing goes to the library. | A one-off component. | Same as above. | Remove the card, or Undo. | `BlueprintPageTest` |
| FIELDS (drag, or Enter) | Drag a field type onto a card, or use "Drop a field here" on the card, to add a field for this contract only. The field dialog opens. | Add a question to a component. | Same as above. | Remove the field, or Undo. | `BlueprintPageTest` (fields and their answers) |
| Field dialog: Name | The field's name. A built-in field keeps its name. | Plain labels. | Same as above. | Change it again. | `BlueprintPageTest` |
| Field dialog: Where do the choices come from? | A pick list takes typed choices ("I'll type them") or takes them from another component's field. The line draws itself. | Staff answer a plain question; nobody draws a connection. | Same as above. | Change the answer. | `BlueprintPageTest` |
| Field dialog: Is this the same for everyone? | A number, money or yes or no is the same for everyone, or different for each choice of a pick list. | Same. | Same as above. | Change the answer. | `BlueprintPageTest` |
| Field dialog: Save | Saves the field. A refusal shows its reason inside the dialog and saves nothing. | Say why a change is refused. | Same as above. | Undo. | `BlueprintPageTest` |
| Field dialog: Remove field | Removes a field you added. A built-in field, or one that another field uses, is refused with the reason. | Keep answers and built-in rules safe. | Same as above. | Undo. | `BlueprintPageTest` |
| Card header (drag, or arrow keys) | Moves the card. Only that card's place is stored, so two people who move different cards keep both moves. Arrow keys move 16 px and save when the key is released. | Layout is not contract behaviour. | Same as above. | Undo. | `BlueprintPageTest` (moving and removing cards, two people at once) |
| Card ✕ | Takes the card off the contract. A ready-made card goes with its settings. A component every contract needs shows a lock instead and is refused by the server. | Keep required settings. | Same as above. | Undo. | `BlueprintPageTest` |
| Click a line or its label | Opens the field that the line belongs to. | The line is a shortcut to its answer. | See contracts (to look), change contracts (to save). | n/a | Browser walk |
| Undo | Saves the state before the last change, through the same path, with this screen's tokens. It keeps up to 50 steps in the session. If someone else changed the part since, it is refused. | Take back a mistake. | Same as above. | Make the change again. | `BlueprintPageTest` (undo) |
| Saved state, Reload | Shows Saving… and Saved. When someone else changed the contract it says "Someone else changed this contract. Reload to see their change." and offers Reload. | Nobody overwrites another person. | n/a | Press Reload. | `BlueprintPageTest` (two people at once) |
| Components tab | A disabled place holder ("Coming later") until BP2c. | The shared library screen is a later slice. | n/a | n/a | `BlueprintPageTest` |
| Settings (on a ready-made card) | Opens that block's own form (for example Returns days). Saves through the same all or nothing save. | The rest of each block's settings stay editable. | Change how a contract is set up. | Change it again. | `OldBuilderLinksTest` |
| Contract basics | Opens the client details, the contract dates, the help contact and the access ceiling. A block the contract does not hold, and that is left empty, is not added. `?basics=dates` opens it from "End on a later date". | These blocks have no card. | Change how a contract is set up. | Change it again. | `OldBuilderLinksTest` |
| Before it can go live | Lists what the publish check still needs, in plain words. | Say what is missing. | See contracts. | n/a | `OldBuilderLinksTest` |

## The old contract builder

Every link now goes to the Blueprint. The old builder address `/admin/contracts/{slug}/rules` answers 404 from BP2b. The page class stays only for its Livewire tests, and BP3 deletes it.

| Where | Now |
| --- | --- |
| Old numeric contract address | Redirects (301) to the Blueprint |
| Hub: Blueprint tab, Edit rules and the overview's rules link | Removed (running a contract and building it are separate) |
| Hub: End on a later date | Needs End and `ContractBlueprint::canEditBasics()` (the check the builder made). It opens the Blueprint with `?basics=dates`. |
| Guided set-up: Open the blueprint | The Blueprint, or no link without access |
| Fix links in set-up and publish | The Blueprint at `?focus=<part>`. Without access there is only the reason, with no link. |
| Version history: header action | Removed |
| People: Change limits | The Blueprint at `?focus=people_accounts` |
