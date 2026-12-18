<?php

use App\Invoicing\Apportion;
use App\Invoicing\Billables;
use App\Invoicing\InvoiceGenerator;
use App\Jobs\BillContract;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Orders\BillableFrom;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/*
 * Task 15: the daily billing run. Orders are delivered on 1 March 2027 (Sydney) under a 14 day cycle,
 * so they are billable from 15 March. Shipped, returned and covered counts are set with helpers;
 * nothing here depends on Task 16.
 */

describe('when an order is billed', function () {
    it('bills the employer’s shipped units on the first day the cycle allows, and not a day before', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        expect(runBilling('2027-03-14 23:59:00')['billed_units'])->toBe(0)->and(invoicesNow())->toHaveCount(0);

        $result = runBilling('2027-03-15 00:30:00');
        $invoice = invoicesNow()->sole();

        expect($result['billed_units'])->toBe(1)
            ->and($invoice->status)->toBe('draft')->and($invoice->number)->toBeNull()->and($invoice->total_cents)->toBe(1100)->and($invoice->gst_cents)->toBe(100)
            ->and($invoice->recipient_email)->toBe('ap@example.com')->and($invoice->payment_terms_days)->toBe(14)
            ->and($invoice->lines)->toHaveCount(1)->and($invoice->lines->first()->order_id)->toBe($w['orderId']);
    });

    it('uses a 30 day cycle when the contract says so', function () {
        $w = invoiceWorld(30);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        expect(runBilling('2027-03-30 12:00:00')['billed_units'])->toBe(0);
        expect(runBilling('2027-03-31 00:01:00')['billed_units'])->toBe(1);
    });

    it('never bills an order whose contract version sets no cycle, and lists it as having none', function () {
        $w = invoiceWorld(null);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        expect(runBilling('2028-01-01 04:00:00')['billed_units'])->toBe(0)->and(invoicesNow())->toHaveCount(0)
            ->and(app(Billables::class)->withoutCycle()->pluck('order.order_id')->all())->toBe([$w['orderId']]);
    });

    it('does not bill an order that is not delivered', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        forceState($w['orderId'], 'shipped');

        expect(runBilling('2027-06-01 04:00:00')['billed_units'])->toBe(0);
    });

    it('counts the Sydney delivery day, not the UTC day, and follows the daylight-saving change', function () {
        // Delivered 1 Oct 2026 22:00 UTC = 2 Oct, 8am in Sydney (AEST). 30 days later is 1 Nov (AEDT after 4 Oct).
        $w = invoiceWorld(30, deliveredAt: '2026-10-01 22:00:00');
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        expect(runBilling('2026-10-31 23:30:00')['billed_units'])->toBe(0);
        expect(runBilling('2026-11-01 04:00:00')['billed_units'])->toBe(1);
    });

    it('counts the Sydney day when delivery is just after UTC midnight and the clocks go back in April', function () {
        // Delivered 2 Apr 2027 16:00 UTC = 3 Apr 3am AEDT. 14 days later: 17 Apr (AEST after 4 Apr).
        $w = invoiceWorld(14, deliveredAt: '2027-04-02 16:00:00');
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        expect(runBilling('2027-04-16 23:00:00')['billed_units'])->toBe(0);
        expect(runBilling('2027-04-17 00:10:00')['billed_units'])->toBe(1);
    });
});

