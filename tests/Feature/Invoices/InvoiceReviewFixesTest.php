<?php

use App\Emails\EmailLink;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoiceRefused;
use App\Invoicing\InvoiceSender;
use App\Invoicing\InvoiceStatus;
use App\Invoicing\InvoiceVoids;
use App\Models\Invoice;
use App\Notifications\InvoiceSent;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;

/*
 * Task 15, interim review fixes: adjustment notes reduce the balance, returned card units are not
 * billed, a full void takes back the line's own GST, the PDF is drawn before the counter is locked,
 * and the email time is set only when the email is sent.
 */

beforeEach(function () {
    Storage::fake('local');
});

function payAs(Invoice $invoice, int $cents): void
{
    $staff = invoiceStaff([InvoicePayments::PERMISSION]);
    asStaff($staff, fn () => app(InvoicePayments::class)->record($invoice->id, $cents, now('Australia/Sydney')->toDateString(), null, $staff));
}

function insertPaymentRow(Invoice $invoice, int $cents): void
{
    DB::transaction(fn () => DB::table('invoice_payments')->insert([
        'contract_id' => $invoice->contract_id, 'invoice_id' => $invoice->id, 'kind' => 'payment', 'amount_cents' => $cents,
        'paid_on' => now()->toDateString(), 'recorded_by_label' => 'Test', 'created_at' => now(), 'updated_at' => now(),
    ]));
}

describe('adjustment notes and the balance', function () {
    beforeEach(function () {
        $this->w = invoiceWorld(14);
        $this->line = lineIdOf($this->w['orderId']);
        setLine($this->line, ['quantity' => 10, 'unit_price' => 1000, 'tax_total' => 0, 'shipped' => 10]);
        runBilling('2027-03-15 04:00:00');
        $this->invoice = asStaffSend(invoicesNow()->sole());
        setLine($this->line, ['returned' => 2]);
        $this->note = Invoice::query()->findOrFail(runBilling('2027-03-16 04:00:00')['credit_note_ids'][0]);
    });

    it('takes the issued adjustment note off what is owed, so the rest paid makes it paid and not overdue', function () {
        expect($this->invoice->total_cents)->toBe(10000)->and($this->note->total_cents)->toBe(2000)
            ->and(InvoicePayments::balance($this->invoice))->toBe(8000);

        payAs($this->invoice, 8000);
        $invoice = Invoice::query()->findOrFail($this->invoice->id);

        expect(InvoicePayments::balance($invoice))->toBe(0)->and(InvoiceStatus::label($invoice))->toBe('Paid')
            ->and(fn () => payAs($invoice, 1))->toThrow(InvoiceRefused::class);

        $this->travelTo(now()->addDays(90));
        expect(InvoiceStatus::isOverdue($invoice))->toBeFalse()->and(InvoiceStatus::label($invoice))->toBe('Paid');
    });

    it('is refused by the database too when a payment would pass the balance net of notes', function () {
        expect(fn () => insertPaymentRow($this->invoice, 8100))->toThrow(QueryException::class, 'balance');

        insertPaymentRow($this->invoice, 8000);
        expect(fn () => insertPaymentRow($this->invoice, 1))->toThrow(QueryException::class, 'balance');
    });

    it('still shows an unpaid invoice with a note as overdue for the reduced balance', function () {
        $this->travelTo(now()->addDays(90));

        expect(InvoiceStatus::label(Invoice::query()->findOrFail($this->invoice->id)))->toBe('Overdue');
    });
});

describe('returned card units', function () {
    it('bills a covered card unit only while it has shipped and not come back', function () {
        $w = invoiceWorld(14);
        $card = lineIdOf($w['orderId'], 'employee');
        setLine($card, ['quantity' => 3, 'shipped' => 2, 'employer_units' => 3]);
        runBilling('2027-03-15 04:00:00');

        expect(invoicesNow()->sole()->lines->sole()->units)->toBe(2);
    });

    it('bills a smaller amount when a covered unit was returned before invoicing', function () {
        $w = invoiceWorld(14);
        $card = lineIdOf($w['orderId'], 'employee');
        setLine($card, ['quantity' => 2, 'shipped' => 2, 'returned' => 1, 'employer_units' => 2]);
        runBilling('2027-03-15 04:00:00');

        expect(invoicesNow()->sole()->lines->sole()->units)->toBe(1);
    });

    it('credits a covered card unit that is returned after the invoice was sent', function () {
        $w = invoiceWorld(14);
        $card = lineIdOf($w['orderId'], 'employee');
        setLine($card, ['quantity' => 2, 'shipped' => 2, 'employer_units' => 2]);
        runBilling('2027-03-15 04:00:00');
        $invoice = asStaffSend(invoicesNow()->sole());
        setLine($card, ['returned' => 1]);
        $result = runBilling('2027-03-16 04:00:00');
        $note = Invoice::query()->findOrFail($result['credit_note_ids'][0]);

        expect($note->credits_invoice_id)->toBe($invoice->id)->and($note->lines->sole()->units)->toBe(1)->and($note->total_cents)->toBe(1100);
    });

    it('issues one note per original invoice for a return spread over two invoices, numbered in order', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 2, 'shipped' => 1]);
        runBilling('2027-03-15 04:00:00');
        $first = asStaffSend(invoicesNow()->sole());
        setLine($line, ['shipped' => 2]);
        runBilling('2027-03-16 04:00:00');
        $second = asStaffSend(invoicesNow()->last());
        setLine($line, ['returned' => 2]);

        $ids = runBilling('2027-03-17 04:00:00')['credit_note_ids'];
        $notes = Invoice::query()->whereIn('id', $ids)->orderBy('id')->get();

        expect($notes->pluck('credits_invoice_id')->all())->toBe([$first->id, $second->id])->and($notes->pluck('number')->all())->toBe(['ADJ-000001', 'ADJ-000002']);
    });
});

