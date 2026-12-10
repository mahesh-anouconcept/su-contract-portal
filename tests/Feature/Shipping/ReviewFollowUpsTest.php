<?php

use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\RefundRequest;
use App\Models\ShipStationSyncState;
use App\Notifications\SystemAlert;
use App\Orders\BillableFrom;
use App\Orders\OrderExits;
use App\Orders\OrdersExport;
use App\Orders\OrderStates;
use App\Orders\PlacedLines;
use App\Orders\RefundRequests;
use App\Orders\StaffOrderReader;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\FakeSessions;

function followUpExportBody(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

/*
 * Task 16A, interim review follow-ups: billing net of cancelled units, safe refunds on cancelRest,
 * freight and decoration, unmatched shipments, the page cap.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
    Notification::fake();
    FakeSessions::use();
    [$this->w, $this->id] = shippingOrder();
    [$this->funded, $this->card] = shippingLines($this->id);
    $this->ssId = sendToShipStation($this->fake, $this->id);
    $this->key = "SU-{$this->id}-1";
    $this->partlyShip = function () {
        $this->fake->shipments = [shipStationShipment($this->key, $this->ssId, [$this->funded => 1, $this->card => 1], 5001)];
        app(ShipmentSync::class)->run();
        expect(stateOf($this->id))->toBe('partially_shipped');
    };
    $this->staff = fn () => signedIn(staffWith(['Cancel:Order']));
    $this->refund = function (int $lineId, int $cents, string $cause) {
        DB::transaction(function () use ($lineId, $cents, $cause): void {
            $locked = app(OrderStates::class)->lock($this->id);
            $line = collect(app(PlacedLines::class)->ofOrder($this->id))->first(fn ($saved) => $saved->id === $lineId);
            app(RefundRequests::class)->request($locked, $line, $cause, $cents);
        });
    };
    $this->extraLine = function (string $type, ?int $productId, int $quantity, int $unit, array $over = []) {
        $row = (array) DB::table('lunar_order_lines')->where('id', $this->card)->first();
        unset($row['id']);
        DB::table('lunar_order_lines')->insert([...$row, 'line_type' => $type, 'product_id' => $productId, 'quantity' => $quantity, 'unit_price' => $unit,
            'sub_total' => $unit * $quantity, 'total' => $unit * $quantity, 'tax_total' => 0, 'shipped' => 0, 'cancelled' => 0, 'returned' => 0, 'employer_units' => 0, ...$over]);

        return (int) DB::table('lunar_order_lines')->max('id');
    };
});

describe('finding 1: billable amount is net of cancelled units', function () {
    it('gives the shipped employer value only, on the desk reader, the export and the report', function () {
        ($this->partlyShip)();
        app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');
        app(ContractContext::class)->clear();

        $reader = staffWith([OrdersDesk::PERMISSION, OrdersExport::PERMISSION]);
        $order = app(StaffOrderReader::class)->orders($reader)->where('order_details.order_id', $this->id)->sole();

        // Two funded tops at $11.00, one shipped, one cancelled.
        expect($order->employer_total_cents)->toBe(2200)
            ->and(BillableFrom::of($order)->employerCents)->toBe(1100);

        $csv = followUpExportBody(app(OrdersExport::class)->download(signedIn($reader), null, null, ''));
        expect($csv)->toContain('"Employer pays"')->and(str_getcsv(explode("\n", trim($csv))[1], ',', '"', '')[4])->toBe('11.00');
    });
});

describe('finding 2: cancelRest refunds never throw or go above what was paid', function () {
    it('refunds only what is left of a line that was part-refunded earlier', function () {
        ($this->partlyShip)();
        // Card line: 3 x $11.00 = $33.00; $22.00 was refunded by the Refund button; 2 units are unshipped ($22.00).
        ($this->refund)($this->card, 2200, 'manual:1');

        expect(app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed'))->toBeTrue()
            ->and((int) RefundRequest::query()->where('order_line_id', $this->card)->sum('amount_cents'))->toBe(3300)
            ->and(RefundRequest::query()->where('cause', 'cancel_rest')->sole()->amount_cents)->toBe(1100);
    });

    it('skips a line that is already refunded in full', function () {
        ($this->partlyShip)();
        ($this->refund)($this->card, 3300, 'manual:1');

        expect(app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed'))->toBeTrue()
            ->and(RefundRequest::query()->where('cause', 'cancel_rest')->count())->toBe(0)
            ->and((int) RefundRequest::query()->sum('amount_cents'))->toBe(3300)
            ->and(stateOf($this->id))->toBe('shipped');
    });

    it('does not throw for a card line of $0', function () {
        $free = ($this->extraLine)('product', (int) DB::table('lunar_order_lines')->where('id', $this->card)->value('product_id'), 2, 0);
        ($this->partlyShip)();

        expect(app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed'))->toBeTrue()
            ->and(RefundRequest::query()->where('order_line_id', $free)->count())->toBe(0)
            ->and(DB::table('lunar_order_lines')->where('id', $free)->value('cancelled'))->toBe(2);
    });
});

describe('finding 3: freight and decoration', function () {
    it('keeps freight earned and unrefunded', function () {
        ($this->extraLine)('freight', null, 1, 1500);
        ($this->partlyShip)();
        app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');

        expect(RefundRequest::query()->count())->toBe(1)->and(RefundRequest::query()->sole()->cause)->toBe('cancel_rest');
        Notification::assertSentOnDemandTimes(SystemAlert::class, 0);
    });

    it('refunds the cancelled units’ share of a linked decoration line, with the same cap', function () {
        $productId = (int) DB::table('lunar_order_lines')->where('id', $this->card)->value('product_id');
        // Decoration for the 3 card units, $3.00 each ($9.00). Two of the three units are cancelled: $6.00 back.
        $decoration = ($this->extraLine)('decoration', $productId, 3, 300);
        ($this->partlyShip)();
        app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');

        expect(RefundRequest::query()->where('order_line_id', $decoration)->sole()->only(['cause', 'amount_cents']))->toBe(['cause' => 'cancel_rest', 'amount_cents' => 600]);
        Notification::assertSentOnDemandTimes(SystemAlert::class, 0);
    });

    it('lists an unlinked card-paid decoration line in an alert instead of refunding it', function () {
        $decoration = ($this->extraLine)('decoration', null, 3, 300);
        ($this->partlyShip)();
        app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');

        expect(RefundRequest::query()->where('order_line_id', $decoration)->count())->toBe(0);
        Notification::assertSentOnDemand(SystemAlert::class, function (SystemAlert $alert) use ($decoration): bool {
            $text = json_encode((fn () => $this->lines)->call($alert));

            return str_contains($text, "#{$this->id}") && str_contains($text, (string) $decoration);
        });
    });
});

describe('finding 4: a shipment that matches no order', function () {
    it('raises one alert per ShipStation order id, not on every poll, and changes no order', function () {
        $this->fake->shipments = [shipStationShipment('SU-9999-1', 424242, [1 => 1], 7001)];
        $before = DB::table('lunar_order_lines')->where('order_id', $this->id)->sum('shipped');

        app(ShipmentSync::class)->run();
        app(ShipmentSync::class)->run();

        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
        expect(stateOf($this->id))->toBe('sent_to_shipstation')
            ->and((int) DB::table('lunar_order_lines')->where('order_id', $this->id)->sum('shipped'))->toBe((int) $before)
            ->and(DB::table('shipments')->count())->toBe(0);
    });

    it('stays quiet for a shipment whose key is not ours', function () {
        $this->fake->shipments = [shipStationShipment('SHOPIFY-1', 424243, [1 => 1], 7002)];
        app(ShipmentSync::class)->run();

        Notification::assertSentOnDemandTimes(SystemAlert::class, 0);
    });
});

describe('finding 5: the page cap', function () {
    it('keeps the bookmark, resumes from the last page read, and alerts staff', function () {
        $state = ShipStationSyncState::shipments();
        $state->forceFill(['cursor_at' => now()->subDay()])->save();
        $cursor = $state->fresh()->cursor_at;

        $this->fake->pagedShipments = ['created' => [1 => [], ShipmentSync::MAX_PAGES + 1 => [shipStationShipment($this->key, $this->ssId, [$this->funded => 1, $this->card => 1], 5001)]], 'voided' => []];

        expect(app(ShipmentSync::class)->run())->toBe('ran');
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
        expect(ShipStationSyncState::shipments()->cursor_at->equalTo($cursor))->toBeTrue()
            ->and(stateOf($this->id))->toBe('sent_to_shipstation');

        $this->fake->listed = [];
        app(ShipmentSync::class)->run();

        // The next run starts at page 11 of the created list, and now the shipment is found.
        expect(collect($this->fake->listed)->where('kind', 'created')->first()['page'])->toBe(ShipmentSync::MAX_PAGES + 1)
            ->and(stateOf($this->id))->toBe('partially_shipped')
            ->and(ShipStationSyncState::shipments()->cursor_at->greaterThan($cursor))->toBeTrue();
    });
});
