# P5a: the guided new-contract assistant

Plan: `docs/plans/contract-builder-one-plan.md` sections 1a and 1c. The screen is `/admin/contracts/new` (`NewContractAssistant`). The tree, skip rules, replies and "Set up so far" lines are in `GuidedTree`. The build is `GuidedContract`.

| Button | What it does | Why | Who | How to reverse | How it is tested |
|---|---|---|---|---|---|
| New contract (Contracts list) | Opens the New contract screen | One place to start a contract | Staff with "Create a contract" | Back to Contracts | `GuidedStartTest` (reached from the list, refused without the permission) |
| Answer a few questions | Shows the assistant, one question at a time | Builds the right shape without a blank page | Staff with "Create a contract" | Pick another start | `GuidedStartTest` (screen walk) |
| Copy another contract | Disabled, with an (i) "Coming later" | No copy service exists yet | Nobody | n/a | `GuidedStartTest` (shown disabled, refused on the server) |
| Start blank (full control) | Asks for a name and makes an empty draft with the required field groups | Full control | Staff with "Create a contract" | Rename or delete the draft later | `BuilderScreensTest`, `GuidedStartTest` (a repeated name is refused) |
| A choice (each has an (i)) | Saves the answer, shows a short reply, and takes out the questions it makes unnecessary | One question at a time | Staff with "Create a contract" | Change | `GuidedStartTest` (skip rules, refused unasked and invalid answers) |
| Change | Removes that answer and every later one, then asks it again | Fix an answer without starting over | Staff with "Create a contract" | Answer again | `GuidedStartTest` |
| Create contract | Makes the draft and sets Structure and values from the answers, then opens its Details tab | The answers become the contract | Staff with "Create a contract" and "Change how a contract is set up" | Edit anything in Structure and Details | `GuidedStartTest` (both real-contract profiles, permissions both ways, audit rows) |

## What the answers set

- How the client is organised: one place has one level and no branches; several sites or branches have two levels and the name "Site" or "Branch".
- Who signs in and orders: the People and places answer.
- Who pays: the company for everything, the company up to a limit (an allowance, with card payment of the extra only when chosen), or each person.
- Over the limit: card, approval (a client admin approves orders past the allowance) or not allowed. No limit means no approval.
- The limit differs by: that Staff details list stays and the other built-in lists are hidden. "Something else" adds your own detail to each person. Items limits vary by the chosen list.
- Delivery: each person's site or each person's home set the Delivery places.

## What the engine cannot do yet

These are written as plain lines in a Notes field group, never as settings:

- A limit counted in money (dollar allowances are not built).
- A limit that differs by "something else".
- "Each branch, itemised by site" invoices.
- Delivery "on set dates" and "head office" as a separate place.

The Copy start is disabled until a copy service exists. "Anything else this contract needs?" (plan 1d) is piece 7.
