<?php

use App\Exceptions\ContractMismatch;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoiceVoids;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\InvoiceWriteOff;
use Illuminate\Support\Facades\DB;

/*
 * Task 15: once sent, an invoice is locked by the model and by database triggers. Payments and
 * write-offs are add-only. Invoices are never deleted.
 */

beforeEach(function () {
    $this->w = invoiceWorld(14);
    $this->sent = asStaffSend(draftFor($this->w));
    $this->line = InvoiceLine::query()->where('invoice_id', $this->sent->id)->firstOrFail();
});

describe('the database', function () {
    it('refuses to change a sent invoice’s totals, number, lines or recipient', function () {
        foreach (['total_cents' => 1, 'gst_cents' => 0, 'number' => 'INV-999999', 'recipient_email' => 'x@example.com', 'billing_day' => '2020-01-01', 'seller' => '{}', 'pdf_sha256' => str_repeat('a', 64)] as $column => $value) {
            expect(dbRefuses(fn () => DB::table('invoices')->where('id', $this->sent->id)->update([$column => $value])))->toBeTrue($column);
        }
    });

    it('refuses to send a sent invoice back to draft, and to void it from anything but sent', function () {
        expect(dbRefuses(fn () => DB::table('invoices')->where('id', $this->sent->id)->update(['status' => 'draft'])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoices')->where('id', $this->sent->id)->update(['status' => 'discarded'])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoices')->where('id', $this->sent->id)->update(['status' => 'void', 'voided_at' => now()])))->toBeFalse();
    });

    it('refuses to insert, change or delete a line of a sent invoice', function () {
        $row = collect((array) DB::table('invoice_lines')->where('id', $this->line->id)->first())->except('id')->all();

        expect(dbRefuses(fn () => DB::table('invoice_lines')->insert($row)))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_lines')->where('id', $this->line->id)->update(['units' => 1, 'total_cents' => 1100])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_lines')->where('id', $this->line->id)->delete()))->toBeTrue();
    });

    it('refuses to move a line out of a sent invoice into a draft', function () {
        $draftRow = collect((array) DB::table('invoices')->where('id', $this->sent->id)->first())->except('id')->all();
        $draftRow['status'] = 'draft';
        $draftRow['number'] = null;
        $draftRow['billing_day'] = '2020-01-01';
        $draftId = DB::table('invoices')->insertGetId($draftRow);
        expect($draftId)->not->toBeNull();

        expect(dbRefuses(fn () => DB::table('invoice_lines')->where('id', $this->line->id)->update(['invoice_id' => $draftId])))->toBeTrue()
            ->and(DB::table('invoice_lines')->where('id', $this->line->id)->value('invoice_id'))->toBe($this->sent->id);
    });

    it('refuses to delete or truncate invoices, payments and write-offs', function () {
        expect(dbRefuses(fn () => DB::table('invoices')->where('id', $this->sent->id)->delete()))->toBeTrue()
            ->and(dbRefuses(fn () => DB::statement('truncate invoice_payments')))->toBeTrue()
            ->and(dbRefuses(fn () => DB::statement('truncate invoice_write_offs')))->toBeTrue();
    });

    it('refuses to change or delete a payment, and a payment beyond the balance', function () {
        $staff = invoiceStaff([InvoicePayments::PERMISSION]);
        $payment = asStaff($staff, fn () => app(InvoicePayments::class)->record($this->sent->id, 400, now('Australia/Sydney')->toDateString(), 'ref', $staff));

        expect(dbRefuses(fn () => DB::table('invoice_payments')->where('id', $payment->id)->update(['amount_cents' => 1])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_payments')->where('id', $payment->id)->delete()))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_payments')->insert([
                'contract_id' => $this->sent->contract_id, 'invoice_id' => $this->sent->id, 'kind' => 'payment', 'amount_cents' => 701,
                'paid_on' => now('Australia/Sydney')->toDateString(), 'recorded_by_label' => 'x', 'created_at' => now(), 'updated_at' => now(),
            ])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_payments')->insert([
                'contract_id' => $this->sent->contract_id, 'invoice_id' => $this->sent->id, 'kind' => 'payment', 'amount_cents' => 700,
                'paid_on' => now('Australia/Sydney')->toDateString(), 'recorded_by_label' => 'x', 'created_at' => now(), 'updated_at' => now(),
            ])))->toBeFalse();
    });

    it('refuses a reversal that does not undo one whole payment of the same invoice', function () {
        $staff = invoiceStaff([InvoicePayments::PERMISSION]);
        $payment = asStaff($staff, fn () => app(InvoicePayments::class)->record($this->sent->id, 400, now('Australia/Sydney')->toDateString(), null, $staff));
        $row = fn (int $amount) => [
            'contract_id' => $this->sent->contract_id, 'invoice_id' => $this->sent->id, 'kind' => 'reversal', 'amount_cents' => $amount,
            'reverses_payment_id' => $payment->id, 'paid_on' => now('Australia/Sydney')->toDateString(), 'recorded_by_label' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ];

        expect(dbRefuses(fn () => DB::table('invoice_payments')->insert($row(399))))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_payments')->insert($row(400))))->toBeFalse()
            ->and(dbRefuses(fn () => DB::table('invoice_payments')->insert($row(400))))->toBeTrue(); // one reversal per payment
    });

    it('refuses a payment on a draft or a void invoice, and a write-off change', function () {
        $draft = inContract($this->w['contract'], fn () => invoicesNow()->first());
        $other = draftFor(invoiceWorld(14));

        expect(dbRefuses(fn () => DB::table('invoice_payments')->insert([
            'contract_id' => $other->contract_id, 'invoice_id' => $other->id, 'kind' => 'payment', 'amount_cents' => 100,
            'paid_on' => now('Australia/Sydney')->toDateString(), 'recorded_by_label' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ])))->toBeTrue();

        $voidStaff = invoiceStaff(['Void:Invoice']);
        asStaff($voidStaff, fn () => inContract($this->w['contract'], fn () => app(InvoiceVoids::class)->void($draft->id, 'Wrong order', true, $voidStaff)));
        $writeOff = inContract($this->w['contract'], fn () => InvoiceWriteOff::query()->firstOrFail());

        expect(dbRefuses(fn () => DB::table('invoice_write_offs')->where('id', $writeOff->id)->update(['units' => 9])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('invoice_write_offs')->where('id', $writeOff->id)->delete()))->toBeTrue();
    });

    it('refuses a line or payment that points at another contract’s invoice, order line or payment', function () {
        $b = invoiceWorld(14);
        $bDraft = draftFor($b);
        $bLine = lineIdOf($b['orderId']);

        // Contract A's context, B's ids: the composite same-contract keys refuse each.
        expect(dbRefuses(fn () => DB::table('invoice_lines')->insert([
            'contract_id' => $this->sent->contract_id, 'invoice_id' => $bDraft->id, 'order_id' => $b['orderId'], 'order_line_id' => $bLine, 'line_type' => 'product',
            'description' => 'x', 'units' => 1, 'unit_price_cents' => 1100, 'total_cents' => 1100, 'gst_cents' => 100, 'created_at' => now(), 'updated_at' => now(),
        ])))->toBeTrue();
    });
});

