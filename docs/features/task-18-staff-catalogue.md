# Staff catalogue (Task 18)

Staff manage products, variants, images, stock and each contract's products and prices from the staff panel, under the **Catalogue** menu. These are our own screens on Lunar's models; Lunar's own admin screens stay locked. Every button goes through one writer class (`App\Lunar\Staff\*`) that checks the permission again, validates, and saves in one transaction with its audit rows. Nobody gets any of these permissions by default; the super admin holds them all. Staff give them to roles on the Roles screen, under "Catalogue" and "Contract catalogue".

| Button | What and why | Who (permission) | How to reverse | How it is tested |
| --- | --- | --- | --- | --- |
| Products > New product | Adds a product: name, description, status (draft or published), type, collections. Drafts are never shown to clients. | `Create:Product` | Archive it | `StaffCatalogueWritesTest` (products), `StaffCatalogueScreensTest` |
| Products > Edit | Changes the same fields. Collections are a link, audited with the before and after sets. | `Update:Product` | Edit it back | same |
| Products > Archive | Soft delete. Contracts stop selling it at once; prices, images and history are kept. No restore button yet (task 19). | `Delete:Product` | Restore is task 19 | same |
| Product > Variants > Add / Edit | SKU and options (size, colour). Option values are a link, audited before and after. New variants take Lunar's default tax class. | `Create:ProductVariant`, `Update:ProductVariant` | Edit it back | `StaffCatalogueWritesTest` (variants) |
| Product > Variants > Archive | Soft delete of one variant; contracts stop selling it at once. | `Delete:ProductVariant` | Restore is task 19 | same |
| Product > Variants > Set stock | Sets the count with a required reason. Writes a stock movement (who, from, to, why) and the new count together; both audited. The count can't be negative. | `Update:ProductStock` | Set it again; the movements show history | `StaffCatalogueWritesTest` (stock) |
| Product > Images > Upload | PNG, JPEG or WebP up to 5 MB, with a matching file name extension (scripts, SVG and other types refused), kept on the private disk. | `Create:ProductImage` | Delete it | `StaffCatalogueWritesTest` (images) |
| Product > Images > Move up / down | Changes the display order; one audited save per image that moves. | `Update:ProductImage` | Move it back | same |
| Product > Images > Delete | Deletes the image row and file; audited. | `Delete:ProductImage` | Upload it again | same |
| Contract catalogue > Save products | Chooses which products a contract sells. Removing a product also removes its variants and prices from that contract, each an audited delete. | `Update:ContractProduct` | Tick the product again (prices must be set again) | `StaffCatalogueWritesTest` (contract), `StaffCatalogueScreensTest` |
| Contract catalogue > Sell on this contract / Stop selling | Adds or removes one variant of a product the contract sells. | `Update:ContractProduct` | Click again | same |
| Contract catalogue > Set price | Sets the contract's single-unit AUD price (dollars typed, stored as integer cents) with a required reason. Shows the current price before and the change after. The reason is kept on the price's audit row, which also holds the before and after values. | `Update:ContractPrice` | Set the old price again | same |

**Rules:**

- **Every write is audited, including links.** Products, variants, media, stock movements, contract products, contract variants and prices are audited models (a raw save is audited too). Collection and option-value links are written with an explicit audit row in the same transaction.
- **Base Lunar classes can't write.** Saving a plain Lunar product, variant or media record is refused, so nothing skips the audit.
- **No bulk writes.** The screens call the writers only, and the writers save one model at a time (reordering loops through the media models). An architecture test fails the build on a query-builder write. Since Task F1 the same rule covers every staff and client screen (pages, resources and shared screen code): a bulk or query-builder write, or a model `save()` or `create()`, fails the build unless it is calling a writer as `app(Service::class)->method()` or is named in the test's allow-list, with its reason (today: creating one draft contract, and the contract builder's call to its service).
- **Prices:** read through the guarded `Catalogue` service, written through the contract-checked `Price` model. A price can be set only for a variant the contract sells, inside that contract.
- **Cross-contract:** the contract context is set to the named contract for every write, so another contract's rows can't be loaded, changed or deleted.
- **Failed write:** nothing is saved, including when the audit row can't be written.
- **Not built here:** images are not shown on screen (no signed-link route yet), the GST incl./excl. figures and mode setting (task 15), restore of archived records (task 19).
- **Tests:** `StaffCatalogueWritesTest`, `StaffCatalogueScreensTest`, `tests/Arch/StaffCatalogueRulesTest.php`, `LockedLunarPanelTest`.
