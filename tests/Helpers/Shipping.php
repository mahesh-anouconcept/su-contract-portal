<?php

use App\Enums\Payer;
use App\Models\IntegrationSetting;
use App\Orders\OrderPayments;
use App\Settings\Integrations;
use App\Shipping\Data\ShipmentPage;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\Ports\ShipStationApi;
use App\Shipping\ShipStationFailed;
use App\Shipping\ShipStationOrders;
use App\Shipping\ShipStationRateLimited;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lunar\Models\Currency;

/**
 * A ShipStation that never touches the network: it records every order saved and every shipment
 * list asked for, and answers with the shipments a test puts in $shipments (and $voided).
 */
class FakeShipStationApi implements ShipStationApi
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];

    /** @var list<ShipStationShipment> */
    public array $shipments = [];

    /** @var list<ShipStationShipment> */
    public array $voided = [];

    /** @var list<array{kind: string, since: string, page: int}> */
    public array $listed = [];

    /** @var array<string, int> orderKey => the ShipStation order id handed out */
    public array $ids = [];

    public int $failSaves = 0;

    public int $rateLimitSaves = 0;

    public bool $rateLimitList = false;

    public bool $failList = false;

    /** @var array<string, array<int, list<ShipStationShipment>>> kind => page => the shipments on that page (when set, the list is paged: it has as many pages as its highest key) */
    public array $pagedShipments = [];

    private int $sequence = 9000;

    public function saveOrder(array $order): int
    {
        if ($this->rateLimitSaves > 0) {
            $this->rateLimitSaves--;

            throw new ShipStationRateLimited(30);
        }

        if ($this->failSaves > 0) {
            $this->failSaves--;

            throw new ShipStationFailed('ShipStation refused the call (status 500).');
        }

        $this->saved[] = $order;

        return $this->ids[$order['orderKey']] ??= ++$this->sequence;
    }

    public function createdShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage
    {
        return $this->list('created', $since, $page, $this->shipments);
    }

    public function voidedShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage
    {
        return $this->list('voided', $since, $page, $this->voided);
    }

    /** @param  list<ShipStationShipment>  $rows */
    private function list(string $kind, CarbonImmutable $since, int $page, array $rows): ShipmentPage
    {
        $this->listed[] = ['kind' => $kind, 'since' => $since->toIso8601String(), 'page' => $page];

        if ($this->rateLimitList) {
            throw new ShipStationRateLimited(30);
        }

        if ($this->failList) {
            throw new ShipStationFailed('ShipStation could not be reached.');
        }

        if (isset($this->pagedShipments[$kind])) {
            return new ShipmentPage($this->pagedShipments[$kind][$page] ?? [], max(array_keys($this->pagedShipments[$kind]) ?: [1]));
        }

        return new ShipmentPage($rows, 1);
    }

    /** The key's ShipStation order id (set once the order was saved). */
    public function idOf(string $orderKey): int
    {
        return $this->ids[$orderKey];
    }
}

/**
 * Puts the fake in place of the real ShipStation and refuses every real HTTP request, so no test
 * can reach ShipStation (live systems are read-only).
 */
function fakeShipStation(): FakeShipStationApi
{
    Http::preventStrayRequests();
    $fake = new FakeShipStationApi;
    app()->instance(ShipStationApi::class, $fake);
    app()->forgetInstance(ShipStationOrders::class);

    return $fake;
}

/** Saves a ShipStation key, secret, store id and webhook token the way the super admin would. Returns the token. */
function configureShipStation(string $storeId = '4242', string $token = 'tokentokentokentokentokentokentokentoken1234'): string
{
    foreach (['shipstation.api_key' => 'test-key-1234', 'shipstation.api_secret' => 'test-secret-1234', 'shipstation.webhook_token' => $token] as $key => $secret) {
        (new IntegrationSetting)->forceFill(['key' => $key, 'secret' => $secret, 'secret_set' => true, 'secret_version' => 1])->save();
    }

    (new IntegrationSetting)->forceFill(['key' => 'shipstation.store_id', 'value' => $storeId])->save();
    app(Integrations::class)->flush();

    return $token;
}

/** A client world (contract set) with an order of 2 funded tops and 3 items paid by card, approved, with a delivery address. */
function shippingOrder(?array $world = null, int $funded = 2, int $card = 3): array
{
    Currency::query()->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]));
    $w = $world ?? orderWorld(approvals: ['mode' => 'none']);
    $id = submitOrder($w['eastUser'], $w['eastUser'], [
        plannedLine($w['product'], $funded, group: $w['tops']->id),
        plannedLine($w['product'], $card, Payer::Employee),
    ]);
    app(OrderPayments::class)->received($id);

    DB::table('lunar_order_addresses')->insert([
        'contract_id' => $w['contract']->id, 'order_id' => $id, 'type' => 'shipping', 'first_name' => 'Sam', 'last_name' => 'Wearer',
        'line_one' => '1 Test Street', 'city' => 'Sydney', 'state' => 'NSW', 'postcode' => '2000', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$w, $id];
}

/** The ids of an order's product lines, funded line first: [fundedLineId, cardLineId]. */
function shippingLines(int $orderId): array
{
    return DB::table('lunar_order_lines')->where('order_id', $orderId)->where('line_type', 'product')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
}

/**
 * A ShipStation shipment of an order.
 *
 * @param  array<int|string, int>  $units  line id (or key text) => units
 */
function shipStationShipment(string $orderKey, int $shipStationOrderId, array $units, int $shipmentId = 5001, bool $voided = false, ?string $shipDate = '2027-01-05'): ShipStationShipment
{
    $items = [];

    foreach ($units as $key => $quantity) {
        $items[] = ['key' => (string) $key, 'quantity' => $quantity];
    }

    return new ShipStationShipment($shipmentId, $shipStationOrderId, $orderKey, '1ZTEST123456', 'australia_post', $shipDate, $voided, $items);
}

/** Sends the current contract's approved orders and returns the fake's order id for the order. */
function sendToShipStation(FakeShipStationApi $fake, int $orderId): int
{
    app(ShipStationOrders::class)->push($orderId);

    return $fake->idOf("SU-{$orderId}-1");
}
