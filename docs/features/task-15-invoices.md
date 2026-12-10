# Employer invoices (Task 15)

The employer is billed for what it pays on delivered orders, on the contract's billing cycle (14 or 30 days after each order's delivery date). Staff review each draft and send it. Employee-paid (card) amounts are never billed to the employer, and nothing is sent to employees. Xero is version 2.

## How billing works

- **The daily run.** At 04:00 Sydney time `invoices:bill` queues one job per contract (live, ending or ended). Each job runs inside its contract and in one database transaction, under the contract's billing row lock. A crash changes nothing, and a re-run bills nothing twice.
- **When an order is billed.** Its delivery day (the day the portal recorded the move to delivered, in Sydney time) plus the cycle from the contract version the order was placed under is today or earlier. An order whose version sets no cycle is never billed and appears in the "no billing cycle" list on the Invoices page.
- **What is billed, in units.**
  - Employer product lines: shipped minus returned.
  - Card-paid product lines: the units the allowance covered (`employer_units`), but never more than shipped minus returned.
  - Employer freight, decoration and adjustment lines: the whole quantity, once the order is delivered.
  - Card-paid freight and the rest: nothing.
  - The run does not use `BillableFrom::date()`, which is empty when the employer owes nothing at delivery, so a cover recorded later is still billed.
- **Only what is left is billed.** For each order line the run compares the units owed with the units already handled: on a draft, on a sent invoice (less credited units), or written off.
- **One draft per contract per billing day,** with lines grouped by order. A draft holds its units. Discarding a draft frees them.
- **Returns after invoicing.** Units still on a draft come off the draft (a draft left empty is discarded). Units already on a sent invoice are credited by a numbered adjustment note that cites the invoice. A later cover is a new charge on the next draft.
- **Recipient and terms** come from the newest contract version among the invoice's orders (the choice is recorded on the invoice).

## Money

- Integer cents, computed on the server only. Prices include GST, and the GST is in `gst_cents`.
- **GST split:** the GST for the first N units of a line is round-half-up of `tax x N / quantity`. An invoice takes the difference between the figures for the units after and before it, and an adjustment note takes it back the same way, always against the units on sent invoices. So the net GST billed for a line always equals the cumulative figure for the units still billed, and never drifts. An adjustment note's GST can differ by a cent from the invoice's GST for the same units; the net never does.
- **Tax invoice contents:** "Tax invoice", the issue date, our legal name and ABN, the buyer's name, each item's description, quantity and price, the GST included, and the due date. Credit notes are titled "Adjustment note" and cite the invoice number.
- **Numbers:** one gap-free series for invoices (`INV-000001`) and one for adjustment notes (`ADJ-000001`), across every contract. A number is taken only at Send (or when a note is issued), from a locked `invoice_counters` row in the same transaction. A draft or discarded draft has none.
- **Locked once sent.** At Send the invoice stores its number, a copy of our business details, the PDF and the PDF's SHA-256. After that, the model and database triggers refuse any change to its totals, lines, number or recipient. Only a void, the email time and the void details can change. Lines of a sent invoice can't be added, changed or removed, and invoices are never deleted.

## Buttons and rules

