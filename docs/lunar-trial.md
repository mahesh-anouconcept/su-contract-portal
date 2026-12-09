# Lunar evaluation

**Recommendation** — Build a light catalogue ourselves. Stable Lunar can supply the catalogue, cart and basic order persistence. We would still own client isolation, allowance accounting, order approval, and the controls that payment and fulfilment must enforce. Filament 4, Livewire 3 and 62 additional dependencies are a significant commitment for the catalogue and cart alone. The January release can use one SKU and product catalogue with explicit contract price records and the existing plan for a Filament admin.

This is the `trial/lunar` experiment. Keep the branch out of `main`.

| Question | Works? | How | Evidence |
| --- | --- | --- | --- |
| Contract prices | Yes, with application ownership checks | The same variant has a base price and two Lunar customer-group prices. A cart's customer supplies its group. The trial checks cart owner, customer membership and a single group before recalculating. It refuses a signed-out caller, both directions of foreign-cart access, a missing customer, a mismatched cart/customer and an ambiguous group assignment. Lunar can fall back to common prices or use several groups, so group pricing alone is insufficient for tenant isolation. | `LunarTrialTest::test_same_variant_has_distinct_prices_and_foreign_carts_are_refused_both_ways` |
| Split payer cart | Yes, with a contract rule | The same cart carries employer-covered and card-funded items. The trial reads Lunar line totals calculated on the server, ignores cart metadata purporting to set payer and prices, caps employer liability against the allowance and reconciles to the cart total in integer AUD cents. Tests cover both a fully employer-funded line and a line split between two payers. The prototype produces allocation totals and leaves reservation, invoicing, payment and refunds to the contract engine. | `LunarTrialTest::test_checkout_allocates_two_cart_lines_using_server_prices_and_allowance_in_cents` |
| Approval states | Yes, with application enforcement | Lunar creates a draft with a configured `awaiting-approval` status. Trial code locks the order for a decision, checks the approver's role and customer membership, and prevents a terminal decision being reversed or reset by resubmission. Pending and rejected orders fail the downstream eligibility check. Approved orders become eligible while still unplaced and without a payment transaction. Production payment and fulfilment entry points would each have to enforce that check. | `LunarTrialTest::test_orders_wait_for_a_contract_approver_before_the_downstream_gate_opens` |
| Laravel and Filament fit | Yes, with panel setup | Stable Lunar **1.5.0** and Lunar Core **1.5.0** installed on Herd PHP **8.3.37**, Laravel **13.46.0**, Filament **4.17.5**, Livewire **3.8.14** and PostgreSQL 17. Composer added 62 packages without updating or removing any existing package. No package was flagged as abandoned. The panel registers, has resources and sends guests to the staff login. Lunar's migration hook requires the panel to be registered and otherwise fails resolving it. The trial registers it in Laravel's testing environment. Compatibility with the future Shield/admin stack was outside the skeleton trial. | `LunarFitTest::test_stable_lunar_and_its_filament_panel_boot_on_the_pinned_stack` and the PostgreSQL migrations exercised by `LunarTrialTest` |
| Cost of leaving | Low for payer rules, higher for commerce data and admin | The same payer allocation rule runs on plain SKU/cents input and on amounts from a real Lunar cart. The trial adapter still uses Lunar pricing, cart and order models. Leaving after launch would require replacing those reads and writes, migrating variants, prices, carts and order history, and replacing Lunar admin screens. The test exercises the payer rule boundary. It does not exercise a data migration. | `LunarTrialTest::test_same_contract_rule_runs_with_plain_catalogue_amounts_or_lunar` |

The trial uses synthetic products with no shipping and a zero-rate tax fixture. It provisions Lunar's schema inside a transaction on local `su_portal_lunar` and rolls the transaction back. The application checkout prototype has no HTTP entry points. Production tenant scopes, database ownership constraints, audit controls and downstream integrations would be separate builds. Lunar 2.0.0-beta.2 requires PHP 8.4 through its dependencies and was excluded. [Packagist](https://packagist.org/packages/lunarphp/lunar) · [Lunar Core on Packagist](https://packagist.org/packages/lunarphp/core) · [Lunar on GitHub](https://github.com/lunarphp/lunar)

## Composer audit

```text
No security vulnerability advisories found.
```

Composer's platform check passed. Composer validation reported only the exact-version constraint warning, expected for a reproducible trial. The baseline has no Larastan executable or CI workflow. Those checks belong to the separate release-checks task.

## Reproduce

From the trial worktree with Herd PHP 8.3 and a local `su_portal_lunar` database configured in `.env`:

```sh
"$HOME/Library/Application Support/Herd/bin/php83" "$HOME/Library/Application Support/Herd/bin/composer" install
"$HOME/Library/Application Support/Herd/bin/php83" artisan test
"$HOME/Library/Application Support/Herd/bin/php83" vendor/bin/pint --test
"$HOME/Library/Application Support/Herd/bin/php83" "$HOME/Library/Application Support/Herd/bin/composer" audit
```
