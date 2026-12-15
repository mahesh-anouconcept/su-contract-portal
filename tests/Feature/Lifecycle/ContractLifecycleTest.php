<?php

use App\Auth\ClientMembership;
use App\Auth\StepUp;
use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractLifecycle;
use App\Enums\ContractStatus;
use App\Enums\Payer;
use App\Models\AllowanceEntry;
use App\Models\Audit;
use App\Models\Contract;
use App\Orders\OrderingWindow;
use App\Orders\OrderRefused;
use App\Orders\WhoMayOrder;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeSessions;

/*
 * Task G2: the status follows the dates (Sydney), the daily command is safe to repeat, ended contracts
 * cancel what waits for approval or payment, and ordering is refused before the start, when paused and after the end.
 */

function lifecycleClock(string $dateTime): void
{
    test()->travelTo(CarbonImmutable::parse($dateTime, 'Australia/Sydney'));
}

function lifecycleAdvance(): string
{
    Artisan::call('contracts:advance');

    return Artisan::output();
}

/** @return list<string> */
function lifecycleStatusOf(Contract $contract): string
{
    return Contract::query()->findOrFail($contract->id)->status->value;
}

/** Publishes a version of the current contract whose Contract dates block holds these dates, as the builder would. */
function lifecycleSetDates(Contract $contract, ?string $starts, ?string $ends, ?string $on = null): void
{
    inContract($contract, fn () => publishContractVersion([
        ...orderRuleParts(approvals: ['mode' => 'su']),
        'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['starts_on' => $starts, 'ends_on' => $ends]]],
    ], on: $on));
}

beforeEach(function () {
    lifecycleClock('2026-12-10 10:00');
    $this->w = orderWorld(approvals: ['mode' => 'su']);
    $this->c = $this->w['contract'];
    FakeSessions::use();
});

describe('the daily command', function () {
    it('is scheduled at 00:15 Sydney time without overlapping', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'contracts:advance'));

        expect($event->expression)->toBe('15 0 * * *')->and($event->timezone)->toBe('Australia/Sydney')->and($event->withoutOverlapping)->toBeTrue();
    });

    it('leaves a contract with no end date, or an end date far away, Live', function () {
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');

        lifecycleSetDates($this->c, null, '2027-02-01'); // 53 days away
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('moves Live to Ending exactly ENDING_DAYS before the end date', function () {
        $ends = CarbonImmutable::parse('2026-12-10')->addDays(ContractLifecycle::ENDING_DAYS + 1)->toDateString();
        lifecycleSetDates($this->c, null, $ends);
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');

        lifecycleClock('2026-12-11 10:00'); // now exactly 30 days away
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ending');
    });

    it('keeps the end date itself open and ends the contract the Sydney day after', function () {
        lifecycleSetDates($this->c, null, '2026-12-20');
        lifecycleClock('2026-12-20 23:59');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ending');

        lifecycleClock('2026-12-21 00:01');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('reads the date in Sydney, not UTC', function () {
        lifecycleSetDates($this->c, null, '2026-12-20');
        // 2026-12-20 20:00 UTC is 2026-12-21 07:00 in Sydney (daylight saving): already past the end date.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 20:00', 'UTC'));
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('is idempotent and writes one audit entry per status change, through the model', function () {
        lifecycleSetDates($this->c, null, '2027-01-10');
        lifecycleClock('2026-12-11 10:00');
        $before = Audit::query()->count();

        expect(lifecycleAdvance())->toContain('Contracts changed: 1');
        $afterFirst = Audit::query()->count();
        expect(lifecycleAdvance())->toContain('Contracts changed: 0')->and(Audit::query()->count())->toBe($afterFirst)->and($afterFirst)->toBe($before + 1);

        $entry = Audit::query()->where('auditable_type', (new Contract)->getMorphClass())->where('auditable_id', $this->c->id)->latest('id')->first();
        expect($entry->old_values['status'])->toBe('live')->and($entry->new_values['status'])->toBe('ending');
    });

    it('does not touch Draft or Archived contracts, and a Suspended one stays paused until its end date passes', function () {
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);
        $archived = Contract::factory()->archived()->create();
        lifecycleSetDates($this->c, null, '2026-12-20');
        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Suspended])->save();
        lifecycleAdvance();

        expect(lifecycleStatusOf($draft))->toBe('draft')->and(lifecycleStatusOf($archived))->toBe('archived')->and(lifecycleStatusOf($this->c))->toBe('suspended');

        lifecycleClock('2026-12-21 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('refuses sign-in for an Ended contract and keeps it for Ending and Suspended', function () {
        $person = $this->w['eastUser']->user;

        foreach (['ending' => true, 'suspended' => true, 'ended' => false] as $status => $open) {
            Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::from($status)])->save();
            expect(ClientMembership::openContractOf($person) !== null)->toBe($open, $status);
        }
    });
});

