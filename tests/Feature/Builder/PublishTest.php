<?php

use App\Auth\ClientAccess;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Lunar\Models\ContractProduct;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

beforeEach(function () {
    $this->contract = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->by = builderStaff();
    $this->publisher = app(ContractPublisher::class);
    $this->today = now('Australia/Sydney')->toDateString();
});

function publishContract(?Staff $by = null, ?string $on = null): ContractVersion
{
    $by ??= test()->by;
    ensurePublishable();

    return asStaff($by, fn () => app(ContractPublisher::class)->publish($on ?? now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken()));
}

it('lists every part as missing while nothing is set up, in reading order, with a reason each', function () {
    $missing = $this->publisher->missing();

    expect(array_keys($missing))->toBe(ContractPartName::values())
        ->and($missing['returns'])->toBe(['A contract can’t go live without a returns rule.']);
});

it('refuses to publish while a required part is empty, and changes nothing', function () {
    completeContract($this->by);
    DB::table('contract_parts')->where('part', 'returns')->update(['blocks' => '[]']);

    expect($this->publisher->missing())->toHaveKey('returns')
        ->and(fn () => publishContract())->toThrow(ContractRulesRefused::class, 'finish every part');

    expect(ContractVersion::query()->count())->toBe(0)
        ->and($this->contract->fresh()->status)->toBe(ContractStatus::Draft);
});

it('re-runs each block’s own checks at publish, so a product removed since the save cannot be frozen into a version', function () {
    $product = builderProduct('Chef jacket');
    completeContract($this->by, [
        'products_prices' => [
            ['type' => 'products', 'data' => ['price_display' => 'show']],
            ['type' => 'decoration', 'data' => ['decorations' => [['name' => 'Company logo', 'position' => 'back', 'method' => 'print']], 'applies' => [['product_id' => $product, 'decoration' => 'Company logo', 'mandatory' => true, 'price_cents' => 650]], 'lead_time_days' => 2, 'no_change_of_mind_returns' => true, 'employer_always_pays' => false]],
        ],
    ]);
    expect($this->publisher->missing())->toBe([]);

    // The product leaves the contract after the block was saved: the stored block is now stale.
    ContractProduct::query()->where('product_id', $product)->get()->each(fn (ContractProduct $selection) => $selection->delete());

    expect(fn () => publishContract())->toThrow(ContractRulesRefused::class, 'Decoration can only be set for products in this contract')
        ->and(ContractVersion::query()->count())->toBe(0)
        ->and($this->contract->fresh()->status)->toBe(ContractStatus::Draft);
});

it('refuses a part that has blocks but not its required one', function () {
    completeContract($this->by);
    DB::table('contract_parts')->where('part', 'payments')->update(['blocks' => '[]']);

    expect(fn () => publishContract())->toThrow(ContractRulesRefused::class);
});

it('refuses to publish without an approval block: the ordering part lists it as missing', function () {
    completeContract($this->by, ['ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]]]]);

    expect($this->publisher->missing())->toBe(['ordering' => ['Add the “Approval” block.']])
        ->and(fn () => publishContract())->toThrow(ContractRulesRefused::class, 'finish every part')
        ->and(ContractVersion::query()->count())->toBe(0);
});

it('publishes once every part is complete: a 12C version, the contract goes live', function () {
    completeContract($this->by, [
        'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'employer', 'card_extras_allowed' => false]]], // a client admin approves every order only when the company pays everything
        'ordering' => [
            ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 48]],
            ['type' => 'approval', 'data' => ['mode' => 'client_admin', 'expiry_days' => 7]],
            ['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'PO number', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'required' => true]]]],
        ],
        'returns' => [['type' => 'returns', 'data' => ['return_days' => 14, 'reasons' => ['Faulty']]]],
        'delivery' => [['type' => 'delivery', 'data' => ['destinations' => ['branch', 'person'], 'default_destination' => 'person']]],
    ]);

    expect($this->publisher->missing())->toBe([]);

    $version = publishContract();

    expect($version->number)->toBe(1)
        ->and($version->published_by)->toBe($this->by->id)
        ->and($version->snapshot['windows'])->toBe(['order_edit_hours' => 48, 'return_days' => 14, 'approval_expiry_days' => 7, 'cover_days' => 60])
        ->and($version->snapshot['parts']['delivery'][0]['data']['destinations'])->toBe(['person', 'branch'])
        ->and(array_keys($version->snapshot['parts']))->toBe(ContractPartName::values())
        ->and($this->contract->fresh()->status)->toBe(ContractStatus::Live)
        ->and(app(ContractVersions::class)->live()->id)->toBe($version->id);

    $field = app(ContractVersions::class)->live()->snapshot['parts']['ordering'][2]['data']['fields'][0];
    expect($field['label'])->toBe('PO number')->and($field['key'])->toHaveLength(26);
});

it('puts the access ceiling in the version, where the client checks read it', function () {
    completeContract($this->by);
    $version = publishContract();

    // Who can order is "both" (completeContract), so ordering for other people is added from it (piece 2: asked once).
    expect(ContractSnapshot::ceiling($version->snapshot))->toBe(['orders.place-own', 'orders.place-for-others', 'people.view'])
        ->and(app(ClientAccess::class)->ceiling())->toBe(['orders.place-own', 'orders.place-for-others', 'people.view']);
});

it('refuses to publish when a part changed after the dialog opened, and publishes nothing', function () {
    completeContract($this->by);
    $seen = app(ContractParts::class)->stateToken();
    saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 7, 'reasons' => ['Faulty']]]], $this->by);

    expect(fn () => asStaff($this->by, fn () => $this->publisher->publish($this->today, AllowanceMode::NextReset, $this->by, $seen)))
        ->toThrow(ContractRulesRefused::class, 'Someone changed this contract')
        ->and(ContractVersion::query()->count())->toBe(0)
        ->and($this->contract->fresh()->status)->toBe(ContractStatus::Draft);
});