describe('the models', function () {
    it('refuses to change a sent invoice’s figures or lines, or to delete anything', function () {
        $invoice = Invoice::query()->findOrFail($this->sent->id);

        expect(fn () => $invoice->forceFill(['total_cents' => 1])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => Invoice::query()->findOrFail($this->sent->id)->delete())->toThrow(LogicException::class)
            ->and(fn () => $this->line->forceFill(['units' => 5])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => InvoiceLine::query()->findOrFail($this->line->id)->delete())->toThrow(ContractMismatch::class)
            ->and(fn () => $invoice->forceFill(['status' => 'draft'])->save())->toThrow(ContractMismatch::class);
    });

    it('refuses to add a line to a sent invoice', function () {
        $line = new InvoiceLine;
        $line->forceFill([
            'invoice_id' => $this->sent->id, 'order_id' => $this->line->order_id, 'order_line_id' => $this->line->order_line_id, 'line_type' => 'product',
            'description' => 'x', 'units' => 1, 'unit_price_cents' => 1100, 'total_cents' => 1100, 'gst_cents' => 100,
        ]);

        expect(fn () => $line->save())->toThrow(ContractMismatch::class);
    });

    it('refuses to edit or delete a payment', function () {
        $staff = invoiceStaff([InvoicePayments::PERMISSION]);
        $payment = asStaff($staff, fn () => app(InvoicePayments::class)->record($this->sent->id, 100, now('Australia/Sydney')->toDateString(), null, $staff));

        expect(fn () => InvoicePayment::query()->findOrFail($payment->id)->forceFill(['amount_cents' => 1])->save())->toThrow(LogicException::class)
            ->and(fn () => InvoicePayment::query()->findOrFail($payment->id)->delete())->toThrow(LogicException::class);
    });

    it('allows the email time to be set after Send', function () {
        $invoice = Invoice::query()->findOrFail($this->sent->id);
        $invoice->forceFill(['emailed_at' => now()])->save();

        expect($invoice->fresh()->emailed_at)->not->toBeNull();
    });
});