describe('dates come from the live version', function () {
    it('ignores a draft: editing Basic info changes nothing until a version is published', function () {
        lifecycleSetDates($this->c, null, '2027-06-30');
        inContract($this->c, fn () => saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['starts_on' => null, 'ends_on' => '2026-12-11']]], builderStaff()));

        lifecycleClock('2026-12-12 10:00');
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('live')->and(ContractDates::of($this->c))->toBe(['starts_on' => null, 'ends_on' => '2027-06-30']);
        app(ContractContext::class)->set($this->c->fresh());
        expect(app(OrderingWindow::class)->closedReason())->toBeNull();
    });

    it('has no dates before the first version, so a Draft contract is untouched', function () {
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);

        expect(ContractDates::of($draft))->toBe(['starts_on' => null, 'ends_on' => null])->and(OrderingWindow::reasonFor($draft))->toBeNull();
    });

    it('lets a version scheduled for later change the dates only on its effective day', function () {
        lifecycleSetDates($this->c, null, null);
        lifecycleSetDates($this->c, null, '2026-12-16', on: '2026-12-15');

        expect(ContractDates::of($this->c)['ends_on'])->toBeNull(); // not started yet
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');

        lifecycleClock('2026-12-15 08:00'); // the new version starts, and the end date is tomorrow
        lifecycleAdvance();
        expect(ContractDates::of($this->c)['ends_on'])->toBe('2026-12-16')->and(lifecycleStatusOf($this->c))->toBe('ending');

        lifecycleClock('2026-12-17 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('lets an Ended contract be edited as a draft and published, and a version with a later end date brings it back', function () {
        lifecycleSetDates($this->c, null, '2026-12-20');
        lifecycleClock('2026-12-21 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        inContract($this->c, fn () => saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['starts_on' => null, 'ends_on' => '2027-06-30']]], builderStaff())); // the draft may be edited
        expect(lifecycleStatusOf($this->c))->toBe('ended'); // and a draft changes nothing

        lifecycleSetDates($this->c, null, '2027-06-30'); // publishing it brings the contract back
        expect(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('does not bring an Ended contract back for a version that clears the end date, or one that predates the ending', function () {
        lifecycleSetDates($this->c, null, '2027-06-30');
        $this->travel(5)->seconds();
        $staff = signedIn(staffWith(['End:Contract']));
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($this->c), totp($staff)))->toBeTrue();
        inContract($this->c, fn () => app(ContractLifecycle::class)->endNow($staff));
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        lifecycleAdvance(); // the live version has a later end date, but it is older than the ending
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        lifecycleSetDates($this->c, null, null); // a new version with no end date is not an extension
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });
});

describe('ordering', function () {
    it('refuses new orders before the start date, still lets people in, and opens on the day', function () {
        lifecycleSetDates($this->c, '2026-12-15', null);
        app(ContractContext::class)->set($this->c->fresh());

        expect(ClientMembership::openContractOf($this->w['eastUser']->user))->not->toBeNull()
            ->and(app(OrderingWindow::class)->closedReason())->toBe('Ordering opens on 15/12/2026')
            ->and(fn () => app(WhoMayOrder::class)->assertMayOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['version']))->toThrow(OrderRefused::class, 'Ordering opens on 15/12/2026')
            ->and(fn () => submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))->toThrow(OrderRefused::class, 'Ordering opens on 15/12/2026');

        lifecycleClock('2026-12-15 00:30');
        expect(app(OrderingWindow::class)->closedReason())->toBeNull();
        expect(submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))->toBeInt();
    });

    it('refuses new orders when Suspended, with the paused message', function () {
        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Suspended])->save();
        app(ContractContext::class)->set($this->c->fresh());

        expect(fn () => submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))
            ->toThrow(OrderRefused::class, 'Ordering is paused for this contract. Contact Southern Uniforms.')
            ->and(app(WhoMayOrder::class)->mayUseCart($this->w['eastUser'], $this->w['version']))->toBeFalse();
    });

    it('refuses new orders after the end date even before the sweep has run, and when Ended', function () {
        lifecycleSetDates($this->c, null, '2026-12-20');
        lifecycleClock('2026-12-21 08:00'); // the command has not run yet: the contract still says Ending
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id));

        expect(fn () => submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))
            ->toThrow(OrderRefused::class, OrderingWindow::ENDED);

        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Ended])->save();
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id));
        expect(app(OrderingWindow::class)->closedReason())->toBe(OrderingWindow::ENDED);
    });

    it('keeps ordering open while Ending, and shows the banner', function () {
        lifecycleSetDates($this->c, null, '2026-12-20');
        lifecycleAdvance();
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id));

        expect(lifecycleStatusOf($this->c))->toBe('ending')
            ->and(app(OrderingWindow::class)->closedReason())->toBeNull()
            ->and(app(OrderingWindow::class)->banner())->toBe(['tone' => 'info', 'text' => 'This contract ends on 20/12/2026'])
            ->and(submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))->toBeInt();

        $html = view('filament.client.contract-banner', app(OrderingWindow::class)->banner())->render();
        expect($html)->toContain('This contract ends on 20/12/2026');
    });
});

