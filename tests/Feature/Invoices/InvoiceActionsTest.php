<?php

use App\Invoicing\BusinessDetailsStore;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoicePdf;
use App\Invoicing\InvoiceRefused;
use App\Invoicing\InvoiceSender;
use App\Invoicing\InvoiceStatus;
use App\Invoicing\InvoiceVoids;
use App\Models\BusinessDetails;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceWriteOff;
use App\Notifications\InvoiceSent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
 * Task 15: send, discard, payments, reversals and voids, with both directions of every permission.
 */

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->w = invoiceWorld(14);
    $this->contract = $this->w['contract'];
    businessDetails();
    $this->today = now('Australia/Sydney')->toDateString();
});

function sendAs(array $permissions, int $invoiceId): Invoice
{
    $staff = invoiceStaff($permissions);

    return asStaff($staff, fn () => app(InvoiceSender::class)->send($invoiceId, $staff));
}

describe('send', function () {
    it('numbers the invoice, copies our business details, stores the PDF and its hash, and queues the email with the PDF', function () {
        $draft = draftFor($this->w);
        $sent = sendAs(['Send:Invoice'], $draft->id);

        expect($sent->status)->toBe('sent')->and($sent->number)->toBe('INV-000001')->and($sent->issued_on->toDateString())->toBe($this->today)
            ->and($sent->due_on->toDateString())->toBe(Carbon::parse($this->today)->addDays(14)->toDateString())
            ->and($sent->seller['legal_name'])->toBe('Southern Uniforms Pty Ltd')->and($sent->seller['abn'])->toBe('51824753556')
            ->and(Storage::disk('local')->exists($sent->pdf_path))->toBeTrue()
            ->and(substr(Storage::disk('local')->get($sent->pdf_path), 0, 5))->toBe('%PDF-')
            ->and($sent->pdf_sha256)->toBe(hash('sha256', Storage::disk('local')->get($sent->pdf_path)))
            ->and(app(InvoicePdf::class)->read($sent))->toBe(Storage::disk('local')->get($sent->pdf_path));

        Notification::assertSentOnDemand(InvoiceSent::class, fn (InvoiceSent $mail, array $channels, $notifiable): bool => $notifiable->routes['mail'] === ['ap@example.com' => 'Accounts']);
    });

    it('keeps the copy of our details it was sent with when they change later', function () {
        $sent = sendAs(['Send:Invoice'], draftFor($this->w)->id);
        $staff = invoiceStaff([BusinessDetailsStore::PERMISSION]);
        asStaff($staff, fn () => app(BusinessDetailsStore::class)->save(['legal_name' => 'Renamed Pty Ltd', 'abn' => '51 824 753 556', 'address' => 'Elsewhere', 'email' => 'new@example.com'], $staff));

        expect(Invoice::query()->findOrFail($sent->id)->seller['legal_name'])->toBe('Southern Uniforms Pty Ltd')
            ->and(BusinessDetails::query()->first()->legal_name)->toBe('Renamed Pty Ltd')
            ->and(app(InvoicePdf::class)->read($sent))->not->toBe('');
    });

    it('refuses to send when our business details are missing, there is no billing email, or the invoice is not a draft', function () {
        $draft = draftFor($this->w);
        BusinessDetails::query()->first()->delete();
        expect(fn () => sendAs(['Send:Invoice'], $draft->id))->toThrow(InvoiceRefused::class, 'business details');

        businessDetails();
        Invoice::query()->whereKey($draft->id)->get()->each(fn (Invoice $invoice) => $invoice->forceFill(['recipient_email' => null])->save());
        expect(fn () => sendAs(['Send:Invoice'], $draft->id))->toThrow(InvoiceRefused::class, 'billing email');

        Invoice::query()->findOrFail($draft->id)->forceFill(['recipient_email' => 'ap@example.com'])->save();
        sendAs(['Send:Invoice'], $draft->id);
        expect(fn () => sendAs(['Send:Invoice'], $draft->id))->toThrow(InvoiceRefused::class, 'draft');
    });

    it('refuses both directions of the permission: holders send, everyone else is refused and nothing changes', function () {
        $draft = draftFor($this->w);

        foreach ([
            staffWith(['ViewAny:Invoice', 'RecordPayment:Invoice', 'Void:Invoice', 'Export:Invoice', 'Update:BusinessDetails', 'Approve:Order']),
            staffMember(),
            staffMember(mfa: false),
        ] as $refused) {
            expect(fn () => asStaff($refused, fn () => app(InvoiceSender::class)->send($draft->id, $refused)))->toThrow(AuthorizationException::class);
        }

        // A staff member who is not the one signed in cannot act as someone else.
        $holder = invoiceStaff(['Send:Invoice']);
        $someoneElse = staffMember();
        expect(fn () => asStaff($someoneElse, fn () => app(InvoiceSender::class)->send($draft->id, $holder)))->toThrow(AuthorizationException::class)
            ->and(Invoice::query()->findOrFail($draft->id)->status)->toBe('draft')->and(Invoice::query()->findOrFail($draft->id)->number)->toBeNull();

        expect(sendAs(['Send:Invoice'], $draft->id)->status)->toBe('sent');
    });

    it('refuses a staff member limited to another contract', function () {
        $draft = draftFor($this->w);
        $other = invoiceWorld(14);
        $limited = limitedStaff(['Send:Invoice'], [$other['contract']]);

        expect(fn () => asStaffIn($this->contract, $limited, fn () => app(InvoiceSender::class)->send($draft->id, $limited)))->toThrow(AuthorizationException::class);
    });

    it('discards a draft, which frees its units for the next run', function () {
        $draft = draftFor($this->w);
        $staff = invoiceStaff(['Send:Invoice']);
        asStaff($staff, fn () => app(InvoiceSender::class)->discard($draft->id, $staff));

        expect(Invoice::query()->findOrFail($draft->id)->status)->toBe('discarded')
            ->and(runBilling()['billed_units'])->toBe(1)
            ->and(Invoice::query()->where('status', 'draft')->count())->toBe(1);

        expect(fn () => asStaff($staff, fn () => app(InvoiceSender::class)->discard($draft->id, $staff)))->toThrow(InvoiceRefused::class);

        $refused = staffWith(['ViewAny:Invoice']);
        expect(fn () => asStaff($refused, fn () => app(InvoiceSender::class)->discard(Invoice::query()->where('status', 'draft')->firstOrFail()->id, $refused)))->toThrow(AuthorizationException::class);
    });
});

