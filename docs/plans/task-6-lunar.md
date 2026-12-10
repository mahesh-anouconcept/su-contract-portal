# Task 6 — Adopt Lunar 1.5

Phase A lands after Task 5 and gives Task 3 a registered, locked staff panel. It also delivers the
contract catalogue and prices for each group. Phase B adds contract-owned carts and cart pricing.

## Phase A — Install and lock the staff panel

- Add the approved MIT release `lunarphp/lunar:1.5.0`. It requires `lunarphp/core:1.5.0` through
  `self.version`. Core supports PHP `^8.3` and Laravel `^12.0|^13.0`, requires `bcmath`, `exif`
  and `intl`, and brings in `lunarphp/nestedset:^1.0` (trial `1.0.0`).
  [Panel](https://packagist.org/packages/lunarphp/lunar) · [Core](https://packagist.org/packages/lunarphp/core) · [Nested set](https://packagist.org/packages/lunarphp/nestedset) · [Release](https://github.com/lunarphp/lunar/releases/tag/1.5.0)
- The trial used PHP 8.3.37, Laravel 13.46.0, PostgreSQL 17, Filament 4.17.5, Livewire 3.8.14 and
  Spatie Permission 6.25.0. Check the new lockfile against main and verify cPanel's PHP and extensions.
- Core migrations add catalogue, media, stock, channels, currencies, groups, customers and links to
  `users`, taxes, carts, orders, discounts and transactions. Keep the `lunar_` prefix for Lunar tables
  and use the same database connection as the audit log. Add timestamped app migrations after Lunar's.
- The lead owns or approves `composer.json`, `composer.lock`, provider registration and migration paths.
  Use `app/Lunar` and `tests/Feature/Catalogue`. Lead-approved overrides are `config/lunar/panel.php`
  in A (Scout off and PDF streaming off) and `config/lunar/cart.php` in B (pricing and cart guards).

### Guard, staff schema and permissions installed by Lunar

- `LunarPanelProvider` sets `auth.guards.staff` to the session driver and `staff` provider at boot.
  It sets `auth.providers.staff` to Eloquent with `Lunar\Admin\Models\Staff`. There is no staff
  password broker or reset-token table in these migrations. The `/lunar` panel defaults to its
  own login, and Filament app MFA with recovery codes is optional until Task 3 requires it.
- The five staff migrations leave one `lunar_staff` table with `id`, indexed `admin` (default false),
  indexed `first_name` and `last_name`, unique `email`, nullable `email_verified_at`, `password`,
  `remember_token`, timestamps and `deleted_at`. The nullable text fields `app_authentication_secret`
  and `app_authentication_recovery_codes` are encrypted by the Staff model's Filament traits.
  The final migration drops the old `two_factor_confirmed_at` column.
- `2023_05_31_100000_create_permission_tables.php` creates missing Spatie tables using its configured
  names. With defaults these are unprefixed `roles`, `permissions`, `model_has_roles`,
  `model_has_permissions` and `role_has_permissions`. Roles and permissions are unique on
  `(name, guard_name)` with teams off. Model pivots key on `(model_type, model_id)` and a role or
  permission ID. The role-permission pivot keys on both IDs. The migration clears Spatie's cache.
  Rollback drops all five tables, including any that were present before installation.
- On `MigrationsEnded` and `NoPendingMigrations`, `EnsureBaseRolesAndPermissions` resolves the panel and
  seeds `staff`-guard roles `admin` and `staff`. It seeds `settings`, `settings:core`,
  `settings:manage-staff`, `settings:manage-attributes`, `catalog:manage-products`,
  `catalog:manage-collections`, `sales:manage-orders`, `sales:manage-customers` and
  `sales:manage-discounts`, with zero staff accounts or assignments. Its legacy `catalogue:manage-*`
  renames lack a guard filter. Reserve those legacy names and verify repeat migrations preserve `web` permissions.
- Register the panel during normal, console and cached boot. Apply unconditional deny middleware to all
  panel routes and persist it on Livewire. Deny at the panel gate, disable stock login and provisioning
  (including `lunar:create-admin`), and keep standalone vendor PDF routes disabled. Lunar's default
  `Staff::canAccessPanel()` allows access, and its Gate callback checks the `admin` flag or permission.
- Lunar is the Southern Uniforms staff admin for catalogue, contracts and accounts. Task 3 wires
  sign-in and MFA for both guards, with mandatory Filament app TOTP on `staff` and a separate client
  panel for client admins and users on `web` with `users`. Task 4 reuses the Spatie tables for both
  guards and adds guard-specific roles and permissions. Open staff access only after both tasks'
  controls pass and an explicit staff permission and resource policies govern access.

### Catalogue, prices and audit

- Southern Uniforms staff manage one shared catalogue of global Lunar products, variants, media and
  options. Use Lunar's Product and ProductVariant models directly. Apply manifest overrides only to
  contract-owned customer groups and prices in A, then carts and lines in B.
- Use an audited `contract_products` model with `BelongsToContract`, an Eloquent `id` and a unique
  composite key on `(contract_id, product_id)`. Store selected variants in audited, contract-scoped
  child rows. Use composite FKs to the parent link and to the product's variant. Only linked, published
  products and selected variants enter client results. An unlinked item returns 404 by ID, including
  a custom item selected by another contract.
- Give each contract one Lunar customer group with a unique, required `contract_id` FK. Give its
  `lunar_prices` rows a required `contract_id` FK and enforce a same-contract composite FK to its
  group. Scope both models with `BelongsToContract`. Validate the variant type and its catalogue link
  on every price write, keeping ownership IDs out of mass assignment.
- All client listing, search, detail, media and quote reads start with the active contract's catalogue
  links in `app/Lunar`. Resolve membership and `ContractContext` before binding, including on Livewire
  updates. Check policies per action, validate with Form Requests or Livewire rules, and refuse missing,
  invalid or archived contexts. Limit returned fields and authorize media access through the same links.
  Keep client routes closed until Tasks 3 and 4 supply identity and permissions.
- Require group and currency, check `min_quantity = 1`, and enforce uniqueness across group,
  priceable type and ID, currency and minimum quantity. The guarded service filters by contract, exact
  group, linked variant type and ID, AUD and minimum quantity. It returns integer cents or marks the variant unavailable.
  Lunar can select a null-group base price, a base tier, a default group or groups from linked customers.
  The catalogue and cart both use the guarded service exclusively. Defer quantity breaks.
- Use Task 5's OwenIt auditing and `AuditedWrites` for contract records and links. For global Product,
  ProductVariant, media and option changes, controlled staff actions write before/after snapshots to the
  existing OwenIt audit model in the same transaction, with null `contract_id`. Record the actor on
  the correct guard and derive contract audit IDs from the records. Keep app-role audit grants append-only.
- Keep native vendor CRUD and association actions closed until audited paths are ready. In particular,
  guard product creation against Lunar's automatic customer-group pivot sync. Use per-record writes,
  refuse quiet and bulk writes, and prevent cascades that would skip link audits.

## Phase B — Guard carts and price every line

- Scope carts and lines with `BelongsToContract` and required contract FKs. Enforce a same-contract
  composite FK from line to cart. Find each cart by active contract and authenticated `web` owner,
  each line within that cart, and the group via the contract. Use the app membership as the identity
  boundary. Defer Lunar customer provisioning and refuse unexpected cart customer associations.
- Replace Lunar's `GetUnitPrice` in `lunar.cart.pipelines.cart_lines` with the Phase A lookup. Supply
  unit prices and tax inputs to Lunar's calculation. Replace group-based availability with the scoped
  catalogue check and keep quantity and stock validation. Remove default eager loads of variant prices.
- Authorize every cart action and recheck all stored lines before recalculation. Refuse stale links,
  missing prices and mismatched groups or variants. Reprice on the server and ignore browser totals.
  Keep guest carts, automatic session association and merges, and discount processing off this path.

## Tests first and release checks

- In A, prove both contracts can see one shared SKU at their own price. Refuse foreign or unlinked
  products, variants, media, groups and prices in both directions across lists, search, IDs and relations.
  Check foreign writes and attaches, duplicate prices and the composite FKs. Exercise the price lookup
  with base, tier and foreign competitors on the vendor schema, then verify final constraints on writes.
- In A, run clean, upgrade and no-op migrations with synthetic data. Assert the exact staff schema,
  seeded permissions, unchanged `web` roles and permissions, and no staff provisioning. Test cached
  routes and config, login, direct resource access and Livewire refusal for guests, clients and even a
  valid staff fixture with `admin` set. Test allow and deny for each permission before enabling its UI.
- In B, assert real Lunar quotes in AUD cents. Test foreign carts and lines both ways, foreign variants
  on owned carts, forged amounts, changed prices and removed links, and missing prices with an
  other-group price present. Assert failed creates, updates, deletes and attaches leave data unchanged.
- In both phases, test audit actors, before/after values, scope, rollback on audit failure, and chain integrity.
  Check vendor migration callbacks for unaudited writes such as weight-unit normalization and use
  lead-reviewed one-time migrations where needed. Use the cPanel release backup and prefer a forward fix.
- Run `herd php vendor/bin/pest -c phpunit.codex.xml` on the isolated test database, Pint, Larastan,
  Composer audit and gitleaks. Require green CI and cross-review. Update the feature reference for
  each exposed action with its purpose, permissions, reversal and test.

Checkout, order placement, payment, refunds, allowances, approvals, delivery and fulfilment follow in later tasks.

## Build notes (Phase B)

- **The cart owner is the membership** (`lunar_carts.membership_id`). It has a composite FK to `contract_user (contract_id, id)`. Lunar's `user_id`, `customer_id`, `merged_id` and `coupon_code` must stay empty (database CHECK). Lunar customer provisioning stays deferred.
- **Lunar's cart methods are replaced on the app `Cart` model.** `add`, `addLines`, `remove`, `updateLine`, `updateLines`, `clear`, `associate`, `setCustomer`, `addAddress`, `setShippingAddress`, `setBillingAddress`, `setShippingOption`, `setTaxZone` and `createOrder` all throw. The checkout tasks add their own audited paths. Lunar's update and clear actions write lines in bulk without audits. `App\Lunar\Cart\ContractCart` writes each line as an audited model instead. It runs Lunar's configured validators: quantity, stock, and the contract catalogue in place of `CartLineAvailability`. It then calls Lunar's `recalculate()`, all in one transaction.
- **`ApplyDiscounts` is removed** from `lunar.cart.pipelines.cart`. Lunar's `CartSessionAuthListener` (sign-in cart association and merge) is unregistered.
- **Tax stays Lunar's.** Prices are stored excluding GST (`stored_inclusive_of_tax` false), fixed in the app's `config/lunar/pricing.php` rather than Lunar's `LUNAR_STORE_INCLUSIVE_OF_TAX` variable, so a changed variable cannot change what stored prices mean. Owner decision pending: GST-inclusive vs exclusive; changing it needs a migration of every stored price. GST comes from Lunar's tax zones and classes, so staff must set up the default AU zone and its GST rate.
- **A removed catalogue link is not blocked in the database.** No FK runs from cart lines to the contract's variant selections, because one would stop staff from unselecting a variant that sits in someone's cart. Instead, `ContractCart` marks the stale line unavailable with a reason (link removed, product unpublished, price missing, or sold in packs), leaves it out of the totals, and never deletes it. The person removes it; changing or adding other lines still works; `assertCheckoutReady()` refuses while one remains. `GuardedUnitPrice` still refuses any such line that reaches the price pipeline.
- **Pack variants (`unit_quantity` above 1) are refused.** Lunar works out a pack line's subtotal as `(int) round(cents / unit_quantity * quantity, 2)`, and the `(int)` cast drops cents. Pack pricing needs its own whole-cent design before it is allowed.
