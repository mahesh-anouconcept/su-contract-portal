# Redesign R4a: product list and product editor

Plan: `docs/plans/task-r-redesign.md`, section 4 "R4". Figma: product editor `18:2` (page `2:7`). The product list has no Figma frame of its own; it follows the table pattern of `17:2` and the "View tab" component (`7:278`). Every write still goes through the audited writers in `App\Lunar\Staff` (`ProductWrites`, `VariantWrites`, `StockWrites`, `ImageWrites`); the screens only collect input. Permissions are unchanged. The URLs keep the product id (`/admin/catalogue-products/{id}/edit`): Lunar products have no unique handle, so there is nothing safer to put in the address.

## Screens and buttons

| Button or screen | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Product list (tabs All, Active, Draft, Low stock, Archived) | Thumbnail, name and first SKU, group, base price range, stock, status. Search by name or SKU | Find a product fast | `ViewAny:Product` | Read only | `ProductEditorScreenTest` (filters), `StaffCatalogueScreensTest` |
| List > Set status (bulk) | Sets Active or Draft on every chosen product, in one transaction, each through `ProductWrites::update` (one audit row each) | Change many products at once | `Update:Product` | Set it back | `ProductEditorScreenTest` |
| List > Add to group (bulk) | Adds one group to every chosen product; the link change is audited before and after | Sort products into groups | `Update:Product` | Remove the group on each product | same |
| List > Archive (bulk and row) | Soft delete through `ProductWrites::archive`. Archived products show on the Archived tab, read only | Stop selling a product | `Delete:Product` | Restore is the Recycle bin (step-up code) | same, `StaffCatalogueScreensTest` |
| Editor > Save | Saves title, description, status, product type and groups through `ProductWrites::update` | The main save | `Update:Product` | Edit back | `StaffCatalogueScreensTest` |
| Editor > Duplicate | Creates a draft "Copy of ..." with the same description, type and groups. Variants and images are not copied | Start from a similar product | `Create:Product` | Archive the copy | `ProductEditorScreenTest` |
| Editor > Archive (Status card) | As the list's Archive, then returns to the list | Stop selling from the product page | `Delete:Product` | Recycle bin | `StaffCatalogueScreensTest` |
| Media > drag to reorder | Saves the new order through `ImageWrites::reorder`; the first image is the main image | Choose the list and shop picture | `Update:ProductImage` | Drag back | `ProductEditorScreenTest` |
| Media > Add images | Uploads one or more PNG, JPEG or WebP files, up to 5 MB each, through `ImageWrites::upload` (type and extension checked) | Add pictures | `Create:ProductImage` | Delete the image | `StaffCatalogueScreensTest`, `ProductEditorScreenTest` |
| Media > delete (hover) | Deletes one image after a confirm | Remove a wrong picture | `Delete:ProductImage` | Upload it again | `ProductEditorScreenTest` |
| Options > Edit | Opens a box with one swatch colour (#RRGGBB) per value of that option, saved through `OptionWrites::setSwatch` (validated, audited). The colour shows on the value chip and on the variants grid column heading. "Add option" opens Sizes and options | Tell colours apart at a glance | `Manage:ProductOptionValues` | Edit the colour back or clear it | `ProductEditorScreenTest` |
| Product groups (chips) | Chips with a remove cross, and an "Add to a group…" box. Each change goes through `ProductWrites::setCollections` (link audit row). Save keeps the groups as they are | Sort the shop and allowance rules | `Update:Product` | Add or remove again | `ProductEditorScreenTest` |
| Base price card | "Price (inc GST)" sets the cheapest variant's price and moves every other size by the same amount, so surcharges stay (`PriceWrites::setBasePrice`). "Cost per item" (`PriceWrites::setCost`, stored as `cost_cents`) is staff only: it is hidden on the model, and no client page, order or export reads it (tested). GST is price / 11. Margin is price less cost, as a percent and dollars per item, worked out on the server from integer cents. "Edit size prices" opens the Price view of the grid | Set what a contract falls back to, and see what it earns | `Update:Product` and `Update:ProductVariant` (cost: `Update:Product`) | Set the old value | `ProductEditorScreenTest` |
| Variants grid > Price view | Each cell edits one variant's reference price through `PriceWrites::setVariantPrice` | Set size surcharges | `Update:ProductVariant` | Set the old value | `ProductEditorScreenTest` |
| Variants grid (Stock, Price, SKU views) | The first option down, the next across. A stock cell saves on change through `StockWrites::set` (movement row, reason "Changed on the product screen"). A SKU cell saves through `VariantWrites::update` and keeps its options. Low below 5 is amber, 0 is red, a missing combination reads "Not made" | Count and name many variants on one page | Stock `Update:ProductStock`, SKU `Update:ProductVariant`; others see the numbers | Set the old value (the movement history keeps it) | `ProductEditorScreenTest` |
| Edit all variants | Opens the full variants table below the page (no tab bar) (add, edit, set stock with a reason, archive) | Add or archive a variant | `ViewAny:ProductVariant` and the matching action permission | As before | `StaffCatalogueScreensTest` |
| In contracts | Lists the contracts the person may see, whether each sells the product and the lowest contract price. Links to the contract catalogue | See where a product is sold | `ViewAny:ContractCatalogue`, limited to the contracts the person may see | Read only | `ProductEditorScreenTest` |
| Recent changes, last edited by | Product audit rows and stock movements, who and when (Australia/Sydney) | Know who changed it | The product screen | Read only | `ProductEditorScreenTest` |

## Not built, and why

- **Rich text toolbar for the description:** the client shop prints the description as plain text (`Storefront::plain`, escaped). Rich text would show tags or lose its formatting, and a sanitiser package is not allowed. The description stays plain text.
- **Add from URL (media):** fetching a file from a web address is a server-side request an outsider could aim inward. Upload only.
- **Preview button:** the client shop has no staff preview route for a single product (the only way in is Act on behalf, R7). Omitted until one exists.
- **Decoration text ("Embroidery allowed · Left chest · up to N stitches"):** decoration is set per contract in its Decoration block and holds no stitch count, so there is no product-level data. The card keeps its read-only switch and its text.
- **Contract tile colour:** uses the contract's brand colour.
- **Variant active toggle and "generate variants from options":** variants have no active flag (archive is the switch) and no generator exists.
- **In contracts toggles:** read only. Turning a product off removes its variants and prices from that contract, so it stays on the contract's own price list screen.
- **Drag to reorder options, Stock tab, Decoration tab:** no data behind them. Tabs on the list are status tabs plus Low stock.
