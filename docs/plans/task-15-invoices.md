# Task 15: employer invoices (refreshed plan)

**Owner:** Claude. **Reviewer:** Codex; Fable stands in for Codex while it is out. **Date:** 11/12/2026. **Base:** main db7cfc9. **Replaces:** the Task 15 plan in PR #20. Xero is version 2.

## Owner decisions (11/12/2026)

- Each contract has a billing cycle of 14 or 30 days. It is set by `InvoiceScheduleBlock.billing_cycle_days` and pinned to each order through its contract version.
- The cycle counts from each order's delivery date. Employer-paid amounts are billed when the delivery date plus the cycle is on or before the billing day.
- Employee-paid (card) lines are never billed to the employer. Staff get a read-only list of card-paid items (a nice-to-have). Nothing is sent to employees.

## Builds

1. **Daily billing job** at 04:00 Sydney time. One `ContractScopedJob` runs per live contract, following the `ExpireOrdersCommand` pattern. It bills each order that is billable under `BillableFrom`.
2. **What is billable on each line, in units:**
   - employer lines: `shipped − returned`
   - card lines: `employer_units`, the part covered from the allowance
   - employer freight, decoration and adjustment lines: in full, once the order is delivered
3. **Idempotent billing.** Each run bills only the billable units minus the units already billed on invoices and credit notes that are not void. The contract's billing row is locked while the job runs. A re-run adds nothing. A cover recorded after invoicing creates a new charge. A return after invoicing creates a credit note.
4. **Staff screens** (`app/Features/invoices.php`):
   - `InvoicesPage` (`ViewAny:Invoice`): drafts, sent, overdue, and orders with no cycle set.
   - `InvoiceRecord`: one invoice.
   - `BusinessDetailsPage`: the super admin, or `Update:BusinessDetails`.
   - Action-only permissions: `Send:Invoice`, `RecordPayment:Invoice`, `Void:Invoice`, `Export:Invoice`.
   - Every staff read goes through 11A's `StaffContracts`, so a hidden contract gives 404.
5. **Client page** `ContractInvoices`: the list and PDF downloads. It needs the new client permission `invoices.view`. The lead gives OK for the `ClientPermissions` change.
6. **Invoice email.** `InvoiceSent` goes to the `recipient_email` set in the block, through `Notification::route('mail', …)`, with the PDF attached. It respects the contract's email switch.

## Money

- **Integer cents.** Line prices include GST, and `tax_total` holds the GST.
- **GST split.** GST is split across invoices cumulatively: round half up of `tax_total × units billed so far / quantity`. Each invoice takes the difference from the previous total, so the totals never drift.
- **Tax invoice contents:** the words "Tax invoice", our ABN, the GST amount and the buyer's name.
- **Numbering:** one gap-free series for invoices and one for credit notes. A number is assigned only at Send, from a locked `invoice_counters` row in the same transaction. A discarded draft uses no number.
- **Locked once sent.** At Send, the number, a snapshot of our business details and the PDF are stored. After that, totals and lines are locked by the model and by database triggers.
- **Payments.** A payment larger than the balance is refused.
- **Voiding.** A void is refused while payments exist. A void creates a credit note. The voided units are billed again unless staff tick "do not bill again", which records a write-off.
- **Card refunds** never touch an employer invoice.

## Risks and tests

- **Double billing:** billing twice after a crash; a re-run.
- **Numbering:** two connections asking for a number at the same time.
- **GST:** off by one cent when units are split across invoices.
- **Late changes:** a cover or return after invoicing.
- **Partly shipped, then cancelled:** handled by Task 16A, where it ends `Shipped` and is then delivered.
- **No cycle set:** the order shows in the "no cycle" list and is not billed.
- **Daylight-saving change** in Sydney.
- **An exchange is not a return.** `returned` counts credited or refunded units only. This is agreed with Task 16B.
- **Permissions:** both directions for every permission.
- **Contract access:** a staff member without access to the contract gets 404.
- **Two-client tests:** for invoices, PDFs and payments, by ID and on every action.
- **Arch test:** refuses `withoutGlobalScope` in `app/Invoicing`.

## Package

`barryvdh/laravel-dompdf` is **not yet approved**. It needs a Fable review, a record in `docs/plans/package-review.md`, and the lead's change to `composer.json`. Until then, the PDF step waits.

## Order of work

1. Migration (`2026_12_13_090000`): `business_details`, `invoice_counters`, `invoices`, `invoice_lines`, `invoice_payments`, `invoice_write_offs`, plus the immutability triggers. Add the raw-SQL allowlist entry for the triggers.
2. Models.
3. `app/Invoicing/`: `Billables`, `Apportion`, `InvoiceGenerator`, `InvoiceNumbers`, `InvoiceSender`, `InvoicePayments`, `InvoiceVoids`, `InvoicePdf`, `InvoiceRefused`.
4. The job and the command. The lead adds the schedule line.
5. Staff pages, then the client page.
6. The PDF.
7. Tests.
8. `docs/features/task-15-invoices.md`.

## Dependency

Task 15 can be built in parallel with 16A. Tests set `shipped`, `returned` and the move to delivered through helpers and `OrderStates::move`. Task 16A merges first.

## Open questions (Fable decides for the owner; the owner may override)

1. Do drafts wait for staff to send them, or go out automatically? Default: staff review and send.
2. Is there one invoice per contract per billing day, or one per account or site? Default: one per contract, with lines grouped by order.

## Checklist

- [ ] Plan review (Fable)
- [ ] dompdf package review
- [ ] Build
- [ ] Interim review (Opus)
- [ ] Final review (Fable), CI green, merge

## Changes from the Fable plan review (11/12/2026)

**Package (rule 7): approved by Fable for the owner.**
- `barryvdh/laravel-dompdf` `^3.1.2` (MIT), with an explicit `dompdf/dompdf` `^3.1.6` (LGPL-2.1, used unmodified). The explicit engine version keeps out six advisories that affect versions below 3.1.6.
- Conditions:
  - remote loading and PHP are turned off
  - chroot is set
  - no user-supplied HTML, SVG or images
- Record both packages in `docs/plans/package-review.md`. The lead gives OK for the `composer.json` change in this task.
- Owner action before go-live: confirm cPanel has `ext-dom` and `mbstring`.

**Owner defaults, decided by Fable (the owner may override):**
- Staff review drafts and send them.
- One invoice per contract per billing day, with lines grouped by order.

**Required changes:**
1. **Tax invoice content.** Add the issue date, the seller's legal name, each item's description, quantity and price, and the due date. Credit notes are titled "Adjustment note" and cite the original invoice number.
2. **Correcting a paid invoice.** Use payment reversal entries, append-only. Never edit or delete a payment.
3. **Database triggers.** They also block invoice line inserts and deletes after Send, and block invoice deletes.
4. **Drafts.** A draft holds its units, so the next run does not bill them again. Discarding a draft frees them. The job locks the contract's billing row (`invoice_counters` is locked separately, at Send).
5. **Credit-note numbers** are assigned when the note is issued (at void, or on a return). The series covers all contracts.
6. **Cancelled units.** Freight and decoration follow the rule from Task 16A: lines for cancelled units are not billed, and freight is billed in full once the order is delivered.
7. **Recipient and terms** come from the order's pinned contract version, through `ContractVersions::forOrder`. Each invoice uses the newest pinned version among its orders, and the choice is recorded on the invoice.
8. **Later covers.** `BillableFrom` returns null when `employerCents < 1`. The billing job must still bill covers recorded after that, so it computes billable units itself and does not filter on `BillableFrom`. Test this.
