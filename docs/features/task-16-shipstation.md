# ShipStation dispatch, shipments and delivered (Task 16A)

Approved orders go to ShipStation. Shipments come back by polling. Shipped orders become delivered. The rest of a partly shipped order can be cancelled without losing the billing of what shipped. Task 16B (order edits, returns, exchanges) follows later.

## What a staff member must do first

- ShipStation has **no sandbox** (live systems are read-only, rule 9). Use a **test store** only. Until the owner confirms a test store, keys stay unset and nothing calls ShipStation.
- The super admin opens **Integrations**, then **ShipStation settings**, and saves the API key, API secret and store id (a fresh one-time code is asked for).
- The super admin then chooses **New ShipStation webhook address**, and registers the address shown (once) in ShipStation. This is optional: without it, polling still finds every shipment within 5 minutes.
- Missing settings never block work. Orders wait, the **Dispatch** page says why, and nothing is lost.

## The flow

1. **Every minute** `shipstation:push` sends up to 20 `approved` orders. The ShipStation order key is `SU-{order}-{batch}`. Each line carries its own line id as `lineItemKey`. The order becomes `sent_to_shipstation` only after ShipStation accepted it, in one transaction with the dispatch record. Sending again updates the same ShipStation order.
2. **Every 5 minutes** `shipstation:sync` reads the store's shipments (created, and voided) from a saved bookmark minus one day of overlap. The first run looks back 7 days. A 429 stops the run early and the bookmark stays, so the next run resumes. One poll runs at a time. A run reads at most 10 pages of a list. If a list is longer, the bookmark does not move, the page reached is saved (`resume_list`, `resume_page`), staff are alerted, and the next run goes on from that page. A shipment whose key starts with `SU-` but matches no order sent from this portal raises one staff alert per ShipStation order id (not on every poll) and changes nothing.
3. **The webhook** (`POST /shipstation/webhook/{token}`) only asks for a poll sooner. Its body is never read (including `resource_url`).
4. **A shipment** is matched to its order by the order key, the ShipStation order id and our store id. Its items are matched to order lines by `lineItemKey`. An order line's `shipped` is recalculated as the sum of its shipment lines, never added to. Some units shipped: `partially_shipped`. All units shipped or cancelled: `shipped`, and the shipped email goes to the buyer.
5. **Daily at 04:30 Sydney time** `orders:mark-delivered` moves `shipped` orders to `delivered` **10 days** after the last shipment's ship date (Fable's choice for the owner; the billing cycle adds 14 or 30 days on top). Task 15's "billable from" reads this move.

## Buttons and rules

| Button or rule | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Dispatch page (Orders menu) | Lists orders sent to ShipStation, waiting or failed, with the last problem and the tries. Shows whether ShipStation is set up, how many approved orders wait, when shipments were last read, and shipments that need a person | One place to see what is stuck | Staff with `ViewAny:Shipment` and an authenticator app, for contracts they may see | Read only | `DispatchPageTest` (holder and super admin allowed; other roles, no-MFA and client users refused; limited, empty and full views; permission taken away mid-session) |
| Send again (Dispatch page) | Sends an order to ShipStation again now (the same key, so ShipStation updates the same order). A failed or waiting approved order is sent. Says why if it cannot | A failure was fixed, or the order changed | Staff with `Resend:Shipment` who may see the contract. Checked again by the service | Not needed: the same key updates the same order | `DispatchPageTest` (both directions, other contract refused, crafted call refused, failure and not-set-up messages) |
| Cancel the rest (order page) | On a **partly shipped** order the Cancel button becomes **Cancel the rest** and asks why. Units not yet shipped are released from the allowance, refunded to the card if the card paid, written as `cancelled` on each line, and ShipStation is told. The order then moves to **shipped** (not cancelled), so it still becomes delivered and billed for what shipped. Only product lines are cancelled. A refund is never more than what is left of the line (earlier refunds count), and a line with nothing left is skipped. Freight is earned and stays. A card-paid decoration line that links to one product line (same item, person, payer and quantity) is refunded for the cancelled units' share, with the same cap. A decoration line that does not link raises a staff alert naming the order and lines, so a person refunds it (use Refund an item). Adjustment lines are not refunded here. The orders desk, its export and "Billable from" show the employer amount net of cancelled units (`CancelledUnits`) | Fixes the billing dead end: a partly shipped order could never be delivered | Staff with `Cancel:Order` who may see the contract, or the buyer who placed the order | Not reversible. The client orders again | `CancelRestTest`, `ReviewFollowUpsTest` (billable net of cancelled units, part-refunded and $0 lines, freight and decoration), and the rewritten `OrderExitsTest` case (every money assertion kept) |
| New ShipStation webhook address (Integrations) | Makes a random token, stores it as an encrypted secret, shows the full address once. The old address stops working at once | The address is the only credential of an unsigned webhook | Super admin, with a fresh one-time code | Make another one | `IntegrationSettingsTest` (ShipStation group) |
| Tracking (order page, My orders) | Shows each shipment with date, carrier, units and tracking number. Known carriers (Australia Post, UPS, FedEx, DHL Express) get a link built from a fixed address. Cancelled units show beside shipped ones | The person asks "where is my parcel" | Staff who may open the desk; the person whose order it is | Read only | `TrackingDisplayTest`, `HttpShipStationApiTest` (links) |

