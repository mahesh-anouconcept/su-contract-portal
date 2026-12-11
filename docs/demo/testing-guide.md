# Demo testing guide

This guide helps you test the portal by hand. It uses three fake client contracts, a few fake people and sample orders in every state. All data is synthetic. Stripe and ShipStation are stand-ins while the data loads, so no real system is touched.

Site address: https://su-contract-portal.test

Menu names below follow the page names. A name may differ slightly on screen.

## 1. Load the demo data

1. Open Terminal in the project folder.
2. Run `herd php artisan migrate`.
3. Run `herd php artisan db:seed --class=DemoSeeder`.
4. Never run `migrate:fresh`. It wipes the database.
5. Copy the password and the list of people from the screen. They show once and are never saved.
6. On a new database, the screen also prints the super admin authenticator key. Copy it too.
7. Running the seeder again is safe. It adds nothing twice and prints no new password.
8. To set a new shared password, run `DEMO_RESET_PASSWORDS=1 herd php artisan db:seed --class=DemoSeeder`.
9. The seeder only runs on a local computer. It refuses on production and staging.
10. If you loaded demo data with the first version of the seeder, the seeder now refuses and changes nothing. It prints how to reset. On your LOCAL development database only, run `herd php artisan migrate:fresh --seed`, then run the seeder again. Never do this on a database you want to keep.
11. The sample history is spread over the 65 days before the day you load it. Each order has its own placed, shipped and delivered dates.

If the screen prints a line that starts with "Skipped:", one sample step could not be done. Tell the lead.

## 2. Where to sign in

- Staff: https://su-contract-portal.test/admin/login
- Clients: https://su-contract-portal.test/login

## 3. The logins

Everyone shares one password. It is the password the seeder printed in step 1. If you lost it, run step 8 again. Every email ends in `@demo.example.test`.

Every client person sets up an authenticator app on first sign-in. You need an authenticator app on your phone. The staff super admin uses the key printed in step 6.

| Contract | Role | Email | Use for |
| --- | --- | --- | --- |
| Staff | Super admin | `admin@demo.example.test` | The whole staff panel |
| Demo Employer Pays | Client main admin | `admin.employer@demo.example.test` | Approving orders. Sees the terms page first |
| Demo Employer Pays | Employee | `alex.employer@demo.example.test` | Orders in most states |
| Demo Employer Pays | Employee | `sam.employer@demo.example.test` | Ordering |
| Demo Allowance | Client main admin | `admin.allowance@demo.example.test` | Team allowances. Has a delivered order |
| Demo Allowance | Employee | `casey.allowance@demo.example.test` | 3 of 4 polo shirts used. One order waits for card payment |
| Demo Allowance | Employee | `jordan.allowance@demo.example.test` | Delivered order with a part-card return |
| Demo Employee Pays | Client main admin | `admin.employee@demo.example.test` | Admin of the card contract. Sees the terms page first |
| Demo Employee Pays | Employee | `riley.employee@demo.example.test` | Card orders and a returned order |
| Demo Employee Pays | Employee | `taylor.employee@demo.example.test` | A shipped order. Leaver test |

## 4. The three contracts

Each has a head office and one branch, and one client main admin. Prices are stored without GST. The cart and checkout add GST on top.

| Contract | Who pays | Approval | Who can order | Invoices |
| --- | --- | --- | --- | --- |
| Demo Employer Pays | The company pays for everything | The client admin approves every order | People order for themselves and for others | Every 14 days |
| Demo Allowance | The company pays 4 polo shirts a person. The person pays extras by card | None | People order for themselves | Every 30 days |
| Demo Employee Pays | The person pays for everything by card | None | People order for themselves | Every 30 days |

## 5. The sample orders

### Demo Employer Pays

| Order | Who | What | State |
| --- | --- | --- | --- |
| 1 | Alex | 2 polo shirts | Awaiting approval (placed 2 days ago) |
| 2 | Sam | Trousers and a cap | Approved |
| 3 | Alex | 2 vests | Sent to ShipStation |
| 4 | Sam | Polo shirt and 2 caps | Shipped (4 days ago) |
| 5 | Alex | Trousers | Delivered, not yet billable |
| 6 | Sam | 3 polo shirts | Delivered and on a sent invoice |
| 7 | Alex | 2 polo shirts and a vest | Delivered. One polo shirt and the vest were returned |

