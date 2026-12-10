<?php

use App\Models\ShipStationDispatch;
use App\Settings\Integrations;
use App\Shipping\Ports\ShipStationApi;
use App\Shipping\ShipStationOrders;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Http;

/*
 * Task 16A: sending approved orders to ShipStation. Every test uses the fake (no real call).
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
});

it('sends an approved order once with its key, store and one lineItemKey per line, then marks it sent', function () {
    [$w, $id] = shippingOrder();
    expect(stateOf($id))->toBe('approved');

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(1)
        ->and(stateOf($id))->toBe('sent_to_shipstation')
        ->and($this->fake->saved)->toHaveCount(1);

    $sent = $this->fake->saved[0];
    [$funded, $card] = shippingLines($id);

    expect($sent['orderKey'])->toBe("SU-{$id}-1")
        ->and($sent['orderNumber'])->toBe((string) $id)
        ->and($sent['orderStatus'])->toBe('awaiting_shipment')
        ->and($sent['advancedOptions'])->toBe(['storeId' => 4242])
        ->and(array_column($sent['items'], 'lineItemKey'))->toBe([(string) $funded, (string) $card])
        ->and(array_column($sent['items'], 'quantity'))->toBe([2, 3])
        ->and($sent['shipTo']['street1'])->toBe('1 Test Street');

    $dispatch = ShipStationDispatch::query()->sole();
    expect($dispatch->status)->toBe('sent')->and($dispatch->shipstation_order_id)->toBe($this->fake->idOf("SU-{$id}-1"))->and($dispatch->store_id)->toBe('4242');

    // The next run has nothing left to send.
    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0)->and($this->fake->saved)->toHaveCount(1);
    Http::assertNothingSent();
});

it('sends again with the same key to update the same ShipStation order', function () {
    [$w, $id] = shippingOrder();
    app(ShipStationOrders::class)->push($id);
    app(ShipStationOrders::class)->push($id);

    expect($this->fake->saved)->toHaveCount(2)
        ->and(array_unique(array_column($this->fake->saved, 'orderKey')))->toBe(["SU-{$id}-1"])
        ->and(ShipStationDispatch::query()->count())->toBe(1)
        ->and(stateOf($id))->toBe('sent_to_shipstation');
});

it('skips the step with no settings, sends nothing and changes nothing', function () {
    DB::table('integration_settings')->delete();
    app(Integrations::class)->flush();
    [$w, $id] = shippingOrder();

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0)
        ->and($this->fake->saved)->toBe([])
        ->and(stateOf($id))->toBe('approved')
        ->and(ShipStationDispatch::query()->count())->toBe(0);

    $this->artisan('shipstation:push')->expectsOutputToContain('not set up')->assertSuccessful();
});

it('keeps a failure on the dispatch, leaves the order approved and sends it on a later run', function () {
    [$w, $id] = shippingOrder();
    $this->fake->failSaves = 1;

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0)
        ->and(stateOf($id))->toBe('approved');

    $dispatch = ShipStationDispatch::query()->sole();
    expect($dispatch->status)->toBe('failed')->and($dispatch->last_error)->toContain('500')->and($dispatch->attempts)->toBe(1);

    // It waits a minute after one failure.
    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0);
    $this->travel(2)->minutes();
    expect(app(ShipStationOrders::class)->pushApproved())->toBe(1)
        ->and(stateOf($id))->toBe('sent_to_shipstation')
        ->and(ShipStationDispatch::query()->sole()->last_error)->toBeNull();
});

it('stops the run on a 429 and sends the order on the next run', function () {
    [$w, $id] = shippingOrder();
    $this->fake->rateLimitSaves = 1;

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0)
        ->and(stateOf($id))->toBe('approved');

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(1)->and(stateOf($id))->toBe('sent_to_shipstation');
});

it('records an order with no delivery address as a failure staff can read', function () {
    [$w, $id] = shippingOrder();
    DB::table('lunar_order_addresses')->where('order_id', $id)->delete();

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0);
    expect(ShipStationDispatch::query()->sole()->only(['status', 'last_error']))->toBe(['status' => 'failed', 'last_error' => 'The order has no delivery address.']);
});

it('sends orders of two contracts, each inside its own contract', function () {
    [$b, $orderB] = shippingOrder();
    [$a, $orderA] = shippingOrder();
    app(ContractContext::class)->clear();

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(2)
        ->and(stateOf($orderA))->toBe('sent_to_shipstation')->and(stateOf($orderB))->toBe('sent_to_shipstation')
        ->and(DB::table('shipstation_dispatches')->where('order_id', $orderA)->value('contract_id'))->toBe($a['contract']->id)
        ->and(DB::table('shipstation_dispatches')->where('order_id', $orderB)->value('contract_id'))->toBe($b['contract']->id)
        ->and(app(ContractContext::class)->has())->toBeFalse();
});

it('only sends approved orders', function () {
    [$w, $id] = shippingOrder();
    forceState($id, 'awaiting_approval');

    expect(app(ShipStationOrders::class)->pushApproved())->toBe(0)->and($this->fake->saved)->toBe([]);
});

it('cancels the new ShipStation order if the portal order was cancelled while the call was in flight', function () {
    [$w, $id] = shippingOrder();
    $fake = $this->fake;
    // The order is cancelled by someone else between the call and the save: simulate with a fake that cancels as it answers.
    $racing = new class($fake, $id) extends FakeShipStationApi
    {
        public function __construct(private FakeShipStationApi $inner, private int $orderId) {}

        public function saveOrder(array $order): int
        {
            $this->saved[] = $order;

            if ($order['orderStatus'] === 'awaiting_shipment') {
                forceState($this->orderId, 'cancelled');
            }

            return 777;
        }
    };
    app()->instance(ShipStationApi::class, $racing);
    app()->forgetInstance(ShipStationOrders::class);

    app(ShipStationOrders::class)->push($id);

    expect(array_column($racing->saved, 'orderStatus'))->toBe(['awaiting_shipment', 'cancelled'])
        ->and(stateOf($id))->toBe('cancelled');
});
