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
 * - One bad shipment (reported, never thrown) cannot stop the others. On any failure the bookmark stays
 *   exactly where the run started (the fetch filters on creation date, so no shipment date is used), and
 *   that decision is saved in the sync state, so a capped and resumed run keeps it. Every run retries the
 *   shipment. Staff are alerted at most once a day per shipment. If the bookmark would stay more than
 *   FIRST_LOOKBACK_DAYS behind, it is released and staff get one final "apply it by hand" alert.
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

    /** Whether a shipment failed in this poll (saved across a capped run, so the bookmark stays). */
    private bool $held = false;

    /** @var list<ShipStationShipment> the shipments that failed in this run */
    private array $failed = [];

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
        $state = ShipStationSyncState::shipments();
        $this->held = (bool) $state->resume_held;
        $this->failed = [];
        $started = CarbonImmutable::now();
        $state->forceFill(['last_run_at' => $started])->save();
        $storeId = $this->settings->storeId();

        if ($storeId === null || ! $this->settings->isReady()) {
            $state->forceFill(['last_error' => 'ShipStation is not set up yet.'])->save();

            return self::NOT_SET_UP;
        }

        $since = ($state->cursor_at ?? $started->subDays(self::FIRST_LOOKBACK_DAYS))->subDays(self::OVERLAP_DAYS);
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
            $this->keepHold($state);
            $state->forceFill(['last_error' => "ShipStation asked us to slow down ({$limited->retryAfterSeconds} seconds). The next run goes on."])->save();

            return self::SLOWED;
        } catch (ShipStationFailed $failed) {
            $this->keepHold($state);
            $state->forceFill(['last_error' => mb_substr($failed->getMessage(), 0, 300)])->save();

            return self::FAILED;
        }

        $bookmark = $began;
        $error = null;

        if ($this->held) {
            // The bookmark stays where it was. On the very first run there is none: keep the first look-back window.
            $kept = $state->cursor_at ?? $began->subDays(self::FIRST_LOOKBACK_DAYS - self::OVERLAP_DAYS);

            if ($kept->lt(CarbonImmutable::now()->subDays(self::FIRST_LOOKBACK_DAYS))) {
                $this->release();
            } else {
                $bookmark = $kept;
                $error = 'A shipment could not be applied. Every run tries it again.';
            }
        }

        $state->forceFill(['cursor_at' => $bookmark, 'last_success_at' => CarbonImmutable::now(), 'last_error' => $error, 'resume_list' => null, 'resume_page' => null, 'resume_started_at' => null, 'resume_held' => false])->save();

        return self::RAN;
    }

    /** A run that stopped early must not forget a failure that a resumed run will not read again. */
    private function keepHold(ShipStationSyncState $state): void
    {
        if ($state->resume_list !== null && $this->held) {
            $state->forceFill(['resume_held' => true])->save();
        }
    }

    /** The hold reached its limit: the bookmark moves on, and staff must apply the shipment by hand. */
    private function release(): void
    {
        $names = $this->failed === []
            ? ['A shipment that failed earlier in this poll (see the earlier alerts and the log)']
            : array_map(fn (ShipStationShipment $s): string => "{$s->orderKey} (ShipStation order id {$s->orderId}, shipment {$s->shipmentId})", $this->failed);

        foreach ($names as $name) {
            Log::error('A ShipStation shipment could not be applied after 7 days. Apply it by hand.', ['shipment' => $name]);
        }

        $this->alerts->raise('A ShipStation shipment could not be applied after 7 days: apply it by hand', [
            'The portal tried for '.self::FIRST_LOOKBACK_DAYS.' days and now stops. Apply it by hand, then check the order:',
            ...$names,
            'This alert is sent once.',
        ]);
    }

    /** The page cap was reached: keep the bookmark, remember where to go on, and tell staff. */
    private function capped(ShipStationSyncState $state, string $list, int $nextPage, CarbonImmutable $began): string
    {
        $state->forceFill(['resume_list' => $list, 'resume_page' => $nextPage, 'resume_started_at' => $began, 'resume_held' => $this->held, 'last_error' => 'ShipStation has more shipments than one run reads. The next run goes on.'])->save();

        if (Cache::add('shipstation:capped-alert', true, now()->addDay())) {
            $this->alerts->raise('ShipStation has more shipments than one poll reads', [
                "The {$list} list stopped at page ".($nextPage - 1).' of the run. The bookmark did not move, and the next run goes on from page '.$nextPage.'.',
                'If this repeats, check ShipStation for a large import of shipments. This alert is sent at most once a day.',
            ]);
        }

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
            // One bad shipment must not stop the others. Keep the bookmark where it is so it is tried again.
            $this->held = true;
            $this->failed[] = $shipment;
            Log::error('A ShipStation shipment could not be applied.', ['order_key' => $shipment->orderKey, 'shipstation_order_id' => $shipment->orderId, 'shipment' => $shipment->shipmentId, 'message' => mb_substr($failed->getMessage(), 0, 300)]);

            if (Cache::add("shipstation:apply-failed:{$shipment->shipmentId}", true, now()->addDay())) {
                $this->alerts->raise('A ShipStation shipment could not be applied', [
                    "Order {$shipment->orderKey} (ShipStation order id {$shipment->orderId}, shipment {$shipment->shipmentId}) could not be applied. The portal tries again every run.",
                    'Check the logs. This alert is sent at most once a day for the same shipment.',
                ]);
            }

            report($failed);
        }
    }
}
