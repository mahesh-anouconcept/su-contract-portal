<?php

use App\Settings\Integrations;
use App\Shipping\HttpShipStationApi;
use App\Shipping\Ports\ShipStationApi;
use App\Shipping\ShipStationFailed;
use App\Shipping\ShipStationRateLimited;
use App\Shipping\TrackingLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Task 16A: the real HTTP client, tested against Http::fake only (every other URL is refused).
 * Checked against ShipStation's API V1 documentation: Basic authentication, POST /orders/createorder,
 * GET /shipments with createDateStart / voidDateStart / storeId / includeShipmentItems, 429 with
 * X-Rate-Limit-Reset, and about 40 calls a minute.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    configureShipStation();
    $this->api = fn (): HttpShipStationApi => app(HttpShipStationApi::class);
});

it('creates an order with Basic authentication and returns ShipStation’s order id', function () {
    Http::fake(['ssapi.shipstation.com/orders/createorder' => Http::response(['orderId' => 123456, 'orderKey' => 'SU-1-1'], 200)]);

    expect(($this->api)()->saveOrder(['orderKey' => 'SU-1-1', 'orderNumber' => '1']))->toBe(123456);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ssapi.shipstation.com/orders/createorder'
        && $request->method() === 'POST'
        && $request->header('Authorization')[0] === 'Basic '.base64_encode('test-key-1234:test-secret-1234')
        && $request['orderKey'] === 'SU-1-1');
});

it('lists a store’s created shipments with their items, and reads each shipment safely', function () {
    Http::fake(['ssapi.shipstation.com/shipments*' => Http::response([
        'shipments' => [
            ['shipmentId' => 11, 'orderId' => 22, 'orderKey' => 'SU-5-1', 'trackingNumber' => '1ZABC123456', 'carrierCode' => 'australia_post', 'shipDate' => '2027-01-05', 'voided' => false,
                'shipmentItems' => [['lineItemKey' => '77', 'quantity' => 2], ['lineItemKey' => null, 'quantity' => 1]]],
            ['shipmentId' => 'bad'], 'not an array',
        ],
        'total' => 1, 'page' => 1, 'pages' => 3,
    ], 200)]);

    $page = ($this->api)()->createdShipments('4242', CarbonImmutable::parse('2027-01-05 12:00:00', 'UTC'), 2);

    expect($page->pages)->toBe(3)->and($page->shipments)->toHaveCount(1)
        ->and($page->shipments[0]->orderKey)->toBe('SU-5-1')->and($page->shipments[0]->items)->toBe([['key' => '77', 'quantity' => 2], ['key' => null, 'quantity' => 1]]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request['storeId'] === '4242' && $request['includeShipmentItems'] === 'true' && $request['page'] === 2 && $request['pageSize'] === 500
        && $request['createDateStart'] === '2027-01-05 04:00:00' // Pacific time, as ShipStation reads it
        && ! isset($request['voidDateStart']));
});

it('asks for voided shipments with voidDateStart', function () {
    Http::fake(['ssapi.shipstation.com/shipments*' => Http::response(['shipments' => [], 'pages' => 1], 200)]);

    ($this->api)()->voidedShipments('4242', CarbonImmutable::parse('2027-01-05 12:00:00', 'UTC'), 1);

    Http::assertSent(fn (Request $request): bool => isset($request['voidDateStart']) && ! isset($request['createDateStart']));
});

it('turns a 429 into ShipStationRateLimited with the reset time', function () {
    Http::fake(['*' => Http::response(['message' => 'Too Many Requests'], 429, ['X-Rate-Limit-Reset' => '20'])]);

    try {
        ($this->api)()->createdShipments('4242', CarbonImmutable::now(), 1);
        $this->fail('Expected a rate limit.');
    } catch (ShipStationRateLimited $limited) {
        expect($limited->retryAfterSeconds)->toBe(20);
    }
});

it('turns any other failure into a message that holds only the status, never ShipStation’s reply or our keys', function () {
    Http::fake(['*' => Http::response(['ExceptionMessage' => 'bad key test-key-1234'], 401)]);

    try {
        ($this->api)()->saveOrder(['orderKey' => 'x']);
        $this->fail('Expected a failure.');
    } catch (ShipStationFailed $failed) {
        expect($failed->getMessage())->toBe('ShipStation refused the call (status 401).')->and($failed->getMessage())->not->toContain('test-key');
    }
});

it('refuses an answer that holds no order id', function () {
    Http::fake(['*' => Http::response(['nothing' => true], 200)]);

    expect(fn () => ($this->api)()->saveOrder(['orderKey' => 'x']))->toThrow(ShipStationFailed::class, 'order id');
});

it('refuses to call ShipStation with no keys saved', function () {
    DB::table('integration_settings')->delete();
    app(Integrations::class)->flush();
    Http::fake();

    expect(fn () => ($this->api)()->saveOrder(['orderKey' => 'x']))->toThrow(ShipStationFailed::class, 'not set');
    Http::assertNothingSent();
});

it('builds a tracking link only for a known carrier and a plain tracking number', function () {
    expect(TrackingLink::for('australia_post', '1ZABC123456'))->toBe('https://auspost.com.au/mypost/track/#/details/1ZABC123456')
        ->and(TrackingLink::for('unknown_carrier', '1ZABC123456'))->toBeNull()
        ->and(TrackingLink::for('australia_post', '1ZAB"><script>'))->toBeNull()
        ->and(TrackingLink::for('australia_post', 'short'))->toBeNull()
        ->and(TrackingLink::for(null, null))->toBeNull();
});

it('binds the port to the HTTP client through the shipping manifest', function () {
    expect(app(ShipStationApi::class))->toBeInstanceOf(HttpShipStationApi::class);
});
