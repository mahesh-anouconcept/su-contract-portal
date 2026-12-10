# Task 15: Employer invoices, employee receipts and (Xero parked for version 2)

**Goal:**
- employers are invoiced for allowance-funded lines each invoice period;
- staff record payments against those invoices;
- employees get a GST tax receipt for what they paid by card;
- ~~invoices go to Xero~~: parked for version 2 (owner, 10 December 2026).

Every invoice line traces back to its person, order, contract version and payer. This follows the approved design ("Employer invoicing").

**Packages:**
- `barryvdh/laravel-dompdf` (approved) for PDFs. It is pure PHP and works on cPanel.
- `calcinai/xero-php` (approved) for Xero.
- Lunar has no invoicing for this employer model, so invoices are our own tables.

## Employer invoices

- **Settings,** from the Invoices block (task 8):
  - grouping: per order, or monthly by site or account;
  - recipient email(s);
  - payment terms (days);
  - number prefix;
  - custom fields (for example a purchase order number).
- **`invoices`:** `BelongsToContract`, audited. Fields:
  - number: unique, sequential per year, with no gaps, from a locked counter row;
  - period;
  - account;
  - status: Draft, Sent, Partly paid, Paid, or Void;
  - totals in cents: excluding GST, GST, including GST;
  - due date;
  - sent at.
- **`invoice_lines`:**
  - order line;
  - person;
  - contract version;
  - description, quantity, unit cents, GST cents;
  - **adjustment lines** for covers (12A) and returns of funded items (credit).
- **Generation:**
  - a cron job at the end of each period, per contract (context set), creates Draft invoices from shipped employer lines not yet invoiced;
  - a unique index on (order line, invoice) stops a line being invoiced twice.
- **Staff screens:**
  - review the draft;
  - send: a PDF is emailed and the invoice moves to Sent;
  - record a payment: amount, date, reference, which makes it Partly paid or Paid;
  - void: an audited credit note, never a delete.
- **Client admins** see their contract's invoices and download the PDFs.

## Employee receipts

- When a card payment succeeds (14), the person gets a **tax receipt**:
  - our ABN and the GST amount;
  - lines and their payer;
  - its own sequential receipt number.

  It's emailed (17) and can be downloaded from "My orders".
- **Refunds** produce a refund receipt.

## Xero

- **Connection:**
  - Xero's sign-in (OAuth 2) from the staff panel settings;
  - tokens stored encrypted;
  - super admin only.
- **Sending:**
  - a sent invoice is pushed to Xero as an accounts-receivable invoice, with its contact (the employer) and its GST lines;
  - a payment recorded here is pushed to Xero too.
  - A queued push runs from cron; a failure retries 3 times and then alerts staff.
  - The Xero invoice ID is stored, so the same invoice never goes twice.
- **Before go-live:** Xero's demo company only (rulebook rule 9).

## Owner details needed by 28 December

- ABN and the business details for the invoice header.
- Number format.
- Default payment terms.
- GST wording.
- Xero access (demo company first).

## Tests

- Per-order and monthly grouping.
- No line invoiced twice.
- Numbering with no gaps, under concurrency.
- Covers and returns as adjustment lines.
- GST to the cent.
- Status changes, including void as a credit note.
- A client admin sees only their own contract's invoices.
- Receipts for paid, partly refunded and refunded orders.
- The Xero push and its idempotency, against a mocked Xero.

## Owner decision (10 December 2026): Xero is parked for version 2

The Xero connection, push and token handling are removed from launch scope. `calcinai/xero-php` is not installed. Invoices and payments live in the portal, with PDFs and CSV export, so accounts can enter them in Xero by hand until version 2.

## Revision 1 (interim plan review, accepted)

1. **No line is ever invoiced twice, and part shipments bill correctly:**
   - Every invoice line has a typed **source**: a shipment line with its quantity, a cover entry, or a return entry.
   - Unique indexes on (source type, source id): one for charges, one for credits.
   - Part shipments bill each shipped quantity once.
   - A void is a credit note pointing at the original lines. Billing again is an explicit new source.
   - Re-running the job after a crash finds every source already billed and does nothing.
2. **Numbers are given out at Send,** from the locked counter row in the same transaction. A discarded draft leaves no gap. Credit notes have their own series.
3. **Receipts use the order number plus a suffix** (no second counter).

## Owner decision (10 December 2026): details are set in the portal, not given in advance

- **Business details screen** (staff panel, Settings, super admin or `Update:Settings`):
  - legal name, ABN, address, email, phone, logo;
  - bank details for payment;
  - invoice number prefix and format;
  - GST wording;
  - footer text.

  It is stored as one audited settings record, with no package, and every change keeps its before and after values. Invoices and receipts read it when they're **sent**, and each sent PDF keeps a copy of what it showed. The build ships placeholders ("Your business name", "ABN 00 000 000 000") that the admin replaces. Sending an invoice is refused while any placeholder remains.
- **Payment terms are per contract,** from the Invoices block (task 8): days until due, set when the contract is built. A contract-level default comes from the business details (for example 14 days) and can be changed per contract.
