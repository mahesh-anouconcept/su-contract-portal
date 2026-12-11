# Demo testing guide

This guide helps you test the portal by hand with demo data. It uses three fake client contracts and a few fake people. Nothing here touches a real system.

## 1. Load the demo data

1. Open Terminal in the project folder.
2. Run `herd php artisan migrate`.
3. Run `herd php artisan db:seed --class=DemoSeeder`.
4. Never run `migrate:fresh`. It wipes the database.
5. Copy the password and the list of people from the screen. They show once.
6. Running the seeder again is safe. It adds nothing twice and prints no new password.
7. To set a new shared password, run `DEMO_RESET_PASSWORDS=1 herd php artisan db:seed --class=DemoSeeder`.
8. The seeder only runs on a local computer. It refuses on production and staging.

## 2. Addresses

- Staff: https://su-contract-portal.test/admin (sign-in at `/admin/login`)
- Clients: https://su-contract-portal.test/login

## 3. The people

Everyone shares the one password printed by the seeder. All emails end in `@demo.example.test`.

| Who | Email | Use for |
| --- | --- | --- |
| Super admin (staff) | `admin@` | Staff panel: orders desk, reports, invoices, integrations |
| Erin Employer (contract admin) | `admin.employer@` | Approving orders; employer pays |
| Alex Employer | `alex.employer@` | Ordering; employer pays |
| Sam Employer | `sam.employer@` | Ordering; employer pays |
| Alana Allowance (contract admin) | `admin.allowance@` | Team allowances |
| Casey Allowance | `casey.allowance@` | Allowance, 2 of 4 used |
| Jordan Allowance | `jordan.allowance@` | Allowance, none used; sees the terms page |
| Eli Employee (contract admin) | `admin.employee@` | Employee-pays contract admin |
| Riley Employee | `riley.employee@` | Card payment; sees the terms page |
| Taylor Employee | `taylor.employee@` | Leaver test |

## 4. What was built for you

- **Demo Employer Pays:** the company pays for everything. The contract admin must approve each order. Invoices every 14 days.
- **Demo Allowance:** each person gets 4 polo shirts a year. Extras are paid by card. Invoices every 30 days.
- **Demo Employee Pays:** every item is paid by card through Stripe.
- **Sample orders:**
  - Employer: one order waits for client approval (Alex, 2 polo shirts).
  - Employer: one approved order (Sam, trousers and a cap).
  - Employer: one approved order (Alex, 2 vests). Shipping is not seeded.
  - Allowance: one approved order (Casey, 2 polo shirts).
- Not seeded: returns, and a delivered order with an invoice.

## 5. Journeys

### Sign-in and authenticator set-up (clients)

You need an authenticator app on your phone.

1. Open https://su-contract-portal.test/login.
2. Sign in as `jordan.allowance@demo.example.test`.
3. Expect a prompt to set up an authenticator app.
4. Scan the code and enter the 6-digit code.
5. Expect the terms page next. Accept the terms.
6. Expect the shop to open.

### Sign-in (staff)

1. Open https://su-contract-portal.test/admin/login.
2. Sign in as `admin@demo.example.test`.
3. Open your authenticator app and add an account by typing the key the seeder printed.
4. Enter the 6-digit code.
5. The staff super admin keeps this key. Staff cannot reset it from the demo.

### Shop and checkout (allowance)

1. Sign in as Jordan Allowance, after the set-up above.
2. Open the shop. Add 2 polo shirts to the cart.
3. Open the cart. Expect the polo shirts to show as paid by the company.
4. Add a cap. Expect the cap to show as paid by card.
5. Remove the cap. Open the checkout.
6. Choose the delivery address. Expect the home address first.
7. Place the order. Expect a confirmation with the order number.
8. Open My allowance. Expect 2 polo shirts left.

### Checkout with card (employee pays)

1. In staff, sign in as the super admin. Open Integrations.
2. Enter Stripe TEST keys. Never use live keys. The seeder sets none.
3. Sign in as `riley.employee@demo.example.test` and accept the terms.
4. Add a polo shirt and check out.
5. Expect the card payment page. Use Stripe's test card 4242 4242 4242 4242.
6. Expect the order to move on after payment.

### Approval (employer pays)

1. Sign in as `admin.employer@demo.example.test`. Set up the authenticator app.
2. Open Approvals.
3. Expect one order from Alex Employer: 2 polo shirts.
4. Open it. Check who pays each line.
5. Press Approve. Add a note if you like.
6. Expect the order to leave the list.
7. Repeat with a new order from Alex: reject it, and give a reason.
8. Expect the order to show as rejected.

### Staff orders desk

1. Sign in to staff as the super admin.
2. Open Orders desk.
3. Choose a contract. Pick Demo Employer Pays.
4. Expect the orders listed with their status.
5. Open an order. Expect lines, who pays, and a history.
6. Change contract. Check that each contract shows only its own orders.

### Dispatch

1. Open Dispatch in the staff panel.
2. Expect it to be empty. No ShipStation keys are set.
3. Dispatch needs ShipStation test keys on the Integrations page. The seeder sets none.
4. Approved orders wait. This is expected.

### Invoices

1. Open Invoices in the staff panel. Choose Demo Employer Pays.
2. Expect no invoices yet. No order has been delivered.
3. Open Business details. Expect the demo company details.

### Reports and activity log

1. Open Reports in the staff panel. Choose a contract.
2. Expect order and spend figures for that contract.
3. Open Activity log. Expect a record of each change, with who made it.
4. As a client admin, open Spend summary and Activity. Expect only your own contract.

### Returns

Returns are not built yet. There is nothing to test.

### Leavers

1. Sign in to staff as the super admin. Open People directory.
2. Choose Demo Employee Pays. Open Taylor Employee.
3. Press Mark as leaver. Confirm.
4. Expect Taylor to be inactive.
5. Open Taylor's address and allowance. Expect them to stay as history.
6. Try signing in as Taylor. Expect it to be refused.
7. Use Undo leaving to bring Taylor back.

## 6. Check client separation

1. Sign in as Erin Employer. Open People.
2. Expect only Erin's contract people.
3. Try the same as Alana Allowance. Expect a different list.
4. Neither admin should ever see the other's orders or people.

## 7. If something looks wrong

Write down the page, the person you signed in as, and what you expected. Send it to the lead.