### Demo Allowance

| Order | Who | What | State |
| --- | --- | --- | --- |
| 1 | Casey | 2 polo shirts | Approved. Both come from the allowance |
| 2 | Casey | 1 polo shirt and 2 caps | Awaiting payment. The caps wait for the card ($30.80). Display only: do not try to pay it |
| 3 | Alana (admin) | 2 polo shirts and a cap | Delivered. The employer's share is on a draft invoice |
| 4 | Jordan | 2 polo shirts and 2 caps | Delivered. One polo shirt and one cap were returned |

### Demo Employee Pays

| Order | Who | What | State |
| --- | --- | --- | --- |
| 1 | Riley | Polo shirt and cap | Approved. Paid by card |
| 2 | Taylor | Trousers | Shipped |
| 3 | Riley | Vest and cap | Delivered. All of it returned and refunded |
| 4 | Taylor | Polo shirt | Awaiting payment (placed today). Display only: do not try to pay it |

## 6. Journeys: Demo Employer Pays

### A. Approve an order

1. Sign in as `admin.employer@demo.example.test`. Set up the authenticator app. Accept the terms.
2. Open Approvals.
3. Expect one order from Alex: 2 polo shirts.
4. Open it. Expect every line to say the company pays.
5. Press Approve.
6. Expect the order to leave the list.
7. Sign in to staff as the super admin. Open Orders desk. Pick Demo Employer Pays.
8. Expect the order to show as approved.

### B. Follow an order

1. Sign in as `alex.employer@demo.example.test`. Set up the authenticator app.
2. Open My orders.
3. Expect orders that are awaiting approval, sent, delivered, and delivered with a return.
4. Open a shipped or delivered order. Expect a tracking number that starts with DEMO.

### C. Place a new order and reject it

1. Stay signed in as Alex. Open the shop. Add a polo shirt.
2. Open the cart. Expect no card payment, because the company pays.
3. Check out. Expect the order to wait for approval.
4. Sign in as the client admin. Reject it, and give a reason.
5. Expect Alex to see it as rejected.

### D. Order for someone else

1. Sign in as `admin.employer@demo.example.test`.
2. Open Order for several people.
3. Expect it to list the contract's people. This contract allows ordering for others.

### E. Invoice

1. Sign in to staff as the super admin. Open Invoices. Pick Demo Employer Pays.
2. Expect one sent invoice for $92.40. Open it. Expect the lines of order 6 only.
3. Download the PDF. Expect the demo business details.
4. Record a part payment. Expect the balance to fall.
5. Sign in as the client admin. Open Invoices. Expect the same invoice.

### F. A return where the company pays

1. In staff, open Returns. Pick Demo Employer Pays.
2. Expect one completed return, for order 7.
3. Open it. Expect no card refund, because the company paid.

## 7. Journeys: Demo Allowance

### A. See the allowance

1. Sign in as `casey.allowance@demo.example.test`. Set up the authenticator app.
2. Open My allowance.
3. Expect 1 polo shirt left of 4.
4. Open My orders. Expect one approved order and one awaiting payment. The unpaid one is display only; do not try to pay it.

### B. Card extras

1. Stay signed in as Casey. Add a polo shirt and a cap to the cart.
2. Expect the polo shirt to be paid from the allowance, and the cap by card.
3. Do not pay yet. See the person-pays journey for Stripe test keys.

### C. A part-card return and its split refund

1. Sign in to staff as the super admin. Open Returns. Pick Demo Allowance.
2. Expect one completed return, for Jordan's order: one polo shirt and one cap.
3. Open it. Expect two results:
   - The cap's money goes back to the card: $15.40.
   - The polo shirt gives its unit back to the allowance.
4. Sign in as `jordan.allowance@demo.example.test`. Open My allowance. Expect 3 left of 4.
5. In staff, open Orders desk. Open Jordan's order. Expect the refund with a status of done.

### D. A draft invoice

1. In staff, open Invoices. Pick Demo Allowance.
2. Expect one draft for $57.20: the 2 polo shirts the company paid for on Alana's order.
3. Open it. Press Send. Expect a numbered invoice and a PDF.

### E. Team allowances

1. Sign in as `admin.allowance@demo.example.test`.
2. Open Team allowances. Expect Alana 2 left, Casey 1 left, Jordan 3 left.
3. Open Spend summary. Expect only this contract's spend.