it('audits the change from Draft to Live with before and after values', function () {
    completeContract($this->by);
    publishContract();

    $audit = Audit::query()->where('auditable_type', $this->contract->getMorphClass())->where('auditable_id', $this->contract->id)->where('event', 'updated')->latest('id')->first();

    expect($audit->old_values['status'])->toBe('draft')->and($audit->new_values['status'])->toBe('live')
        ->and($audit->user_id)->toBe($this->by->id);
});

it('adds a new version to a live contract and leaves its status alone', function () {
    completeContract($this->by);
    publishContract();
    saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 90, 'reasons' => ['Faulty']]]], $this->by);
    $second = publishContract();

    expect($second->number)->toBe(2)
        ->and($second->snapshot['windows']['return_days'])->toBe(90)
        ->and(ContractVersion::query()->orderBy('number')->first()->snapshot['windows']['return_days'])->toBe(30)
        ->and($this->contract->fresh()->status)->toBe(ContractStatus::Live);
});

it('needs the publish permission, separately from the edit permission', function () {
    completeContract($this->by);
    $editor = staffWith(['ViewAny:Contract', 'Update:Contract']);
    $publisher = staffWith(['ViewAny:Contract', 'Publish:Contract']);

    expect(fn () => publishContract($editor))->toThrow(AuthorizationException::class)
        ->and(fn () => saveBuilderPart('returns', builderBlocks()['returns'], $publisher))->toThrow(AuthorizationException::class)
        ->and(ContractVersion::query()->count())->toBe(0)
        ->and(publishContract($publisher)->number)->toBe(1);
});

it('refuses staff with no role, no MFA or a role without the permission', function () {
    completeContract($this->by);

    foreach ([staffMember(), staffMember(mfa: false, roles: ['super_admin']), staffWith(['ViewAny:Staff'])] as $nobody) {
        expect(fn () => publishContract($nobody))->toThrow(AuthorizationException::class);
    }

    expect($this->contract->fresh()->status)->toBe(ContractStatus::Draft);
});

it('refuses a start date in the past or a bad date, and stays a draft', function () {
    completeContract($this->by);

    expect(fn () => publishContract(on: now('Australia/Sydney')->subDay()->toDateString()))->toThrow(ContractRulesRefused::class)
        ->and(fn () => publishContract(on: 'tomorrow'))->toThrow(ContractRulesRefused::class)
        ->and($this->contract->fresh()->status)->toBe(ContractStatus::Draft)
        ->and(ContractVersion::query()->count())->toBe(0);
});

it('refuses an archived contract, and lets an ended one publish so staff can extend it', function () {
    completeContract($this->by);
    $this->contract->forceFill(['status' => ContractStatus::Archived])->save();

    // An archived contract is out of reach altogether: the publish finds nothing to lock.
    expect(fn () => publishContract())->toThrow(ModelNotFoundException::class);

    $this->contract->forceFill(['status' => ContractStatus::Ended])->save();
    expect(publishContract())->not->toBeNull();
});

it('publishes the contract in context only, never another contract’s parts', function () {
    $other = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    inContract($other, fn () => completeContract($this->by, ['returns' => [['type' => 'returns', 'data' => ['return_days' => 7, 'reasons' => ['Faulty']]]]]));

    // Alpha has nothing set up: Bravo's complete parts don't make it ready.
    expect(array_keys($this->publisher->missing()))->toBe(ContractPartName::values())
        ->and(fn () => publishContract())->toThrow(ContractRulesRefused::class);

    completeContract($this->by);
    $version = publishContract();

    expect($version->snapshot['windows']['return_days'])->toBe(30)
        ->and($other->fresh()->status)->toBe(ContractStatus::Draft)
        ->and(inContract($other, fn () => ContractVersion::query()->count()))->toBe(0);
});
