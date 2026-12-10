<?php

namespace App\Shipping;

use App\Models\ShipStationSyncState;
use App\Shipping\Data\ShipmentPage;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\Ports\ShipStationApi;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads ShipStation's shipments for our store. Polling is the source of truth (the webhook only
 * asks for a poll sooner). Every 5 minutes it reads from the saved bookmark minus a day of overlap
 * (ShipStation times are Pacific and the call has no "modified since" filter), page by page. Every
 * shipment is idempotent, so the overlap and a repeated run change nothing.
 *
 * - One poll at a time (a cache lock, with the schedule's own no-overlap).
 * - A 429 stops the run early; the bookmark stays, so the next run resumes.
 * - One bad shipment (reported, never thrown) cannot block the bookmark.
 * - A shipment for an order that is not ours (no dispatch with that key, ShipStation order id and
 *   store) is ignored; the contract is found by ShipStationOrderLookup and nowhere else.
 */
final class ShipmentSync
{
    public const OVERLAP_DAYS = 1;

    public const FIRST_LOOKBACK_DAYS = 7;

    public const MAX_PAGES = 10;

    public const RAN = 'ran';

    public const NOT_SET_UP = 'not_set_up';

    public const BUSY = 'busy';

    public const SLOWED = 'slowed';

    public const FAILED = 'failed';

    public function __construct(
        private readonly ShipStationApi $api,
        private readonly ShipStationSettings $settings,
        private readonly ShipStationOrderLookup $lookup,
        private readonly ShipmentRecorder $recorder,
    ) {}

    /** @return self::* */
    public function run(): string
    {
        $lock = Cache::lock('shipstation:shipment-sync', 240);

        if (! $lock->get()) {
            return self::BUSY;
        }

        try {
            return $this->poll();
        } finally {
            $lock->release();
        }
    }

    /** @return self::* */
    private function poll(): string
    {
        $state = ShipStationSyncState::shipments();
        $started = CarbonImmutable::now();
        $state->forceFill(['last_run_at' => $started])->save();
        $storeId = $this->settings->storeId();

        if ($storeId === null || ! $this->settings->isReady()) {
            $state->forceFill(['last_error' => 'ShipStation is not set up yet.'])->save();

            return self::NOT_SET_UP;
        }

        $since = ($state->cursor_at ?? $started->subDays(self::FIRST_LOOKBACK_DAYS))->subDays(self::OVERLAP_DAYS);

        try {
            $this->eachPage(fn (int $page): ShipmentPage => $this->api->createdShipments($storeId, $since, $page), fn (ShipStationShipment $s) => $this->apply($s, $storeId));
            $this->eachPage(fn (int $page): ShipmentPage => $this->api->voidedShipments($storeId, $since, $page), fn (ShipStationShipment $s) => $this->apply($s, $storeId));
        } catch (ShipStationRateLimited $limited) {
            $state->forceFill(['last_error' => "ShipStation asked us to slow down ({$limited->retryAfterSeconds} seconds). The next run goes on."])->save();

            return self::SLOWED;
        } catch (ShipStationFailed $failed) {
            $state->forceFill(['last_error' => mb_substr($failed->getMessage(), 0, 300)])->save();

            return self::FAILED;
        }

        $state->forceFill(['cursor_at' => $started, 'last_success_at' => CarbonImmutable::now(), 'last_error' => null])->save();

        return self::RAN;
    }

    /**
     * @param  Closure(int): ShipmentPage  $fetch
     * @param  Closure(ShipStationShipment): void  $each
     */
    private function eachPage(Closure $fetch, Closure $each): void
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $result = $fetch($page);

            foreach ($result->shipments as $shipment) {
                $each($shipment);
            }

            if ($page >= $result->pages) {
                return;
            }
        }
    }

    private function apply(ShipStationShipment $shipment, string $storeId): void
    {
        try {
            $this->lookup->within($shipment->orderKey, $shipment->orderId, $storeId, fn ($dispatch): string => $shipment->voided
                ? $this->recorder->voided($shipment, $dispatch)
                : $this->recorder->record($shipment, $dispatch));
        } catch (Throwable $failed) {
            // One bad shipment must not stop the others or the bookmark; it is tried again on the next poll.
            Log::error('A ShipStation shipment could not be applied.', ['shipment' => $shipment->shipmentId, 'exception' => $failed::class]);
            report($failed);
        }
    }
}
