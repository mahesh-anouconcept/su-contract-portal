<?php

use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractVersion;
use Illuminate\Auth\Access\AuthorizationException;

/*
 * Task G2: a publish or roll back can end a contract by moving its end date, so the date is checked there.
 * It can't be before the day the version starts, and moving it earlier than the live version's needs End:Contract.
 */

function lifecyclePublishAs(Contract $contract, ?string $ends, array $permissions, ?string $on = null): ContractVersion
{
    return inContract($contract, fn () => publishContractVersion([
        ...orderRuleParts(approvals: ['mode' => 'su']),
        'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => $ends]]],
    ], on: $on, by: builderStaff($permissions)));
}

beforeEach(function () {
    lifecycleClock('2026-12-10 10:00');
    $this->w = orderWorld(approvals: ['mode' => 'su']);
    $this->c = $this->w['contract'];
    lifecycleSetDates($this->c, '2027-06-30'); // the live version ends on 30/06/2027
    $this->base = inContract($this->c, fn () => ContractVersion::query()->max('number'));
});

describe('the end date of a new version', function () {
    it('can’t be before the day the version starts, in Sydney time', function () {
        expect(fn () => lifecyclePublishAs($this->c, '2026-12-09', ['End:Contract']))->toThrow(ContractRulesRefused::class, 'before the day this version starts')
            ->and(fn () => lifecyclePublishAs($this->c, '2027-01-04', ['End:Contract'], on: '2027-01-05'))->toThrow(ContractRulesRefused::class, 'before the day this version starts');

        // The same day is the last day of ordering, and is allowed.
        expect(lifecyclePublishAs($this->c, '2026-12-10', ['End:Contract'])->number)->toBe($this->base + 1);
    });

    it('needs End:Contract to move the end date earlier, in both directions', function () {
        expect(fn () => lifecyclePublishAs($this->c, '2027-01-31', []))->toThrow(AuthorizationException::class, 'permission to end a contract');
        expect(inContract($this->c, fn () => ContractVersion::query()->max('number')))->toBe($this->base);

        expect(lifecyclePublishAs($this->c, '2027-01-31', ['End:Contract'])->number)->toBe($this->base + 1);
    });

    it('does not need End:Contract to keep, extend or clear the end date', function () {
        expect(lifecyclePublishAs($this->c, '2027-06-30', [])->number)->toBe($this->base + 1)
            ->and(lifecyclePublishAs($this->c, '2028-06-30', [])->number)->toBe($this->base + 2)
            ->and(lifecyclePublishAs($this->c, null, [])->number)->toBe($this->base + 3);
    });

    it('needs End:Contract to set an end date where there was none', function () {
        lifecyclePublishAs($this->c, null, []);

        expect(fn () => lifecyclePublishAs($this->c, '2027-09-30', []))->toThrow(AuthorizationException::class)
            ->and(lifecyclePublishAs($this->c, '2027-09-30', ['End:Contract'])->number)->toBe($this->base + 2);
    });
});

describe('roll back', function () {
    beforeEach(function () {
        $this->rollBackStaff = fn (array $extra = []) => signedIn(staffWith(['Publish:Contract', 'RollBack:Contract', 'ViewAny:Contract', ...$extra]));
    });

    it('needs End:Contract when the old version ends earlier than the live one', function () {
        lifecyclePublishAs($this->c, '2027-01-31', ['End:Contract']); // ends 31/01/2027
        lifecyclePublishAs($this->c, null, []); // no end date, live
        $earlier = inContract($this->c, fn () => ContractVersion::query()->where('number', $this->base + 1)->firstOrFail());
        $today = now('Australia/Sydney')->toDateString();

        $without = ($this->rollBackStaff)();
        expect(fn () => inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($earlier, $today, $without)))->toThrow(AuthorizationException::class, 'permission to end a contract');

        $with = ($this->rollBackStaff)(['End:Contract']);
        $new = inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($earlier, $today, $with));
        expect($new->number)->toBe($this->base + 3);
    });

    it('lets an Ended contract be rolled back, brings it back to Live, and refuses an archived one', function () {
        lifecycleSetDates($this->c, '2028-06-30'); // base + 1
        $this->travel(5)->seconds();
        lifecycleEndNow($this->c);
        expect(lifecycleStatusOf($this->c))->toBe('ended');

        $this->travel(5)->seconds();
        $staff = ($this->rollBackStaff)(['End:Contract']); // the old version ends earlier than the live one
        $second = inContract($this->c, fn () => ContractVersion::query()->where('number', $this->base)->firstOrFail()); // ends 30/06/2027
        $new = inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($second, now('Australia/Sydney')->toDateString(), $staff));

        expect($new->number)->toBe($this->base + 2)->and(lifecycleStatusOf($this->c))->toBe('live');

        Contract::query()->findOrFail($this->c->id)->forceFill(['status' => ContractStatus::Archived])->save();
        expect(fn () => inContract($this->c, fn () => app(ContractPublisher::class)->rollBack($second, now('Australia/Sydney')->toDateString(), $staff)))->toThrow(ContractRulesRefused::class, 'archived');
    });
});
