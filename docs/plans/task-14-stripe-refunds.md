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
