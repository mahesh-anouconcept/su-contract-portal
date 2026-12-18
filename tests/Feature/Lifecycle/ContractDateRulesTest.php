<?php

use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractVersion;
use Illuminate\Auth\Access\AuthorizationException;

/*
 * Task G2: a publish or roll back can end a contract by moving its end date, so the date is checked there.
 * It can't be before the day the version starts. Moving it earlier than the newest version's (scheduled ones included),
 * or setting one where there was none, needs End:Contract AND a fresh one-time code, as "End now" does.
 */

/** Publishes with these permissions. The code is confirmed unless $withCode is false (and only staff who hold End:Contract can have one). */
function lifecyclePublishAs(Contract $contract, ?string $ends, array $permissions, ?string $on = null, bool $withCode = true): ContractVersion
{
    $by = builderStaff($permissions);

    if ($withCode) {
        lifecycleConfirmEndCode($by, $contract);
    }

    return inContract($contract, fn () => publishContractVersion([
        ...orderRuleParts(approvals: ['mode' => 'su']),
        'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => $ends]]],
    ], on: $on, by: $by, legacy: true));
}

beforeEach(function () {
    lifecycleClock('2026-12-10 10:00');
    $this->w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
    $this->c = $this->w['contract'];
    lifecycleSetDates($this->c, '2027-06-30'); // the live version ends on 30/06/2027
    $this->base = inContract($this->c, fn () => ContractVersion::query()->max('number'));
    $this->newest = fn () => inContract($this->c, fn () => ContractVersion::query()->max('number'));
});

/** Ends the contract the way staff do, then moves the clock on so a new version is newer than the end. */
function lifecycleEndByStaff(Contract $contract): void
{
    lifecycleEndNow($contract);
    test()->travel(5)->seconds();
    expect(lifecycleStatusOf($contract))->toBe('ended');
}

describe('the end date of a new version', function () {
    it('can’t be before the day the version starts, in Sydney time', function () {
        expect(fn () => lifecyclePublishAs($this->c, '2026-12-09', ['End:Contract']))->toThrow(ContractRulesRefused::class, 'before the day this version starts')
            ->and(fn () => lifecyclePublishAs($this->c, '2027-01-04', ['End:Contract'], on: '2027-01-05'))->toThrow(ContractRulesRefused::class, 'before the day this version starts');

        // The same day is the last day of ordering, and is allowed.
        expect(lifecyclePublishAs($this->c, '2026-12-10', ['End:Contract'])->number)->toBe($this->base + 1);
    });

    it('needs End:Contract to move the end date earlier, in both directions', function () {
        expect(fn () => lifecyclePublishAs($this->c, '2027-01-31', [], withCode: false))->toThrow(AuthorizationException::class, 'permission to end a contract')
            ->and(($this->newest)())->toBe($this->base)
            ->and(lifecyclePublishAs($this->c, '2027-01-31', ['End:Contract'])->number)->toBe($this->base + 1);
    });

    it('also needs a fresh one-time code: the permission alone is refused, and a code works once', function () {
        expect(fn () => lifecyclePublishAs($this->c, '2027-01-31', ['End:Contract'], withCode: false))->toThrow(ContractRulesRefused::class, 'fresh code')
            ->and(($this->newest)())->toBe($this->base);

        $by = builderStaff(['End:Contract']);
        lifecycleConfirmEndCode($by, $this->c);
        $publish = fn () => inContract($this->c, fn () => publishContractVersion([
            ...orderRuleParts(approvals: ['mode' => 'su']),
            'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => '2027-01-31']]],
        ], by: $by, legacy: true));

        expect($publish()->number)->toBe($this->base + 1);

        // The code was used up, so the same person publishing another earlier date needs a new one.
        expect(fn () => inContract($this->c, fn () => publishContractVersion([
            ...orderRuleParts(approvals: ['mode' => 'su']),
            'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => '2027-01-15']]],
        ], by: $by, legacy: true)))->toThrow(ContractRulesRefused::class, 'fresh code');
    });

    it('does not need End:Contract or a code to keep, extend or clear the end date', function () {
        expect(lifecyclePublishAs($this->c, '2027-06-30', [], withCode: false)->number)->toBe($this->base + 1)
            ->and(lifecyclePublishAs($this->c, '2028-06-30', [], withCode: false)->number)->toBe($this->base + 2)
            ->and(lifecyclePublishAs($this->c, null, [], withCode: false)->number)->toBe($this->base + 3);
    });

    it('needs End:Contract and a code to set an end date where there was none', function () {
        lifecyclePublishAs($this->c, null, [], withCode: false);

        expect(fn () => lifecyclePublishAs($this->c, '2027-09-30', [], withCode: false))->toThrow(AuthorizationException::class)
            ->and(fn () => lifecyclePublishAs($this->c, '2027-09-30', ['End:Contract'], withCode: false))->toThrow(ContractRulesRefused::class, 'fresh code')
            ->and(lifecyclePublishAs($this->c, '2027-09-30', ['End:Contract'])->number)->toBe($this->base + 2);
    });

    it('compares with the newest version, scheduled ones included, not only the live one', function () {
        // Version base + 1 is scheduled for later and ends on 31/12/2028. The live one still ends on 30/06/2027.
        lifecyclePublishAs($this->c, '2028-12-31', ['End:Contract'], on: '2027-02-01');

        // 31/10/2027 is later than the live version's end date but earlier than the newest version's.
        expect(fn () => lifecyclePublishAs($this->c, '2027-10-31', [], withCode: false))->toThrow(AuthorizationException::class)
            ->and(fn () => lifecyclePublishAs($this->c, '2027-10-31', ['End:Contract'], withCode: false))->toThrow(ContractRulesRefused::class, 'fresh code')
            ->and(lifecyclePublishAs($this->c, '2027-10-31', ['End:Contract'])->number)->toBe($this->base + 2);
    });
});

