<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\Allowances;
use App\Allowances\Periods;
use App\Auth\ClientAccess;
use App\ContractEngine\Blocks\AllowanceBlock;
use App\Exceptions\MissingContractContext;
use App\Jobs\ResetAllowances;
use App\Models\AllowanceEntry;
use App\Models\AllowanceGroup;
use App\Models\Membership;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StubOrderLines;

/** Travels to a Sydney wall-clock time. */
function sydney(string $time): void
{
    test()->travelTo(CarbonImmutable::parse($time, 'Australia/Sydney'));
}

/** [period_start, period_end] of the person's account. */
function periodOf(Membership $person, AllowanceGroup $group): array
{
    $account = allowanceAccount($person, $group);

    return [$account->period_start->toDateString(), $account->period_end->toDateString()];
}

beforeEach(function () {
    useStubOrderLines();
    sydney('2026-12-10 10:00');
    $this->w = clientWorld();
    $this->product = contractProduct();
    $this->tops = allowanceGroup('Tops', [$this->product], [['kind' => 'replacement', 'quantity' => 3]]);
    $this->person = $this->w['eastUser'];
    $this->person->forceFill(['started_on' => '2026-03-15'])->save();
    $this->allowances = app(Allowances::class);
    $this->allowances->start($this->person);
});

describe('periods', function () {
    it('steps from the anchor by whole months, for every period length', function (int $months, string $date, array $expected) {
        [$start, $end] = Periods::containing(CarbonImmutable::parse('2026-03-01'), $months, CarbonImmutable::parse($date));

        expect([$start->toDateString(), $end->toDateString()])->toBe($expected);
    })->with([
        [6, '2026-12-10', ['2026-09-01', '2027-03-01']],
        [12, '2026-12-10', ['2026-03-01', '2027-03-01']],
        [18, '2027-09-01', ['2027-09-01', '2029-03-01']],
        [24, '2028-02-29', ['2026-03-01', '2028-03-01']],
        [36, '2029-03-01', ['2029-03-01', '2032-03-01']],
        'before the anchor' => [12, '2025-06-30', ['2025-03-01', '2026-03-01']],
    ]);

    it('keeps 29 February and month ends from drifting', function () {
        $starts = collect(range(0, 4))->map(fn (int $year) => Periods::containing(CarbonImmutable::parse('2028-02-29'), 12, CarbonImmutable::parse('2028-03-01')->addYears($year))[0]->toDateString());

        expect($starts->all())->toBe(['2028-02-29', '2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29'])
            ->and(Periods::containing(CarbonImmutable::parse('2027-01-31'), 6, CarbonImmutable::parse('2028-02-15'))[0]->toDateString())->toBe('2028-01-31');
    });

    it('uses the Sydney date, across daylight saving', function () {
        $this->travelTo(CarbonImmutable::parse('2027-02-28 13:30', 'UTC')); // 00:30 on 1 March in Sydney (AEDT)
        expect(Periods::today()->toDateString())->toBe('2027-03-01');

        $this->travelTo(CarbonImmutable::parse('2027-04-03 15:30', 'UTC')); // 02:30 on 4 April, the hour that repeats as AEDT ends
        expect(Periods::today()->toDateString())->toBe('2027-04-04');

        $this->travelTo(CarbonImmutable::parse('2026-10-03 16:30', 'UTC')); // 03:30 on 4 October, after the skipped hour
        expect(Periods::today()->toDateString())->toBe('2026-10-04');
    });

    it('is scheduled daily at 03:30 Sydney time', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'allowances:reset'));

        expect($event->expression)->toBe('30 3 * * *')->and($event->timezone)->toBe('Australia/Sydney');
    });
});

