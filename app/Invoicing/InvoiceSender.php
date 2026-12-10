<?php

namespace App\Invoicing;

use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Emails\EmailLink;
use App\Models\BusinessDetails;
use App\Models\Invoice;
use App\Notifications\InvoiceSent;
use App\Orders\BillableFrom;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/**
 * Staff review a draft and send it, or discard it (Task 15). Sending is the moment that matters:
 * in one transaction, under the contract's billing lock and the invoice's own lock, it recalculates
 * the GST, draws the PDF and takes the next number from the gap-free series (the PDF is drawn before
 * the counter is locked), stores a copy of our business details
 * and the PDF, and locks the invoice. The email to the contract's billing contact is queued after
 * the commit, with the PDF attached. The email time is set when the mail is really sent (MarkInvoiceEmailed).
 *
 * `Send:Invoice` covers both actions. The staff member is re-read and checked inside the contract
 * (StaffActor), so a person who may not see the contract is refused.
 */
final class InvoiceSender
{
    public const PERMISSION = 'Send:Invoice';

    private const LINK_DAYS = 30;

    public function __construct(
        private readonly InvoiceLocks $locks,
        private readonly InvoiceGenerator $generator,
        private readonly InvoiceNumbers $numbers,
        private readonly InvoicePdf $pdf,
    ) {}

    public function send(int $invoiceId, Staff $by): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $by): Invoice {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $this->locks->contract();
            $invoice = $this->draft($invoiceId);

            if ($invoice->lines()->doesntExist()) {
                throw new InvoiceRefused('This draft has no lines, so there is nothing to send.');
            }

            if (blank($invoice->recipient_email)) {
                throw new InvoiceRefused('This contract has no billing email. Set one in the contract’s invoice schedule first.');
            }

            $details = BusinessDetails::query()->first()
                ?? throw new InvoiceRefused('Southern Uniforms’ business details are not set yet. Ask a super admin to fill them in first.');

            $this->generator->recalculate($invoice);

            if ($invoice->total_cents < 1) {
                throw new InvoiceRefused('This draft totals nothing, so there is nothing to send.');
            }

            $today = CarbonImmutable::now(BillableFrom::TIMEZONE)->startOfDay();
            $invoice->forceFill([
                'status' => Invoice::SENT,
                'issued_on' => $today->toDateString(),
                'due_on' => $today->addDays($invoice->payment_terms_days)->toDateString(),
                'seller' => $details->snapshot(),
                'sent_at' => now(),
            ]);
            $taken = $this->numbers->takeWithPdf(InvoiceNumbers::INVOICE, function (string $number) use ($invoice): string {
                $invoice->forceFill(['number' => $number]);

                return $this->pdf->render($invoice);
            });
            $stored = $this->pdf->store($invoice, $taken['bytes']);
            $invoice->forceFill(['pdf_path' => $stored['path'], 'pdf_sha256' => $stored['sha256']])->save();

            AuditRow::write($invoice, 'invoice_sent', $staff, ['status' => Invoice::DRAFT], [
                'staff_id' => $staff->getKey(), 'number' => $invoice->number, 'total_cents' => $invoice->total_cents, 'gst_cents' => $invoice->gst_cents,
            ], $invoice->contract_id);

            Notification::route('mail', [(string) $invoice->recipient_email => (string) ($invoice->recipient_name ?? '')])->notify(new InvoiceSent(
                $invoice->contract_id,
                (string) $invoice->number,
                $invoice->total_cents,
                $invoice->due_on,
                EmailLink::to('invoices', self::LINK_DAYS),
                false,
                $invoice->pdf_path,
                $invoice->pdf_sha256,
                $invoice->id,
            ));

            return $invoice;
        });
    }

    /** Discards a draft. Its units are free again: the next run bills them. It never had a number. */
    public function discard(int $invoiceId, Staff $by): Invoice
    {
        return DB::transaction(function () use ($invoiceId, $by): Invoice {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $this->locks->contract();
            $invoice = $this->draft($invoiceId);
            $invoice->forceFill(['status' => Invoice::DISCARDED])->save();

            AuditRow::write($invoice, 'invoice_discarded', $staff, ['status' => Invoice::DRAFT], [
                'staff_id' => $staff->getKey(), 'total_cents' => $invoice->total_cents,
            ], $invoice->contract_id);

            return $invoice;
        });
    }

    /** The invoice, locked, only if it is a draft invoice of the current contract. */
    private function draft(int $invoiceId): Invoice
    {
        $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();

        if ($invoice->isCreditNote() || ! $invoice->isDraft()) {
            throw new InvoiceRefused('Only a draft invoice can be sent or discarded.');
        }

        return $invoice;
    }
}