describe('what is billed', function () {
    it('bills the employer line by shipped minus returned, and the card line by the units the allowance covered', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['quantity' => 5, 'shipped' => 4, 'returned' => 1]);
        setLine(lineIdOf($w['orderId'], 'employee'), ['quantity' => 3, 'shipped' => 3, 'employer_units' => 2]);

        runBilling();
        $lines = invoicesNow()->sole()->lines->keyBy('order_line_id');

        expect($lines[lineIdOf($w['orderId'])]->units)->toBe(3)
            ->and($lines[lineIdOf($w['orderId'], 'employee')]->units)->toBe(2)
            ->and(invoicesNow()->sole()->total_cents)->toBe(5 * 1100);
    });

    it('bills nothing for a card line nobody covered, and still bills a cover recorded after the order was delivered', function () {
        $w = invoiceWorld(14);
        $card = lineIdOf($w['orderId'], 'employee');
        // Nothing for the employer to pay at delivery: BillableFrom::date() is empty, but a later cover must still be billed.
        DB::table('order_details')->where('order_id', $w['orderId'])->update(['employer_total_cents' => 0]);
        expect(BillableFrom::of(orderOf($w['orderId']))->date())->toBeNull();

        expect(runBilling()['billed_units'])->toBe(0)->and(invoicesNow())->toHaveCount(0);

        setLine($card, ['shipped' => 1, 'employer_units' => 1]);
        $result = runBilling('2027-03-20 04:00:00');

        expect($result['billed_units'])->toBe(1)->and(invoicesNow()->sole()->lines->sole()->order_line_id)->toBe($card);
    });

    it('bills employer freight and decoration in full once the order is delivered, and never card-paid ones', function () {
        $w = invoiceWorld(14);
        addChargeLine($w['orderId'], 'freight', 1, 1650, 150);
        addChargeLine($w['orderId'], 'decoration', 3, 550, 150);
        $card = addChargeLine($w['orderId'], 'freight', 1, 900, 82);
        DB::table('lunar_order_lines')->where('id', $card)->update(['payer' => 'employee']);

        runBilling();
        $lines = invoicesNow()->sole()->lines;

        expect($lines->pluck('line_type')->sort()->values()->all())->toBe(['decoration', 'freight'])
            ->and($lines->sum('total_cents'))->toBe(1650 + 1650);
    });

    it('groups one invoice per contract per billing day, with lines grouped by order', function () {
        $w = invoiceWorld(14);
        $second = orderUnderCycle($w['world'], 14);
        deliverOrder($second, $w['contract']);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        setLine(lineIdOf($second), ['shipped' => 1]);

        runBilling();

        expect(invoicesNow())->toHaveCount(1)->and(invoicesNow()->sole()->lines->pluck('order_id')->unique()->sort()->values()->all())->toBe([$w['orderId'], $second]);
    });

    it('takes the recipient and terms from the newest contract version among the invoice’s orders', function () {
        $w = invoiceWorld(14);
        // A second order under a newer version with another recipient and terms.
        $parts = orderRuleParts();
        $parts['invoices'] = [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'New AP', 'recipient_email' => 'new@example.com', 'payment_terms_days' => 30]]];
        $version = publishContractVersion($parts, legacy: true); // the orders under it were placed in a contract where the company pays up to a limit and every order is approved
        $second = submitOrder($w['world']['eastUser'], $w['world']['eastUser'], [plannedLine($w['world']['product'], 1, group: $w['world']['tops']->id)]);
        deliverOrder($second, $w['contract']);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        setLine(lineIdOf($second), ['shipped' => 1]);

        runBilling();
        $invoice = invoicesNow()->sole();

        expect($invoice->recipient_email)->toBe('new@example.com')->and($invoice->payment_terms_days)->toBe(30)->and($invoice->contract_version_id)->toBe($version->id);
    });
});

