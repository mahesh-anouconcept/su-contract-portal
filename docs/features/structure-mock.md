# Structure tab, as the agreed mock

The Structure tab of a contract shows its field groups on the left and the open group's fields on the right. The header (name, status, tabs and Go live) is the same on every tab.

| Button | What it does | Why | Who | How to reverse | Tested in |
| --- | --- | --- | --- | --- | --- |
| + Create field group | Adds a field group from the library | A contract needs its own groups | "Change how a contract is set up" | Remove the group | `ContractBuilderPageTest` |
| + Add another field | Opens the "Add a field" window: name, kind, what it does, who provides it | New information can arrive at any time | "Change how a contract is set up" | Delete the field | `FieldGroupControlsTest` |
| Rename, Hide, Require (built-in field) | Renames, hides or requires a field the portal supplies | The client calls things by other names | "Change how a contract is set up" | Use the same button again | `BuiltInFieldsTest` |
| Edit, Delete (your own field) | Changes or removes a field you added | Corrections | "Change how a contract is set up" | Add it again | `FieldGroupControlsTest` |
| Lock, Unlock | A locked group is changed only by the person who locked it | Stops two people editing one group | "Lock, disable and make optional a contract's field groups" and a fresh one-time code | Unlock (only the same person) | `FieldGroupControlsTest` |
| Disable, Enable | Marks the group as disabled; the contract keeps working | Retire a group without losing it | Same permission and code | Enable | `FieldGroupControlsTest` |
| Required: on, off | Lets a group the contract normally needs be removed. Greyed where the portal has no safe default | Some contracts do not need every group | Same permission and code | Turn it on again | `FieldGroupControlsTest` |

Each control writes one audited row (`field_group_controls`, one per contract and group). The controls are drawn only for people who hold the permission, and every change checks it again on the server.