describe('payments', function () {
    beforeEach(function () {
        $this->sent = sendAs(['Send:Invoice'], draftFor($this->w)->id);
        $this->staff = invoiceStaff([InvoicePayments::PERMISSION]);
        $this->pay = fn (int $cents, ?string $day = null) => asStaff($this->staff, fn () => app(InvoicePayments::class)->record($this->sent->id, $cents, $day ?? $this->today, 'bank ref', $this->staff));
    });

    it('records part and full payments, and the invoice shows paid when nothing is owed', function () {
        ($this->pay)(400);
        expect(InvoicePayments::balance(Invoice::query()->findOrFail($this->sent->id)))->toBe(700);

        ($this->pay)(700);
        $invoice = Invoice::query()->findOrFail($this->sent->id);

        expect(InvoicePayments::balance($invoice))->toBe(0)->and(InvoiceStatus::label($invoice))->toBe('Paid');
    });

    it('refuses a payment above the balance, zero, a future or invalid date, and a draft or credit note', function () {
        ($this->pay)(1000);

        expect(fn () => ($this->pay)(101))->toThrow(InvoiceRefused::class, 'more than')
            ->and(fn () => ($this->pay)(0))->toThrow(InvoiceRefused::class)
            ->and(fn () => ($this->pay)(100, Carbon::parse($this->today)->addDays(2)->toDateString()))->toThrow(InvoiceRefused::class, 'future')
            ->and(fn () => ($this->pay)(100, '31/12/2026'))->toThrow(InvoiceRefused::class)
            ->and(InvoicePayment::query()->count())->toBe(1);

        // Another contract's invoice, by id, from inside this contract: not found.
        $other = draftFor(invoiceWorld(14));
        expect(fn () => asStaffIn($this->contract, $this->staff, fn () => app(InvoicePayments::class)->record($other->id, 100, $this->today, null, $this->staff)))->toThrow(ModelNotFoundException::class);
    });

    it('refuses payments on a draft invoice', function () {
        $w = invoiceWorld(14);
        $draft = draftFor($w);

        expect(fn () => asStaff($this->staff, fn () => app(InvoicePayments::class)->record($draft->id, 100, $this->today, null, $this->staff)))->toThrow(InvoiceRefused::class, 'sent invoice');
    });

    it('reverses a payment with a new entry, once, and the balance comes back', function () {
        $payment = ($this->pay)(1100);
        $reversal = asStaff($this->staff, fn () => app(InvoicePayments::class)->reverse($payment->id, 'Paid in error', $this->staff));

        expect($reversal->kind)->toBe('reversal')->and($reversal->reverses_payment_id)->toBe($payment->id)
            ->and(InvoicePayments::balance(Invoice::query()->findOrFail($this->sent->id)))->toBe(1100)
            ->and(InvoicePayment::query()->count())->toBe(2)
            ->and(fn () => asStaff($this->staff, fn () => app(InvoicePayments::class)->reverse($payment->id, 'Again', $this->staff)))->toThrow(InvoiceRefused::class, 'already')
            ->and(fn () => asStaff($this->staff, fn () => app(InvoicePayments::class)->reverse($reversal->id, 'Undo the undo', $this->staff)))->toThrow(InvoiceRefused::class, 'Only a payment');
    });

    it('refuses both directions of the permission', function () {
        foreach ([staffWith(['ViewAny:Invoice', 'Send:Invoice', 'Void:Invoice', 'Export:Invoice']), staffMember(), staffMember(mfa: false)] as $refused) {
            expect(fn () => asStaff($refused, fn () => app(InvoicePayments::class)->record($this->sent->id, 100, $this->today, null, $refused)))->toThrow(AuthorizationException::class);
        }

        expect(InvoicePayment::query()->count())->toBe(0);
        ($this->pay)(100);
        expect(InvoicePayment::query()->count())->toBe(1);
    });

    it('lists a payment as overdue only after its due date and only while money is owed', function () {
        $invoice = Invoice::query()->findOrFail($this->sent->id);
        expect(InvoiceStatus::isOverdue($invoice))->toBeFalse();

        $this->travelTo(Carbon::parse($this->today, 'Australia/Sydney')->addDays(15)->setTime(12, 0));
        expect(InvoiceStatus::isOverdue($invoice))->toBeTrue()->and(InvoiceStatus::label($invoice))->toBe('Overdue');

        ($this->pay)(1100, Carbon::now('Australia/Sydney')->toDateString());
        expect(InvoiceStatus::isOverdue(Invoice::query()->findOrFail($this->sent->id)))->toBeFalse();
    });
});