describe('billing once only', function () {
    it('adds nothing on a re-run, because a draft holds its units', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        runBilling();
        $again = runBilling();

        expect($again['billed_units'])->toBe(0)->and($again['invoice_id'])->toBeNull()
            ->and(invoicesNow())->toHaveCount(1)->and(InvoiceLine::query()->count())->toBe(1);
    });

    it('adds nothing on a later day while the draft is unsent', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

        runBilling('2027-03-15 04:00:00');
        runBilling('2027-03-16 04:00:00');

        expect(invoicesNow())->toHaveCount(1)->and(InvoiceLine::query()->sum('units'))->toBe(1);
    });

    it('bills a cover or extra shipment recorded after invoicing as a new charge, on a new draft the next day', function () {
        $w = invoiceWorld(14);
        $card = lineIdOf($w['orderId'], 'employee');
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        runBilling('2027-03-15 04:00:00');
        asStaffSend(invoicesNow()->sole());

        setLine($card, ['shipped' => 1, 'employer_units' => 1]);
        $result = runBilling('2027-03-16 04:00:00');

        expect($result['billed_units'])->toBe(1)->and(invoicesNow())->toHaveCount(2)
            ->and(invoicesNow()->last()->status)->toBe('draft')->and(invoicesNow()->last()->lines->sole()->order_line_id)->toBe($card);
    });

    it('adds a late cover to the day’s draft when the draft is still open', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        runBilling('2027-03-15 04:00:00');
        setLine(lineIdOf($w['orderId'], 'employee'), ['shipped' => 1, 'employer_units' => 1]);

        runBilling('2027-03-15 16:00:00');

        expect(invoicesNow())->toHaveCount(1)->and(invoicesNow()->sole()->lines)->toHaveCount(2)->and(invoicesNow()->sole()->total_cents)->toBe(2200);
    });

    it('rolls the whole run back if it crashes, so a retry bills everything exactly once', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        setLine(lineIdOf($w['orderId'], 'employee'), ['shipped' => 1, 'employer_units' => 1]);
        runBilling('2027-03-15 04:00:00');
        asStaffSend(invoicesNow()->sole());
        setLine(lineIdOf($w['orderId']), ['returned' => 1]); // needs a credit note, which needs a number

        DB::table('invoice_counters')->where('series', 'credit_note')->delete(); // the credit note's number cannot be taken: the run fails part way
        $before = [Invoice::query()->count(), InvoiceLine::query()->count()];

        expect(fn () => app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-16 04:00:00', 'Australia/Sydney')))->toThrow(ModelNotFoundException::class)
            ->and([Invoice::query()->count(), InvoiceLine::query()->count()])->toBe($before);
    });

    it('runs through the queued job inside the contract and changes nothing for another contract', function () {
        $a = invoiceWorld(14);
        setLine(lineIdOf($a['orderId']), ['shipped' => 1]);
        $b = invoiceWorld(14);
        setLine(lineIdOf($b['orderId']), ['shipped' => 1]);
        $this->travelTo(CarbonImmutable::parse('2027-03-15 04:00:00', 'Australia/Sydney'));

        BillContract::dispatch($a['contract']->id);

        expect(inContract($a['contract'], fn () => Invoice::query()->count()))->toBe(1)
            ->and(inContract($b['contract'], fn () => Invoice::query()->count()))->toBe(0);
    });
});