describe('the anniversary reset', function () {
    it('expires what is left, then grants the new period, once', function () {
        $this->allowances->reserve($this->person, $this->tops->id, 1, StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1, ['shipped' => 1]));
        expect(periodOf($this->person, $this->tops))->toBe(['2026-03-15', '2027-03-15']);

        sydney('2027-03-14 23:59');
        expect($this->allowances->runResets())->toBeFalse()->and(figures($this->person, $this->tops))->toBe([2, 0, 1]);

        sydney('2027-03-15 03:30');
        $this->allowances->runResets();
        $this->allowances->runResets();

        expect(periodOf($this->person, $this->tops))->toBe(['2027-03-15', '2028-03-15'])
            ->and(figures($this->person, $this->tops))->toBe([3, 0, 1])
            ->and(AllowanceEntry::query()->where('source', 'reset')->orderBy('id')->get(['type', 'quantity', 'period_start'])->map(fn ($e) => [$e->type, $e->quantity, $e->period_start->toDateString()])->all())
            ->toBe([['expire', -2, '2026-03-15'], ['grant', 3, '2027-03-15']]);
    });

    it('catches up on missed periods one by one', function () {
        allowanceSettings(['period_months' => 6]);
        sydney('2028-01-10 03:30');
        $this->allowances->runResets();

        expect(periodOf($this->person, $this->tops))->toBe(['2027-09-15', '2028-03-15'])
            ->and(AllowanceEntry::query()->where('source', 'reset')->where('type', 'grant')->count())->toBe(2)
            ->and(figures($this->person, $this->tops))->toBe([3, 0, 0]);
    });

    it('is protected against a second grant for one period by the database', function () {
        $account = allowanceAccount($this->person, $this->tops);
        $row = ['contract_id' => $this->w['contract']->id, 'allowance_account_id' => $account->id, 'type' => 'grant', 'quantity' => 3,
            'source' => 'reset', 'period_start' => '2027-03-15', 'effective_on' => '2027-03-15', 'created_at' => now()];
        DB::table('allowance_entries')->insert($row);

        expect(fn () => DB::transaction(fn () => DB::table('allowance_entries')->insert($row)))->toThrow(UniqueConstraintViolationException::class);
    });

    it('never expires a negative balance', function () {
        DB::table('allowance_entries')->insert(['contract_id' => $this->w['contract']->id, 'allowance_account_id' => allowanceAccount($this->person, $this->tops)->id,
            'type' => 'adjust', 'quantity' => -5, 'reason' => 'Overdrawn by a migration', 'requested_by' => 'Test', 'period_start' => '2026-03-15',
            'effective_on' => '2026-12-10', 'created_at' => now()]);
        sydney('2027-03-15 03:30');
        $this->allowances->runResets();

        expect(AllowanceEntry::query()->where('type', 'expire')->count())->toBe(0)->and(figures($this->person, $this->tops))->toBe([1, 0, 0]);
    });

    it('expires but grants nothing to a deactivated person', function () {
        $this->person->forceFill(['deactivated_at' => now()])->save();
        sydney('2027-03-15 03:30');
        $this->allowances->runResets();

        expect(figures($this->person, $this->tops))->toBe([0, 0, 0])->and(periodOf($this->person, $this->tops))->toBe(['2027-03-15', '2028-03-15']);
    });
});

describe('an overdue period before the daily job runs', function () {
    it('rolls the period under the lock, so a reserve at 00:30 cannot spend last period’s units', function () {
        sydney('2027-03-15 00:30');
        $entries = $this->allowances->reserve($this->person, $this->tops->id, 1, StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1));

        expect($entries->sole()->period_start->toDateString())->toBe('2027-03-15')
            ->and(periodOf($this->person, $this->tops))->toBe(['2027-03-15', '2028-03-15'])
            ->and(figures($this->person, $this->tops))->toBe([2, 1, 0])
            ->and(AllowanceEntry::query()->where('type', 'expire')->where('source', 'reset')->sum('quantity'))->toBe(-3);
    });

    it('keeps a staff adjustment made before the late reset runs', function () {
        sydney('2027-03-15 00:30');
        $staff = signedIn(staffWith(['Adjust:Allowance']));
        $this->allowances->adjust($this->person, $this->tops->id, 2, 'Extra shifts', 'Site manager', null, $staff);
        $this->allowances->runResets();

        expect(figures($this->person, $this->tops))->toBe([5, 0, 0]);
    });
});

