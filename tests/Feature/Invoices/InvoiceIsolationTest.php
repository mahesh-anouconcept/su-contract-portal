<?php

use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoicePdf;
use App\Invoicing\InvoiceVoids;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\InvoiceWriteOff;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * Task 15: two-client tests for every invoice model. A person of contract A tries contract B's records
 * by id, and tries to create or attach across contracts. Each is refused.
 */

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    businessDetails();
    $this->b = invoiceWorld(14);
    $this->bInvoice = asStaffSend(draftFor($this->b));
    $this->bLine = inContract($this->b['contract'], fn () => InvoiceLine::query()->firstOrFail());
    $staff = invoiceStaff([InvoicePayments::PERMISSION, InvoiceVoids::PERMISSION]);
    $this->bPayment = inContract($this->b['contract'], fn () => asStaff($staff, fn () => app(InvoicePayments::class)->record($this->bInvoice->id, 100, now('Australia/Sydney')->toDateString(), null, $staff)));
    $this->a = invoiceWorld(14);
    $this->aInvoice = asStaffSend(draftFor($this->a));
    $this->aLine = inContract($this->a['contract'], fn () => InvoiceLine::query()->firstOrFail());
    inContract($this->b['contract'], function () {
        // A write-off in B: void a second invoice with "do not bill again".
        runBilling('2027-03-20 04:00:00');
        $second = Invoice::query()->where('status', 'draft')->first();
        $this->bWriteOff = null;
        if ($second !== null) {
            $sent = asStaffSend($second);
            $void = invoiceStaff([InvoiceVoids::PERMISSION]);
            asStaff($void, fn () => app(InvoiceVoids::class)->void($sent->id, 'Gift', true, $void));
            $this->bWriteOff = InvoiceWriteOff::query()->first();
        }
    });
    app(ContractContext::class)->set($this->a['contract']);
});

it('does not find contract B’s invoices, lines, payments or write-offs by id from contract A', function () {
    expect(Invoice::query()->find($this->bInvoice->id))->toBeNull()
        ->and(InvoiceLine::query()->find($this->bLine->id))->toBeNull()
        ->and(InvoicePayment::query()->find($this->bPayment->id))->toBeNull()
        ->and(Invoice::query()->pluck('id')->all())->toBe([$this->aInvoice->id])
        ->and(fn () => Invoice::query()->findOrFail($this->bInvoice->id))->toThrow(ModelNotFoundException::class);

    if ($this->bWriteOff !== null) {
        expect(InvoiceWriteOff::query()->find($this->bWriteOff->id))->toBeNull();
    }
});

it('refuses to update or delete contract B’s records loaded from another place', function () {
    $invoice = Invoice::query()->withoutGlobalScopes()->findOrFail($this->bInvoice->id);
    $line = InvoiceLine::query()->withoutGlobalScopes()->findOrFail($this->bLine->id);
    $payment = InvoicePayment::query()->withoutGlobalScopes()->findOrFail($this->bPayment->id);

    expect(fn () => $invoice->forceFill(['void_reason' => 'x'])->save())->toThrow(ContractMismatch::class)
        ->and(fn () => $line->forceFill(['units' => 3])->save())->toThrow(ContractMismatch::class)
        ->and(fn () => $payment->forceFill(['note' => 'x'])->save())->toThrow(Exception::class)
        ->and(fn () => $invoice->delete())->toThrow(Exception::class)
        ->and(fn () => $line->delete())->toThrow(Exception::class)
        ->and(fn () => $payment->delete())->toThrow(Exception::class);
});

