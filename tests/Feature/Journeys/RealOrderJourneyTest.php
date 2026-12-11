<?php

use App\Allowances\Allowances;
use App\Invoicing\InvoiceGenerator;
use App\Models\AllowanceEntry;
use App\Models\RefundRequest;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Shipping\DeliveredSweep;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lunar\Base\Casts\TaxBreakdown as LunarTaxBreakdown;
use Lunar\Models\OrderLine as LunarOrderLine;

/*
 * Task B1: an order placed through checkout must survive every later step. The orders in earlier
 * tests were written by helpers, which hid a crash in OrderWriter's tax breakdown.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    Notification::fake();
    config(['emails.alert_to' => 'ops@example.test']);
    $this->approveAndSend = function (int $id) {
        $approver = staffWith(['Approve:Order']);
        asStaff($approver, fn () => app(OrderApprovals::class)->approve($id, $approver));

        return sendToShipStation($this->fake, $id);
    };
    $this->lineIds = fn (int $id): array => DB::table('lunar_order_lines')->where('order_id', $id)->where('line_type', 'product')->orderBy('id')->pluck('id')->map(fn ($v): int => (int) $v)->all();
});

it('takes a real order from checkout to a correct invoice', function () {
    [$w, $id] = realOrder();
    [$funded, $card] = ($this->lineIds)($id);
    $ssId = ($this->approveAndSend)($id);

    expect(stateOf($id))->toBe('sent_to_shipstation');

    $this->fake->shipments = [shipStationShipment("SU-{$id}-1", $ssId, [$funded => 2, $card => 1], 5001, shipDate: '2027-03-01')];
    app(ShipmentSync::class)->run();
    expect(stateOf($id))->toBe('shipped');

    $this->travelTo(CarbonImmutable::parse('2027-03-11 04:30:00', 'Australia/Sydney'));
    app(ContractContext::class)->clear();
    expect(app(DeliveredSweep::class)->run())->toBe(1)->and(stateOf($id))->toBe('delivered');

    // Delivered 11 March: billable 14 days later.
    $this->travelTo(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
    app(ContractContext::class)->clear();
    $result = app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
    expect($result['billed_units'])->toBe(2);

    $invoice = inContract($w['contract'], fn () => invoicesNow()->sole());

    // The employer paid for the 2 allowance polos ($11.00 each, $1.00 GST each); the card paid for the cap.
    expect($invoice->total_cents)->toBe(2200)->and($invoice->gst_cents)->toBe(200)
        ->and($invoice->lines)->toHaveCount(1)->and($invoice->lines->first()->order_id)->toBe($id);
});

it('cancels the rest of a part-shipped real order and refunds the card for it', function () {
    [$w, $id] = realOrder(2, 3);
    [$funded, $card] = ($this->lineIds)($id);
    $ssId = ($this->approveAndSend)($id);

    $this->fake->shipments = [shipStationShipment("SU-{$id}-1", $ssId, [$funded => 1, $card => 1], 5001)];
    app(ShipmentSync::class)->run();
    expect(stateOf($id))->toBe('partially_shipped');

    $staff = signedIn(staffWith(['Cancel:Order']));

    expect(app(OrderExits::class)->cancelRest($id, $staff, 'Client does not want the rest'))->toBeTrue()
        ->and(stateOf($id))->toBe('shipped')
        // 3 caps at $5.50, 1 shipped: $11.00 back to the card.
        ->and(RefundRequest::query()->sole()->only(['cause', 'amount_cents']))->toBe(['cause' => 'cancel_rest', 'amount_cents' => 1100])
        ->and(DB::table('lunar_order_lines')->where('id', $card)->value('cancelled'))->toBe(2);
});

it('covers a card-paid unit of a real order with allowance and writes the refund request', function () {
    // 3 polos: the allowance of 2 funds two lines' worth, the third is paid by card.
    [$w, $id] = realOrder(3, 0);
    $lines = DB::table('lunar_order_lines')->where('order_id', $id)->where('line_type', 'product')->orderBy('id')->get();
    $cardLine = (int) $lines->firstWhere('payer', 'employee')->id;
    $staff = signedIn(staffWith(['Adjust:Allowance']));
    $allowances = app(Allowances::class);

    $allowances->adjust($w['eastUser'], $w['group']->id, 1, 'Extra top approved', 'Client HR', null, $staff);
    $covered = $allowances->cover($cardLine, 1, 'Approved by client HR by phone', $staff);

    expect($covered)->toHaveCount(1)
        ->and(AllowanceEntry::query()->where('type', 'cover')->count())->toBe(1)
        ->and(DB::table('lunar_order_lines')->where('id', $cardLine)->value('employer_units'))->toBe(1)
        ->and(RefundRequest::query()->sole()->amount_cents)->toBe(1100);
});

it('reads a real order line’s tax breakdown through Lunar as an AUD price', function () {
    [, $id] = realOrder();
    // Lunar's own cast, as its activity-log hook applies it on every update of a line.
    $raw = DB::table('lunar_order_lines')->where('order_id', $id)->orderBy('id')->value('tax_breakdown');
    $amount = (new LunarTaxBreakdown)->get(new LunarOrderLine, 'tax_breakdown', $raw, [])->amounts->first();

    expect($amount->price->value)->toBe(200)
        ->and($amount->price->currency->code)->toBe('AUD')
        ->and($amount->identifier)->toBe('gst')
        ->and($amount->percentage)->toEqual(10);
});
