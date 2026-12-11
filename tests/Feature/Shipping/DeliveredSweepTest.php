<?php

use App\Lunar\Models\OrderLine;
use App\Models\Audit;
use App\Models\OrderDetail;
use App\Models\ShipStationSyncState;
use App\Notifications\SystemAlert;
use App\Orders\BillableFrom;
use App\Orders\StaffOrderReader;
use App\Shipping\DeliveredSweep;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/*
 * Task 16A: shipped orders become delivered 10 days after the last shipment (ShipStation V1 gives no
 * delivery status). Dates are Sydney calendar days, also across a daylight-saving change.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    Notification::fake();
    $this->shipOrder = function (string $shipDate, int $shipmentId = 5001) {
        [$w, $id] = shippingOrder();
        [$funded, $card] = shippingLines($id);
        $ssId = sendToShipStation($this->fake, $id);
        $this->fake->shipments = [shipStationShipment("SU-{$id}-1", $ssId, [$funded => 2, $card => 3], $shipmentId, shipDate: $shipDate)];
        app(ShipmentSync::class)->run();
        expect(stateOf($id))->toBe('shipped');

        return [$w, $id];
    };
    $this->sweepAt = function (string $sydneyTime): int {
        $this->travelTo(CarbonImmutable::parse($sydneyTime, 'Australia/Sydney'));
        app(ContractContext::class)->clear();

        return app(DeliveredSweep::class)->run();
    };
});

it('moves a shipped order to delivered once 10 whole days have passed, and not a day sooner', function () {
    [$w, $id] = ($this->shipOrder)('2027-01-05');

    expect(($this->sweepAt)('2027-01-14 23:59:00'))->toBe(0)->and(stateOf($id))->toBe('shipped')
        ->and(($this->sweepAt)('2027-01-15 04:30:00'))->toBe(1)->and(stateOf($id))->toBe('delivered');

    $log = DB::table('order_state_changes')->where('order_id', $id)->where('to_state', 'delivered')->sole();
    expect($log->actor_type)->toBe('system')->and($log->reason)->toContain('10 days');

    // Run again: nothing more to do.
    expect(($this->sweepAt)('2027-01-16 04:30:00'))->toBe(0);
});

it('counts calendar days in Sydney across the daylight-saving change on 4 April 2027', function () {
    [$w, $id] = ($this->shipOrder)('2027-03-28');

    expect(($this->sweepAt)('2027-04-06 23:30:00'))->toBe(0)
        ->and(($this->sweepAt)('2027-04-07 00:10:00'))->toBe(1)
        ->and(stateOf($id))->toBe('delivered');
});

it('counts calendar days in Sydney across the daylight-saving change on 3 October 2027', function () {
    [$w, $id] = ($this->shipOrder)('2027-09-25');

    expect(($this->sweepAt)('2027-10-04 23:30:00'))->toBe(0)
        ->and(($this->sweepAt)('2027-10-05 04:30:00'))->toBe(1);
});

it('waits for the last shipment, and leaves partly shipped orders alone', function () {
    [$w, $id] = shippingOrder();
    [$funded, $card] = shippingLines($id);
    $ssId = sendToShipStation($this->fake, $id);
    $this->fake->shipments = [shipStationShipment("SU-{$id}-1", $ssId, [$funded => 2, $card => 1], 5101, shipDate: '2027-01-01')];
    app(ShipmentSync::class)->run();

    expect(($this->sweepAt)('2027-02-20 04:30:00'))->toBe(0)->and(stateOf($id))->toBe('partially_shipped');

    $this->fake->shipments[] = shipStationShipment("SU-{$id}-1", $ssId, [$card => 2], 5102, shipDate: '2027-02-15');
    app(ShipmentSync::class)->run();

    expect(($this->sweepAt)('2027-02-24 04:30:00'))->toBe(0)->and(($this->sweepAt)('2027-02-25 04:30:00'))->toBe(1);
});

it('moves only the orders that are due, in every contract', function () {
    [$wa, $a] = ($this->shipOrder)('2027-01-05', 5201);
    [$wb, $b] = ($this->shipOrder)('2027-01-10', 5202);

    expect(($this->sweepAt)('2027-01-15 04:30:00'))->toBe(1)
        ->and(stateOf($a))->toBe('delivered')->and(stateOf($b))->toBe('shipped')
        ->and(app(ContractContext::class)->has())->toBeFalse();
});

it('gives the orders desk a delivery date that the billing date counts from', function () {
    [$w, $id] = ($this->shipOrder)('2027-01-05');
    ($this->sweepAt)('2027-01-15 04:30:00');
    app(ContractContext::class)->set($w['contract']);

    $order = app(StaffOrderReader::class)->orders(superAdmin())->where('order_details.order_id', $id)->sole();

    expect(BillableFrom::of($order)->deliveredAt?->format('Y-m-d'))->toBe('2027-01-15');
});

it('is scheduled daily at 04:30 Sydney time', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'orders-mark-delivered');

    expect($event->expression)->toBe('30 4 * * *')->and($event->timezone)->toBe('Australia/Sydney')->and($event->withoutOverlapping)->toBeTrue();
});

it('runs from the command line', function () {
    ($this->shipOrder)('2027-01-05');
    $this->travelTo(CarbonImmutable::parse('2027-01-20 04:30:00', 'Australia/Sydney'));
    app(ContractContext::class)->clear();

    $this->artisan('orders:mark-delivered')->expectsOutputToContain('Marked 1 orders')->assertSuccessful();
});

it('has a sync state row for the last run', function () {
    ($this->shipOrder)('2027-01-05');

    expect(ShipStationSyncState::shipments()->last_success_at)->not->toBeNull();
});

it('alerts for an order that cannot move (once a day), rolls it back whole, and still moves the later orders and contracts', function () {
    config(['emails.alert_to' => 'ops@example.test']);
    [$wa, $a] = ($this->shipOrder)('2027-01-05', 5301);
    [$wb, $b] = ($this->shipOrder)('2027-01-05', 5302);
    $broken = true;
    $lineIds = DB::table('lunar_order_lines')->where('order_id', $a)->pluck('id')->map(fn ($id) => (int) $id)->all();
    $saves = 0;
    // The failure comes on the SECOND line's save, after the state change and the first line were written.
    Event::listen('eloquent.updating: '.OrderLine::class, function (OrderLine $line) use (&$broken, &$saves, $lineIds) {
        if ($broken && in_array((int) $line->id, $lineIds, true) && ++$saves % 2 === 0) {
            throw new RuntimeException('disk full');
        }
    });
    $detailId = DB::table('order_details')->where('order_id', $a)->value('id');
    $touched = fn (): int => DB::table((new Audit)->getTable())->where('event', 'updated')->where(fn ($q) => $q
        ->where(fn ($q) => $q->where('auditable_type', (new OrderLine)->getMorphClass())->whereIn('auditable_id', $lineIds))
        ->orWhere(fn ($q) => $q->where('auditable_type', (new OrderDetail)->getMorphClass())->where('auditable_id', $detailId)))->count();
    $before = $touched();

    expect(($this->sweepAt)('2027-01-15 04:30:00'))->toBe(1)
        ->and($saves)->toBe(2)
        ->and(stateOf($a))->toBe('shipped')->and(stateOf($b))->toBe('delivered')
        ->and(DB::table('lunar_order_lines')->where('order_id', $a)->whereNotNull('delivered_on')->count())->toBe(0)
        ->and(DB::table('order_state_changes')->where('order_id', $a)->where('to_state', 'delivered')->count())->toBe(0)
        ->and($touched())->toBe($before)
        ->and(app(ContractContext::class)->has())->toBeFalse();
    Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

    // A day later it is tried and alerted again, so a stuck order is never left silently.
    expect(($this->sweepAt)('2027-01-16 04:31:00'))->toBe(0);
    Notification::assertSentOnDemandTimes(SystemAlert::class, 2);

    $broken = false;
    expect(($this->sweepAt)('2027-01-17 04:30:00'))->toBe(1)->and(stateOf($a))->toBe('delivered');
});
