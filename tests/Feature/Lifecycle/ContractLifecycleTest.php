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
use App\Orders\OrderApprovals;
use App\Orders\OrderingWindow;
use App\Orders\OrderRefused;
use App\Orders\WhoMayOrder;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\FakeSessions;

/*
 * Task G2: the status follows the dates (Sydney), the daily command is safe to repeat, ended contracts
 * cancel what waits for approval or payment, and ordering is refused before the start, when paused and after the end.
 */

beforeEach(function () {
    lifecycleClock('2026-12-10 10:00');
    $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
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

        lifecycleSetDates($this->c, '2027-02-01'); // 53 days away
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('moves Live to Ending exactly ENDING_DAYS before the end date', function () {
        $ends = CarbonImmutable::parse('2026-12-10')->addDays(ContractLifecycle::ENDING_DAYS + 1)->toDateString();
        lifecycleSetDates($this->c, $ends);
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');

        lifecycleClock('2026-12-11 10:00'); // now exactly 30 days away
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ending');
    });

    it('keeps the end date itself open and ends the contract the Sydney day after', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleClock('2026-12-20 23:59');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ending');

        lifecycleClock('2026-12-21 00:01');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('reads the date in Sydney, not UTC', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        // 2026-12-20 20:00 UTC is 2026-12-21 07:00 in Sydney (daylight saving): already past the end date.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 20:00', 'UTC'));
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('is idempotent and writes one audit entry per status change, through the model', function () {
        lifecycleSetDates($this->c, '2027-01-10');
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
        lifecycleSetDates($this->c, '2026-12-20');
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
        lifecycleSetDates($this->c, '2027-06-30');
        inContract($this->c, fn () => saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => '2026-12-11']]], builderStaff()));

        lifecycleClock('2026-12-12 10:00');
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('live')->and(ContractDates::endDateOf($this->c))->toBe('2027-06-30');
        app(ContractContext::class)->set($this->c->fresh());
        expect(app(OrderingWindow::class)->closedReason())->toBeNull();
    });

    it('has no dates before the first version, so a Draft contract is untouched', function () {
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);

        expect(ContractDates::endDateOf($draft))->toBeNull()->and(app(OrderingWindow::class)->reasonFor($draft))->toBeNull();
    });

    it('lets a version scheduled for later change the dates only on its effective day', function () {
        lifecycleSetDates($this->c, null);
        lifecycleSetDates($this->c, '2026-12-16', on: '2026-12-15');

        expect(ContractDates::endDateOf($this->c))->toBeNull(); // not started yet
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('live');

        lifecycleClock('2026-12-15 08:00'); // the new version starts, and the end date is tomorrow
        lifecycleAdvance();
        expect(ContractDates::endDateOf($this->c))->toBe('2026-12-16')->and(lifecycleStatusOf($this->c))->toBe('ending');

        lifecycleClock('2026-12-17 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('lets an Ended contract be edited as a draft and published, and a version with a later end date brings it back', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleClock('2026-12-21 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        inContract($this->c, fn () => saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => '2027-06-30']]], builderStaff())); // the draft may be edited
        expect(lifecycleStatusOf($this->c))->toBe('ended'); // and a draft changes nothing

        lifecycleSetDates($this->c, '2027-06-30'); // publishing it brings the contract back
        expect(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('keeps a contract ended by "End now" ended when a version scheduled before it starts, and records when and why', function () {
        lifecycleSetDates($this->c, '2027-06-30');
        lifecycleSetDates($this->c, '2027-12-31', on: '2026-12-15'); // scheduled before the contract is ended
        $this->travel(5)->seconds();
        $staff = signedIn(staffWith(['End:Contract']));
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($this->c), totp($staff)))->toBeTrue();
        inContract($this->c, fn () => app(ContractLifecycle::class)->endNow($staff));

        $ended = Contract::query()->findOrFail($this->c->id);
        expect($ended->status)->toBe(ContractStatus::Ended)->and($ended->ended_reason)->toBe('staff')->and($ended->ended_at)->not->toBeNull();
        $entry = Audit::query()->where('auditable_type', (new Contract)->getMorphClass())->where('auditable_id', $this->c->id)->latest('id')->first();
        expect($entry->new_values)->toHaveKeys(['status', 'ended_at', 'ended_reason']);

        lifecycleClock('2026-12-15 08:00'); // the scheduled version's day
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');
    });

    it('brings an ended contract back for a version published after "End now" with a later end date, and clears when and why', function () {
        lifecycleSetDates($this->c, '2027-06-30');
        $this->travel(5)->seconds();
        $staff = signedIn(staffWith(['End:Contract']));
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($this->c), totp($staff)))->toBeTrue();
        inContract($this->c, fn () => app(ContractLifecycle::class)->endNow($staff));

        lifecycleAdvance(); // the live version has a later end date, but it is older than the ending
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        lifecycleSetDates($this->c, '2028-06-30');
        $back = Contract::query()->findOrFail($this->c->id);
        expect($back->status)->toBe(ContractStatus::Live)->and($back->ended_at)->toBeNull()->and($back->ended_reason)->toBeNull();
    });

    it('brings it back for a new version that clears the end date', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleClock('2026-12-21 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        lifecycleSetDates($this->c, null, on: '2026-12-21');
        expect(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('lets a version that was scheduled before the date ended the contract bring it back on its day, even after an unrelated save', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleSetDates($this->c, '2027-12-31', on: '2026-12-22'); // already scheduled, with a later end date
        lifecycleClock('2026-12-21 01:00');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ended')->and(Contract::query()->findOrFail($this->c->id)->ended_reason)->toBe('date');

        lifecycleClock('2026-12-22 00:05'); // the version has started; before the daily run, staff save the branding
        Contract::query()->findOrFail($this->c->id)->forceFill(['brand_name' => 'New brand'])->save();
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('live');
    });
});