## Rules the build enforces

- **Contract separation:** `ShipStationOrderLookup` is the only shipping class that lifts the contract scope (on the architecture allow-list). It finds the dispatch by key **and** ShipStation order id **and** store id, then runs the work inside that contract and clears the context afterwards, even on failure. A shipment that names another contract's lines is kept as `skipped` and changes nothing.
- **Idempotent:** the ShipStation shipment id is unique; there is one shipment line per shipment and order line. A shipment seen again changes nothing and sends no second email.
- **A shipment that cannot be applied** (an unknown `lineItemKey`, more units than ordered, units already cancelled, an order that has ended) is kept as `skipped` with a note and staff get one alert. It never blocks the bookmark.
- **A voided shipment:** one voided before we processed it is ignored. One voided **after** is marked and staff get one alert. It does **not** change `shipped` (which drives billing) and the order is not moved back. Staff resolve it.
- **Database checks:** `shipped + cancelled <= quantity` on every order line. The database also no longer allows `partially_shipped` to `cancelled`.
- **Alerts** carry order numbers only, never names or addresses.
- **The webhook:** unsigned in ShipStation's V1, so the secret token in the address is the only credential. **Known V1 limit:** the token sits in the URL path, so it shows in the cPanel access logs. If the logs are exposed, rotate the token with "New ShipStation webhook address" at once. A missing or wrong token is a 404. It is throttled (30 a minute) before the token is checked. It is CSRF-exempt like Stripe's.
- **Tests never reach ShipStation:** every test uses `FakeShipStationApi` and `Http::preventStrayRequests`. `HttpShipStationApiTest` uses `Http::fake`.

## ShipStation facts, checked against the V1 documentation (11/12/2026)

- Basic authentication with the API key and secret. About 40 calls a minute. A 429 carries `X-Rate-Limit-Reset`.
- `POST /orders/createorder` creates or updates by `orderKey`. A shipped or cancelled order cannot be updated.
- `GET /shipments` has `createDateStart`, `voidDateStart`, `storeId`, `includeShipmentItems`, paging. **It has no "modified since" filter** and **no delivery status**. Times are Pacific time without a zone.

## Deviations from the plan, and things the next task must know

- The plan said a "modify-date cursor". ShipStation V1 has none for shipments, so the bookmark uses the **create date** (and the void date for voids) with a day of overlap. Every shipment is idempotent, so the overlap is safe.
- The plan said delivery comes from tracking "if ShipStation provides it". V1 does not, so only the **10 day rule** is built.
- **Task 15 (invoices):** `order_details.employer_total_cents` is not reduced when the rest is cancelled. An invoice must bill the employer for shipped units only (`lunar_order_lines.cancelled` holds the cancelled units). `SpendReport` already leaves cancelled employer units out.
- `OrderLine` is not audit-logged (the model switches logging off for every order line). The shipped count is therefore traced through the audited `shipments` and `shipment_lines` rows and the add-only state log.
- Settings: `shipstation.store_id` and `shipstation.webhook_token` were added to the Integrations page (a small edit to `IntegrationsPage` and `ManageIntegrations`, not in the plan's file list).