| Button or rule | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Daily run (`invoices:bill`, 04:00 Sydney) | Creates or tops up drafts, shrinks drafts and issues adjustment notes for returns | Employers are billed on the cycle | The system | Discard the draft, or void the invoice | `InvoiceBillingTest` (cycle day, no cycle, Sydney days across both daylight-saving changes, covers, returns, re-run, crash, queued job) |
| Invoices page (Orders menu, `?contract=`) | Lists a contract's drafts, sent, overdue, adjustment notes and void invoices, and the delivered orders with no cycle | One place for the back office to see what is owed | Staff with `ViewAny:Invoice` and an authenticator app, for contracts they may see | Read only | `InvoiceScreensTest` (holder allowed; other roles, no-MFA and clients refused; limited staff get 404 for another contract; filters) |
| Invoice page | One invoice or adjustment note: figures, lines by order, payments, adjustment notes | Answer any question about an invoice | Same | Read only | `InvoiceScreensTest` |
| Send invoice | Recalculates the GST, takes the next number, stores our details and the PDF, locks the invoice and queues the email to the contract's billing contact with the PDF | The invoice goes to the employer | `Send:Invoice` | Void it (next row) | `InvoiceActionsTest`, `InvoiceNumberingTest`, `InvoiceLockTest` |
| Discard draft | Discards a draft. Its units are billed again by the next run. It never had a number | A draft is wrong or not wanted yet | `Send:Invoice` | The next run makes a new draft | `InvoiceActionsTest` |
| Record payment | Records money received (amount, date, reference). More than the balance, zero, a future date, and a payment on a draft or void invoice are refused. Locks the invoice row; the database checks the cap again | The employer paid | `RecordPayment:Invoice` | Reverse a payment (next row) | `InvoiceActionsTest`, `InvoiceLockTest` |
| Reverse a payment | Adds a reversal entry that undoes one payment in full, with a reason. A payment is never edited or deleted | A payment was recorded by mistake | `RecordPayment:Invoice` | Record the payment again | `InvoiceActionsTest`, `InvoiceLockTest` |
| Void invoice | Issues an adjustment note for everything not yet credited and marks the invoice void. Refused while payments stand on it. The units are billed again unless "Do not bill these items again" is ticked, which writes them off | The invoice was wrong | `Void:Invoice` | A void is final. The next run bills the units again unless written off | `InvoiceActionsTest` |
| Download PDF (staff) | Serves the stored PDF after checking its hash | Send a copy by hand | `Export:Invoice`, for contracts the person may see | Read only | `InvoiceScreensTest`, `InvoicePdfTest` |
| Business details (Settings menu) | Sets our legal name, ABN (checksum checked), address, email, phone and how to pay | Printed on every tax invoice | Super admin, or `Update:BusinessDetails` | Change it again. Invoices already sent keep their own copy | `InvoiceActionsTest`, `InvoiceScreensTest` |
| Invoices (client page, `invoices.view`) | Lists the company's sent invoices, adjustment notes and void invoices with PDF downloads. Never drafts | The employer's finance team can find its invoices | A client role holding `invoices.view`, where the contract's ceiling allows it | Read only | `InvoiceScreensTest` (allowed; no permission, ceiling without it and guest refused; no other contract's invoice; draft never served; changed file refused) |
| Invoice email | Sends `InvoiceSent` to the billing contact set in the contract's invoice schedule, with the PDF attached and a signed link to the invoices page. It is a required email: it ignores the contract's email switch and can't be switched off. This is a deliberate deviation from the plan's "respects the switch", because an employer must always receive its invoice. The email time (`emailed_at`) is set only after the mail has really been sent, and the job checks the stored PDF's SHA-256 first and fails loudly if it does not match | The invoice reaches the employer | The system, at Send | Void and resend | `InvoiceActionsTest` |

## Rules

- **Contract scope:** every model carries `contract_id` and the global scope, with composite same-contract keys in the database (a line, payment, write-off or credit can't point at another contract). Staff screens read inside one contract chosen with `?contract=` and found through `StaffContracts` on every request, so a hidden contract or an invoice of another contract is a 404. `app/Invoicing` lifts no scope (architecture test).
- **Lock order:** the contract's billing row, then every invoice row involved in ascending id, then a number counter. The PDF is drawn before the counter is locked, so the global counter lock is not held while dompdf works. Payments lock only the invoice.
- **Balance:** the invoice total, less the issued adjustment notes against it, less net payments. The payment cap uses the same figure in PHP and in the database trigger.
- **GST of a void:** a credit that takes back every unit still standing on a line takes back that line's own GST (less earlier credits), so a full void leaves no GST net. A part return uses the cumulative split.
- **Audit:** every model change is audited. Send, discard and void also write an explicit audit row naming the staff member. The audit table stays append-only.
- **PDF:** drawn by dompdf (`barryvdh/laravel-dompdf` with `dompdf/dompdf` 3.1.6 or later, approved in `docs/plans/package-review.md`) from a fixed template. Remote files, PHP and JavaScript are off, the chroot is the template folder, and every value is escaped. Files are stored privately under `invoices/<contract id>/`. Before go-live the owner must confirm cPanel has `ext-dom` and `mbstring`.
- **Not built (nice-to-have):**
  - The read-only list of card-paid items for staff is deferred.
  - The adjustment-note email is not built yet. Notes show on the client Invoices page.
  - Decoration lines for cancelled units: see `docs/plans/review-follow-ups.md`.
  - Xero is version 2.
