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
| Options | Shows each option the variants use with its values. "Add option" and "Edit" open Sizes and options | See the sizes and colours | Link needs `Manage:ProductOptionValues` | Read only | `ProductEditorScreenTest` |
| Variants grid (Stock, Price, SKU views) | The first option down, the next across. A stock cell saves on change through `StockWrites::set` (movement row, reason "Changed on the product screen"). A SKU cell saves through `VariantWrites::update` and keeps its options. Price shows the base price (read only). Low below 5 is amber, 0 is red, a missing combination reads "Not made" | Count and name many variants on one page | Stock `Update:ProductStock`, SKU `Update:ProductVariant`; others see the numbers | Set the old value (the movement history keeps it) | `ProductEditorScreenTest` |
| Edit all variants | Jumps to the full variants table below the page (add, edit, set stock with a reason, archive) | Add or archive a variant | `ViewAny:ProductVariant` and the matching action permission | As before | `StaffCatalogueScreensTest` |
| In contracts | Lists the contracts the person may see, whether each sells the product and the lowest contract price. Links to the contract catalogue | See where a product is sold | `ViewAny:ContractCatalogue`, limited to the contracts the person may see | Read only | `ProductEditorScreenTest` |
| Recent changes, last edited by | Product audit rows and stock movements, who and when (Australia/Sydney) | Know who changed it | The product screen | Read only | `ProductEditorScreenTest` |

## Not built, and why

- **Rich text toolbar for the description:** the description is plain text everywhere it is shown (escaped output). Rich text would need an HTML sanitiser, which needs lead approval.
- **Add from URL (media):** fetching a file from a web address is a server-side request an outsider could aim inward. Upload only.
- **Preview button:** there is no client preview of a single product yet.
- **Cost per item, margin, GST line, editable base price:** the catalogue stores one reference price per variant and no cost. Base price is shown read only; no writer edits it (money stays out of this stage).
- **Colour dots on option chips and the colour of a contract tile:** a colour option has no swatch value. Chips show a neutral dot. Contract tiles use the contract's brand colour.
- **Variant active toggle and "generate variants from options":** variants have no active flag (archive is the switch) and no generator exists.
- **Decoration toggle:** decoration is set per contract in its Decoration block, so the card explains that and its switch is a read-only indicator.
- **In contracts toggles:** read only. Turning a product off removes its variants and prices from that contract, so it stays on the contract's own price list screen.
- **Drag to reorder options, product groups tab, Stock tab, Decoration tab:** no data behind them. Tabs on the list are status tabs plus Low stock.
