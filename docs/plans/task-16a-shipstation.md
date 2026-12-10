# Task 16A: ShipStation dispatch, shipments and delivered (refreshed plan)

**Owner:** Claude. **Reviewer:** Codex; Fable stands in while Codex is out. **Date:** 11/12/2026. **Base:** main db7cfc9.

This plan replaces the launch half of the Task 16 plan in PR #20. Task 16B (order edits, returns and exchanges) follows later.

## Rules

- ShipStation keys come from the super admin's integration settings (Task 21). Missing keys never block work: the system skips the step and shows a notice.
- Only a ShipStation **test store** is used. Live systems are read-only (rule 9).
- Tests use `FakeShipStationApi` with `Http::preventStrayRequests`.
- The ShipStation API facts below (V1 Basic auth, unsigned V1 webhooks, no sandbox, about 40 calls a minute) must be checked against ShipStation's V1 documentation during the build.

## What 16A builds

1. **Sending orders** (every minute).
   - Each `approved` order goes to `createorder` with the key `SU-{order}-{batch}`.
   - The store is fixed to `store_id`.
   - Each line carries `lineItemKey`, our line id.
   - The order then moves to `sent_to_shipstation`.
   - Sending again updates the same key.
2. **Reading shipments.** Polling is the source of truth.
   - Every 5 minutes, the system calls `GET /shipments` for the store, starting from a stored modify-date cursor with some overlap.
   - The webhook only triggers an immediate poll.
3. **Webhook.**
   - The URL carries a secret token, checked with `hash_equals`. A wrong token gets 404.
   - The request body is ignored, including `resource_url`.
   - The webhook is rate-limited.
   - The lead adds the route and the CSRF exemption.
4. **Idempotency.**
   - `shipstation_shipment_id` is unique.
   - There is one shipment line per shipment and order line.
   - An order line's `shipped` count is always recalculated as a sum, never added to.
5. **Finding the order.** `ShipStationOrderLookup` is the only class allowed to lift the contract scope, and it is on the allow-list. It finds the order by key, then sets the contract context.
6. **State moves.**
   - Some units shipped: `PartiallyShipped`.
   - All units shipped (excluding cancelled units): `Shipped`, and the `OrderShipped` email goes out through `OrderEmails::shipped()`.
   - A voided shipment that was never processed is ignored. If it was already processed, staff get an alert and the order is not moved back automatically.
7. **Delivered** (daily, 04:30 Sydney time). The order moves from shipped to delivered when tracking confirms delivery, if ShipStation provides it. Otherwise it moves when the last ship date plus N days has passed (default 14). Task 15's `BillableFrom` reads this move.
8. **Cancel the rest** (fixes the billing dead end).
   - Cancelling a `PartiallyShipped` order releases and refunds the unshipped units, through `OrderExits`.
   - It writes a `cancelled` count on each line and cancels the rest of the ShipStation order.
   - The order then moves to **`Shipped`**, not `Cancelled`, so it is still delivered and billed.
   - `OrderState`: `PartiallyShipped` may now move only to `Shipped`.
9. **Dispatch page** (`ViewAny:Shipment`). It shows unsent orders, failures and the last sync. `Resend:Shipment` is action-only.
10. **Tracking.** The tracking number and link are shown on the 11A order page and in 13B My orders.
11. **Settings.** New `Integrations::KEYS` entries: `shipstation.store_id` and `shipstation.webhook_token`.

## What could go wrong, and the tests

- **Webhooks:** a duplicate or forged webhook; a missed webhook, which polling catches.
- **Shipments:**
  - a shipment seen twice
  - a shipment carrying another contract's order key (two-client test: it never changes another contract's order)
  - a partial shipment, then the rest
- **Order changes:** cancel the rest; a voided shipment.
- **Failures:** missing keys; a 429 response, where the run stops early and resumes on the next run.
- **Dates:** the delivered date across a Sydney daylight-saving change.
- **Permissions:** both directions for the dispatch page and Resend.

## Files

- **Migration** `2026_12_13_100000` creates:
  - `shipstation_dispatches`
  - `shipments`
  - `shipment_lines`
  - `shipstation_sync_state`
  - a `cancelled` column on order lines
- **`app/Shipping/`:**
  - `Ports/ShipStationApi`
  - `HttpShipStationApi`
  - `ShipStationOrders`
  - `ShipmentSync`
  - `DeliveredSweep`
  - `ShipStationOrderLookup`
- **Webhook controller.**
- **Commands:** `shipstation:push`, `shipstation:sync`, `orders:mark-delivered`.
- **Feature manifest:** `app/Features/shipping.php`, binding `ShipStationApi` to the HTTP version.
- **Lead OK for edits to other features:** `OrderState`, `OrderExits`, `OrderEmails`, `Integrations`, `OrderDeskRecord` and `MyOrders`, display only. The lead also adds the routes and the schedule lines.
- **Tests:** `tests/Feature/Shipping/*` and `tests/Helpers/Shipping.php`.
- **Docs:** `docs/features/task-16-shipstation.md`.

## Open question (Fable decides for the owner; the owner may override)

How many days after shipping does an order count as delivered when there is no tracking confirmation? Default: 14.

## Checklist

- [ ] Plan review (Fable)
- [ ] Build
- [ ] Interim review (Opus)
- [ ] Final review (Fable), CI green, merge