describe('open orders at the end', function () {
    it('cancels orders awaiting approval or payment, releases allowances, and lets approved orders carry on', function () {
        $waiting = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        $payment = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        $approved = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        forceState($approved, 'approved');
        expect(figures($this->w['eastUser'], $this->w['tops']))->toBe([0, 2, 0]);

        lifecycleSetDates($this->c, null, '2026-12-11');
        lifecycleClock('2026-12-12 01:00');
        expect(lifecycleAdvance())->toContain('Orders cancelled: 2');

        expect(lifecycleStatusOf($this->c))->toBe('ended')
            ->and(stateOf($waiting))->toBe('cancelled')->and(stateOf($payment))->toBe('cancelled')->and(stateOf($approved))->toBe('approved')
            ->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([1, 1, 0])
            ->and(AllowanceEntry::query()->where('type', 'release')->count())->toBe(1);

        expect(lifecycleAdvance())->toContain('Orders cancelled: 0'); // a repeat changes nothing
    });

    it('catches an order committed at the moment of the status change on the next run', function () {
        lifecycleSetDates($this->c, null, '2026-12-11');
        lifecycleClock('2026-12-12 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        // An order whose request began on the last day and committed just after the flip.
        lifecycleClock('2026-12-11 23:59');
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Live]));
        $late = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        expect(stateOf($late))->toBe('awaiting_approval');

        lifecycleClock('2026-12-12 01:00');
        expect(lifecycleAdvance())->toContain('Orders cancelled: 1')->and(stateOf($late))->toBe('cancelled')->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([2, 0, 0]);
    });

    it('never touches another contract’s orders', function () {
        $other = orderWorld(approvals: ['mode' => 'su']);
        $theirs = submitOrder($other['eastUser'], $other['eastUser'], [plannedLine($other['product'], 1, group: $other['tops']->id)]);
        app(ContractContext::class)->clear();

        lifecycleSetDates($this->c, null, '2026-12-11');
        lifecycleClock('2026-12-12 01:00');
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('ended')->and(lifecycleStatusOf($other['contract']))->toBe('live')->and(stateOf($theirs))->toBe('awaiting_approval');
    });
});
