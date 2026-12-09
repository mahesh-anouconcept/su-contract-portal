# Task 14: Card payments (Stripe) and refunds

**Goal:** employee-paid lines are charged by card. Payment is confirmed only by verified Stripe events, each processed exactly once. Refunds go back per line, exactly once, even if the server crashes mid-way. Test mode only until go-live (rulebook rule 9).

**Package:** `lunarphp/stripe` 1.5.0 (approved; matches our Lunar 1.5), which brings Stripe's official `stripe/stripe-php`. The source was checked on 10 December:
- it uses **Stripe Payment Intents**, with Stripe's card form on our checkout page (Stripe.js);
- it verifies the webhook signature;
- it records Lunar transactions;
- it refunds against a transaction.

**What it lacks, and we add:**
- a unique record of each Stripe event ID (rule 4);
- our order states;
- our refund requests.

**This changes the design's "Stripe Checkout Session, 60 minutes":** the card form stays on our page, and the 60-minute limit is applied by us. When it expires, we cancel the payment intent.

## Payment flow

1. Checkout (13A) creates the order in `awaiting_payment`. The add-on creates a payment intent for the **card total only**, in AUD cents, from the server.
2. The person pays in the Stripe card form. 3-D Secure is handled by Stripe.
3. **Our webhook controller** wraps the add-on's verification:
   - it verifies the signature;
   - it writes the event to `stripe_events`, with a unique Stripe event ID, in a transaction;
   - a duplicate event returns 200 and does nothing.

   Then, under the order lock:
   - `payment_intent.succeeded`: record the Lunar transaction, then move to `awaiting_approval` or `approved` (12B);
   - `payment_intent.payment_failed` or `canceled`: stay in `awaiting_payment` until expiry;
   - `charge.refunded`: mark the matching refund request done.

   An event for an order already in a side state creates a refund request (12B revision 1).
4. **The sweep** runs every minute from cron:
   - orders in `awaiting_payment` for more than 60 minutes are checked with Stripe;
   - if not paid, the intent is cancelled, the order moves to `payment_expired`, and the reservations are released (12A);
   - this covers missed webhooks.
5. **cPanel has no workers.** Webhook processing runs inside the request, which is fast: one transaction. Nothing waits on a queue to take payment.

## Refunds

- **`refund_requests`** (12B revision 2): order line, cause, amount in cents, status (pending, sent, done, failed), Stripe refund ID, attempts, failure reason.
- **The sender job** runs every minute: it sends each pending request as a Stripe refund against the line's payment intent, using **the request ID as the Stripe idempotency key**. A crash or retry can't refund twice.
- **Sources of requests:**
  - side exits (12B);
  - cancelling a line (16);
  - returns (16);
  - cover (12A);
  - staff manual refunds (11A: reason required, capped at what was paid, audited).
- **A failed refund** alerts SU staff. Staff record the alternative refund (a bank transfer reference) on the request (12A scenario 8).
- **Totals:** a trigger and the order lock keep refunds at or below what was paid, per line.

## Money rules

- Integer cents, AUD, GST included. Amounts are computed only on the server (12B). Stripe amounts are checked against our total before confirming: a mismatch is refused and alerted.
- Test keys only in development and staging. The keys live in `.env` and are never committed. Live keys are set by the owner on 9 January.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| A forged or replayed webhook | Signature check; unique event ID; a test replays the same event and nothing changes |
| An event arrives before the order exists, or out of order | Allowed transitions only; unknown intents are logged and ignored; tests send events in every order |
| Paid twice (double submit) | One payment intent per order, created idempotently (13A key) |
| Refunded twice | The idempotency key is the request ID; unique (line, cause); total capped |
| A missed webhook leaves the order stuck | The every-minute sweep confirms with Stripe |
| The amount changed in the browser | The server sets the intent amount and checks it again on success |

## Tests

- Uses the add-on's mock client and Stripe test events; no live calls in tests.
- **Success, failure, expiry and a missed webhook** (the sweep).
- **Duplicate events:** the same `payment_intent.succeeded` delivered twice changes nothing.
- **Out-of-order events:** a refund event before success, and success after cancel, which creates a refund request.
- **Refunds:** partial, full, retry after a crash, Stripe failure, and the total cap.
- **Money:** the split total paid equals what is charged, in cents; GST is exact.
- **Permissions:** only staff with the refund permission refund manually; clients can never refund.