## 8. Journeys: Demo Employee Pays

### A. Card checkout

1. Sign in to staff as the super admin. Open Integrations.
2. Enter Stripe TEST keys (publishable key, secret key and webhook secret). Never use live keys. The seeder saves none.
3. Sign in as `taylor.employee@demo.example.test`. Set up the authenticator app.
4. Place a NEW order. Choose any item and go to checkout.
5. Pay with Stripe's test card 4242 4242 4242 4242, any future expiry date and any CVC.
6. Expect the order to stay "awaiting payment" for now. Stripe cannot reach a `.test` site, so it cannot tell the portal about the payment. Do step 7 so the portal hears about it.
7. Forward Stripe's messages to your Mac with the free Stripe CLI. There is no screen in the portal that rechecks a payment.
   1. Install the Stripe CLI and run `stripe login` once.
   2. In a Terminal window, run `stripe listen --forward-to https://su-contract-portal.test/stripe/webhook`. Leave it running.
   3. The CLI prints a secret that starts `whsec_`. In staff Integrations, replace the webhook signing secret with it. This secret is for local testing only. Never use it on a live site.
   4. Pay again with the test card (steps 4 and 5). Expect the CLI to show the message was forwarded, and the order to move to approved.
   5. If you skip this, the portal checks with Stripe itself after 60 minutes, and then marks the order paid or expired.

Do not try to pay the seeded unpaid orders. Their payment numbers came from a stand-in, so Stripe does not know them.

With real test keys and the scheduler running, the portal may ask Stripe about the seeded unpaid orders. Stripe answers that it does not know them. The portal skips them and writes one log line a day for each. It also raises one staff alert a day for each (kind `sweep_unknown_payment_intent`, "Stripe can't find the payment for order N"). This is expected in the demo: ignore these alerts. The sample unpaid orders stay unpaid.

### B. A returned order

1. Sign in as `riley.employee@demo.example.test`.
2. Open Returns. Expect one completed return for the vest and the cap.
3. In staff, open the order on Orders desk. Expect two refunds, $22.00 and $14.30, both done.

### C. Ask for a new return

1. As Taylor, open the shipped order. Ask for a return of the trousers.
2. In staff, open Returns. Approve it, receive it, then complete it.
3. Expect a refund request for the full price to the card.

## 9. Staff journeys (super admin)

### Orders desk and dispatch

1. Open Orders desk. Pick each contract. Expect a different list for each.
2. Open Dispatch. The seeder removes its stand-in ShipStation settings after loading. Expect it to say ShipStation is not set up. Sent orders keep a made-up ShipStation number.
3. To test dispatch yourself, enter ShipStation sandbox keys on Integrations.

### Reports and activity log

1. Open Reports. Pick a contract. Expect order and spend figures.
2. Open Activity log. Expect a record of every change, with who made it.

### Leavers

Marking Taylor as a leaver cancels Taylor's open orders, including any that wait for payment. Finish journey 8A first.

1. Open People directory. Pick Demo Employee Pays. Open Taylor Employee.
2. Press Mark as leaver. Confirm. Expect Taylor to be inactive and the open orders to be cancelled.
3. Try to sign in as Taylor. Expect a refusal.
4. Press Undo leaving. Expect the leaving mark to go.
5. Undo leaving keeps Taylor deactivated and does not bring back cancelled orders. A client admin must reactivate Taylor on the People page of the client portal.

## 10. Check client separation

1. Sign in as `admin.employer@demo.example.test`. Open People. Expect only that contract's people.
2. Sign in as `admin.allowance@demo.example.test`. Expect a different list.
3. Neither admin should see the other contract's orders, people or invoices.

## 11. How the data was made

- Each contract is published through the contract builder's own save and publish steps.
- Orders go through the cart and checkout. Card payments go through the Stripe payment event. Approvals use the approval service.
- ShipStation sends and shipment polls use the real services against a stand-in. The seeder moves each demo order to delivered by the delivery sweep's rule. In real use the scheduled delivery sweep does it. Invoices come from the billing run.
- Returns and refunds use the return services and the refund sender against a Stripe stand-in. No real money moves.

## 12. If something looks wrong

Write down the page, the person you signed in as, and what you expected. Send it to the lead.