describe('roll back', function () {
    beforeEach(function () {
        $this->rollBackStaff = fn (array $extra = []) => signedIn(staffWith(['Publish:Contract', 'RollBack:Contract', 'ViewAny:Contract', ...$extra]));
    });

    it('needs End:Contract and a code when the old version ends earlier than the newest one', function () {
        lifecyclePublishAs($this->c, '2027-01-31', ['End:Contract']); // ends 31/01/2027
        lifecyclePublishAs($this->c, null, [], withCode: false); // no end date, live
        $earlier = inContract($this->c, fn () => ContractVersion::query()->where('number', $this->base + 1)->firstOrFail());
        $today = now('Australia/Sydney')->toDateString();
        $rollBack = fn ($staff) => inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($earlier, $today, $staff));

        $without = ($this->rollBackStaff)();
        expect(fn () => $rollBack($without))->toThrow(AuthorizationException::class, 'permission to end a contract');

        $withPermission = ($this->rollBackStaff)(['End:Contract']);
        expect(fn () => $rollBack($withPermission))->toThrow(ContractRulesRefused::class, 'fresh code');

        lifecycleConfirmEndCode($withPermission, $this->c);
        expect($rollBack($withPermission)->number)->toBe($this->base + 3);
    });

    it('lets an Ended contract be rolled back, brings it back to Live, and refuses an archived one', function () {
        lifecycleSetDates($this->c, '2028-06-30'); // base + 1
        $this->travel(5)->seconds();
        lifecycleEndNow($this->c);
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        $staff = ($this->rollBackStaff)(['End:Contract']); // the old version ends earlier than the live one
        lifecycleConfirmEndCode($staff, $this->c);
        $second = inContract($this->c, fn () => ContractVersion::query()->where('number', $this->base)->firstOrFail()); // ends 30/06/2027
        $new = inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($second, now('Australia/Sydney')->toDateString(), $staff));

        expect($new->number)->toBe($this->base + 2)->and(lifecycleStatusOf($this->c))->toBe('live');

        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Archived])->save();
        expect(fn () => inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($second, now('Australia/Sydney')->toDateString(), $staff)))->toThrow(ContractRulesRefused::class, 'archived');
    });
});

describe('reopening an ended contract', function () {
    it('needs End:Contract and a fresh code to publish a later end date after staff ended the contract', function () {
        lifecycleEndByStaff($this->c);

        expect(fn () => lifecyclePublishAs($this->c, '2028-06-30', [], withCode: false))->toThrow(AuthorizationException::class, 'ended by staff')
            ->and(fn () => lifecyclePublishAs($this->c, '2028-06-30', ['End:Contract'], withCode: false))->toThrow(ContractRulesRefused::class, 'ended by staff')
            ->and(lifecycleStatusOf($this->c))->toBe('ended');

        expect(lifecyclePublishAs($this->c, '2028-06-30', ['End:Contract'])->number)->toBe($this->base + 1)
            ->and(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('needs the same for a roll back that reopens a contract staff ended', function () {
        lifecycleEndByStaff($this->c);
        $old = inContract($this->c, fn () => ContractVersion::query()->where('number', $this->base)->firstOrFail());
        $today = now('Australia/Sydney')->toDateString();
        $rollBack = fn ($staff) => inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($old, $today, $staff));

        expect(fn () => $rollBack(signedIn(staffWith(['Publish:Contract', 'RollBack:Contract', 'ViewAny:Contract']))))->toThrow(AuthorizationException::class, 'ended by staff');
        $holder = signedIn(staffWith(['Publish:Contract', 'RollBack:Contract', 'ViewAny:Contract', 'End:Contract']));
        expect(fn () => $rollBack($holder))->toThrow(ContractRulesRefused::class, 'ended by staff')
            ->and(lifecycleStatusOf($this->c))->toBe('ended');

        lifecycleConfirmEndCode($holder, $this->c);
        $rollBack($holder);
        expect(lifecycleStatusOf($this->c))->toBe('live');
    });

    it('needs only Publish:Contract when the contract ended because its date passed', function () {
        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Ended, 'ended_at' => now(), 'ended_reason' => ContractLifecycle::ENDED_BY_DATE])->save();
        $this->travel(5)->seconds();

        expect(lifecyclePublishAs($this->c, '2028-06-30', [], withCode: false)->number)->toBe($this->base + 1)
            ->and(lifecycleStatusOf($this->c))->toBe('live');
    });
});

describe('whose code (StaffActor ties the step-up to the signed-in staff)', function () {
    it('refuses an earlier end date when the publishing staff member is not the signed-in one', function () {
        $by = builderStaff(['End:Contract']);
        $other = builderStaff(['End:Contract']);
        lifecycleConfirmEndCode($by, $this->c);
        inContract($this->c, function () use ($by, $other) {
            saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => '2027-01-31']]], $by);

            asStaff($other, fn () => expect(fn () => app(ContractPublisher::class)->publish('2026-12-10', AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken()))
                ->toThrow(AuthorizationException::class, 'permission to do that'));
        });
        expect(($this->newest)())->toBe($this->base);
    });
});