## Depends on

- 12B (states, refund requests), 13A (checkout), 16 (cancel and returns).
- The owner's Stripe **test** keys, by 21 December.

## Revision 1 (interim plan review: 4 blocking, accepted; the add-on was re-checked against its source)

**What we use from `lunarphp/stripe`:** only its webhook event builder (signature check), its Stripe client set-up and its card form. **What we don't use:** its intent creation, its `authorize()`, its update-order-from-intent and its webhook route. The source showed four problems:
- the intent amount is the **whole cart total**, so a mixed allowance-and-card order would be charged in full or refused;
- it writes Lunar's own order status;
- it overwrites order addresses;
- it swallows cancel errors and sends refunds without an idempotency key.

Its route at `stripe/webhook` is disabled (the path is overridden to one never registered with Stripe). A test proves that route never changes an order.

1. **Our own payment intent:**
   - amount = the **card total only**, in AUD cents, from the server;
   - metadata `order_id` and `contract_id`;
   - created with an idempotency key per order.

   Order states live in their own column (`spatie/laravel-model-states`), never Lunar's `status`. `sync_addresses` is off, so the 12C address copy is never overwritten. Cancel and refund call the Stripe client directly, then re-fetch the intent to read its real status.
2. **Our own webhook route and controller,** registered with Stripe for `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled` and `charge.refunded`. It is processed inside the request, with no queue.
3. **One transaction per event:** insert the `stripe_events` row, lock the order, make the transition. On any error everything rolls back and Stripe gets a 5xx, so it retries. A duplicate event ID returns 200 only when its earlier processing committed.
4. **Refunds are exactly once:**
   - The states are `pending`, then `sent` (the Stripe refund ID is saved in the same commit as the call's result), then `done` (on `charge.refunded`), or `failed`.
   - Each refund carries `refund_request_id` in its Stripe metadata. **Before any retry,** the job lists the payment intent's refunds and matches on that metadata, so a crash after the call never refunds twice, even after Stripe's 24-hour idempotency memory.
   - After 20 hours without success, a request goes to `failed` for staff to reconcile.
   - **The cap counts** `pending`, `sent` and `done`, plus failed requests with a recorded bank-transfer refund.
   - A `charge.refunded` with no matching request (a refund made in the Stripe dashboard) alerts staff.
5. **This replaces 12B's Checkout Session wording:** one sweep, **every minute, at 60 minutes**. It is the only sweep, replacing 12B's hourly 70-minute sweep.
   - Stripe's `processing` status counts as "not expired yet".
   - When the sweep confirms a payment, a late success webhook finds the order already moved on and records nothing twice.

## Revision 2 (re-review: 2 blocking, accepted; the add-on is dropped)

1. **We drop `lunarphp/stripe` entirely.** Its card form (`PaymentForm`) creates its own payment intent for the **whole cart** (`StripeManager::createIntent`), so no part of it fits a split-payer order. All that was left was the webhook signature check, which Stripe's official library already does (`\Stripe\Webhook::constructEvent`).
   - **We use `stripe/stripe-php` directly:** Stripe's official library, MIT, 11.7 million downloads a month. It replaces `lunarphp/stripe` in the approved package list.
   - **We build a small card form:** a Livewire component that mounts Stripe.js's Payment Element using **our** intent's client secret. The secret is read on the server under the order's policy.
   - **Lunar transactions** are recorded by our code (`lunar_transactions`, contract-scoped, 13A revision 1).
   - With the add-on not installed, there is no stray webhook route.
2. **Late refund failures are caught:**
   - We subscribe to `refund.updated` and `refund.failed` as well as `charge.refunded`.
   - Matching is on the refund's own `refund_request_id` metadata, not on the charge's refund list.
   - Allowed moves: `sent` → `done` or `failed`. A failure alerts staff and counts against the cap only once staff record the alternative refund.
   - A test covers a refund that fails after it was sent.

Plan rounds end here; the build review checks these in code.