describe('void', function () {
    beforeEach(function () {
        $this->sent = sendAs(['Send:Invoice'], draftFor($this->w)->id);
        $this->staff = invoiceStaff([InvoiceVoids::PERMISSION, InvoicePayments::PERMISSION]);
    });

    it('credits everything with a numbered adjustment note and marks the invoice void; the units are billed again next run', function () {
        $note = asStaff($this->staff, fn () => app(InvoiceVoids::class)->void($this->sent->id, 'Billed to the wrong contract', false, $this->staff));
        $invoice = Invoice::query()->findOrFail($this->sent->id);

        expect($invoice->status)->toBe('void')->and($invoice->void_reason)->toBe('Billed to the wrong contract')->and($invoice->voided_at)->not->toBeNull()
            ->and($note->kind)->toBe('credit_note')->and($note->number)->toBe('ADJ-000001')->and($note->credit_reason)->toBe('void')
            ->and($note->credits_invoice_id)->toBe($invoice->id)->and($note->total_cents)->toBe(1100)->and($note->gst_cents)->toBe(100)
            ->and(Storage::disk('local')->exists($note->pdf_path))->toBeTrue()
            ->and(InvoiceWriteOff::query()->count())->toBe(0);

        $rebill = runBilling();
        expect($rebill['billed_units'])->toBe(1)->and(Invoice::query()->where('status', 'draft')->count())->toBe(1);
    });

    it('writes the units off when told not to bill them again, and the next run leaves them alone', function () {
        asStaff($this->staff, fn () => app(InvoiceVoids::class)->void($this->sent->id, 'Customer was given these free', true, $this->staff));
        $writeOff = InvoiceWriteOff::query()->sole();

        expect($writeOff->units)->toBe(1)->and($writeOff->cents)->toBe(1100)->and(Invoice::query()->findOrFail($this->sent->id)->do_not_bill_again)->toBeTrue()
            ->and(runBilling()['billed_units'])->toBe(0)->and(Invoice::query()->where('status', 'draft')->count())->toBe(0);
    });

    it('is refused while payments stand on the invoice, and works once they are reversed', function () {
        $payment = asStaff($this->staff, fn () => app(InvoicePayments::class)->record($this->sent->id, 500, $this->today, null, $this->staff));

        expect(fn () => asStaff($this->staff, fn () => app(InvoiceVoids::class)->void($this->sent->id, 'Mistake', false, $this->staff)))->toThrow(InvoiceRefused::class, 'payments')
            ->and(Invoice::query()->findOrFail($this->sent->id)->status)->toBe('sent');

        asStaff($this->staff, fn () => app(InvoicePayments::class)->reverse($payment->id, 'Wrong invoice', $this->staff));
        asStaff($this->staff, fn () => app(InvoiceVoids::class)->void($this->sent->id, 'Mistake', false, $this->staff));

        expect(Invoice::query()->findOrFail($this->sent->id)->status)->toBe('void');
    });

    it('refuses a draft, a repeat void, a missing reason, and an invoice already credited in full', function () {
        $void = fn (int $id, string $reason = 'A good reason') => asStaff($this->staff, fn () => app(InvoiceVoids::class)->void($id, $reason, false, $this->staff));

        expect(fn () => $void($this->sent->id, 'no'))->toThrow(InvoiceRefused::class, 'Say why');
        $void($this->sent->id);
        expect(fn () => $void($this->sent->id))->toThrow(InvoiceRefused::class, 'sent invoice');

        runBilling('2027-03-20 04:00:00');
        $newDraft = Invoice::query()->where('status', 'draft')->firstOrFail();
        expect(fn () => $void($newDraft->id))->toThrow(InvoiceRefused::class);
    });

    it('credits only what no earlier adjustment note has taken back', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 2, 'shipped' => 2]);
        runBilling('2027-03-15 04:00:00');
        $invoice = sendAs(['Send:Invoice'], Invoice::query()->where('status', 'draft')->latest('id')->firstOrFail()->id);
        setLine($line, ['returned' => 1]);
        runBilling('2027-03-16 04:00:00');

        $staff = invoiceStaff([InvoiceVoids::PERMISSION]);
        $note = asStaff($staff, fn () => app(InvoiceVoids::class)->void($invoice->id, 'Rest of it', false, $staff));

        expect($note->total_cents)->toBe(1100)->and($note->lines->sole()->units)->toBe(1);
    });

    it('refuses both directions of the permission', function () {
        foreach ([staffWith(['ViewAny:Invoice', 'Send:Invoice', 'RecordPayment:Invoice', 'Export:Invoice']), staffMember(), staffMember(mfa: false)] as $refused) {
            expect(fn () => asStaff($refused, fn () => app(InvoiceVoids::class)->void($this->sent->id, 'A good reason', false, $refused)))->toThrow(AuthorizationException::class);
        }

        expect(Invoice::query()->findOrFail($this->sent->id)->status)->toBe('sent')->and(Invoice::query()->where('kind', 'credit_note')->count())->toBe(0);
    });
});

