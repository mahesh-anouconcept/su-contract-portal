# Structure and limits, stage L1: the rules block and its enforcement

A contract can say how many account levels its client may build, and how many branches and people it may hold. The server enforces it. Stage L2 (per-account switches, manager) and L3 (add-people screens) come later.

| Button or control | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| "Structure and limits" block (builder, People and accounts) | One block per contract: number of levels (1 to 5) with a name for each, "Client admins may add branches", maximum branches, maximum users, maximum users per branch. An empty number means no limit. It is checked on save and on publish like every block, and it travels in the version snapshot. | Southern Uniforms sells a contract with an agreed size. | Staff who hold "Update contracts" (the same permission as every other rules block). Staff with "See contracts" only are refused. | Remove the block (or empty a number): the next version has no such limit. A contract with no block has no limits, so every older contract is unchanged. | `StructureLimitsTest` (block, snapshot, permission), `LimitReachedScreenTest` |
| Per-branch cap | The per-branch number can't be higher than the contract number. | A branch can't hold more than the whole contract. | Staff (on save). | Change the numbers. | `StructureLimitsTest` |
| "What the client sees" panel (builder side) | Shows the level names as a chain, a plain line for each limit, and "12 of 50 users · 3 of 10 branches". Read-only. It shows the saved draft. | Staff see what the client's main admin will meet. | Staff who can open the builder. | n/a (read-only) | `LimitReachedScreenTest` |
| Levels: Add account, Move to | A new account deeper than the last level is refused. A move is refused if the account, or anything below it, would end up past the last level. | Keeps the tree as sold. | Staff with account permissions (checked as before). | Raise the number of levels. | `StructureLimitsTest` |
| Restore an account from the recycle bin (staff, or a client main admin with the restore flag) | A restored account counts like a new branch: refused when the contract is at its maximum branches, or when it would sit below the last level. The check runs under the contract lock, before the step-up code is used. | A deactivated branch can't be used to get past the limit. | Whoever could restore before. | Raise the limit, or remove another branch first. | `RecycleBinTest` |
| Branches: Add account | Refused when the contract already has the maximum number of branches (every account below the head office). Moves don't change the count. | Same. | Staff. | Raise the maximum. | `StructureLimitsTest` |
| Users: Invite people, Invite main admin, Import people (CSV), client admin invite, Move person, Reactivate person | Each refuses with "This contract allows 50 users. Ask Southern Uniforms to raise the limit." when the contract is full, or "This account allows 25 users." when one account is full. Only active people who can sign in count: recipients, people who left and deactivated people don't. A CSV import adds rows until the limit, then gives each remaining row its own error. | Same. | Whoever could do the action before. | Raise the limit. | `StructureLimitsTest` |
| Limit reached banner, disabled buttons, "Request more" (People step and hub People tab) | At the user limit, Import people and Invite are disabled and the banner shows the message. At the branch limit, Add account is disabled. "Request more" opens the contract's rules builder, where staff raise the number. A hint shows the counts. | Staff see why a button is off. | Staff who see the People tab. | Raise the limit. | `LimitReachedScreenTest` |

## Rules of the engine

- **Where the numbers come from:** the live version's snapshot, or the draft while no version is live (as invitations are held until the first publish). The builder's cache is never used.
- **Race safety:** every check takes the contract row lock (`lockForWrite`) before it counts, in the lock order contract, membership, invitation. Two requests at "limit minus one" run one after the other, so only one gets the last place. `StructureLimitsTest` checks that the lock is taken and that a second invitation is refused.
- **Lowering a limit never removes anyone.** People and accounts stay. Nobody can add more until the count drops.
- **Two clients:** the counts use the contract scope, so contract A's limit never counts contract B's people or branches.
- **Refusals** are `ClientAccessRefused` (people) and `AccountsRefused` (accounts), both `Refusal`, with plain messages.

## Decisions and what is left for L2

- "Max branches" applies to everyone who adds a branch. "Client admins may add branches" is stored and shown, but no client-side add-branch path exists yet, so only staff add branches today. L2 enforces the switch where a client admin gets that path.
- A person who moves account is checked against the new account's per-branch limit only (the contract total does not change).
- The "Invite" button on the contract overview card is not disabled at the limit. The server still refuses it with the same message.
