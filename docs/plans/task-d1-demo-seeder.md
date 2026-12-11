# Task D1: demo data for hand testing (plan)

**Owner:** Claude. **Reviewer:** Fable (stands in for Codex). **Date:** 11/12/2026. **Base:** main 280717d.

## What it builds

A local seeder, `Database\Seeders\DemoSeeder`, run with `artisan db:seed --class=DemoSeeder`. The owner uses it to test the portal by hand.

- **People:** one super admin, and per contract one contract admin and two employees. All emails end in `example.test`.
- **Contracts:** three, one of each type.
  - **Demo Employer Pays:** employer pays everything, client admin approves, 14-day invoice cycle, business details for invoices.
  - **Demo Allowance:** 4 units a year per person (starter and yearly replacement), card for extras, 30-day invoice cycle.
  - **Demo Employee Pays:** every item paid by card through Stripe. The seeder sets no Stripe keys.
- **Each contract:** a brand colour, 3 to 5 products with sizes and prices, published settings, a delivery address for each person.
- **Sample orders (updated 11/12/2026, after B1 to B4a):** every contract has orders in many states: awaiting approval or payment, approved, sent, shipped, delivered, invoiced (an invoice run), and returned with a refund (a split refund on the allowance contract). History is spread over 65 days.
- **Tester guide:** `docs/demo/testing-guide.md`.

## How it works

Everything goes through the app's own services (invitations, contract builder, publisher, catalogue writers, allowance rules, checkout, approvals, shipment recorder, invoice generator). There are no raw inserts and no query-builder writes to audited models.

- The seeder signs a person in on the right guard for each call, as the tests do.
- Services need an actor with an authenticator secret. The seeder sets a temporary secret on the person for the call and clears it afterwards. A real secret that a tester enrolled is never touched. The tester is still asked to enrol on first sign-in.
- Invitations are accepted through `ClientInvitations::accept` with one random password for the run. The seeder catches the invitation link instead of emailing it. The password is printed once, never stored.
- The staff super admin is created like the test helper does it (no first-admin command works when staff exist), then given the `super_admin` role through `StaffRoles::assignFromConsole`.
- Contracts publish once, with main's keys (`who_pays.payer_model`, `approval.mode`, `who_can_order`, `allowance`).
- Orders use checkout. A card payment goes through `StripeEventProcessor` with a `payment_intent.succeeded` event. Approval uses `OrderApprovals`. Sending uses `ShipStationOrders::push` and shipments use `ShipmentSync`, both against `DemoShipStationApi` (a stand-in). Delivery uses `DeliveredSweep`. Invoices use `InvoiceGenerator` and `InvoiceSender`. Returns use `ReturnRequests` and `ReturnCompletion`, and refunds use `RefundSender` against the test Stripe fake (`Tests\Support\FakeStripe`, so the seeder needs dev packages). No real call is made.
- ShipStation's key and store id are saved (audited) only when the first send needs them and the owner has none, and are deleted at the end of the run.
- Time moves back with `Carbon::setTestNow` so each step happens on its own day, then the clock is restored.

## Who runs it

The owner or the lead, on a local database only. `migrate` first, never `migrate:fresh`.

## Risks

| Risk | Control |
| --- | --- |
| Run on production or staging | Refuses unless `app()->environment('local', 'testing')`. Tested. |
| Running twice duplicates data | Every record is looked up by a stable name or email first. Tested. |
| A password is written to disk | Printed once to the console only. Not logged, not in any file. |
| Temporary authenticator secret left behind | Cleared in a `finally` block. Tested. |
| Real Stripe or ShipStation calls | None made. Stripe's transport is the test fake and ShipStation is a stand-in. |
| Cross-contract leaks | Every record is made inside its contract context. A two-client test proves separation. |
| Engine reads blocks the builder does not write | Fixed on main by B2 and B4a. The seeder now publishes only the builder's blocks. |

## Tests (`tests/Feature/Demo/DemoSeederTest.php`)

1. Refuses in production and in staging, and creates nothing.
2. Runs twice and creates nothing new.
3. Creates exactly the listed users, contracts and orders.
4. Two-client separation: contract A's admin cannot see contract B's people or orders; every demo record has a contract.
5. Passwords work for sign-in but are not stored in plain text; MFA is unset after the run.

## Checklist

- [x] Plan and draft PR
- [x] DemoSeeder
- [x] Tester guide
- [x] Tests
- [x] Full suite (1975 passed), pint, phpstan, composer audit
- [x] Brought up to date with main (merge, 11/12/2026): workarounds removed, orders in every state, invoices, returns and refunds, testing guide rewritten, seeder tests extended

## Findings for the lead

- **B1 and B2 closed the earlier gaps.** Shipping real checkout orders works, and the builder and the engine use the same keys. The workarounds are gone.
- **No screen or rule creates product options (sizes).** The seeder opens the `write-lunar-catalogue` gate for its own run so the global writer can save them.
- **No service creates accounts (branches).** The seeder saves them through the audited model.
- **The super admin keeps an authenticator secret.** The database floor refuses to clear it. The key is printed once.
- **Integration keys.** There is no service to save ShipStation keys without a fresh one-time code, so the seeder saves them through the audited model for its own run and removes them.