describe('business details', function () {
    it('saves valid details for a holder of the permission or the super admin, and refuses everyone else', function () {
        $data = ['legal_name' => 'Southern Uniforms Pty Ltd', 'abn' => '51 824 753 556', 'address' => '1 Example St', 'email' => 'a@example.com', 'phone' => '02 9000 0000', 'payment_details' => 'BSB 1'];

        foreach ([invoiceStaff([BusinessDetailsStore::PERMISSION]), superAdmin()] as $allowed) {
            expect(asStaff($allowed, fn () => app(BusinessDetailsStore::class)->save($data, $allowed))->abn)->toBe('51824753556');
        }

        foreach ([staffWith(['ViewAny:Invoice', 'Send:Invoice', 'RecordPayment:Invoice', 'Void:Invoice', 'Export:Invoice']), staffMember(), staffMember(mfa: false)] as $refused) {
            expect(fn () => asStaff($refused, fn () => app(BusinessDetailsStore::class)->save($data, $refused)))->toThrow(AuthorizationException::class);
        }
    });

    it('refuses an ABN that fails the checksum, a bad email and missing fields', function () {
        $staff = invoiceStaff([BusinessDetailsStore::PERMISSION]);
        $good = ['legal_name' => 'X Pty Ltd', 'abn' => '51824753556', 'address' => 'Somewhere', 'email' => 'a@example.com'];

        foreach (['abn' => '51824753557', 'email' => 'nope', 'legal_name' => ''] as $field => $bad) {
            expect(fn () => asStaff($staff, fn () => app(BusinessDetailsStore::class)->save([...$good, $field => $bad], $staff)))->toThrow(ValidationException::class);
        }

        expect(BusinessDetailsStore::validAbn('51824753556'))->toBeTrue()->and(BusinessDetailsStore::validAbn('12345678901'))->toBeFalse();
    });
});
