# Feature reference

## Contract catalogue and pricing

Phase A provides the internal catalogue for each contract. The staff panel and client catalogue have no available user actions in this phase.

| Operation | Purpose and access | Reversal | Verification |
| --- | --- | --- | --- |
| List, search and view catalogue items | An internal caller with a resolved contract can read linked, published products and selected variants. Image metadata follows the same links and variant selections. | Remove the affected selections and product link through audited model writes, or unpublish the shared product to remove it from every contract. Remove any dependent prices before removing a selection. | `ContractCatalogueTest` covers isolation in both directions, variant and media lookups by ID, and unpublishing. |
| Read a unit price | The internal lookup uses the contract's dedicated customer group, the selected variant and the one-unit AUD price. A missing price marks that variant unavailable for a quote. | Update or remove the contract price through an audited model write. | `ContractCatalogueTest` covers separate prices on one SKU, competing legacy prices, foreign keys and duplicate price refusal. |
| Save shared catalogue data | The internal writer requires an authenticated staff actor and explicit authorization per record. It records the actor and before and after values in the global audit trail. | Use a further authorized save to restore the previous values. | `GlobalCatalogueAuditTest` covers authorization, audit rollback and customer-group pivot protection. |
| Open the Lunar staff panel | The panel is registered for the future staff sign-in flow. The dashboard, resources, Livewire updates and provisioning are closed in Phase A. | Staff access requires the sign-in, MFA and permission controls in Tasks 3 and 4. | `LockedLunarPanelTest` covers guests, clients and staff administrators. |

Deploy on PostgreSQL from the Task 5 schema. Back up the database first. The contract ownership migration rejects populated Lunar groups or prices pending a reviewed contract assignment. It provisions an audited group for each existing unarchived contract. New and restored contracts get a group when saved. Use a forward fix after release. Rolling back Lunar's vendor permission migration can drop the shared Spatie role and permission tables.
