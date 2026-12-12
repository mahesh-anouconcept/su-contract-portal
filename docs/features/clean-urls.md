# Clean URLs and sign-in at /admin

| Button or address | What | Why | Who | How to reverse | Tested by |
| --- | --- | --- | --- | --- | --- |
| `/admin` (signed out) | Filament's own `Login` page is the panel root (`loginRouteSlug('/')`). It is a normal Filament route, so its Livewire updates (password, app code, throttle) work. Signed in, `/admin` redirects to the dashboard at `/admin/dashboard`. | One address to remember. | Anyone (guests). | Remove `->loginRouteSlug('/')` and the `StaffDashboard` page override. | `SignInAtAdminTest`, `SignInEndpointTest`, `StaffSignInTest` |
| `/admin/login` | Redirects for good (301) to `/admin` (`OldSignInAddressController`). A signed-out visit to a deep link (for example `/admin/orders`) goes to `/admin`; the intended address is kept for after sign-in. | Old bookmarks keep working. | Anyone. | Remove the `auth.login-old` route. | `SignInAtAdminTest` |
| Contract slug | Each contract has a unique readable `slug`, made from its name on create (`harbour-hotels`, then `harbour-hotels-2`). It always holds a letter, so it can never look like an old id. It does not change when the contract is renamed. The migration back-fills existing contracts in id order. | Readable addresses. | Set by the system. | Drop the column (migration `down`). | `ContractSlugTest` |
| `/admin/contracts/{slug}` | The contract hub (was `/admin/contracts/{id}/hub`). | Readable address. | Staff who may see the contract list and that contract. | n/a | `ContractHubTest`, `CleanContractUrlsTest` |
| `/admin/contracts/{slug}/rules` | The contract builder (was `/admin/contracts/{id}`). | Readable address. | As before. | n/a | `BuilderScreensTest` |
| `?contract={slug}` | Every staff page that works inside one contract, the price grid, the contract emails page and the dashboard filter now take the slug (was the id, or `?contractId=`). The contract is looked up only among the contracts the person may see. | Readable addresses. | As before. | n/a | `CleanContractUrlsTest`, the screen tests |
| Old numeric addresses | `/admin/contracts/12`, `/admin/contracts/12/hub`, `?contract=12` and `?contractId=12` redirect for good (301) to the slug address, but only for a contract the person may see. Otherwise they answer 404, so no slug is ever shown for a contract the person cannot open. | Old bookmarks and emails keep working. | Staff. | Remove `RedirectOldContractIds` and the hub's old-address route. | `CleanContractUrlsTest` |

Slugs are labels, not secrets. Every policy, the contract scope and the two-client tests stay.

Stays numeric (no unique human key exists yet): orders (`?order=`; Lunar's `reference` column is never filled, the shown reference is the id), invoices (`?invoice=`; drafts have no number), returns, people (`?membership=`), products and variants (admin and shop), account ids, and the contract filter inside table filters (`tableFilters[contract][value]=`).

The client portal keeps `/login`. It is the site root, so no sign-in could sit at the same address as the shop.
