# CF: values for fields people add to a field group

Owner request (17/12/2026, Grace Care demo): "I added a new field to Staff details in Structure, but it did not appear in People or Details."

## Rule: every field has one visible home

Where a field's value is entered depends on two things: the field group, and who fills it in (`filled_by`).

| Field group | Filled in by | Where the value is entered | Stored in |
|---|---|---|---|
| Staff details (per-person group) | Client admin or Southern Uniforms | Each person's record: staff People record, People import column; client portal person form in phase 2 | `contract_user.field_values` (jsonb, key → value) |
| Any other field group | Southern Uniforms or client admin | The field group's step on the contract's Details tab | `data.values` of that field group's blueprint block in `contract_parts` (versioned with the contract, so it publishes like every other contract value) |
| Any | The person ordering | Order form at checkout (already built: `CheckoutFields`, `order_details.checkout_fields`) | unchanged |

On the Details step, every added field of the group is listed:
- **Editable,** when its value lives on the contract.
- **As a plain line,** when its value lives elsewhere: "Asked on the order form", or "Filled in for each person on People" with a link. So no field ever disappears.

## Security and data rules (AGENTS.md)

- **Contract values** are saved only through `ContractParts` (lock, stale token, audit). A new method saves values only. It never lets a values save change field definitions, and it is refused when the person lacks `ContractParts::UPDATE_PERMISSION`.
- **Values are validated against the field's type:** text ≤ 200, number, money in integer cents, date `Y-m-d`, yes/no, choice in its list, email, phone. Unknown keys are dropped. A removed field's value stays stored but is not shown.
- **Per-person values** go on the membership row, which is contract-owned and audited. They are validated the same way and checked for ownership on every update. There is a two-client test.
- **The engine stays the same:** no engine field (`engine` key set) gets a free value; those keep their engine meaning.

## Tests

- **Details shows added fields.** A contract-level added field is saved, stored in the part, audited and refused on a stale token. Its validation errors land on the field.
- **Per-person fields:** a per-person added field shows as a line on Details. The People record saves it; a staff member limited to contract A cannot set it on contract B's person. The import accepts its column.
- **Orderer fields:** an orderer field shows "Asked on the order form".
- **Permissions:** viewers see read-only, and saves return 403.
