<?php

use App\Models\RefundRequest;
use App\Models\ShipStationDispatch;
use App\Orders\OrderExits;
use App\Shipping\Ports\ShipStationApi;
use App\Shipping\ShipmentSync;
use App\Shipping\ShipStationOrders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeSessions;

/*
 * Task 11C with Task 16A: orders the warehouse already has are listed when the wearer leaves, never
 * cancelled. An approved order not yet sent is cancelled like any other, and the ShipStation push
 * and the leaver take the same order lock.
 */

beforeEach(function () {
    Notification::fake();
    FakeSessions::use();
    $this->fake = fakeShipStation();
    configureShipStation();
    [$this->w, $this->id] = shippingOrder();
    $this->person = $this->w['eastUser'];
    $this->leave = fn () => markAsClient($this->w['eastAdmin'], $this->person);
});

it('lists an order sent to ShipStation, and neither cancels it nor tells ShipStation', function () {
    sendToShipStation($this->fake, $this->id);
    expect(stateOf($this->id))->toBe('sent_to_shipstation');
    $saved = $this->fake->saved;

    $outcome = ($this->leave)();

    expect($outcome->warehouseOrders)->toBe([$this->id])->and($outcome->cancelledOrders)->toBe([])
        ->and(stateOf($this->id))->toBe('sent_to_shipstation')
        ->and($this->fake->saved)->toBe($saved)
        ->and(RefundRequest::query()->count())->toBe(0)
        ->and(DB::table('allowance_entries')->where('type', 'release')->count())->toBe(0);
});

it('lists a partly shipped order, and neither cancels it nor tells ShipStation', function () {
    [$funded, $card] = shippingLines($this->id);
    $ssId = sendToShipStation($this->fake, $this->id);
    $this->fake->shipments = [shipStationShipment("SU-{$this->id}-1", $ssId, [$funded => 1, $card => 1], 5001)];
    app(ShipmentSync::class)->run();
    expect(stateOf($this->id))->toBe('partially_shipped');
    $saved = $this->fake->saved;

    $outcome = ($this->leave)();

    expect($outcome->warehouseOrders)->toBe([$this->id])->and($outcome->cancelledOrders)->toBe([])
        ->and(stateOf($this->id))->toBe('partially_shipped')
        ->and($this->fake->saved)->toBe($saved)
        ->and(RefundRequest::query()->count())->toBe(0);

    // Staff can still end the rest themselves afterwards: the leaver did not close the order.
    expect(app(OrderExits::class)->cancelRest($this->id, signedIn(staffWith(['Cancel:Order'])), 'The person left'))->toBeTrue()
        ->and(stateOf($this->id))->toBe('shipped');
});

it('cancels an approved order that was not sent yet, and the push then leaves it alone', function () {
    expect(stateOf($this->id))->toBe('approved');

    $outcome = ($this->leave)();

    expect($outcome->cancelledOrders)->toBe([$this->id])->and(stateOf($this->id))->toBe('cancelled')
        ->and(app(ShipStationOrders::class)->push($this->id))->toBeFalse()
        ->and($this->fake->saved)->toBe([]);
});

it('takes the order row lock the same way as the push, before anything else it locks', function () {
    $capture = function (callable $run): array {
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update/', $query->sql) === 1) {
                preg_match('/from "(\w+)"/', $query->sql, $table);
                $locks[] = ($table[1] ?? '?').(str_contains($query->sql, '"order_id" = ?') ? ':order_id' : '');
            }
        });
        $run();

        return $locks;
    };

    $push = $capture(fn () => app(ShipStationOrders::class)->push($this->id));
    // A second world and order for the leave, so the push above does not change what the leave sees.
    [$w2, $id2] = shippingOrder();
    $leave = $capture(fn () => markAsClient($w2['eastAdmin'], $w2['eastUser']));

    // Both lock the order by its order id, and the push takes the order before its dispatch row.
    expect($push)->toContain('order_details:order_id')->and($leave)->toContain('order_details:order_id')
        ->and(array_search('order_details:order_id', $push, true))->toBeLessThan(array_search('shipstation_dispatches', $push, true))
        ->and(stateOf($id2))->toBe('cancelled');
});

it('cancels the new ShipStation order when the person leaves while the push is in flight', function () {
    $racing = new class($this) extends FakeShipStationApi
    {
        public function __construct(private object $test) {}

        public function saveOrder(array $order): int
        {
            $this->saved[] = $order;

            if ($order['orderStatus'] === 'awaiting_shipment') {
                ($this->test->leave)();
            }

            return 777;
        }
    };
    app()->instance(ShipStationApi::class, $racing);
    app()->forgetInstance(ShipStationOrders::class);

    app(ShipStationOrders::class)->push($this->id);

    expect(array_column($racing->saved, 'orderStatus'))->toBe(['awaiting_shipment', 'cancelled'])
        ->and(stateOf($this->id))->toBe('cancelled')
        ->and(ShipStationDispatch::query()->where('order_id', $this->id)->exists())->toBeTrue();
});
