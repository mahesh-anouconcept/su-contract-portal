# Contract price list grid

Open **Manage → Contract catalogue** in the staff panel. The page opens the first non-archived contract you can access, ordered by name, or opens the accessible contract named in a `?contractId=` link. The grid groups sold variants by product, with the first product image or a placeholder in each group heading. It shows the SKU, available options, base price and contract price in AUD. Prices are stored in cents before GST. The catalogue reference price comes from the variant's optional Lunar `base_price_cents` number attribute. A missing base price appears as a muted dash. The demo seeder fills missing base prices on demo variants. The shop uses the contract price.

Only staff with **Open and export a contract’s catalogue** can open the page or export the list. Staff must also have access to the selected contract. The page uses short-lived signed links for images stored on a private disk. The product and price permissions control their respective changes. Client roles have no access.

| Control | What it does | Permission | How to reverse a change |
| --- | --- | --- | --- |
| Contract, SKU search, pagination | Find variants in one contract. Switching contracts discards unsaved changes. | View catalogue | Choose the previous contract or clear the search. |
| Add products | Search the product catalogue, choose products, and add their variants to the pending grid. An existing variant keeps its price. Newly added variants need a contract price before shoppers can order them. | Update contract products | Undo the pending variant or stop selling it after saving. |
| Contract price | Stage a positive dollar amount with up to two decimal places. The cell shows the previous price below the proposed price. | Update contract prices | Undo the pending edit or enter the previous price and save again. |
| Adjust selected prices | Stage a positive or negative percentage or dollar amount across the selected rows. Uses the prices currently in the grid and rounds the resulting prices to the nearest cent, with half cents rounded up. Every selected row must have a contract price. | Update contract prices | Undo the pending edits or restore the previous prices. |
| Stop selling | Stage a variant and its contract price for removal. | Update contract products | Undo before saving, or add the product again and re-enter the price. |
| Export CSV | Download all saved variants in the selected contract, including filtered or off-page rows. | View catalogue | The download leaves the catalogue as it was. |
| Import CSV | Validate a file and preview its price changes in the pending grid. | Update contract prices | Undo individual rows or discard the preview. |
| Pending changes only | Show staged additions, removals and price edits across pages. | View catalogue | Clear the filter. |
| Undo and Discard changes | Restore the saved value on one pending row or clear all changes for the contract. | View catalogue | Stage the intended changes again. |
| Save | Enter a reason and apply all pending changes together. The audit records store the before and after values, actor and reason. If a row fails or changes after preview, the entire save is rolled back. | Update products or prices, according to each pending row | Make and save a new change with a reason. |

Use the exported CSV as a template. Keep the contract IDs and SKUs and edit the `contract_price` column. Leave any export-added apostrophe at the start of a SKU in place. Export uses it to protect formula-sensitive prefixes, including full-width markers recognised by some spreadsheets, and import removes exactly one before matching the SKU. A three-column file with `contract_id,sku,contract_price` also works and reads SKUs as written. A blank price leaves the row unchanged. Import refuses duplicate, unknown or ambiguous SKUs, rows from another contract, and variants outside the selected contract's saved assortment. Each file may contain up to 5,000 rows and be up to 2 MB.

## Demo walkthrough

1. Sign in to the demo staff panel and open **Contract catalogue**. Choose **Demo Employer Pays** and search for a SKU.
2. Edit a price and select two priced rows for a percentage adjustment. Open **Pending changes only** to review the previous and proposed amounts.
3. Export the saved list, edit a contract price in the file and preview the import. Add a product and mark an existing variant to stop selling. Use **Undo** on one row.
4. Save with a reason. Review the refreshed grid, check the new price in the shop and confirm the reason in the audit record.
5. Repeat with staff assigned to one contract. The other contract is absent from the picker and its CSV is refused. A client admin cannot open the staff page.

`ContractPriceGridTest` and `StaffCatalogueScreensTest` exercise the grid actions, permission refusals, direct Livewire state updates, default and linked contract selection, CSV round trips, product images, rounding, audit records, and transaction rollback. `StaffCatalogueWritesTest` covers the catalogue writer and contract ownership checks. `DemoSeederTest` checks the demo base prices and verifies that reseeding leaves them intact.
