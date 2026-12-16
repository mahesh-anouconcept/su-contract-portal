# BP1b: The Blueprint page

The page is at `/admin/contracts/{slug}/blueprint`. It is a tab of the contract hub. The old contract builder does not link to it, and it does not link to the old builder.

| Part | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| Open the page | Three columns: the block library, the contract's blueprint in its nine parts, and the block editor. A "Blueprint check" at the bottom lists what the contract still needs. | One screen for a contract's structure. | See contracts, and staff access to that contract, after MFA. Client users are refused. | n/a | `BlueprintPageTest` (who can open) |
| Add a block | Drag a block from the library into a part, or use "Add to this part" in the part (a list, for the keyboard). "+ Create block" adds an empty block of your own to Ordering. | Build the structure without code. | Change how a contract is set up. The server checks it on every change. | Remove the block. | `BlueprintPageTest` (changing) |
| Ready-made block | Opens "not saved yet" with its usual settings. It is saved once the settings are valid. | A ready-made block cannot be stored empty. | Same as above. | Remove it, or close it before it is saved. | `BlueprintPageTest` |
| Block editor | Name, icon and the fields. "+ Add another field" picks a type (text, pick list, number, money, date, yes or no, relation), then asks for its settings. A relation picks another block, a field and 1 to 1, 1 to many or many to many. | Fields become the questions in Fill. | Same as above. | Remove the field or change it. | `BlueprintPageTest` |
| Move | Drag inside a part, or use Move up and Move down. | Order of blocks. | Same as above. | Move it back. | `BlueprintPageTest` |
| Autosave | A change is saved when a field loses focus and after each add, move or remove. The header shows Saving… or Saved. | No lost work, and one audit row per change. | Same as above. | Change it again. | `BlueprintPageTest` |
| Two people at once | A save is refused if the part changed since the screen loaded it. The header says "Someone else changed this part. Reload to see their change." Other parts still save. | Nobody overwrites another person. | n/a | Press Reload. | `BlueprintPageTest` |
| Remove from this contract | Takes the block out of the part. Refused (with the reason) while another block links to it, or if the block is required. | Keeps links and required blocks safe. | Change how a contract is set up. | Add the block again. | `BlueprintPageTest` |
| Keep in my library | Saves the open block of your own to the global library. Pick-list options and links are not kept. | Reuse a block on other contracts. | Manage block library, plus See contracts. Hidden without it, and the server refuses. | Add a new version in the library. | `BlueprintPageTest` (keep in my library) |
