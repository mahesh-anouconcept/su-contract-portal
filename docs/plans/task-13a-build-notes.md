# Task 13A build notes: storefront and checkout

Built from `task-13a-storefront-checkout.md` with revisions 1 and 2, on top of 6B, 12A to 12D and the merged 12B and 14 (`claude/payments-merge`).

## What is built

- **Screens (client panel):** Shop (home), product page, cart, checkout, order confirmation with the card form, terms, privacy notice, and a help and contact footer. Plain CSS (`public/css/storefront.css`, `sf-` classes): the project has no Vite theme.
- **Checkout service:** `App\Orders\Checkout` (`preview`, `place`). `place()` takes the wearer, a delivery key, the checkout fields and a checkout key. It never takes a price, payer, quantity or amount.
- **Orders:** `OrderWriter` writes the Lunar order, typed lines and address copies directly (see deviations). `SavedOrderLines` serves 12A's `OrderLines` and 12B's `PlacedLines`. `SavedPayableOrders` serves task 14's `PayableOrders`.
- **Payments:** `place()` opens the payment intent after the order commits. The confirmation page opens it again, for the buyer only, if Stripe was down. Stripe's webhook moves the order on. The intent id is stored on `order_details.payment_intent_id`. A payment is a contract-owned, audited `Transaction`, unique per intent.
- **Schema:** `contract_id` and composite foreign keys on `lunar_orders`, `lunar_order_lines`, `lunar_order_addresses` and `lunar_transactions`. Typed lines, payer, version, allowance group. Database checks for totals, quantity and units. Foreign keys for `allowance_entries`, `allowance_adjustment_requests` and `refund_requests` (to the order and the line). The refund cap trigger. The unit-count trigger on `allowance_entries`.
- **Closed "Required in 13A" items:** the 12A, 12B, 12C, 12D and 6B items, and items 1 to 10 of 14's "Required in 13A / 12B", except the one below. The final review also closed three more: an overdue allowance period is rolled under the lock, a wearer's home address is masked from orderers who may not see it, and a zero or missing GST rate is refused unless the class is GST-free.
- **Still open (a later item):** the card-total database tie. The refund cap trigger does not yet use `payer = 'employee'` to tie the card total to the lines.

## Required in 14 (what is still open for Stripe work)

1. **Register the webhook with Stripe** (owner, test mode first) and put `STRIPE_KEY`, `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET` in `.env`. The card form needs `STRIPE_KEY` (the publishable key). Without it the page says only the buyer can pay "once card payment is open".
2. **Try the card form against Stripe's test mode** by hand. The automated tests use `fakeStripe()` and never reach Stripe, so Stripe.js on the confirmation page is not covered by a browser test.
3. **Payment failures and retries on screen:** a declined card shows Stripe's message in the form. A "payment failed" notice after the redirect is not built.
4. **Alerts:** `PaymentAlerts` still logs. 11A or the staff email must replace it.
5. **`stripe_payment_intents` table:** the plan (revision 1) named one. It was not needed: the intent id lives on the order and Stripe is the record. Add the table only if 11A needs payment history per attempt.
6. **Retire 12B's `CheckoutSessions`.** The 70-minute stale-payment loop is already gone from `ExpireOrders` (merged from `claude/payments-merge`), so 14's one-minute sweep is the only sweep. The interface and `NoCheckoutSessions` are still bound and `OrderExits` still calls `expire()` on them after a cancel. Remove them together with that call, and cancel the payment intent through `PaymentIntentService` instead. This is left to the lead because `OrderExits` and its tests are 12B's.

## Required after task 8 (clean, linked accounts)

Task 8 plan revision 2, point 3. Every order line already has a type, its payer, cents excluding GST, GST cents and the contract version.

1. **Freight lines:** build them from the contract's freight rule. Insert them in `OrderWriter` with `line_type = 'freight'` and no `product_id`. The payer split, `PayerSplit::totals` and the totals check already accept them.
2. **Decoration lines:** one line per decoration (embroidery, print) linked to its product line. Needs the decoration records from task 8.
3. **Adjustment lines** (credits, price corrections): staff only, audited, with a reason.
4. **Accounting codes** per line type, once task 8 defines them. They belong on the line, not on the order.
5. **Help block editor:** the `help_contact` block in a contract version is validated but has no editor. Task 8's builder must offer it.
6. **Refunds of non-product lines:** `RefundRequests::request` takes any employee-paid line. Check this with the freight rule.

## Deviations and notes

- **No Lunar `CreateOrder` and no Lunar shipping option or validation.** A cart line the allowance covers in part must become two order lines with different payers, which Lunar's pipeline cannot do. The writer builds the same rows Lunar would.
- **Route parameters are `productId`, `orderId`, `mediaId`.** Lunar registers `Route::model('product')` and `('order')`. A route parameter with those names loads the record in `SubstituteBindings`, before the contract is known, and fails with a 500.
- **Product foreign key is restrictive.** A product that was ordered cannot be deleted. Withdraw it from the contract instead.
- **Billing address:** the buyer's default address and name when there are card lines, because only the buyer can pay by card; otherwise (no card lines, or the buyer has no address) the delivery address. A wearer's home address is never put on another person's order (Australian Privacy Principle 3). Decided by Fable for the owner, 10/12/2026.
- **Terms and privacy wording is a draft for legal review.** The retention period needs the owner's sign-off.
- **`RequireTermsAccepted` skips Livewire calls.** Checkout enforces the terms on the server.
- **Shop replaces the Dashboard** as the home page of the client panel.
- **`SavedOrderLines` resolves `RefundRequests` when it is used.** `RefundRequests` reads the saved lines, so a constructor dependency would loop.
- **A Stripe outage at checkout does not lose the order.** The intent is opened after commit, errors are reported, and the confirmation page retries.
- **Every feature test installs `FakeStripe`** (`tests/Pest.php`), so no test can reach Stripe even with real keys in `.env`.
- **Not covered by automated tests:** the Stripe.js form in a real browser, and two PHP processes racing for one order (the tests prove the locks and the unique keys).
- **Card form mounting (interim review fix).** Livewire 3 does not run plain `<script>` tags that arrive in a morph update. Stripe.js now loads through `@assets`. The mount code is in a `@script` block that is on the page from the first render. `preparePayment()` dispatches `card-form-ready` with the one-time secret, and the script mounts Stripe Elements on that event. `clientSecret` stays `#[Locked]`. **A manual Stripe test-mode browser check is still required** before release: no automated test runs Stripe.js. The tests prove the event, the script and the asset are present.
- **Payment already made.** If Stripe's intent is `succeeded` or `processing` when the buyer clicks Pay now (webhook not yet arrived), `PaymentIntentService` throws `PaymentAlreadyMade`. The page shows "Payment received, confirming…", hides Pay now and creates no new intent.
- **Cancelling an order cancels its intent.** `CheckoutSessions` is now bound to `App\Payments\CancelsPaymentIntent` (key `cancel-{intent}`). It skips an intent that is already cancelled, and never cancels a succeeded one: the late-payment path refunds it. Item 6 above (retire `CheckoutSessions`) is still open for the lead.
- **Removed dead code:** `UnwiredPayableOrders`, `PaymentsNotWired`, `NoCheckoutSessions` and the `PaymentsNotWired` catches in the sweep and refund commands.
