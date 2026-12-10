<?php

namespace App\Invoicing;

use App\Allowances\StaffActor;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Orders\BillableFrom;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Staff record that an employer paid an invoice, or undo a payment recorded by mistake (Task 15).
 * Payments are add-only: a correction is a reversal entry that undoes one payment in full, and a
 * payment is never edited or deleted (the model and the database refuse it). Each action locks the
 * invoice row, so two people recording at once cannot overpay it, and the database checks the cap again.
 */
final class InvoicePayments
{
    public const PERMISSION = 'RecordPayment:Invoice';

    /** What is still owed: the total less issued adjustment notes against it, less payments, plus reversals. */
    public static function balance(Invoice $invoice): int
    {
        return $invoice->total_cents - self::credited($invoice) - self::paid($invoice);
    }

    /** The total of the issued adjustment notes against this invoice. */
    public static function credited(Invoice $invoice): int
    {
        return (int) Invoice::query()->where('kind', Invoice::KIND_CREDIT_NOTE)->where('status', Invoice::ISSUED)
            ->where('credits_invoice_id', $invoice->id)->sum('total_cents');
    }

    /** Net money received: payments less reversals. */
    public static function paid(Invoice $invoice): int
    {
        return (int) $invoice->payments()->get()->sum(fn (InvoicePayment $payment): int => $payment->kind === InvoicePayment::PAYMENT ? $payment->amount_cents : -$payment->amount_cents);
    }

    public function record(int $invoiceId, int $cents, string $paidOn, ?string $reference, Staff $by): InvoicePayment
    {
        return DB::transaction(function () use ($invoiceId, $cents, $paidOn, $reference, $by): InvoicePayment {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $invoice = $this->sentInvoice($invoiceId);
            $day = $this->day($paidOn);

            if ($cents < 1) {
                throw new InvoiceRefused('Enter an amount above zero.');
            }

            if ($cents > self::balance($invoice)) {
                throw new InvoiceRefused('A payment can’t be more than what is still owed on the invoice.');
            }

            return $this->add($invoice, InvoicePayment::PAYMENT, $cents, $day, null, $reference, null, $staff);
        });
    }

    public function reverse(int $paymentId, string $note, Staff $by): InvoicePayment
    {
        return DB::transaction(function () use ($paymentId, $note, $by): InvoicePayment {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $payment = InvoicePayment::query()->whereKey($paymentId)->firstOrFail();
            $invoice = $this->sentInvoice($payment->invoice_id);
            $note = trim($note);

            if ($payment->kind !== InvoicePayment::PAYMENT) {
                throw new InvoiceRefused('Only a payment can be reversed.');
            }

            if (InvoicePayment::query()->where('reverses_payment_id', $payment->id)->exists()) {
                throw new InvoiceRefused('This payment has already been reversed.');
            }

            if (mb_strlen($note) < 3 || mb_strlen($note) > 500) {
                throw new InvoiceRefused('Say why the payment is reversed (3 to 500 characters).');
            }

            return $this->add($invoice, InvoicePayment::REVERSAL, $payment->amount_cents, CarbonImmutable::now(BillableFrom::TIMEZONE), $payment->id, $payment->reference, $note, $staff);
        });
    }

    /** The invoice locked, only if it is a sent invoice of the current contract. */
    private function sentInvoice(int $invoiceId): Invoice
    {
        $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();

        if ($invoice->isCreditNote() || $invoice->status !== Invoice::SENT) {
            throw new InvoiceRefused('Payments can only be recorded against a sent invoice.');
        }

        return $invoice;
    }

    private function day(string $paidOn): CarbonImmutable
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $paidOn, BillableFrom::TIMEZONE) : false;

        if ($day === false || $day->format('Y-m-d') !== $paidOn) {
            throw new InvoiceRefused('Choose the date the payment arrived.');
        }

        if ($day->gt(CarbonImmutable::now(BillableFrom::TIMEZONE)->endOfDay())) {
            throw new InvoiceRefused('A payment can’t be dated in the future.');
        }

        return $day;
    }

    private function add(Invoice $invoice, string $kind, int $cents, CarbonImmutable $day, ?int $reverses, ?string $reference, ?string $note, Staff $staff): InvoicePayment
    {
        $payment = new InvoicePayment;
        $payment->forceFill([
            'invoice_id' => $invoice->id, 'kind' => $kind, 'amount_cents' => $cents, 'reverses_payment_id' => $reverses,
            'paid_on' => $day->toDateString(), 'reference' => $reference === null ? null : mb_substr(trim($reference), 0, 120),
            'note' => $note, 'recorded_by_staff_id' => $staff->getKey(), 'recorded_by_label' => mb_substr((string) $staff->full_name, 0, 150),
        ])->save();

        return $payment;
    }
}