describe('the fixed-date reset', function () {
    it('resets everyone on the contract’s date', function () {
        allowanceSettings(['reset_basis' => 'fixed_date', 'anchor_date' => '2026-07-01', 'period_months' => 12]);
        $this->allowances->start($newcomer = $this->w['westUser']);

        expect(periodOf($newcomer, $this->tops))->toBe(['2026-07-01', '2027-07-01']);

        sydney('2027-07-01 03:30');
        $this->allowances->runResets();
        expect(periodOf($newcomer, $this->tops))->toBe(['2027-07-01', '2028-07-01']);
    });
});

describe('across a reset', function () {
    it('posts an expiry with a release after the reset, so the new period gains nothing (revision 1)', function () {
        allowanceSettings(['reset_basis' => 'fixed_date', 'anchor_date' => '2026-03-01']);
        $this->allowances->start($person = $this->w['westUser']);
        sydney('2027-02-28 12:00');
        $line = StubOrderLines::line($this->w['contract']->id, $person->id, $this->product, 2);
        $this->allowances->reserve($person, $this->tops->id, 2, $line);

        sydney('2027-03-01 03:30');
        $this->allowances->runResets();
        expect(figures($person, $this->tops))->toBe([3, 2, 0]); // 1 unused expired, 3 granted, 2 still reserved

        sydney('2027-03-03 09:00');
        $this->allowances->release($line, 'Rejected by the approver');

        expect(figures($person, $this->tops))->toBe([3, 0, 0])
            ->and(AllowanceEntry::query()->where('source', 'release_after_reset')->count())->toBe(2)
            ->and(AllowanceEntry::query()->where('source', 'release_after_reset')->get()->every(fn ($expire) => AllowanceEntry::find($expire->reverses_entry_id)->type === 'release'))->toBeTrue();
    });

    it('expires the unused part of an ended adjustment, once (revision 2)', function () {
        $adjuster = signedIn(staffWith(['Adjust:Allowance']));
        $this->allowances->adjust($this->person, $this->tops->id, 2, 'Extra for winter', 'Site manager', CarbonImmutable::parse('2027-01-31'), $adjuster);
        $this->allowances->reserve($this->person, $this->tops->id, 4, StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 4));

        sydney('2027-01-31 12:00');
        $this->allowances->runResets();
        expect(figures($this->person, $this->tops))->toBe([1, 4, 0]);

        sydney('2027-02-01 03:30');
        $this->allowances->runResets();
        $this->allowances->runResets();

        expect(figures($this->person, $this->tops))->toBe([0, 4, 0])
            ->and(AllowanceEntry::query()->where('source', 'adjust_end')->sole()->quantity)->toBe(-1);
    });

    it('expires nothing when an adjustment ends after a reset already expired it (revision 2)', function () {
        $adjuster = signedIn(staffWith(['Adjust:Allowance']));
        sydney('2027-02-20 10:00');
        $this->allowances->adjust($this->person, $this->tops->id, 2, 'Extra for autumn', 'Site manager', CarbonImmutable::parse('2027-04-30'), $adjuster);

        sydney('2027-03-15 03:30');
        $this->allowances->runResets();
        sydney('2027-05-01 03:30');
        $this->allowances->runResets();

        expect(AllowanceEntry::query()->where('source', 'adjust_end')->count())->toBe(0)->and(figures($this->person, $this->tops))->toBe([3, 0, 0]);
    });
});

describe('moving branch', function () {
    it('keeps the allowance with the person, and the next reset uses their new site’s rule', function () {
        allowanceGroup('Hats', [], [['kind' => 'replacement', 'quantity' => 1], ['kind' => 'replacement', 'quantity' => 4, 'account_id' => $this->w['west']->id]]);
        $this->allowances->start($this->person);
        $hats = AllowanceGroup::query()->where('name', 'Hats')->sole();
        $this->allowances->reserve($this->person, $this->tops->id, 1, StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1));

        actAs($this->w['owner']);
        app(ClientAccess::class)->moveAccount($this->person, $this->w['west']->id, $this->w['owner']);

        expect(figures($this->person, $this->tops))->toBe([2, 1, 0])->and(figures($this->person, $hats))->toBe([1, 0, 0]);

        auth('web')->logout();
        sydney('2027-03-15 03:30');
        $this->allowances->runResets();
        expect(figures($this->person->fresh(), $hats))->toBe([4, 0, 0]);
    });
});

