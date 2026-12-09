# Task 13A: Storefront, cart screens and checkout

**Goal:** an employee signs in to their contract's portal and sees only their contract's products at their contract's prices. They pick sizes, see what their allowance covers, and check out to an allowed address with the contract's fields. Then they pay by card for anything not covered. It works well on a phone and on a laptop.

**Packages:**
- Lunar 1.5 (already in use) for products, variants, media, cart, cart lines, orders and tax.
- `lunarphp/stripe` (approved) for card payment, via task 14.
- The screens are Livewire in the client panel, with no new UI package. Lunar has no storefront screens of its own (it is headless), so these are ours.

## Screens (client portal, contract-branded by task 7)

1. **Shop home:**
   - "My allowance" summary: the units left per group, and the reset date (12A);
   - categories, using Lunar collections linked to the contract;
   - search within the contract catalogue only.
2. **Product page:**
   - images, description, size and colour selector (Lunar variants);
   - stock status;
   - price;
   - **"Covered by your allowance: 2 left"** or **"You pay $X"**, worked out on the server by `PayerSplit` (12B) before adding to the cart;
   - size guide (media).
3. **Cart:**
   - lines grouped into "Covered by allowance" and "You pay";
   - totals in cents including GST, from 6B's guarded pricing;
   - change quantity or remove.

   Every change reprices on the server.
4. **Checkout** (one page, steps):
   1. Delivery address: from `DeliveryRules` (12C), with the 12D add-your-address prompt if needed.
   2. Contract checkout fields (12C).
   3. Review: payer split, approval note ("This order needs approval from your manager").
   4. Pay: Stripe card form (14), only if there are card lines.
   5. Confirmation: order number, status, what happens next.
5. **Empty and blocked states:**
   - "You have no allowance left and this contract doesn't allow card payments";
   - "Your contract hasn't started yet";
   - "Add your delivery address".

## Placing the order (server, one transaction, lock order from 12A and 12B)

1. Re-read the cart. Reprice every line (6B). Refuse stale or removed products.
2. `PayerSplit` decides the employer and employee lines. `Allowances::reserve` posts one entry per funded unit.
3. Create the Lunar order and lines from the cart (Lunar's create-order action). Then add our `order_details` (12C):
   - contract version;
   - buyer, wearer and payer;
   - checkout fields;
   - a copy of the delivery address.
4. Set the state:
   - `awaiting_payment` if there are card lines (14 takes payment);
   - otherwise `awaiting_approval` or `approved` (12B).
5. Clear the cart. Send the confirmation email (17).

- **Double-submit protection:** an idempotency key per checkout, enforced by a unique index, so a double click creates one order.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| Seeing another contract's products or prices | 6A's contract-scoped catalogue and guarded price service; two-client tests by ID, search and media URL |
| A forged price, payer or quantity from the browser | Everything repriced and decided on the server; tests post forged values |
| Overspending the allowance by racing two checkouts | 12A's row lock; race test |
| Stock running out between cart and checkout | Lunar stock check at placement; a back order only if the contract allows it (16) |
| Slow pages with large catalogues | Pagination, eager loading, query budgets (AGENTS.md speed rules); a load test in week 5 |

## Tests

- Browse, cart and checkout end to end for each contract type:
  - Aeralife-style: allowance plus card for extras, home delivery;
  - SimplyHelp-style: sub-agent delivery;
  - Manor Court-style: employer pays everything, work-site delivery.
- Every refusal: another contract's product, forged price, no address, extras not allowed, contract not live.
- Double submit.

## Depends on

- 6A and 6B (catalogue, prices, cart).
- 7 (branding).
- 12A to 12D.
- 14 (card).
- 17 (emails).

## Revision 1 (interim plan review: 2 blocking, accepted)

1. **Lunar's order tables get contract scope** (rulebook rule 2). This is done in 13A, before any order exists:
   - `contract_id` (NOT NULL), `BelongsToContract`, and composite same-contract foreign keys go on `lunar_orders`, `lunar_order_lines`, `lunar_order_addresses`, `lunar_transactions` and `stripe_payment_intents`. This matches what 6B does for carts.
   - Two-client tests by ID, list, relation and export for each table.
   - **Background work sets the context explicitly:**
     - jobs (the sweep, the refund sender, exports) go through contracts one at a time and set the context, as the 12A reset job does;
     - webhooks resolve the contract from the payment intent's metadata, check it matches the order's, then set the context (14).
2. **Lunar's create-order action needs a billing address and a shipping option:**
   - a zero-cost **"Contract delivery"** shipping option is registered;
   - the billing address comes from the payer: the person's address, or the account's for employer-only orders.

   A test runs Lunar's own validation.
