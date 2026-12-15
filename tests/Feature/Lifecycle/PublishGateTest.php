<?php

use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Support\ContractContext;

/*
 * Task G2: the first publish needs a product in the catalogue and a main admin. Later publishes do not.
 */

beforeEach(function () {
    $this->contract = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->by = builderStaff();
    completeContract($this->by);
});

function lifecyclePublishFirst(): ContractVersion
{
    $by = test()->by;

    return asStaff($by, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken()));
}

it('blocks the first publish while there is no product, then while there is no main admin, and changes nothing', function () {
    expect(app(ContractPublisher::class)->missing())->toBe([])
        ->and(app(ContractPublisher::class)->blockers())->toBe(['Add at least one product to the contract’s catalogue.', 'Choose the main admin: invite them or add them to a head office.'])
        ->and(fn () => lifecyclePublishFirst())->toThrow(ContractRulesRefused::class, 'at least one product');

    builderProduct();
    expect(app(ContractPublisher::class)->blockers())->toBe(['Choose the main admin: invite them or add them to a head office.'])
        ->and(fn () => lifecyclePublishFirst())->toThrow(ContractRulesRefused::class, 'main admin');

    expect(ContractVersion::query()->count())->toBe(0)->and($this->contract->fresh()->status)->toBe(ContractStatus::Draft);
});

it('publishes once there is a product and a main admin, held or active', function () {
    builderProduct();
    clientMember(Account::factory()->create(['name' => 'Head office']), null, mainAdmin: true);

    expect(app(ContractPublisher::class)->blockers())->toBe([]);
    lifecyclePublishFirst();

    expect($this->contract->fresh()->status)->toBe(ContractStatus::Live);
});

it('does not count a deactivated main admin', function () {
    builderProduct();
    $admin = clientMember(Account::factory()->create(['name' => 'Head office']), null, mainAdmin: true);
    $admin->forceFill(['deactivated_at' => now()])->save();

    expect(app(ContractPublisher::class)->blockers())->toHaveCount(1)->and(fn () => lifecyclePublishFirst())->toThrow(ContractRulesRefused::class, 'main admin');
});

it('checks the first publish only: later versions publish with the admin gone', function () {
    builderProduct();
    $admin = clientMember(Account::factory()->create(['name' => 'Head office']), null, mainAdmin: true);
    lifecyclePublishFirst();

    Membership::query()->whereKey($admin->id)->firstOrFail()->forceFill(['deactivated_at' => now()])->save();

    expect(app(ContractPublisher::class)->blockers())->toBe([])->and(lifecyclePublishFirst())->toBeInstanceOf(ContractVersion::class);
});

it('shows the blockers on the publish screen as things to fix, not as advice', function () {
    $html = view('filament.staff.contract-publish', ['missing' => [], 'blockers' => app(ContractPublisher::class)->blockers(), 'fields' => [], 'isDraft' => true, 'people' => 0])->render();

    expect($html)->toContain('data-publish-blockers')->toContain('Add at least one product')->toContain('can’t go live yet')->not->toContain('Every part is complete');

    $ready = view('filament.staff.contract-publish', ['missing' => [], 'blockers' => [], 'fields' => [], 'isDraft' => true, 'people' => 0])->render();
    expect($ready)->toContain('Every part is complete')->not->toContain('data-publish-blockers');
});
