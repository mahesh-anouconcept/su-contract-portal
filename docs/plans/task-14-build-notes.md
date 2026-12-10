# Task 14 build notes: Stripe payments and refunds (foundation)

Built from `task-14-stripe-refunds.md` with revisions 1 and 2. This is the **foundation only**. Orders (13A) and order states (12B) are built in parallel, so the payment code talks to orders through two small ports and is tested against stubs.

## What is built

- **Package:** `stripe/stripe-php` only (MIT, Stripe's own library). `lunarphp/stripe` is not installed.
- **Config:** `config/services.php` `stripe` (key, secret, webhook secret, from `.env`). `StripeClient` is bound in `App\Payments\PaymentsServiceProvider`. AUD is fixed in `PaymentIntentService::CURRENCY`.
- **Webhook:** `POST /stripe/webhook` (`StripeWebhookController`). CSRF-exempt in `bootstrap/app.php`. It reads the raw body and checks `Stripe-Signature` with `Webhook::constructEvent` (5-minute tolerance). Missing, wrong or old signature: 400. No webhook secret on the server: 500, so Stripe retries.
- **`stripe_events`:** unique `stripe_event_id`. `StripeEventProcessor` runs one transaction: claim the id (`insert ... on conflict do nothing`), process, write the outcome. A failure rolls back everything and Stripe retries. A repeat delivery returns 200 and changes nothing. No payload is stored.
- **Events handled:** `payment_intent.succeeded` (confirm), `payment_failed` and `canceled` (noted, the order stays awaiting payment), `charge.refunded`, `refund.updated`, `refund.failed`. Anything else is recorded and ignored.
- **`PaymentConfirmer`:** the one place a payment changes an order. It checks the intent id, then the amount and currency against the server's card total. Only an order awaiting payment moves. An order already past payment: nothing. An order on a side exit: a refund request per card line (cause `late_payment`).
- **`PaymentIntentService`:** `forOrder($orderId)` has no amount parameter. The amount is the order's card total from the port. Idempotency key per order and amount. A second call reuses the intent and updates its amount if the server total changed.
- **`refund_requests`:** `BelongsToContract`, audited. Unique (order line, cause). Database checks: amount at least 1 cent, valid status, `sent` and `done` always carry a Stripe refund id, an alternative refund only on `failed`.
- **`RefundRequests`:** creates requests under the order lock. Refuses unknown lines, a repeated cause, and a total over what the card paid on the line. The cap counts pending, sent, done, and failed requests with a recorded alternative refund. `recordAlternativeRefund()` records the bank transfer reference.
- **`RefundSender` (`payments:send-refunds`, every minute):**
  - It works one contract at a time, so it never bypasses the contract scope.
  - It locks the request row for the whole send and re-reads it.
  - Before any create it lists the intent's refunds and matches `refund_request_id` in the metadata.
  - The create uses `refund-request-{id}` as its idempotency key.
  - A Stripe outage keeps the request pending and counts the attempt. A 4xx refusal fails it at once. After 20 hours it fails. Every failure alerts.
- **`RefundReconciler`:** matches on the refund's own metadata. `pending` or `sent` moves to `done` or `failed`. A settled request never changes again. A mismatch in amount or intent alerts and changes nothing.
- **`StalePaymentSweep` (`payments:sweep`, every minute):** orders awaiting payment for more than 60 minutes. Succeeded: confirm. `processing`: skip. Otherwise cancel the intent, read it again, then expire the order or confirm if it was paid meanwhile. A Stripe error on one order alerts and the sweep carries on.
- **Alerts:** `PaymentAlerts` port. The default `LogPaymentAlerts` writes a critical log line. The staff email arrives with 11A.

## Required in 13A / 12B

13A binds `App\Payments\Ports\PayableOrders` (replacing `UnwiredPayableOrders`; until then webhooks answer 5xx and the sweep skips). Each method runs inside the contract's context and the caller's transaction.

1. **`lockForPayment(contractId, orderId)`:** lock the order row, following 12A's lock order, and return a `PayableOrder`: its `OrderPaymentPosition` (awaiting payment, past payment, or side exit), the **card total in cents (server computed)**, the stored payment intent id, and when it entered awaiting payment. Return null if the order is not in that contract.
2. **`recordPaymentIntent(order, intentId)`:** save the intent id on the order.
3. **`markPaid(order, intentId, amountCents)`:** record the Lunar transaction (contract-scoped, 13A revision 1) and move `awaiting_payment` to `awaiting_approval` or `approved` (12B), with an audit row.
4. **`expire(order)`:** move `awaiting_payment` to `payment_expired` and release the reservations (12A). No refund (nothing was paid).
5. **`refundLatePayment(order)`:** call 12B's `OrderPayments::received()` for an order on a side exit. It writes the refund requests (cause `late_payment`) once.
6. **`staleAwaitingPayment(cutoff)`:** orders awaiting payment since before the cutoff, across contracts (read only).
7. **Checkout** calls `PaymentIntentService::forOrder($orderId)` inside the contract context, then reads the client secret under the order's policy for the card form. The Livewire card form (Stripe.js Payment Element) is 13A's.
8. **Side exits (12B)**, cancel and returns (16), cover (12A) and manual refunds (11A) call 12B's `App\Orders\RefundRequests::request()` in the same transaction as their state change. 11A checks the staff refund permission and a reason before calling, and `App\Orders\RefundRequests::recordAlternativeRefund()` is its action for a failed refund.
9. **Foreign keys:** `refund_requests.order_id` and `order_line_id` have no foreign key yet. 13A adds composite (`contract_id`, `id`) foreign keys to its order and line tables.
10. **Database cap:** the plan's trigger that keeps refunds at or below what was paid needs the order lines. 13A adds it. Until then the cap is enforced in `RefundRequests` under the order lock.
11. **Alert email:** 11A or 13A binds `PaymentAlerts` to a mail or Filament notification to staff.
12. **Register with Stripe** (owner, test mode first): the URL `/stripe/webhook` for `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `charge.refunded`, `refund.updated`, `refund.failed`. Put the signing secret in `STRIPE_WEBHOOK_SECRET`.
13. **Order metadata:** intents carry `order_id` and `contract_id`. Do not rename them: the webhook finds the order by them.

## Deviations and limits

- **`stripe_events` is not an audited model.** It is a write-once ledger written inside the processing transaction, and the model refuses update and delete. The effects (order, refund request) carry the audits.
- **A refund request may move straight from `pending` to `done` or `failed`** when Stripe's event shows a refund that carries our request id. The plan's `sent` to `done` or `failed` would lose a refund made just before a crash.
- **`done` to `failed` is allowed** when Stripe reports a refund failed after it succeeded. It alerts (`refund_failed`) and stays open for an alternative refund. A `failed` request that meets a `succeeded` Stripe refund changes nothing and alerts `refund_conflict`.
- **The 20-hour give-up asks Stripe first.** The refund is searched by our request id before the age check; only when Stripe holds none does the request fail. If Stripe cannot be reached, the request stays pending. A 429 is a retry, never a failure.
- **Idempotency keys start with the app environment** (`IdempotencyKey`).
- **A payment amount mismatch alerts once** per intent and amount (cache key, 7 days), not every sweep.
- **`stripe_events`:** a database trigger allows only received to outcome, once, and no delete or truncate. The model writes the outcome through Eloquent.
- **Concurrency:** one test database transaction cannot show two PHP processes. The tests prove the row lock (`for update`), the re-read under it, the sequential repeat, the crash after the call, and Stripe's idempotency honoured by the fake. They do not run two real processes at once.
- **An amount or currency mismatch** is refused and alerted, not refunded automatically. A person decides.
- **An intent whose id is not the order's stored intent** (an orphan after a crash between create and save) is ignored with an alert.

## Merge with 12B (planned)

The lead runs this merge once 12B's fixes land. Task 14 does not change its tables for it yet.

- **12B owns** the `refund_requests` table, the `RefundRequests::request()` creator and the caps. It gains these columns from 14: `payment_intent_id`, `stripe_refund_id` (unique), `attempts`, `failure_reason`, `alternative_refund_reference` and `alternative_refund_recorded_at`, `unique(contract_id, id)`, and the `sent_has_refund` and `alternative_when_failed` checks.
- **The cap** is measured against card cents. Failed requests count only once an alternative refund is recorded.
- **14 keeps** `RefundSender`, `RefundReconciler`, `RefundStatus` and `stripe_events`. It drops its own `refund_requests` migration block and its own `request()`.
- **One `RefundRequest` model:** 14's casts, enum and factory, plus 12B's `AuditsOwnContract` trait and `$fillable = []`.

## Merged with 12B (done)

Branch `claude/payments-merge`. `refund_requests` is created in 12B's migration with 14's columns and checks, and `App\Orders\RefundRequests` owns creation, the cap and `recordAlternativeRefund()`. 14's `App\Payments\RefundRequests` and `RefundRefused` are gone.

- **`payment_intent_id` is nullable.** 12B writes a request without it. `RefundSender` reads it from the order through `PayableOrders::lockForPayment()` the first time it sends, and keeps it. No intent yet: the request waits (and fails after 20 hours).
- **One stale-payment sweep.** 12B's hourly 70-minute stale-payment loop is removed from `ExpireOrders` (approval expiry stays). 14's one-minute sweep owns stale payments and leaves Stripe's `processing` alone. 13A has nothing to retire there. 12B's `CheckoutSessions` keeps only `expire()` (called when an order exits); 13A binds it to cancelling the payment intent, and binds `PayableOrders` to the order module.
- **Lock order is order, then refund request,** in `RefundSender::send()` and in `RefundRequests::recordAlternativeRefund()` (tests record the order of the `for update` queries). Recording a bank transfer re-reads the line and is refused if it would pass what the card paid.
