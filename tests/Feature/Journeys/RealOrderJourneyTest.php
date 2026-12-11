<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\Allowances;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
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
use Lunar\Models\Order as LunarOrder;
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
    $result = inContract($w['contract'], fn (): array => app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney')));
    expect($result['billed_units'])->toBe(2);

    $invoice = inContract($w['contract'], fn () => invoicesNow()->sole()->load('lines'));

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

it('returns units of a delivered real order: the card is refunded to the cent and the allowance gets its unit back', function () {
    [$w, $id] = realOrder();
    [$funded, $card] = ($this->lineIds)($id);
    $ssId = ($this->approveAndSend)($id);
    $this->fake->shipments = [shipStationShipment("SU-{$id}-1", $ssId, [$funded => 2, $card => 1], 5001, shipDate: '2027-03-01')];
    app(ShipmentSync::class)->run();
    $this->travelTo(CarbonImmutable::parse('2027-03-11 04:30:00', 'Australia/Sydney'));
    app(ContractContext::class)->clear();
    expect(app(DeliveredSweep::class)->run())->toBe(1);
    app(ContractContext::class)->set($w['contract']);
    $before = figures($w['eastUser'], $w['group'])[0];

    $return = finishReturn($w['eastUser'], $id, [$funded => 1, $card => 1]);

    // The cap cost $5.50 on the card; the polo was funded, so only the allowance moves.
    expect($return->status)->toBe('completed')
        ->and(refundCauses($id))->toBe(["return:{$return->rma}:{$card}" => 550])
        ->and(lineCounts($card)['returned'])->toBe(1)->and(lineCounts($funded)['returned'])->toBe(1)
        ->and(figures($w['eastUser'], $w['group'])[0])->toBe($before + 1);
});

describe('allowance cover on a delivered real order', function () {
    beforeEach(function () {
        // 3 polos: the allowance funds 2, the third is paid by card. Shipped 1 March, delivered 11 March (Sydney).
        [$this->w, $this->id] = realOrder(3, 0);
        [$funded, $this->card] = ($this->lineIds)($this->id);
        $ssId = ($this->approveAndSend)($this->id);
        $this->fake->shipments = [shipStationShipment("SU-{$this->id}-1", $ssId, [$funded => 2, $this->card => 1], 5001, shipDate: '2027-03-01')];
        app(ShipmentSync::class)->run();
        $this->travelTo(CarbonImmutable::parse('2027-03-11 04:30:00', 'Australia/Sydney'));
        app(ContractContext::class)->clear();
        expect(app(DeliveredSweep::class)->run())->toBe(1);
        app(ContractContext::class)->set($this->w['contract']);
        $this->staff = signedIn(staffWith(['Adjust:Allowance']));
        app(Allowances::class)->adjust($this->w['eastUser'], $this->w['group']->id, 1, 'Extra top approved', 'Client HR', null, $this->staff);
    });

    it('writes the Sydney delivery date on every line when the order is delivered', function () {
        expect(DB::table('lunar_order_lines')->where('order_id', $this->id)->pluck('delivered_on')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->all())->toBe(['2027-03-11']);
    });

    it('covers a card-paid unit inside the window and writes the refund request', function () {
        $covered = app(Allowances::class)->cover($this->card, 1, 'Approved by client HR by phone', $this->staff);

        expect($covered)->toHaveCount(1)
            ->and(AllowanceEntry::query()->where('type', 'cover')->count())->toBe(1)
            ->and(DB::table('lunar_order_lines')->where('id', $this->card)->value('employer_units'))->toBe(1)
            ->and(RefundRequest::query()->sole()->amount_cents)->toBe(1100);
    });

    it('closes the cover window the set number of days after delivery', function () {
        $days = TimeWindows::of(app(ContractVersions::class)->live())->all()['cover_days'];

        $this->travelTo(CarbonImmutable::parse('2027-03-11 12:00:00', 'Australia/Sydney')->addDays($days));
        expect(app(Allowances::class)->cover($this->card, 1, 'Approved by client HR by phone', $this->staff))->toHaveCount(1);

        $this->travelTo(CarbonImmutable::parse('2027-03-11 12:00:00', 'Australia/Sydney')->addDays($days + 1));
        app(Allowances::class)->adjust($this->w['eastUser'], $this->w['group']->id, 1, 'Another top approved', 'Client HR', null, $this->staff);

        expect(fn () => app(Allowances::class)->cover($this->card, 1, 'Approved by client HR by phone', $this->staff))->toThrow(AllowanceRefused::class);
    });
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

it('reads the order header’s tax breakdown through Lunar as an AUD price', function () {
    [, $id] = realOrder();
    $raw = DB::table('lunar_orders')->where('id', $id)->value('tax_breakdown');
    $amount = (new LunarTaxBreakdown)->get(new LunarOrder, 'tax_breakdown', $raw, [])->amounts->first();

    // 2 polos ($2.00 GST) and a cap ($0.50 GST), all at 10 percent.
    expect($amount->price->value)->toBe(250)
        ->and($amount->price->currency->code)->toBe('AUD')
        ->and($amount->percentage)->toEqual(10);
});
