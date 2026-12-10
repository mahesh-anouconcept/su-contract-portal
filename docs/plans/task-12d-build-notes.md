# Task 12D build notes

What was built, against `docs/plans/task-12d-addresses.md` (on `claude/launch-scope`).

## Owner action needed before production

**Confirm the Neon plan's storage before G-NAF is imported in production.** The full file is about 15 million addresses and needs roughly 3 to 5 GB of database storage, plus its search index. Until it is imported, suggestions return nothing and manual entry still works (the suburb check is skipped). The importer is `gnaf:import <folder>`; it has not been run against real data anywhere.

## Built

- `person_addresses` (contract-scoped, audited, composite foreign key to the membership, one default per person by a partial unique index) and `PersonAddresses` (every write re-checks the actor and the person under row locks).
- Client permission `people.manage-addresses`; staff permissions `ViewAny:PersonAddress` and `Update:PersonAddress`.
- My details page, the banner, the People list action, badge, filter and reminder email, and a staff "People's addresses" page.
- `DeliveryRules` now offers the person's own address, and refuses ordering while a contract lists it and the person has none.
- G-NAF: `gnaf_addresses`, `gnaf_suburbs`, `gnaf_street_types`, `gnaf:import` (streams the PSV files), `AddressSuggestions` (4+ characters, 10 results, indexed prefix search on a `C`-collated key, 500 ms budget, 30 searches a minute per person) and the reusable `AddressFields` Filament field.

## Deviations and loose ends

- The "Find an address" box is used on the people forms only. Retrofitting it to branch and account addresses, checkout and other staff screens is left for those screens' tasks (13A at checkout).
- Admins edit a person's default address from the People list; managing several addresses for someone else is not built (the person does that in My details).
- The suburb check uses G-NAF only after it has been imported.

## Required in 13A

- At checkout, show the address form inline when the wearer has none and the orderer may edit it (the delivery choices return a "needs address" choice; submit through `DeliveryRules::saveAddress()`).