describe('the reset job', function () {
    it('runs per contract inside that contract, and queues itself again while more remain', function () {
        $other = clientWorld();
        allowanceGroup('Their tops');
        app(Allowances::class)->start($other['eastUser']);
        app(ContractContext::class)->clear();

        sydney('2027-03-15 03:30');
        Queue::fake();
        Artisan::call('allowances:reset');
        Queue::assertPushed(ResetAllowances::class, 2);

        // Without its contract context (the middleware sets it), the job is refused.
        expect(fn () => (new ResetAllowances($this->w['contract']->id))->handle(app(Allowances::class)))->toThrow(MissingContractContext::class);
    });

    it('resets through the queue with the contract context set and cleared', function () {
        app(ContractContext::class)->clear();
        sydney('2027-03-15 03:30');
        ResetAllowances::dispatch($this->w['contract']->id);

        expect(app(ContractContext::class)->has())->toBeFalse()
            ->and(inContract($this->w['contract'], fn () => periodOf($this->person, $this->tops)))->toBe(['2027-03-15', '2028-03-15']);
    });

    it('reports more work when a batch is full', function () {
        $this->allowances->start($this->w['westUser']);
        sydney('2027-12-10 03:30');

        $runs = 1;

        while ($this->allowances->runResets(1)) {
            $runs++;
        }

        expect($runs)->toBeGreaterThan(2)
            ->and(periodOf($this->person, $this->tops))->toBe(['2027-03-15', '2028-03-15'])
            ->and(periodOf($this->w['westUser'], $this->tops)[1])->toBe('2028-12-10');
    });

    it('gives people their allowance in a group added after they started', function () {
        $pants = allowanceGroup('Pants', [], [['kind' => 'starter', 'quantity' => 2]]);
        $this->allowances->runResets();

        expect(figures($this->person, $pants))->toBe([2, 0, 0]);
    });
});

describe('an allowance with no period', function () {
    it('holds one money limit for the whole contract: reserved across what would be two periods, and never reset', function () {
        allowanceSettings(['period_months' => 0]);
        $money = moneyLimit(5000);
        $person = $this->w['westUser'];
        $other = contractProduct(); // in no items group, so only the money limit counts it
        $person->forceFill(['started_on' => '2026-03-15'])->save();
        $this->allowances->start($person);

        // The account counts from the person's start date and has no end.
        expect(periodOf($person, $money))->toBe(['2026-03-15', '9999-12-31']);

        $first = StubOrderLines::line($this->w['contract']->id, $person->id, $other, 2, ['unit_cents' => 1100]);
        $this->allowances->reserveLines([['line' => $first, 'group' => $money->id, 'quantity' => 2, 'membership' => $person->id]]);
        expect(figures($person, $money))->toBe([2800, 2200, 0]);

        // A year and a half later (what would be two 12-month periods): nothing expired, nothing granted, the same period.
        sydney('2028-06-01 03:30');
        $this->allowances->runResets();
        $this->allowances->runResets();
        expect(figures($person, $money))->toBe([2800, 2200, 0])
            ->and(periodOf($person, $money))->toBe(['2026-03-15', '9999-12-31'])
            ->and(AllowanceEntry::query()->where('allowance_account_id', allowanceAccount($person, $money)->id)->where('source', 'reset')->count())->toBe(0);

        // It still spends and gives back across that time, unit by unit, and a spent unit stays spent.
        $second = StubOrderLines::line($this->w['contract']->id, $person->id, $other, 1, ['unit_cents' => 2800]);
        $this->allowances->reserveLines([['line' => $second, 'group' => $money->id, 'quantity' => 1, 'membership' => $person->id]]);
        expect(figures($person, $money))->toBe([0, 5000, 0]);

        $this->allowances->release($first, 'Cancelled');
        expect(figures($person, $money))->toBe([2200, 2800, 0]);
        expect(fn () => $this->allowances->reserveLines([['line' => $first, 'group' => $money->id, 'quantity' => 3, 'membership' => $person->id]]))->toThrow(AllowanceRefused::class);
    });

    it('holds an items limit with no period the same way, and the Details choice explains it', function () {
        allowanceSettings(['period_months' => 0]);
        $person = $this->w['westUser'];
        $this->allowances->start($person);
        expect(periodOf($person, $this->tops)[1])->toBe('9999-12-31');

        sydney('2030-01-10 03:30');
        $this->allowances->runResets();
        expect(figures($person, $this->tops))->toBe([3, 0, 0])
            ->and(AllowanceBlock::PERIODS[0])->toBe('No reset (once, for the whole contract)');
    });
});

