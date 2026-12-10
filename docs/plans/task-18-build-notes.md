# Task 18 build notes: staff catalogue screens

Branch `claude/catalogue-build`, stacked on `claude/cart-pricing`. Plan: `docs/plans/task-18-staff-catalogue.md` on `claude/ops-plans` (with Revision 1). Feature reference: "Staff catalogue (Task 18)" in `docs/feature-reference.md`.

## What was built

- **Audited model classes** (Lunar model replacement, as for `Price` in 6A): `App\Lunar\Models\Product`, `ProductVariant`, `Media` (set as `media-library.media_model` in `register()`, so Spatie's file-deleting observer attaches to it), and `StockMovement` (new table `stock_movements`). They use `AuditedWrites` and OwenIt auditing; audit rows carry no contract id (shared records). Saving the plain Lunar classes is refused (`refuseBaseClassWrites`). Factories: `Database\Factories\CatalogueProduct*Factory`.
- **Writers** (`app/Lunar/Staff`): `ProductWrites`, `VariantWrites`, `StockWrites`, `ImageWrites`, `ContractCatalogueWrites`, with `ActsAsStaff` (re-reads the signed-in staff member, active and MFA, checks the permission, makes the staff guard the audit actor). `Cents` parses dollars to integer cents by string arithmetic. `App\Audit\LinkAudit` writes explicit audit rows for pivot links (collections, option values).
- **Screens**: `ProductResource` (list, create, edit, archive) with `VariantsRelationManager` (add, edit, set stock, archive) and `ImagesRelationManager` (upload, move up/down, delete); `ContractCatalogue` page (products, variants, prices). Reopened one by one in the plan's order; routes added to the `StaffPanelAccess` allow-list. Every other Lunar route stays 403 (test walks all `filament.lunar.*` GET routes).
- **Permissions** (Shield names, in `StaffPermissions`): `ViewAny|Create|Update|Delete:Product`, `…:ProductVariant`, `…:ProductImage`, `Update:ProductStock`, `ViewAny:ContractCatalogue`, `Update:ContractProduct`, `Update:ContractPrice`. Product ones come from Shield; the rest are in `ACTION_ONLY`. Policies: `ProductPolicy`, `ProductVariantPolicy`, `MediaPolicy`.

## Shared files touched (lead's OK assumed from the task brief)

`config/filament-shield.php` (product resource methods, page excluded), `app/Lunar/LunarCoreServiceProvider.php`, `app/Lunar/LunarPanelServiceProvider.php`, `app/Lunar/Http/StaffPanelAccess.php`, `app/Lunar/Catalogue.php` (`priceRow`, `unitPricesByVariant` for staff: prices of unpublished products), `app/Lunar/GlobalCatalogueWriter.php` (now options and option values only), `app/Filament/Outcome.php` (shows validation and ownership refusals).

## Existing tests changed

- Four test files import `App\Lunar\Models\{Product,ProductVariant,Media}` instead of Lunar's base classes (base writes are now refused).
- `GlobalCatalogueAuditTest` now exercises the writer on a product option.
- `ContractCartTest`: `$this->shared->refresh()` before a stock edit (the stale-record check needs the real row).
- `RestoreAndLockdownTest`: the "unnamed ability" probe uses `ViewAny:Order`, since `ViewAny:Product` is now a real permission.

## Deviations and decisions

- **Images are not shown.** Plan: served only through a signed route. No route serves files yet, so the screen lists name, type and size only. Needed with the client catalogue or a staff preview task.
- **Stock movement table** added (Lunar 1.5 has none).
- **Price reason** is stored as the audit row's tag (`reason: …`), because audit rows have no reason column.
- **Conversion audits:** Lunar's image conversions update the media row several times; each is audited (noise, not a gap).
- **Cross-contract guard** lives in the writers and the existing `Price`, `ContractProduct`, `ContractProductVariant` models (composite foreign keys from 6A); no new migration for them.
- Draft products can be priced before publishing (the staff price lookup ignores product status; the client reader still requires published).
- Allowance reservations (12A) do not exist yet, so stock does not read them.

## Final-review fixes

- **Side-table rows:** product creation no longer writes `lunar_urls` or `lunar_channelables` (unaudited). `LunarCoreServiceProvider` sets `lunar.urls.generator` to null at boot, removes the `HasChannels` created listener for the audited product (like `HasCustomerGroups`), and removes `ProductObserver@deleting`, whose bulk association delete would run on every archive. Creation also works with no default language.
- **Reference data:** `App\Lunar\ReferenceData`, run by a migration, adds what is missing (default language `en`, AUD as default currency, one product type, default tax class, Australia, an Australian tax zone with 10% GST). Idempotent; each record written has its own audit row (actor: the system). `TestCase::setUp` clears these tables so existing tests build their own; the provisioning test runs it explicitly.
- The default zone's `price_display: tax_exclusive` matches `config/lunar/pricing.php` (`stored_inclusive_of_tax` false). The GST mode stays a task 15 super-admin setting; changing it there is the reversal.
- Reference data fills gaps separately: an existing default tax zone does not stop a missing default tax class or rate being added.
- `setPrice` throws a `ValidationException` ("The AUD currency is missing...") instead of a 404.
- Contract catalogue: archived contracts are not offered and not loaded; the picker is a search (50 results) instead of a 200-row list.
- Image upload also needs a jpg, jpeg, png or webp file name extension.
- Variant add and edit show a writer's refusal as a notification.
- `ContractCatalogueWrites::setVariants` is not called by any screen but is kept: the writer tests use it for the stale-set and cross-contract checks. Remove it with those tests if the owner wants.

## Required in 15

GST pricing mode is **not built here**, per the owner decision of 10 December: the "Prices are entered including GST / excluding GST" setting, its step-up conversion with preview, and showing both incl. and excl. GST figures on the price screens belong on the Business details screen (task 15). `config/lunar/pricing.php` is unchanged (`stored_inclusive_of_tax` false). The contract catalogue shows prices "AUD, as stored" until then.

## Checks

Full suite, Pint, PHPStan (level 6, 2G), `composer audit` and `gitleaks detect` results are in the pull request.
