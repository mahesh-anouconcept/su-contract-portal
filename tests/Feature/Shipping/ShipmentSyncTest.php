<?php

use App\Exceptions\MissingContractContext;
use App\Models\Audit;
use App\Models\Shipment;
use App\Models\ShipmentLine;
use App\Models\ShipStationDispatch;
use App\Models\ShipStationSyncState;
use App\Models\User;
use App\Notifications\OrderShipped;
use App\Notifications\SystemAlert;
use App\Settings\Integrations;
use App\Shipping\ShipmentSync;
use App\Shipping\ShipStationOrderLookup;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/*
 * Task 16A: reading shipments back. Polling is the source of truth; every shipment is idempotent.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
    Notification::fake();
    [$this->w, $this->id] = shippingOrder();
    [$this->funded, $this->card] = shippingLines($this->id);
    $this->ssId = sendToShipStation($this->fake, $this->id);
    $this->key = "SU-{$this->id}-1";
    $this->sync = fn (): string => app(ShipmentSync::class)->run();
    $this->shipped = fn (): array => array_map('intval', [DB::table('lunar_order_lines')->where('id', $this->funded)->value('shipped'), DB::table('lunar_order_lines')->where('id', $this->card)->value('shipped')]);
    $this->ship = fn (array $units, int $shipmentId = 5001, bool $voided = false) => shipStationShipment($this->key, $this->ssId, $units, $shipmentId, $voided);
});

describe('a shipment, then the rest', function () {
    it('moves to partially shipped, then to shipped with one email, and counts each unit once', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 1, $this->card => 1])];

        expect(($this->sync)())->toBe('ran')
            ->and(stateOf($this->id))->toBe('partially_shipped')
            ->and(($this->shipped)())->toBe([1, 1]);
        Notification::assertNotSentTo(User::query()->get(), OrderShipped::class);

        $this->fake->shipments[] = ($this->ship)([$this->funded => 1, $this->card => 2], 5002);
        ($this->sync)();

        expect(stateOf($this->id))->toBe('shipped')
            ->and(($this->shipped)())->toBe([2, 3])
            ->and(Shipment::query()->count())->toBe(2)
            ->and(ShipmentLine::query()->count())->toBe(4)
            ->and(Shipment::query()->where('shipstation_shipment_id', 5002)->sole()->tracking_number)->toBe('1ZTEST123456');
        Notification::assertSentToTimes(User::query()->findOrFail(DB::table('contract_user')->where('id', $this->w['eastUser']->id)->value('user_id')), OrderShipped::class, 1);
    });

    it('is the same shipment seen twice: no second row, no second count, no second email', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 2, $this->card => 3])];
        ($this->sync)();
        ($this->sync)();
        ($this->sync)();

        expect(stateOf($this->id))->toBe('shipped')
            ->and(($this->shipped)())->toBe([2, 3])
            ->and(Shipment::query()->count())->toBe(1)
            ->and(ShipmentLine::query()->count())->toBe(2)
            ->and(DB::table('order_state_changes')->where('order_id', $this->id)->where('to_state', 'shipped')->count())->toBe(1);
        Notification::assertSentToTimes($this->w['eastUserModel'] ?? User::query()->findOrFail(DB::table('contract_user')->where('id', $this->w['eastUser']->id)->value('user_id')), OrderShipped::class, 1);
    });

    it('audits the shipment, its lines and the state move', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 2, $this->card => 3])];
        ($this->sync)();

        expect(Audit::query()->where('auditable_type', Shipment::class)->where('event', 'created')->count())->toBe(1)
            ->and(Audit::query()->where('auditable_type', ShipmentLine::class)->where('event', 'created')->count())->toBe(2)
            ->and(DB::table('order_state_changes')->where('order_id', $this->id)->where('actor_type', 'system')->count())->toBeGreaterThanOrEqual(2);
    });
});

describe('a shipment that cannot be applied', function () {
    it('keeps an unknown line as skipped, alerts once, changes nothing and never blocks the bookmark', function () {
        $this->fake->shipments = [($this->ship)(['not-our-line' => 1], 6001), ($this->ship)([$this->funded => 1], 6002)];

        expect(($this->sync)())->toBe('ran')
            ->and(($this->shipped)())->toBe([1, 0])
            ->and(Shipment::query()->where('shipstation_shipment_id', 6001)->sole()->only(['status']))->toBe(['status' => 'skipped'])
            ->and(ShipStationSyncState::shipments()->cursor_at)->not->toBeNull();

        ($this->sync)();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    });

    it('skips a shipment with more units than were ordered', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 3])];
        ($this->sync)();

        expect(($this->shipped)())->toBe([0, 0])->and(stateOf($this->id))->toBe('sent_to_shipstation')
            ->and(Shipment::query()->sole()->problem)->toContain('more units');
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    });

    it('skips units that were already cancelled, with an alert', function () {
        DB::table('lunar_order_lines')->where('id', $this->card)->update(['cancelled' => 3]);
        $this->fake->shipments = [($this->ship)([$this->card => 1])];
        ($this->sync)();

        expect(($this->shipped)())->toBe([0, 0])->and(Shipment::query()->sole()->problem)->toContain('already cancelled');
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    });

    it('skips a shipment for an order that has ended', function () {
        forceState($this->id, 'cancelled');
        $this->fake->shipments = [($this->ship)([$this->funded => 1])];
        ($this->sync)();

        expect(($this->shipped)())->toBe([0, 0])->and(Shipment::query()->sole()->status)->toBe('skipped');
    });
});

describe('voided shipments', function () {
    it('ignores a shipment voided before it was ever processed', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 1], 7001, voided: true)];
        $this->fake->voided = [($this->ship)([$this->funded => 1], 7001, voided: true)];
        ($this->sync)();

        expect(Shipment::query()->count())->toBe(0)->and(($this->shipped)())->toBe([0, 0]);
        Notification::assertSentOnDemandTimes(SystemAlert::class, 0);
    });

    it('marks one voided after it was processed, alerts staff once, and changes neither the count nor the order', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 1, $this->card => 1], 7002)];
        ($this->sync)();
        expect(stateOf($this->id))->toBe('partially_shipped');

        $this->fake->voided = [($this->ship)([$this->funded => 1, $this->card => 1], 7002, voided: true)];
        ($this->sync)();
        ($this->sync)();

        expect(($this->shipped)())->toBe([1, 1])
            ->and(stateOf($this->id))->toBe('partially_shipped')
            ->and(Shipment::query()->sole()->voided_at)->not->toBeNull();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    });
});

describe('the run', function () {
    it('stops on a 429 without moving the bookmark, then resumes', function () {
        $this->fake->shipments = [($this->ship)([$this->funded => 2, $this->card => 3])];
        $this->fake->rateLimitList = true;

        expect(($this->sync)())->toBe('slowed')
            ->and(ShipStationSyncState::shipments()->cursor_at)->toBeNull()
            ->and(ShipStationSyncState::shipments()->last_error)->toContain('slow down')
            ->and(stateOf($this->id))->toBe('sent_to_shipstation');

        $this->fake->rateLimitList = false;
        expect(($this->sync)())->toBe('ran')->and(stateOf($this->id))->toBe('shipped')->and(ShipStationSyncState::shipments()->last_error)->toBeNull();
    });

    it('keeps the bookmark when ShipStation cannot be reached', function () {
        $this->fake->failList = true;

        expect(($this->sync)())->toBe('failed')->and(ShipStationSyncState::shipments()->cursor_at)->toBeNull();
    });

    it('reads from the bookmark minus a day of overlap, after a first look-back of a week', function () {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', 'UTC'));
        ($this->sync)();
        expect($this->fake->listed[0]['since'])->toBe(CarbonImmutable::parse('2027-01-02 10:00:00', 'UTC')->toIso8601String());

        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:05:00', 'UTC'));
        ($this->sync)();
        expect(end($this->fake->listed)['since'])->toBe(CarbonImmutable::parse('2027-01-09 10:00:00', 'UTC')->toIso8601String());
    });

    it('does nothing while another poll runs', function () {
        $lock = Cache::lock('shipstation:shipment-sync', 60);
        $lock->get();
        $this->fake->shipments = [($this->ship)([$this->funded => 1])];

        expect(($this->sync)())->toBe('busy')->and(Shipment::query()->count())->toBe(0);
        $lock->release();
    });

    it('does nothing and says so when ShipStation is not set up', function () {
        DB::table('integration_settings')->delete();
        app(Integrations::class)->flush();

        expect(($this->sync)())->toBe('not_set_up')->and($this->fake->listed)->toBe([])
            ->and(ShipStationSyncState::shipments()->last_error)->toContain('not set up');
    });

    it('ignores a shipment that is not for one of our orders, and leaves no contract set', function () {
        $this->fake->shipments = [shipStationShipment('SU-999999-1', 123, ['1' => 1], 8001)];
        app(ContractContext::class)->clear();

        expect(($this->sync)())->toBe('ran')->and(DB::table('shipments')->count())->toBe(0)
            ->and(app(ContractContext::class)->has())->toBeFalse();
    });
});

describe('two clients', function () {
    beforeEach(function () {
        // A second contract with its own sent order.
        [$this->w2, $this->id2] = shippingOrder();
        $this->ssId2 = sendToShipStation($this->fake, $this->id2);
        [$this->funded2, $this->card2] = shippingLines($this->id2);
        app(ContractContext::class)->clear();
    });

    it('applies each contract’s shipment to its own order only', function () {
        $this->fake->shipments = [
            shipStationShipment($this->key, $this->ssId, [$this->funded => 1], 9001),
            shipStationShipment("SU-{$this->id2}-1", $this->ssId2, [$this->funded2 => 2, $this->card2 => 3], 9002),
        ];
        ($this->sync)();

        expect(stateOf($this->id))->toBe('partially_shipped')->and(stateOf($this->id2))->toBe('shipped')
            ->and((int) DB::table('lunar_order_lines')->where('id', $this->funded)->value('shipped'))->toBe(1)
            ->and((int) DB::table('lunar_order_lines')->where('id', $this->funded2)->value('shipped'))->toBe(2)
            ->and(DB::table('shipments')->where('order_id', $this->id)->value('contract_id'))->toBe($this->w['contract']->id)
            ->and(DB::table('shipments')->where('order_id', $this->id2)->value('contract_id'))->toBe($this->w2['contract']->id);
    });

    it('never lets a shipment for one contract’s order touch another contract’s lines', function () {
        // Contract 2's real key and ShipStation id, but the line ids of contract 1.
        $this->fake->shipments = [shipStationShipment("SU-{$this->id2}-1", $this->ssId2, [$this->funded => 1, $this->card => 1], 9003)];
        ($this->sync)();

        expect((int) DB::table('lunar_order_lines')->where('id', $this->funded)->value('shipped'))->toBe(0)
            ->and((int) DB::table('lunar_order_lines')->where('id', $this->card)->value('shipped'))->toBe(0)
            ->and(stateOf($this->id))->toBe('sent_to_shipstation')->and(stateOf($this->id2))->toBe('sent_to_shipstation')
            ->and(DB::table('shipments')->where('shipstation_shipment_id', 9003)->value('status'))->toBe('skipped');
    });

    it('finds nothing for a forged key, a wrong ShipStation order id or a wrong store', function () {
        $lookup = app(ShipStationOrderLookup::class);
        $found = fn (string $key, int $ssId, string $store): bool => $lookup->within($key, $ssId, $store, fn () => true) === true;

        expect($found($this->key, $this->ssId, '4242'))->toBeTrue()
            ->and($found($this->key, $this->ssId2, '4242'))->toBeFalse()
            ->and($found($this->key, $this->ssId, '9999'))->toBeFalse()
            ->and($found("SU-{$this->id}-2", $this->ssId, '4242'))->toBeFalse()
            ->and($found('SU-1-1', 1, '4242'))->toBeFalse()
            ->and(app(ContractContext::class)->has())->toBeFalse();
    });

    it('clears the contract context after a lookup, even when the callback throws', function () {
        $lookup = app(ShipStationOrderLookup::class);

        expect(fn () => $lookup->within($this->key, $this->ssId, '4242', fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
            ->and(app(ContractContext::class)->has())->toBeFalse();
    });

    it('refuses every shipping record read with no contract set', function () {
        expect(fn () => Shipment::query()->count())->toThrow(MissingContractContext::class)
            ->and(fn () => ShipStationDispatch::query()->count())->toThrow(MissingContractContext::class);
    });
});

describe('a shipment that cannot be applied', function () {
    beforeEach(function () {
        $this->broken = true;
        Event::listen('eloquent.creating: '.Shipment::class, function (Shipment $shipment) {
            if ($this->broken && $shipment->shipstation_shipment_id === 5001) {
                throw new RuntimeException('disk full');
            }
        });
        $this->day = CarbonImmutable::now()->subDays(2)->startOfDay();
        $this->failing = fn (int $id = 5001) => shipStationShipment($this->key, $this->ssId, [$this->funded => 1], $id, shipDate: $this->day->format('Y-m-d'));
    });

    it('alerts staff once, still applies the others, holds the bookmark and applies it once fixed', function () {
        $this->fake->shipments = [($this->failing)(), shipStationShipment($this->key, $this->ssId, [$this->card => 1], 5002, shipDate: $this->day->format('Y-m-d'))];

        expect(($this->sync)())->toBe('ran')
            ->and(($this->shipped)())->toBe([0, 1])
            ->and(Shipment::query()->where('shipstation_shipment_id', 5001)->exists())->toBeFalse()
            ->and(ShipStationSyncState::shipments()->cursor_at?->toDateString())->toBe(CarbonImmutable::now()->subDays(ShipmentSync::FIRST_LOOKBACK_DAYS - ShipmentSync::OVERLAP_DAYS)->toDateString());
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

        // Still broken: later runs retry, hold the bookmark, and do not alert again.
        ($this->sync)();
        ($this->sync)();
        expect(ShipStationSyncState::shipments()->cursor_at?->toDateString())->toBe(CarbonImmutable::now()->subDays(ShipmentSync::FIRST_LOOKBACK_DAYS - ShipmentSync::OVERLAP_DAYS)->toDateString());
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

        $this->broken = false;
        ($this->sync)();

        expect(($this->shipped)())->toBe([1, 1])
            ->and(Shipment::query()->where('shipstation_shipment_id', 5001)->sole()->status)->toBe(Shipment::APPLIED)
            ->and(ShipStationSyncState::shipments()->last_error)->toBeNull();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

        // Nothing is held now: the bookmark moves on.
        ($this->sync)();
        expect(ShipStationSyncState::shipments()->cursor_at?->isToday())->toBeTrue();
    });
});

describe('the hold-back rule: a failure leaves the bookmark where the run started', function () {
    beforeEach(function () {
        $this->broken = true;
        Event::listen('eloquent.creating: '.Shipment::class, function (Shipment $shipment) {
            if ($this->broken && $shipment->shipstation_shipment_id === 5001) {
                throw new RuntimeException('disk full');
            }
        });
        $this->state = ShipStationSyncState::shipments();
        $this->state->forceFill(['cursor_at' => now()->subDays(2)])->save();
        $this->cursor = $this->state->fresh()->cursor_at;
    });

    it('still retries a failure from an early page of a capped run, once the run is resumed', function () {
        $failing = shipStationShipment($this->key, $this->ssId, [$this->funded => 1], 5001);
        $later = shipStationShipment($this->key, $this->ssId, [$this->card => 1], 5002);
        $this->fake->pagedShipments = ['created' => [1 => [$failing], ShipmentSync::MAX_PAGES + 1 => [$later]], 'voided' => []];

        ($this->sync)();
        ($this->sync)(); // the resumed run reads page 11 only and finishes

        expect(($this->shipped)())->toBe([0, 1])
            ->and(ShipStationSyncState::shipments()->cursor_at->equalTo($this->cursor))->toBeTrue();

        $this->broken = false;
        ($this->sync)();
        ($this->sync)(); // the list is longer than one run again: the second run finishes it

        expect(($this->shipped)())->toBe([1, 1])
            ->and(ShipStationSyncState::shipments()->cursor_at->greaterThan($this->cursor))->toBeTrue();
    });

    it('retries a failed shipment whose ship date is in the future', function () {
        $this->fake->shipments = [shipStationShipment($this->key, $this->ssId, [$this->funded => 1], 5001, shipDate: now()->addDays(5)->format('Y-m-d'))];

        ($this->sync)();
        expect(ShipStationSyncState::shipments()->cursor_at->equalTo($this->cursor))->toBeTrue();

        $this->broken = false;
        ($this->sync)();

        expect(($this->shipped)())->toBe([1, 0]);
    });

    it('releases the bookmark after 7 days and sends one "apply it by hand" alert', function () {
        Log::spy();
        $this->fake->shipments = [shipStationShipment($this->key, $this->ssId, [$this->funded => 1], 5001)];
        ($this->sync)();
        expect(ShipStationSyncState::shipments()->cursor_at->equalTo($this->cursor))->toBeTrue();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

        $this->travelTo(now()->addDays(5)->addHour()); // the bookmark is now more than 7 days old
        ($this->sync)();

        expect(ShipStationSyncState::shipments()->cursor_at->greaterThan($this->cursor))->toBeTrue()
            ->and(ShipStationSyncState::shipments()->cursor_at->diffInDays(now(), true))->toBeLessThan(1);
        // The daily re-alert (1) and the final alert (1).
        Notification::assertSentOnDemandTimes(SystemAlert::class, 3);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'apply it by hand'))->once();

        // The bookmark moved on, so the next reads no longer include the old shipment.
        $this->fake->shipments = [];
        $this->travelTo(now()->addDay());
        ($this->sync)();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 3);
    });

    it('alerts a held shipment at most once a day', function () {
        $this->fake->shipments = [shipStationShipment($this->key, $this->ssId, [$this->funded => 1], 5001)];
        ($this->sync)();
        ($this->sync)();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

        $this->travelTo(now()->addDay()->addMinute());
        ($this->sync)();
        Notification::assertSentOnDemandTimes(SystemAlert::class, 2);
    });

    it('alerts about the page cap at most once a day', function () {
        $this->broken = false;
        $this->fake->pagedShipments = ['created' => [1 => [], (ShipmentSync::MAX_PAGES * 2) + 1 => []], 'voided' => []];

        ($this->sync)();
        ($this->sync)(); // capped again: no second alert
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);

        ($this->sync)(); // reaches the end
        expect(ShipStationSyncState::shipments()->resume_list)->toBeNull();
    });
});
