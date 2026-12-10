<?php

namespace App\Shipping;

use App\Shipping\Data\ShipmentPage;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\Ports\ShipStationApi;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * ShipStation API V1 over HTTPS: Basic authentication (key and secret), about 40 calls a minute,
 * unsigned webhooks, and no sandbox (so only a test store may ever be used). Times in ShipStation
 * are Pacific time without a zone, so the polling keeps a day of overlap and every shipment is
 * idempotent. A failure message never holds ShipStation's reply.
 */
final class HttpShipStationApi implements ShipStationApi
{
    public const BASE_URL = 'https://ssapi.shipstation.com';

    private const PAGE_SIZE = 500;

    public function __construct(private readonly ShipStationSettings $settings) {}

    public function saveOrder(array $order): int
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http->post('/orders/createorder', $order));
        $id = $response->json('orderId');

        if (! is_int($id)) {
            throw new ShipStationFailed('ShipStation did not return an order id.');
        }

        return $id;
    }

    public function createdShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage
    {
        return $this->shipments(['createDateStart' => $this->time($since), 'sortBy' => 'CreateDate', 'sortDir' => 'ASC'], $storeId, $page);
    }

    public function voidedShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage
    {
        return $this->shipments(['voidDateStart' => $this->time($since), 'sortBy' => 'CreateDate', 'sortDir' => 'ASC'], $storeId, $page);
    }

    /** @param  array<string, string>  $filters */
    private function shipments(array $filters, string $storeId, int $page): ShipmentPage
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http->get('/shipments', [
            ...$filters, 'storeId' => $storeId, 'includeShipmentItems' => 'true', 'pageSize' => self::PAGE_SIZE, 'page' => $page,
        ]));

        $shipments = [];

        foreach ((array) $response->json('shipments', []) as $row) {
            if (! is_array($row) || ! is_numeric($row['shipmentId'] ?? null) || ! is_numeric($row['orderId'] ?? null) || ! is_string($row['orderKey'] ?? null)) {
                continue;
            }

            $items = [];

            foreach ((array) ($row['shipmentItems'] ?? []) as $item) {
                if (is_array($item) && is_numeric($item['quantity'] ?? null)) {
                    $key = $item['lineItemKey'] ?? null;
                    $items[] = ['key' => is_string($key) || is_int($key) ? (string) $key : null, 'quantity' => (int) $item['quantity']];
                }
            }

            $shipments[] = new ShipStationShipment(
                (int) $row['shipmentId'],
                (int) $row['orderId'],
                $row['orderKey'],
                is_string($row['trackingNumber'] ?? null) ? mb_substr($row['trackingNumber'], 0, 120) : null,
                is_string($row['carrierCode'] ?? null) ? mb_substr($row['carrierCode'], 0, 60) : null,
                is_string($row['shipDate'] ?? null) ? substr($row['shipDate'], 0, 10) : null,
                (bool) ($row['voided'] ?? false),
                $items,
            );
        }

        return new ShipmentPage($shipments, max(1, (int) $response->json('pages', 1)));
    }

    /** ShipStation reads times as Pacific time with no zone. */
    private function time(CarbonImmutable $at): string
    {
        return $at->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s');
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call): Response
    {
        [$key, $secret] = $this->settings->credentials();

        try {
            $response = $call(Http::baseUrl(self::BASE_URL)->withBasicAuth($key, $secret)->acceptJson()->timeout(20));
        } catch (ConnectionException) {
            throw new ShipStationFailed('ShipStation could not be reached.');
        }

        if ($response->status() === 429) {
            $reset = (int) $response->header('X-Rate-Limit-Reset');

            throw new ShipStationRateLimited($reset > 0 ? $reset : 60);
        }

        if (! $response->successful()) {
            throw new ShipStationFailed('ShipStation refused the call (status '.$response->status().').');
        }

        return $response;
    }
}
