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
- **Sample orders:** awaiting client approval, approved, shipped then delivered with a draft invoice, and an allowance order. A returns order is skipped: `app/Returns` is not on main.
- **Tester guide:** `docs/demo/testing-guide.md`.

## How it works

Everything goes through the app's own services (invitations, contract builder, publisher, catalogue writers, allowance rules, checkout, approvals, shipment recorder, invoice generator). There are no raw inserts and no query-builder writes to audited models.

- The seeder signs a person in on the right guard for each call, as the tests do.
- Services need an actor with an authenticator secret. The seeder sets a temporary secret on the person for the call and clears it afterwards. A real secret that a tester enrolled is never touched. The tester is still asked to enrol on first sign-in.
- Invitations are accepted through `ClientInvitations::accept` with one random password for the run. The seeder catches the invitation link instead of emailing it. The password is printed once, never stored.
- The staff super admin is created like the test helper does it (no first-admin command works when staff exist), then given the `super_admin` role through `StaffRoles::assignFromConsole`.
- Shipping drives `ShipmentRecorder` with a made-up shipment. No ShipStation call is made and no key is set. Time moves back with `Carbon::setTestNow` so the delivered order is old enough to invoice, then the clock is restored.

## Who runs it

The owner or the lead, on a local database only. `migrate` first, never `migrate:fresh`.

## Risks

| Risk | Control |
| --- | --- |
| Run on production or staging | Refuses unless `app()->environment('local', 'testing')`. Tested. |
| Running twice duplicates data | Every record is looked up by a stable name or email first. Tested. |
| A password is written to disk | Printed once to the console only. Not logged, not in any file. |
| Temporary authenticator secret left behind | Cleared in a `finally` block. Tested. |
| Real Stripe or ShipStation calls | None made. The seeder never sets keys. |
| Cross-contract leaks | Every record is made inside its contract context. A two-client test proves separation. |
| Engine reads blocks the builder does not write | Found in code: the builder writes `who_pays.payer_model` and `approval`, the order engine reads `who_pays.card_extras`, `employer_pays_all` and `approvals`. The seeder publishes the builder blocks plus the engine fields. Reported to the lead. |

## Tests (`tests/Feature/Demo/DemoSeederTest.php`)

1. Refuses in production and in staging, and creates nothing.
2. Runs twice and creates nothing new.
3. Creates exactly the listed users, contracts and orders.
4. Two-client separation: contract A's admin cannot see contract B's people or orders; every demo record has a contract.
5. Passwords work for sign-in but are not stored in plain text; MFA is unset after the run.

## Checklist

- [ ] Plan and draft PR
- [ ] DemoSeeder
- [ ] Tester guide
- [ ] Tests
- [ ] Full suite, pint, phpstan, composer audit
