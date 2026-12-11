# Task B2: the contract builder and the order engine use the same keys

## What was wrong
The builder wrote `who_pays` as `payer_model` and `card_extras_allowed`, and `approval` as `approver`. The order engine read `who_pays` as `card_extras` and `employer_pays_all`, and read a block called `approvals` with a `mode`. A contract made in the builder therefore never reached the engine: nobody could pay by card, and every order went to Southern Uniforms. Tests passed because they published through a helper that wrote the engine's shape and skipped the publisher.

## What changed
The builder's keys are canonical. The engine now reads them. Published versions are immutable and no production data exists, so there is no data move and no reader for the old shape.

| Builder value | What the order engine does |
|---|---|
| `who_pays`: `payer_model` = `allowance` | The company pays what the allowance covers. The rest goes on the person's card only if `card_extras_allowed` is true. Otherwise the order is refused ("Remove N ... to continue"). |
| `payer_model` = `employer` | The company pays every line. No card. `card_extras_allowed` is ignored. |
| `payer_model` = `person` | The person pays every line by card. The allowance is not used, and an employer-paid line is refused at submit. `card_extras_allowed` is ignored. |
| any other `payer_model`, or `allowance` without a true or false `card_extras_allowed` | Refused (`ContractRulesRefused`). |
| no `who_pays` block | Nothing beyond an allowance can be bought. |
| `approval`: `mode` = `none` | No approval. The order is approved at once (after payment, if there is a card part). |
| `mode` = `su` | Southern Uniforms approves every order. |
| `mode` = `client_admin` | A client admin approves every order. If nobody on the client side may approve, the step goes to Southern Uniforms. |
| `mode` = `both` | A client admin first, then Southern Uniforms. |
| `mode` = `over_allocation_only` | Only an order past the allowance needs approval (see below). `over_allocation_approver` (`su` or `client_admin`) decides who. Required for this mode, dropped for every other mode. Refused at publish with the `person` payer model. |
| `expiry_days` | How long an approval step waits (`windows.approval_expiry_days`). Unchanged. |
| no `approval` block | Southern Uniforms approves every order (deny by default). A contract cannot be published without the block, so this only guards old or damaged data. |
| any other `mode` or approver (including `manager`) | Refused. |

## What "past the allowance" means
An order is past the allowance when any product line is not funded by an allowance group. That covers a card or employee-paid line, and an employer-paid line with no allowance group. One method, `OrderRules::pastAllowance()`, decides it for both the checkout note and the approval routing, so the two cannot differ.
- `allowance` model: no change. A card extra is past the allowance.
- `employer` model: an order beyond the allowance (company-paid, but not covered by an allowance group) now needs approval under `over_allocation_only`. An order inside the allowance needs none.
- `person` model: there is no allowance, so the mode has no meaning. The publisher refuses it ("choose none, su, client_admin or both"). If a stored version still has it, the engine treats every order as past the allowance and sends it to Southern Uniforms (deny by default).

## Behaviour changes
- **The approval block is required.** Publishing a contract without it is refused, and the Ordering part lists it as missing. In the builder, `mode` defaults to "Only orders that go past the allowance need approval", with Southern Uniforms as the approver.
- **The approval block is now labelled "Approval"** (it was "Approval over allowance"), because it holds every mode.
- **The `manager` approver is gone.** It never had a meaning in the engine.
- **Per-person and per-rule overrides are gone from the engine** (`people`, `rules` in the old block). They had no form. See `docs/plans/review-follow-ups.md`.
- **Publishing re-checks every stored block against its own rules,** not only its extra checks. A stored value the builder would refuse (for example an unknown payer model written by hand) stops the publish.
- **Checkout wording:** the approval note now says "a client admin", not "your manager".

## Who, why, how to reverse, how tested
| Item | Who | Why | Reverse | Test |
|---|---|---|---|---|
| `OrderRules::whoPays`, `approvalMode` | System | One meaning for each builder value | Code change only; no data | `ContractRulesJourneyTest` (every payer model and approval mode, to the cent), `OrderApprovalsTest`, `PayerSplitTest` |
| Approval block rules and form | Staff with Update contracts | Say who approves | Edit the block and publish a new version; orders keep the version they were placed under | `BlockValidationTest`, `PublishTest`, `ContractRulesJourneyTest` |
| Person pays everything | System, at checkout and submit | The `person` model had no engine meaning | Publish a new version | `ContractRulesJourneyTest` (split, allowance untouched) |
| Test helpers | Tests | A test can no longer hold a version the builder could not write | n/a | `publishContractVersion()` saves through `ContractParts` and publishes through `ContractPublisher` |

## Tests that changed on purpose
- **Publishing helper:** `publishVersion()` and `orderParts()` are replaced by `publishContractVersion()` and `orderRuleParts()`. About 170 calls moved with them. Each test keeps its intent. A part a test gives replaces the builder defaults for that part, and any block the builder requires is added back.
- **`ContractVersionsTest` and `CheckoutFieldsTest`** test the version service and the snapshot checks below the builder. They use `publishSnapshotDirect()` (`tests/Helpers/Snapshots.php`), which says it is for those two files only.
- **`OrderApprovalsTest`:** the two tests for per-person and per-rule modes are replaced by tests that each builder mode and approver is read as itself, and that a missing block, an unknown mode and `manager` are denied in the engine. The tests' intent (the engine resolves a mode, deny by default) stays. Their subject (overrides) is gone with the overrides.
- **Builder tests:** the approval data uses `mode`, the ordering part now lists the approval block as missing when it is absent.

## Not in B2
Allowance, decoration, freight, invoice frequency, price display and staff details are B4's. Who may order is B4's.
