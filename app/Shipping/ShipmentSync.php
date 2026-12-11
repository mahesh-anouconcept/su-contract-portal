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
 * - One bad shipment (reported, never thrown) cannot stop the others. Staff are alerted once per
 *   shipment, and the bookmark is held back to that shipment's day, so every run retries it until it
 *   applies. A shipment with no date holds the bookmark where it is.
 * - At most MAX_PAGES pages are read in a run. If a list is longer, the bookmark stays, the page reached is
 *   saved, staff are alerted, and the next run goes on from there (created list, then voided list).
 * - A shipment whose key starts with SU- but matches none of our dispatches raises one alert per ShipStation
 *   order id (remembered for 30 days), so it is never lost silently and never repeated every poll.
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
        private readonly ShippingAlerts $alerts,
    ) {}

    /** The earliest day of a shipment that failed in this run (the bookmark must not pass it). */
    private ?CarbonImmutable $heldBack = null;

    /** Where this run started reading (the fallback hold-back for a shipment with no date). */
    private ?CarbonImmutable $since = null;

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

    private function poll(): string
    {
        $this->heldBack = null;
        $state = ShipStationSyncState::shipments();
        $started = CarbonImmutable::now();
        $state->forceFill(['last_run_at' => $started])->save();
        $storeId = $this->settings->storeId();

        if ($storeId === null || ! $this->settings->isReady()) {
            $state->forceFill(['last_error' => 'ShipStation is not set up yet.'])->save();

            return self::NOT_SET_UP;
        }

        $since = ($state->cursor_at ?? $started->subDays(self::FIRST_LOOKBACK_DAYS))->subDays(self::OVERLAP_DAYS);
        $this->since = $since;
        $resumeList = $state->resume_list ?? 'created';
        $resumePage = $state->resume_page ?? 1;
        $began = $state->resume_started_at ?? $started;

        try {
            if ($resumeList === 'created') {
                $reached = $this->eachPage(fn (int $page): ShipmentPage => $this->api->createdShipments($storeId, $since, $page), fn (ShipStationShipment $s) => $this->apply($s, $storeId), $resumePage);

                if ($reached !== null) {
                    return $this->capped($state, 'created', $reached, $began);
                }

                $resumePage = 1;
            }

            $reached = $this->eachPage(fn (int $page): ShipmentPage => $this->api->voidedShipments($storeId, $since, $page), fn (ShipStationShipment $s) => $this->apply($s, $storeId), $resumePage);

            if ($reached !== null) {
                return $this->capped($state, 'voided', $reached, $began);
            }
        } catch (ShipStationRateLimited $limited) {
            $state->forceFill(['last_error' => "ShipStation asked us to slow down ({$limited->retryAfterSeconds} seconds). The next run goes on."])->save();

            return self::SLOWED;
        } catch (ShipStationFailed $failed) {
            $state->forceFill(['last_error' => mb_substr($failed->getMessage(), 0, 300)])->save();

            return self::FAILED;
        }

        $bookmark = $this->heldBack !== null && $this->heldBack->lt($began) ? $this->heldBack : $began;
        $state->forceFill(['cursor_at' => $bookmark, 'last_success_at' => CarbonImmutable::now(), 'last_error' => $this->heldBack !== null ? 'A shipment could not be applied. Every run tries it again.' : null, 'resume_list' => null, 'resume_page' => null, 'resume_started_at' => null])->save();

        return self::RAN;
    }

    /** The page cap was reached: keep the bookmark, remember where to go on, and tell staff. */
    private function capped(ShipStationSyncState $state, string $list, int $nextPage, CarbonImmutable $began): string
    {
        $state->forceFill(['resume_list' => $list, 'resume_page' => $nextPage, 'resume_started_at' => $began, 'last_error' => 'ShipStation has more shipments than one run reads. The next run goes on.'])->save();
        $this->alerts->raise('ShipStation has more shipments than one poll reads', [
            "The {$list} list stopped at page ".($nextPage - 1).' of the run. The bookmark did not move, and the next run goes on from page '.$nextPage.'.',
            'If this repeats, check ShipStation for a large import of shipments.',
        ]);

        return self::RAN;
    }

    /**
     * @param  Closure(int): ShipmentPage  $fetch
     * @param  Closure(ShipStationShipment): void  $each
     * @return int|null null when the list was read to its end; else the next page to read (the cap was reached)
     */
    private function eachPage(Closure $fetch, Closure $each, int $from = 1): ?int
    {
        for ($page = $from; $page < $from + self::MAX_PAGES; $page++) {
            $result = $fetch($page);

            foreach ($result->shipments as $shipment) {
                $each($shipment);
            }

            if ($page >= $result->pages) {
                return null;
            }
        }

        return $page;
    }

    private function apply(ShipStationShipment $shipment, string $storeId): void
    {
        try {
            $matched = $this->lookup->within($shipment->orderKey, $shipment->orderId, $storeId, fn ($dispatch): string => $shipment->voided
                ? $this->recorder->voided($shipment, $dispatch)
                : $this->recorder->record($shipment, $dispatch));

            if ($matched === null && str_starts_with($shipment->orderKey, 'SU-') && Cache::add("shipstation:unmatched:{$shipment->orderId}", true, now()->addDays(30))) {
                $this->alerts->raise('A ShipStation shipment matches no order', [
                    "ShipStation order id {$shipment->orderId} (shipment {$shipment->shipmentId}) has a Southern Uniforms order key but matches no order sent from this portal. It was ignored.",
                    'Check the order in ShipStation. This alert is not repeated for the same ShipStation order.',
                ]);
            }
        } catch (Throwable $failed) {
            // One bad shipment must not stop the others. Hold the bookmark back so it is tried again.
            $day = $shipment->shipDate !== null ? CarbonImmutable::parse($shipment->shipDate)->startOfDay() : ($this->since ?? CarbonImmutable::now())->addDays(self::OVERLAP_DAYS);
            $this->heldBack = $this->heldBack === null || $day->lt($this->heldBack) ? $day : $this->heldBack;
            Log::error('A ShipStation shipment could not be applied.', ['order_key' => $shipment->orderKey, 'shipstation_order_id' => $shipment->orderId, 'shipment' => $shipment->shipmentId, 'message' => mb_substr($failed->getMessage(), 0, 300)]);

            if (Cache::add("shipstation:apply-failed:{$shipment->shipmentId}", true, now()->addDays(30))) {
                $this->alerts->raise('A ShipStation shipment could not be applied', [
                    "Order {$shipment->orderKey} (ShipStation order id {$shipment->orderId}, shipment {$shipment->shipmentId}) could not be applied. The portal tries again every run.",
                    'Check the logs. This alert is not repeated for the same shipment.',
                ]);
            }

            report($failed);
        }
    }
}