describe('changing between no reset and a periodic allowance after go-live', function () {
    it('to no reset: the open accounts get no end, and the old end grants nothing again', function () {
        $this->allowances->alignPeriodsToTerms();
        $before = periodOf($this->person, $this->tops);
        expect($before[1])->not->toBe('9999-12-31'); // 12 months from 15/03/2026

        // Published through the real publisher, which re-windows the open accounts in its own transaction.
        publishContractVersion(['ordering' => [['type' => 'allowance', 'data' => ['period_months' => 0, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]]], withDefaults: true);

        expect(periodOf($this->person, $this->tops))->toBe([$before[0], '9999-12-31']);
        sydney('2027-04-01 03:30'); // past the old end
        $this->allowances->runResets();
        expect(figures($this->person, $this->tops))->toBe([3, 0, 0])
            ->and(AllowanceEntry::query()->where('allowance_account_id', allowanceAccount($this->person, $this->tops)->id)->where('source', 'reset')->count())->toBe(0);
    });

    it('from no reset: the end is the first future end from the start date, and the next reset then grants once', function () {
        allowanceSettings(['period_months' => 0]);
        $person = $this->w['westUser'];
        $person->forceFill(['started_on' => '2026-03-15'])->save();
        $this->allowances->start($person);
        expect(periodOf($person, $this->tops)[1])->toBe('9999-12-31');

        publishContractVersion(['ordering' => [['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]]], withDefaults: true);

        // Today is 10/12/2026, so the period that holds today ends on the next anniversary.
        expect(periodOf($person, $this->tops)[1])->toBe('2027-03-15');
        sydney('2027-03-16 03:30');
        $this->allowances->runResets();
        $this->allowances->runResets();
        expect(AllowanceEntry::query()->where('allowance_account_id', allowanceAccount($person, $this->tops)->id)->where('source', 'reset')->where('type', 'grant')->count())->toBe(1)
            ->and(periodOf($person, $this->tops)[1])->toBe('2028-03-15');
    });

    it('a version dated for later is handled the day it starts, by the daily reset', function () {
        allowanceSettings(['period_months' => 0]);
        $person = $this->w['westUser'];
        $person->forceFill(['started_on' => '2026-03-15'])->save();
        $this->allowances->start($person);
        publishContractVersion(['ordering' => [['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]]], on: '2026-12-20', withDefaults: true);

        // Not live yet, so the publish left the account alone; the daily reset re-windows it the day the version starts.
        expect(periodOf($person, $this->tops)[1])->toBe('9999-12-31');
        sydney('2026-12-21 03:30');
        $this->allowances->runResets();
        expect(periodOf($person, $this->tops)[1])->toBe('2027-03-15')
            ->and($this->allowances->alignPeriodsToTerms())->toBe(0); // nothing left to change
    });
});

describe('changing to no reset when a period has already ended', function () {
    it('expires the old balance through the normal reset first, then ends at 9999-12-31', function () {
        $person = $this->person;
        $account = allowanceAccount($person, $this->tops);
        $account->forceFill(['period_start' => '2025-12-09', 'period_end' => '2026-12-09'])->save(); // ended yesterday, not reset yet
        expect(figures($person, $this->tops))->toBe([3, 0, 0]);

        allowanceSettings(['period_months' => 0]); // publishing re-windows the open accounts

        $expired = AllowanceEntry::query()->where('allowance_account_id', $account->id)->where('type', 'expire')->where('source', 'reset')->get();
        expect($expired)->toHaveCount(1)->and($expired[0]->quantity)->toBe(-3)
            ->and(periodOf($person, $this->tops)[1])->toBe('9999-12-31');
    });
});
