<?php

use App\Invoicing\InvoiceNumbers;
use App\Invoicing\InvoiceSender;
use App\Models\Invoice;
use App\Models\InvoiceCounter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Task 15: one gap-free series for invoices and one for credit notes. A number is taken only at Send
 * (or when a credit note is issued), under a row lock, in the sender's own transaction.
 */

it('gives gap-free numbers at Send, one series for invoices and another for credit notes', function () {
    $w = invoiceWorld(14);
    $line = lineIdOf($w['orderId']);
    setLine($line, ['quantity' => 3, 'shipped' => 1]);
    runBilling('2027-03-15 04:00:00');
    $one = asStaffSend(invoicesNow()->sole());
    setLine($line, ['shipped' => 2]);
    runBilling('2027-03-16 04:00:00');
    $two = asStaffSend(invoicesNow()->last());
    setLine($line, ['returned' => 1]);
    $note = Invoice::query()->findOrFail(runBilling('2027-03-17 04:00:00')['credit_note_ids'][0]);
    setLine($line, ['shipped' => 3, 'returned' => 0]);
    runBilling('2027-03-18 04:00:00');
    $three = asStaffSend(invoicesNow()->last());

    expect([$one->number, $two->number, $three->number])->toBe(['INV-000001', 'INV-000002', 'INV-000003'])
        ->and($note->number)->toBe('ADJ-000001');
});

it('gives a draft and a discarded draft no number, and a discard uses none', function () {
    $w = invoiceWorld(14);
    $draft = draftFor($w);
    expect($draft->number)->toBeNull();

    $staff = invoiceStaff(['Send:Invoice']);
    asStaff($staff, fn () => app(InvoiceSender::class)->discard($draft->id, $staff));

    expect(Invoice::query()->findOrFail($draft->id)->number)->toBeNull()
        ->and(InvoiceCounter::query()->where('series', 'invoice')->value('last_number'))->toBe(0);

    runBilling('2027-03-15 05:00:00');
    expect(asStaffSend(invoicesNow()->last())->number)->toBe('INV-000001');
});

it('returns the number if the transaction that took it rolls back, so there is no gap', function () {
    try {
        DB::transaction(function () {
            expect(app(InvoiceNumbers::class)->next('invoice'))->toBe('INV-000001');

            throw new RuntimeException('the send failed after taking a number');
        });
    } catch (RuntimeException) {
    }

    expect(DB::transaction(fn () => app(InvoiceNumbers::class)->next('invoice')))->toBe('INV-000001');
});

it('refuses to take a number outside a transaction', function () {
    // The test itself runs in a transaction: step out of it by checking the guard directly.
    $level = DB::transactionLevel();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    try {
        expect(fn () => app(InvoiceNumbers::class)->next('invoice'))->toThrow(LogicException::class);
    } finally {
        while (DB::transactionLevel() < $level) {
            DB::beginTransaction();
        }
    }
});

it('makes a second connection wait while the first holds the invoice counter, so two senders never get the same number', function () {
    config(['database.connections.second' => config('database.connections.'.config('database.default'))]);

    DB::transaction(fn () => app(InvoiceNumbers::class)->next('invoice')); // the first sender holds the counter row until its transaction ends (this test's)
    $second = DB::connection('second');
    $second->statement("set lock_timeout = '300ms'");

    $blocked = false;

    try {
        $second->transaction(fn () => $second->table('invoice_counters')->where('series', 'invoice')->lockForUpdate()->first());
    } catch (QueryException $wait) {
        $blocked = str_contains($wait->getMessage(), 'lock timeout') || str_contains($wait->getMessage(), '55P03');
    } finally {
        DB::purge('second');
    }

    expect($blocked)->toBeTrue();
});

it('lets the other series go on while one is held', function () {
    config(['database.connections.second' => config('database.connections.'.config('database.default'))]);

    DB::transaction(fn () => app(InvoiceNumbers::class)->next('invoice'));
    $second = DB::connection('second');
    $second->statement("set lock_timeout = '300ms'");

    try {
        $row = $second->transaction(fn () => $second->table('invoice_counters')->where('series', 'credit_note')->lockForUpdate()->first());
    } finally {
        DB::purge('second');
    }

    expect($row->series)->toBe('credit_note');
});

it('has only the two series, and the database refuses any other', function () {
    expect(InvoiceCounter::query()->orderBy('series')->pluck('series')->all())->toBe(['credit_note', 'invoice'])
        ->and(dbRefuses(fn () => DB::table('invoice_counters')->insert(['series' => 'other', 'last_number' => 0, 'created_at' => now(), 'updated_at' => now()])))->toBeTrue();
});