describe('the GST split', function () {
    it('gives each invoice the difference of the cumulative split, so the pieces add up to the line’s GST', function () {
        // 3 units at $11.00 with $1.00 GST in all: cumulative GST is 33, 67, 100 cents.
        expect(Apportion::gstUpTo(100, 3, 1))->toBe(33)->and(Apportion::gstUpTo(100, 3, 2))->toBe(67)->and(Apportion::gstUpTo(100, 3, 3))->toBe(100)
            ->and(Apportion::gstBetween(100, 3, 1, 2))->toBe(34)->and(Apportion::gstBetween(100, 3, 2, 1))->toBe(-34);

        foreach ([[100, 3], [101, 7], [1, 2], [999, 13], [5, 9]] as [$tax, $quantity]) {
            $sum = 0;
            $before = 0;

            for ($units = 1; $units <= $quantity; $units++) {
                $sum += Apportion::gstBetween($tax, $quantity, $before, $units);
                $before = $units;
            }

            expect($sum)->toBe($tax);
        }
    });

    it('splits a line shipped over two invoices without drifting', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 3, 'tax_total' => 100, 'shipped' => 1]);
        runBilling('2027-03-15 04:00:00');
        $first = asStaffSend(invoicesNow()->sole());

        setLine($line, ['shipped' => 2]);
        runBilling('2027-03-16 04:00:00');
        $second = asStaffSend(invoicesNow()->last());

        setLine($line, ['shipped' => 3]);
        runBilling('2027-03-17 04:00:00');
        $third = asStaffSend(invoicesNow()->last());

        expect([$first->gst_cents, $second->gst_cents, $third->gst_cents])->toBe([33, 34, 33])
            ->and($first->gst_cents + $second->gst_cents + $third->gst_cents)->toBe(100)
            ->and($first->total_cents + $second->total_cents + $third->total_cents)->toBe(3300);
    });

    it('takes GST back by the same cumulative split when units are returned, keeping the net equal to the remaining units', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 3, 'tax_total' => 100, 'shipped' => 3]);
        runBilling('2027-03-15 04:00:00');
        $invoice = asStaffSend(invoicesNow()->sole());

        setLine($line, ['returned' => 1]);
        $result = runBilling('2027-03-16 04:00:00');
        $note = Invoice::query()->findOrFail($result['credit_note_ids'][0]);

        expect($invoice->gst_cents)->toBe(100)->and($note->gst_cents)->toBe(33)->and($note->total_cents)->toBe(1100)
            ->and($invoice->gst_cents - $note->gst_cents)->toBe(Apportion::gstUpTo(100, 3, 2));
    });
});

describe('returns after invoicing', function () {
    it('takes a returned unit off a draft before anything is sent, and discards a draft left empty', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 2, 'shipped' => 2]);
        runBilling('2027-03-15 04:00:00');

        setLine($line, ['returned' => 1]);
        runBilling('2027-03-16 04:00:00');
        $draft = invoicesNow()->sole();

        expect($draft->status)->toBe('draft')->and($draft->lines->sole()->units)->toBe(1)->and($draft->total_cents)->toBe(1100);

        setLine($line, ['returned' => 2]);
        runBilling('2027-03-17 04:00:00');

        expect(invoicesNow()->sole()->status)->toBe('discarded')->and(invoicesNow()->sole()->total_cents)->toBe(0);
    });

    it('issues a numbered credit note, citing the original, when a unit is returned after the invoice was sent', function () {
        $w = invoiceWorld(14);
        $line = lineIdOf($w['orderId']);
        setLine($line, ['quantity' => 2, 'shipped' => 2]);
        runBilling('2027-03-15 04:00:00');
        $invoice = asStaffSend(invoicesNow()->sole());

        setLine($line, ['returned' => 1]);
        $result = runBilling('2027-03-16 04:00:00');
        $note = Invoice::query()->findOrFail($result['credit_note_ids'][0]);

        expect($note->kind)->toBe('credit_note')->and($note->status)->toBe('issued')->and($note->number)->toBe('ADJ-000001')
            ->and($note->credits_invoice_id)->toBe($invoice->id)->and($note->credit_reason)->toBe('return')
            ->and($note->total_cents)->toBe(1100)->and($note->title())->toBe('Adjustment note')
            ->and($note->pdf_path)->not->toBeNull()->and($note->lines->sole()->credits_line_id)->toBe($invoice->lines->sole()->id);

        // Credited once: a re-run does not credit again, and does not rebill.
        $again = runBilling('2027-03-17 04:00:00');
        expect($again['credit_note_ids'])->toBe([])->and(invoicesNow())->toHaveCount(2)->and($again['billed_units'])->toBe(0);
    });
});

it('refuses to import a Sydney day boundary wrongly: the billing day is the Sydney date', function () {
    $w = invoiceWorld(14);
    setLine(lineIdOf($w['orderId']), ['shipped' => 1]);

    runBilling('2027-03-15 04:00:00');

    expect(invoicesNow()->sole()->billing_day->toDateString())->toBe('2027-03-15');
});
