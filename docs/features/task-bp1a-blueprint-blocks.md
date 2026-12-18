# BP1a: Blueprint blocks and the block library (backend)

No screen yet. The Blueprint page (BP1b) and the library page (BP1c) use these parts.

| Part | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| `blueprint_block` | A contract's own named set of fields, in any part. Field types: text, pick list, number (money is a number with `unit: cents`), date, yes or no, relation. The server issues block and field keys. | Staff build a contract's structure without code. | Staff with Update contracts (the save re-checks it). | Remove the block from the part and save. | `BlueprintBlockTest` |
| Old builder | Its picker does not list the type. Saves from the old page, set-up and the seeder ignore blueprint blocks in the payload and keep the stored ones at their stored place. | The old page cannot see or break them. | n/a | n/a | `BlueprintBlockTest` (old save path) |
| Relations | A field can link to another blueprint block's field (one, many, many to many). Checked across the whole contract on every save, on publish and on rollback: the target exists in this contract, no self link, no circle, no removing a target that is linked. | A link never points at nothing or at another client. | Same as saving. | Remove the link first. | `BlueprintBlockTest` (relations, publish and rollback) |
| Checkout | Non-relation blueprint fields reach checkout through the existing custom-field path. Relations never do. | One checkout path. | n/a | n/a | `BlueprintBlockTest` (checkout) |
| Library | Global tables `library_blocks` (audited, retired never deleted) and `library_block_versions` (append-only: triggers and revoked grants). Copying a block into a contract issues new keys and records its source; later library edits never change a contract. | Reuse a block on any contract. | Copy: staff with Update contracts. Save back: Manage block library plus See contracts. | Retire the library block. Versions are never changed. | `BlockLibraryTest` |
| Save back | Keeps names, types and Required. Removes pick-list choices and relations, which can name a client. | The library is global. | Manage block library (super admin by default; can be granted). | Add a new version. | `BlockLibraryTest` |
