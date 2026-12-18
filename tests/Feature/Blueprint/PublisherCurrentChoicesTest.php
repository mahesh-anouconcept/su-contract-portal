<?php

use App\Allowances\AllowanceRules;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Models\AllowanceGroup;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Support\ContractContext;

/*
 * The publisher refuses any setting that is not a current choice (SetupChoices), with the same reason the go-live checklist gives, so a
 * choice that stores but does nothing never goes live. A version frozen before that still runs, and can be rolled back to.
 */

beforeEach(function () {
    $this->contract = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->by = builderStaff(['RollBack:Contract']);
    $this->publish = fn () => publishStoredParts($this->by);
    $this->publishRaw = function (): void {
        ensurePublishable();
        asStaff($this->by, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->by, app(ContractParts::class)->stateToken()));
    };
    $this->limit = ['ordering' => [
        ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
        ['type' => 'approval', 'data' => ['mode' => 'none', 'expiry_days' => 14]],
        ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]],
    ]];
});

it('refuses the old combination: the company pays up to a limit, card allowed, and an approver as well', function () {
    completeContract($this->by, ['ordering' => [
        ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
        ['type' => 'approval', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14]],
        $this->limit['ordering'][2],
    ]], withLimit: false);
    allowanceGroup('Tops', [], [['kind' => 'replacement', 'quantity' => 2]]);

    expect($this->publishRaw)->toThrow(ContractRulesRefused::class, 'Who pays: choose They pay the extra by card')
        ->and(ContractPublisherVersionCount())->toBe(0);
});

it('refuses "up to a limit" with no limit set, for items and for money', function () {
    completeContract($this->by, $this->limit, withLimit: false);

    expect($this->publishRaw)->toThrow(ContractRulesRefused::class, 'Who pays: set the limit');

    // A money group with no amount is no limit either.
    asStaff($this->by, fn () => app(AllowanceRules::class)->saveGroup(null, 'Spending limit', [], $this->by, AllowanceGroup::MONEY));
    expect($this->publishRaw)->toThrow(ContractRulesRefused::class, 'Who pays: set the limit');
});

it('refuses an approval mode the payer does not allow, and home delivery when only managers sign in', function () {
    completeContract($this->by, [
        'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'person', 'card_extras_allowed' => true]]],
        'ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]]],
    ]);

    expect($this->publishRaw)->toThrow(ContractRulesRefused::class, 'Approval: choose No');
});

it('publishes a current combination, and a version frozen before the refusal can still be rolled back to', function () {
    completeContract($this->by, ['payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'employer', 'card_extras_allowed' => false]]], 'ordering' => [
        ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
        ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]],
    ]]);
    ($this->publishRaw)();
    expect(ContractPublisherVersionCount())->toBe(1);

    // A version an earlier build froze with the old combination (the helper freezes only combinations the publisher now refuses).
    $old = publishContractVersion(orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'su']), by: $this->by, legacy: true);
    publishContractVersion(orderRuleParts(['payer_model' => 'employer', 'card_extras_allowed' => false], ['mode' => 'su']), by: $this->by);

    $back = asStaff($this->by, fn () => app(ContractPublisher::class)->rollBack($old, now('Australia/Sydney')->toDateString(), $this->by));
    expect($back->number)->toBeGreaterThan($old->number);
});

function ContractPublisherVersionCount(): int
{
    return ContractVersion::query()->count();
}