describe('ordering', function () {
    it('opens on the first version’s day: before it people can sign in but not order', function () {
        $new = Contract::factory()->create(['name' => 'Opens later']);
        inContract($new, fn () => publishContractVersion(on: '2026-12-15'));
        app(ContractContext::class)->set($new->fresh());

        expect(app(OrderingWindow::class)->closedReason())->toBe('Ordering opens on 15/12/2026')
            ->and(app(OrderingWindow::class)->banner())->toBe(['tone' => 'warning', 'text' => 'Ordering opens on 15/12/2026']);

        lifecycleClock('2026-12-15 00:30');
        app(OrderingWindow::class)->forget();
        expect(app(OrderingWindow::class)->closedReason())->toBeNull();
    });

    it('refuses new orders when Suspended, with the paused message', function () {
        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Suspended])->save();
        app(ContractContext::class)->set($this->c->fresh());

        expect(fn () => submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))
            ->toThrow(OrderRefused::class, 'Ordering is paused for this contract. Contact Southern Uniforms.')
            ->and(app(WhoMayOrder::class)->mayUseCart($this->w['eastUser'], $this->w['version']))->toBeFalse();
    });

    it('refuses new orders after the end date even before the sweep has run, and when Ended', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleClock('2026-12-21 08:00'); // the command has not run yet: the contract still says Ending
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id));

        expect(fn () => submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))
            ->toThrow(OrderRefused::class, OrderingWindow::ENDED);

        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Ended])->save();
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id));
        expect(app(OrderingWindow::class)->closedReason())->toBe(OrderingWindow::ENDED);
    });

    it('keeps ordering open while Ending, and shows the banner', function () {
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleAdvance();
        app(ContractContext::class)->set(Contract::query()->findOrFail($this->c->id));

        expect(lifecycleStatusOf($this->c))->toBe('ending')
            ->and(app(OrderingWindow::class)->closedReason())->toBeNull()
            ->and(app(OrderingWindow::class)->banner())->toBe(['tone' => 'info', 'text' => 'This contract ends on 20/12/2026'])
            ->and(submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]))->toBeInt();

        $html = view('filament.client.contract-banner', app(OrderingWindow::class)->banner())->render();
        expect($html)->toContain('This contract ends on 20/12/2026')->toContain('data-tone="info"')->not->toContain('bg-warning-50');
    });
});

describe('approving', function () {
    it('is refused after the end date even before the daily run has moved the status', function () {
        $waiting = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        lifecycleSetDates($this->c, '2026-12-20');
        lifecycleAdvance();
        expect(lifecycleStatusOf($this->c))->toBe('ending');

        lifecycleClock('2026-12-21 08:00'); // yesterday was the last day; the run has not happened yet
        $approver = staffWith(['Approve:Order']);
        $approve = fn () => inContract($this->c, fn () => asStaff($approver, fn () => app(OrderApprovals::class)->approve($waiting, $approver)));

        expect(lifecycleStatusOf($this->c))->toBe('ending')
            ->and($approve)->toThrow(OrderRefused::class, 'isn’t taking orders')
            ->and(stateOf($waiting))->toBe('awaiting_approval');
    });
});

describe('open orders at the end', function () {
    it('cancels orders awaiting approval or payment, releases allowances, and lets approved orders carry on', function () {
        $waiting = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        $payment = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employee)]);
        $approved = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        forceState($approved, 'approved');
        expect(figures($this->w['eastUser'], $this->w['tops']))->toBe([0, 2, 0]);

        lifecycleSetDates($this->c, '2026-12-11');
        lifecycleClock('2026-12-12 01:00');
        expect(lifecycleAdvance())->toContain('Orders cancelled: 2');

        expect(lifecycleStatusOf($this->c))->toBe('ended')
            ->and(stateOf($waiting))->toBe('cancelled')->and(stateOf($payment))->toBe('cancelled')->and(stateOf($approved))->toBe('approved')
            ->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([1, 1, 0])
            ->and(AllowanceEntry::query()->where('type', 'release')->count())->toBe(1);

        expect(lifecycleAdvance())->toContain('Orders cancelled: 0'); // a repeat changes nothing
    });

    it('catches an order that was committed as the status changed on the next run', function () {
        $late = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
        // The status flips to Ended without the sweep having seen the order (a request that committed just before the flip).
        $this->travel(5)->seconds();
        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Ended, 'ended_at' => now(), 'ended_reason' => 'staff'])->save();
        expect(stateOf($late))->toBe('awaiting_approval');

        expect(lifecycleAdvance())->toContain('Orders cancelled: 1')->and(stateOf($late))->toBe('cancelled')->and(figures($this->w['eastUser'], $this->w['tops']))->toBe([2, 0, 0]);
    });

    it('never touches another contract’s orders', function () {
        $other = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        $theirs = submitOrder($other['eastUser'], $other['eastUser'], [plannedLine($other['product'], 1, group: $other['tops']->id)]);
        app(ContractContext::class)->clear();

        lifecycleSetDates($this->c, '2026-12-11');
        lifecycleClock('2026-12-12 01:00');
        lifecycleAdvance();

        expect(lifecycleStatusOf($this->c))->toBe('ended')->and(lifecycleStatusOf($other['contract']))->toBe('live')->and(stateOf($theirs))->toBe('awaiting_approval');
    });
});
