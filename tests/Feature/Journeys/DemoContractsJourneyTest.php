<?php

use App\Allowances\Allowances;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Invoicing\InvoiceGenerator;
use App\Models\Invoice;
use App\Models\OrderApproval;
use App\Models\RefundRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Task B4b: one whole journey for each of the three demo contracts, on real paths only (see
 * demoWorld() in tests/Helpers/Journeys.php): contract publisher, cart, Checkout::place, the Stripe
 * webhook, ShipStation's shipments, the delivered sweep, the invoice run and sender, and returns.
 * Prices: a Polo is $11.00 and a Cap $5.50 (GST included); the allowance covers the first 2 Polos.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    Notification::fake();
    config(['emails.alert_to' => 'ops@example.test']);
    usePanel('portal');
    $this->billAt = fn (string $sydney): array => inContract($this->w['contract'], fn (): array => app(InvoiceGenerator::class)->run(CarbonImmutable::parse($sydney, 'Australia/Sydney')));
    $this->allowance = fn (): array => figures($this->w['eastUser'], $this->w['group']);
});

describe('employer pays, a client admin approves, invoiced every 14 days', function () {
    it('runs from order to approval, shipment, delivery, invoice and a return, to the cent', function () {
        $this->w = $w = demoWorld('employer');
        $order = demoCheckout($w, 3, 1); // 3 Polos ($33.00) and a Cap ($5.50), GST $3.50

        expect([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([3850, 0, 350])
            ->and($order->payment_intent_id)->toBeNull()
            ->and(stateOf($order->order_id))->toBe('awaiting_approval');
        $steps = OrderApproval::query()->where('order_id', $order->order_id)->get();
        expect($steps->map(fn ($s): string => "{$s->kind}:{$s->decision}")->all())->toBe(['client_admin:pending']);

        // The branch admin approves from the approvals page.
        actAs($w['eastAdmin']);
        Livewire::test(OrderApprovalsInbox::class)->callTableAction('approve', orderOf($order->order_id), data: ['note' => 'Approved for the new starters'])->assertNotified('Order approved');
        expect(stateOf($order->order_id))->toBe('approved')
            ->and(OrderApproval::query()->where('order_id', $order->order_id)->sole()->decided_by_membership_id)->toBe($w['eastAdmin']->id);

        demoShipAndDeliver($w, $this->fake, $order->order_id);
        [$funded, $extraPolo, $cap] = array_keys(demoLines($order->order_id));
        expect(($this->allowance)())->toBe([0, 0, 2]); // two Polos used

        // Delivered 11 March: billable 14 days later, so not on 24 March, and the whole order on 25 March.
        expect(($this->billAt)('2027-03-24 04:30:00')['billed_units'])->toBe(0);
        $this->travelTo(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
        expect(($this->billAt)('2027-03-25 04:30:00')['billed_units'])->toBe(4);

        $draft = inContract($w['contract'], fn () => invoicesNow()->sole()->load('lines'));
        expect($draft->status)->toBe('draft')->and([$draft->total_cents, $draft->gst_cents])->toBe([3850, 350])
            ->and($draft->lines->pluck('units', 'order_line_id')->all())->toBe([$funded => 2, $extraPolo => 1, $cap => 1]);

        $sent = inContract($w['contract'], fn () => asStaffSend($draft));
        expect($sent->number)->toBe('INV-000001')->and($sent->status)->toBe('sent');

        // The company returns an extra Polo and one allowance Polo: no card, so no refund. The allowance gets one unit back.
        $return = finishReturn($w['eastUser'], $order->order_id, [$extraPolo => 1, $funded => 1]);
        expect($return->status)->toBe('completed')
            ->and(refundCauses($order->order_id))->toBe([])
            ->and(($this->allowance)())->toBe([1, 0, 1]);

        // The next run credits both units on an adjustment note citing the invoice: $22.00, GST $2.00.
        $run = ($this->billAt)('2027-03-26 04:30:00');
        $note = inContract($w['contract'], fn () => Invoice::query()->findOrFail($run['credit_note_ids'][0]));
        expect($run['credited_units'])->toBe(2)->and($run['billed_units'])->toBe(0)
            ->and([$note->kind, $note->number, $note->credits_invoice_id, $note->total_cents, $note->gst_cents])->toBe(['credit_note', 'ADJ-000001', $sent->id, 2200, 200])
            ->and($sent->total_cents - $note->total_cents)->toBe(1650)
            ->and($sent->gst_cents - $note->gst_cents)->toBe(150);
    });
});

describe('allowance with card extras, invoiced every 30 days', function () {
    it('splits an order part allowance, part card, and a return of both parts refunds the card and restores the allowance, to the cent', function () {
        $this->w = $w = demoWorld('allowance');
        $order = demoCheckout($w, 3, 1); // 2 Polos from the allowance; the third Polo ($11.00) and the Cap ($5.50) by card

        expect([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([2200, 1650, 350])
            ->and(stateOf($order->order_id))->toBe('awaiting_payment');
        [$funded, $cardPolo, $cap] = array_keys(demoLines($order->order_id));
        expect(DB::table('lunar_order_lines')->whereIn('id', [$funded, $cardPolo, $cap])->orderBy('id')->pluck('payer')->all())->toBe(['employer', 'employee', 'employee']);

        demoCardPaid($order);
        expect(stateOf($order->order_id))->toBe('approved'); // no approval on this contract

        demoShipAndDeliver($w, $this->fake, $order->order_id);
        expect(($this->allowance)())->toBe([0, 0, 2]);

        // Delivered 11 March: billable 30 days later (10 April). Only the allowance Polos are the employer's.
        expect(($this->billAt)('2027-04-09 04:30:00')['billed_units'])->toBe(0);
        $this->travelTo(CarbonImmutable::parse('2027-04-10 04:30:00', 'Australia/Sydney'));
        expect(($this->billAt)('2027-04-10 04:30:00')['billed_units'])->toBe(2);
        $draft = inContract($w['contract'], fn () => invoicesNow()->sole()->load('lines'));
        expect([$draft->total_cents, $draft->gst_cents])->toBe([2200, 200])
            ->and($draft->lines->pluck('units', 'order_line_id')->all())->toBe([$funded => 2]); // the card lines are not on the employer's invoice
        $sent = inContract($w['contract'], fn () => asStaffSend($draft));

        // One Polo from each part comes back, and the card Polo and the Cap.
        $return = finishReturn($w['eastUser'], $order->order_id, [$funded => 1, $cardPolo => 1, $cap => 1]);
        $refunds = RefundRequest::query()->where('order_id', $order->order_id)->get();

        expect($return->status)->toBe('completed')
            ->and(refundCauses($order->order_id))->toBe(["return:{$return->rma}:{$cardPolo}" => 1100, "return:{$return->rma}:{$cap}" => 550])
            ->and($refunds->sum('amount_cents'))->toBe(1650) // the card gets back what it paid; the allowance Polo moves no money
            ->and(($this->allowance)())->toBe([1, 0, 1]);

        // The invoice is credited for the allowance Polo only: $11.00, GST $1.00.
        $run = ($this->billAt)('2027-04-11 04:30:00');
        $note = inContract($w['contract'], fn () => Invoice::query()->findOrFail($run['credit_note_ids'][0]));
        expect([$run['credited_units'], $note->total_cents, $note->gst_cents, $note->credits_invoice_id])->toBe([1, 1100, 100, $sent->id])
            ->and($sent->total_cents - $note->total_cents)->toBe(1100);
    });

    it('returns a card Polo the allowance covered later: the allowance gets the unit back and the card is not refunded twice', function () {
        $this->w = $w = demoWorld('allowance');
        $order = demoCheckout($w, 3); // the third Polo is paid by card
        demoCardPaid($order);
        demoShipAndDeliver($w, $this->fake, $order->order_id);
        [$funded, $cardPolo] = array_keys(demoLines($order->order_id));

        // Client HR agrees to cover it: the card gets $11.00 back and the allowance pays for the unit.
        $staff = signedIn(staffWith(['Adjust:Allowance']));
        app(Allowances::class)->adjust($w['eastUser'], $w['group']->id, 1, 'Extra top approved', 'Client HR', null, $staff);
        app(Allowances::class)->cover($cardPolo, 1, 'Approved by client HR by phone', $staff);
        expect(refundCauses($order->order_id))->toHaveCount(1)->and(RefundRequest::query()->where('order_id', $order->order_id)->sole()->amount_cents)->toBe(1100)
            ->and(($this->allowance)())->toBe([0, 0, 3]);

        $this->travelTo(CarbonImmutable::parse('2027-04-10 04:30:00', 'Australia/Sydney'));
        expect(($this->billAt)('2027-04-10 04:30:00')['billed_units'])->toBe(3); // the covered unit is the employer's now
        $draft = inContract($w['contract'], fn () => invoicesNow()->sole());
        expect([$draft->total_cents, $draft->gst_cents])->toBe([3300, 300]);
        $sent = inContract($w['contract'], fn () => asStaffSend($draft));

        // The covered Polo and one allowance Polo come back: no card refund (it was refunded at the cover), two units back to the allowance.
        $return = finishReturn($w['eastUser'], $order->order_id, [$cardPolo => 1, $funded => 1]);
        expect(refundCauses($order->order_id))->toHaveCount(1) // still only the cover's refund
            ->and((int) DB::table('refund_requests')->where('order_id', $order->order_id)->sum('amount_cents'))->toBe(1100)
            ->and(($this->allowance)())->toBe([2, 0, 1]);

        $run = ($this->billAt)('2027-04-11 04:30:00');
        $note = inContract($w['contract'], fn () => Invoice::query()->findOrFail($run['credit_note_ids'][0]));
        expect([$run['credited_units'], $note->total_cents, $note->gst_cents])->toBe([2, 2200, 200])
            ->and($sent->total_cents - $note->total_cents)->toBe(1100);
    });
});

describe('the person pays everything by card, so there is never an employer invoice', function () {
    it('runs from order to payment, shipment, delivery and a return, with no allowance used and nothing invoiced', function () {
        $this->w = $w = demoWorld('employee');
        $order = demoCheckout($w, 3, 1); // 3 Polos and a Cap, all by card

        expect([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([0, 3850, 350])
            ->and(stateOf($order->order_id))->toBe('awaiting_payment')
            ->and(DB::table('lunar_order_lines')->where('order_id', $order->order_id)->where('line_type', 'product')->pluck('payer')->unique()->all())->toBe(['employee']);

        demoCardPaid($order);
        expect(stateOf($order->order_id))->toBe('approved');

        demoShipAndDeliver($w, $this->fake, $order->order_id);
        [$polos, $cap] = array_keys(demoLines($order->order_id));
        expect(($this->allowance)())->toBe([2, 0, 0]); // untouched

        // Nothing is ever billed to the employer, however long we wait.
        foreach (['2027-04-10 04:30:00', '2027-06-01 04:30:00'] as $day) {
            $this->travelTo(CarbonImmutable::parse($day, 'Australia/Sydney'));
            expect(($this->billAt)($day))->toBe(['billed_units' => 0, 'credited_units' => 0, 'invoice_id' => null, 'credit_note_ids' => []]);
        }
        expect(inContract($w['contract'], fn () => invoicesNow()))->toHaveCount(0);

        // Two Polos and the Cap come back inside the 30 day window: the card gets $22.00 + $5.50 back, the allowance is untouched.
        $this->travelTo(CarbonImmutable::parse('2027-04-10 12:00:00', 'Australia/Sydney'));
        $return = finishReturn($w['eastUser'], $order->order_id, [$polos => 2, $cap => 1]);

        expect($return->status)->toBe('completed')
            ->and(refundCauses($order->order_id))->toBe(["return:{$return->rma}:{$polos}" => 2200, "return:{$return->rma}:{$cap}" => 550])
            ->and(($this->allowance)())->toBe([2, 0, 0])
            ->and(($this->billAt)('2027-04-11 04:30:00')['credit_note_ids'])->toBe([])
            ->and(inContract($w['contract'], fn () => invoicesNow()))->toHaveCount(0);
    });
});
