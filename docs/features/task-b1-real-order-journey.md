# Task B1: orders placed through checkout survive every later step

## What was wrong
`OrderWriter` wrote each `tax_breakdown` entry as `{description, identifier, percentage, total}`. Lunar's `TaxBreakdown` cast needs `value` and `currency_code`. Lunar's activity-log hook runs that cast on every update of an order line. So shipping, cancel-rest, allowance cover and returns crashed on any order placed through checkout. Tests passed because they built orders with helpers that wrote `[]`.

## What changed
- **Shared builder:** `App\Orders\TaxBreakdowns::gst()` writes `{description: 'GST', identifier: 'gst', percentage, value (integer cents), currency_code: 'AUD'}`. `OrderWriter` (header and lines) and `tests/Support/StubOrderLines` both use it, so they cannot drift.
- **Delivery date:** `OrderStates::apply()` now writes `delivered_on` (the Sydney calendar day) on every line of an order when it becomes Delivered. This is the single place every state move passes through, so `DeliveredSweep` and any other delivery move set it. The allowance cover window (`Allowances::cover`) counts from this column. Each line is saved one by one, so each change is audited. The date is also written on fully cancelled lines and on non-product lines. This is harmless: nothing reads it for those lines.
- **Journey helper:** `realOrder()` in `tests/Helpers/Journeys.php` uses services only: reference data from `App\Lunar\ReferenceData`, a real cart, `Checkout::place` and the card payment.

## Who, why, how to reverse, how tested
| Item | Who | Why | Reverse | Test |
|---|---|---|---|---|
| Tax breakdown shape | System, at checkout | Lunar reads it on every line update | New migration or code fix; no production data exists | `RealOrderJourneyTest` (header and line read through Lunar's cast), `CheckoutTest` (GST) |
| `delivered_on` | System, when an order is delivered | Starts the cover window | Not reversible by users; staff cannot edit it | `RealOrderJourneyTest` (date written, window closes N days after) |
| Whole journey | Tests | Approve, send, sync, sweep and invoice a real order, to the cent | n/a | `RealOrderJourneyTest` |

## For later
Lunar's shipping breakdown shape, for when freight lines are written: `{name, identifier, value, currency: {code}}`. The order's `shipping_breakdown` and `discount_breakdown` columns are nullable and written as null today.
The returns step is added to the journey once 16B-1 (#48) merges.