it('refuses to create a record in contract B from contract A', function () {
    foreach ([
        fn () => (new Invoice)->forceFill(['contract_id' => $this->b['contract']->id, 'kind' => 'invoice', 'status' => 'draft', 'billing_day' => '2027-03-20', 'contract_version_id' => $this->aInvoice->contract_version_id, 'buyer_name' => 'x'])->save(),
        fn () => (new InvoiceLine)->forceFill(['contract_id' => $this->b['contract']->id, 'invoice_id' => $this->bInvoice->id, 'order_id' => $this->bLine->order_id, 'order_line_id' => $this->bLine->order_line_id, 'line_type' => 'product', 'description' => 'x', 'units' => 1, 'unit_price_cents' => 1, 'total_cents' => 1, 'gst_cents' => 0])->save(),
        fn () => (new InvoicePayment)->forceFill(['contract_id' => $this->b['contract']->id, 'invoice_id' => $this->bInvoice->id, 'kind' => 'payment', 'amount_cents' => 1, 'paid_on' => '2027-03-20', 'recorded_by_label' => 'x'])->save(),
        fn () => (new InvoiceWriteOff)->forceFill(['contract_id' => $this->b['contract']->id, 'invoice_id' => $this->bInvoice->id, 'order_id' => $this->bLine->order_id, 'order_line_id' => $this->bLine->order_line_id, 'units' => 1, 'cents' => 1, 'reason' => 'x'])->save(),
    ] as $create) {
        expect($create)->toThrow(ContractMismatch::class);
    }
});

it('refuses to attach a record of contract A to contract B’s invoice, order line or payment (same-contract keys)', function () {
    $day = now('Australia/Sydney')->toDateString();
    $bOrderLine = $this->bLine->order_line_id;

    // Created in contract A (so the model accepts it), pointing at B's parents: the database refuses.
    foreach ([
        fn () => (new InvoicePayment)->forceFill(['invoice_id' => $this->bInvoice->id, 'kind' => 'payment', 'amount_cents' => 1, 'paid_on' => $day, 'recorded_by_label' => 'x'])->save(),
        fn () => (new InvoiceWriteOff)->forceFill(['invoice_id' => $this->aInvoice->id, 'order_id' => $this->bLine->order_id, 'order_line_id' => $bOrderLine, 'units' => 1, 'cents' => 1, 'reason' => 'x'])->save(),
        fn () => (new InvoicePayment)->forceFill(['invoice_id' => $this->aInvoice->id, 'kind' => 'reversal', 'amount_cents' => 100, 'reverses_payment_id' => $this->bPayment->id, 'paid_on' => $day, 'recorded_by_label' => 'x'])->save(),
    ] as $attach) {
        expect($attach)->toThrow(QueryException::class);
    }

    // A credit note in A cannot credit B's invoice or B's invoice line.
    $draft = Invoice::query()->where('kind', 'credit_note')->exists();
    expect($draft)->toBeFalse()
        ->and(fn () => (new Invoice)->forceFill([
            'kind' => 'credit_note', 'status' => 'draft', 'credit_reason' => 'void', 'credits_invoice_id' => $this->bInvoice->id, 'billing_day' => $day,
            'contract_version_id' => $this->aInvoice->contract_version_id, 'buyer_name' => 'x',
        ])->save())->toThrow(QueryException::class);
});

it('refuses every record action when no contract is set', function () {
    app(ContractContext::class)->clear();

    expect(fn () => Invoice::query()->get())->toThrow(MissingContractContext::class)
        ->and(fn () => InvoiceLine::query()->get())->toThrow(MissingContractContext::class)
        ->and(fn () => InvoicePayment::query()->get())->toThrow(MissingContractContext::class)
        ->and(fn () => InvoiceWriteOff::query()->get())->toThrow(MissingContractContext::class);
});

it('serves a PDF only from inside its own contract', function () {
    expect(app(InvoicePdf::class)->read(Invoice::query()->findOrFail($this->aInvoice->id)))->toStartWith('%PDF-');

    expect(Invoice::query()->find($this->bInvoice->id))->toBeNull();
    // The path is per contract: the stored file for B sits in B's folder, and A's record never names it.
    expect($this->aInvoice->pdf_path)->toStartWith('invoices/'.$this->a['contract']->id.'/')
        ->and($this->bInvoice->pdf_path)->toStartWith('invoices/'.$this->b['contract']->id.'/');
});