describe('the GST of a void', function () {
    it('takes back the line’s own GST, so a full void leaves no GST net, even when the split would round differently', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 3, 'tax_total' => 100, 'shipped' => 1]);
        runBilling('2027-03-15 04:00:00');
        $a = asStaffSend(invoicesNow()->sole());
        setLine($line, ['shipped' => 2]);
        runBilling('2027-03-16 04:00:00');
        $b = asStaffSend(invoicesNow()->last());
        setLine($line, ['shipped' => 3]);
        runBilling('2027-03-17 04:00:00');
        asStaffSend(invoicesNow()->last());

        $staff = invoiceStaff([InvoiceVoids::PERMISSION]);
        $note = asStaff($staff, fn () => app(InvoiceVoids::class)->void($b->id, 'Sent in error', false, $staff));

        expect($b->gst_cents)->toBe(34)->and($note->gst_cents)->toBe(34)->and($b->gst_cents - $note->gst_cents)->toBe(0)->and($a->gst_cents)->toBe(33);
    });
});

describe('sending', function () {
    it('does not hold the number counter while the PDF is drawn', function () {
        $w = invoiceWorld(14);
        businessDetails();
        $draft = draftFor($w);
        config(['database.connections.second' => config('database.connections.'.config('database.default'))]);
        $locked = null;

        View::composer('invoices.pdf', function () use (&$locked): void {
            if ($locked !== null) {
                return;
            }

            $second = DB::connection('second');

            try {
                $second->transaction(function () use ($second): void {
                    $second->statement("set local lock_timeout = '300ms'");
                    $second->select("select * from invoice_counters where series = 'invoice' for update");
                });
                $locked = false;
            } catch (QueryException) {
                $locked = true;
            } finally {
                DB::purge('second');
            }
        });

        asStaffSend($draft);

        expect($locked)->toBeFalse();
    });

    it('draws the PDF again with the right number if another sender took the number first', function () {
        $w = invoiceWorld(14);
        businessDetails();
        $draft = draftFor($w);
        $renders = 0;

        View::composer('invoices.pdf', function () use (&$renders): void {
            if ($renders++ === 0) {
                DB::table('invoice_counters')->where('series', 'invoice')->update(['last_number' => 5]);
            }
        });

        $sent = asStaffSend($draft);

        expect($renders)->toBe(2)->and($sent->number)->toBe('INV-000006')->and($sent->pdf_sha256)->toBe(hash('sha256', Storage::disk('local')->get($sent->pdf_path)));
    });

    it('sets the email time only when the email is really sent, not when it is queued', function () {
        $w = invoiceWorld(14);
        businessDetails();
        $draft = draftFor($w);
        $staff = invoiceStaff([InvoiceSender::PERMISSION]);
        Notification::fake();

        $sent = asStaff($staff, fn () => app(InvoiceSender::class)->send($draft->id, $staff));

        expect($sent->emailed_at)->toBeNull()->and(Invoice::query()->findOrFail($sent->id)->emailed_at)->toBeNull();
    });

    it('sets the email time after the email has gone out', function () {
        $w = invoiceWorld(14);
        businessDetails();
        $draft = draftFor($w);
        $staff = invoiceStaff([InvoiceSender::PERMISSION]);
        Mail::fake();

        $sent = asStaff($staff, fn () => app(InvoiceSender::class)->send($draft->id, $staff));

        expect(Invoice::query()->findOrFail($sent->id)->emailed_at)->not->toBeNull();
    });

    it('fails loudly instead of attaching a PDF whose hash does not match', function () {
        $w = invoiceWorld(14);
        $sent = asStaffSend(draftFor($w));
        $notification = fn (?string $hash) => new InvoiceSent($sent->contract_id, (string) $sent->number, $sent->total_cents, $sent->due_on, EmailLink::to('invoices', 30), false, $sent->pdf_path, $hash, $sent->id);

        $notification($sent->pdf_sha256)->toMail(new AnonymousNotifiable);
        Storage::disk('local')->put($sent->pdf_path, 'tampered');

        expect(fn () => $notification($sent->pdf_sha256)->toMail(new AnonymousNotifiable))->toThrow(InvoiceRefused::class)
            ->and(Invoice::query()->findOrFail($sent->id)->emailed_at)->toBeNull();

        Storage::disk('local')->delete($sent->pdf_path);
        expect(fn () => $notification($sent->pdf_sha256)->toMail(new AnonymousNotifiable))->toThrow(InvoiceRefused::class);
    });
});
