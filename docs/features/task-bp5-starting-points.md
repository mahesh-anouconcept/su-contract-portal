# BP5: Copy another contract and Templates

A starting point is a copy of one contract's setup. Two ways in, one result: a new draft contract.

**Copied:** every part's blocks (a draft gives its draft; any other contract gives its newest published version), the Structure layout and its field groups, the products with their contract prices, and the allowance groups and rules (a rule for one site is left behind, because the new contract has no sites).

**Never copied:** people, accounts, invitations, orders, invoices, addresses, history. The client's name, the client contact, the help contact and the last day of ordering are cleared. The new client's name is the one typed. The main contact answer (the same "Who is the main contact?" question as the guided questions) sets the client contact, the help contact and the main admin invitation (held until go live).

The new contract is made by `StartingPoints::build` in one transaction, through the same audited saves as New contract (`NewContract`, `ContractParts::startFrom`, `ContractCatalogueWrites::saveGrid`, `AllowanceRules`, `GuidedContract::setMainContact`). A refusal at any step leaves no contract, part, product, allowance or audit row behind.

| Button or action | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| New contract > Copy another contract | Pick a contract from a searchable list of those the person may see, type the new client's name, answer the main contact, then Create contract. The end screen is the guided one: Ready to go live, or the real go-live reasons. | Start a similar client from a known good setup. | Create:Contract, see contracts, change contract set-up, and for products the product and price permissions; the main contact also needs Create:Membership. A contract the person may not see is refused on the server, even by a posted id. | Archive or delete the draft. | `StartingPointsTest` |
| New contract > Start from a template | Same, from a saved template. | Reuse a setup that no single contract is the master of. | Create:Contract (not the template permission). | Same. | `StartingPointsTest` |
| Contract page > Save as template | Saves a snapshot of this contract's setup, with its products and prices (templates are staff tools, so prices are kept), and no client data. | Keep a setup for later. | Manage:ContractTemplate and may see the contract. | Delete the template. | `StartingPointsTest` |
| Templates > Rename | Renames a template. Names are unique among kept templates, whatever the capitals. | Tidy. | Manage:ContractTemplate | Rename again. | `StartingPointsTest` |
| Templates > Delete, Show deleted, Restore | Soft delete. The deleted list shows each with Restore. Restore is refused while another template has the name. Contracts already made from it are not changed. | Undo a mistake. | Manage:ContractTemplate | Restore. | `StartingPointsTest` |

Templates are global (no contract) and audited. The audit rows keep the name, who made it and the source contract, not the copy of the setup. The setup is a frozen copy: changing the source contract later does not change it.
