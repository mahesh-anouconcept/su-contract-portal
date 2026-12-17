<?php

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Support\ContractContext;

/*
 * Decision 3 (B4a): checkout writes product lines only, so the publisher refuses a charged freight
 * or decoration price until B4c builds them. Free and "included" settings publish. The builder says
 * which blocks are not active yet, and the unused price_display key is gone.
 */

beforeEach(function () {
    $this->contract = Contract::factory()->create(['status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->by = builderStaff();
    $this->product = builderProduct('Chef jacket');
    ensurePublishable();
    $this->publish = fn () => asStaff($this->by, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->by, app(ContractParts::class)->stateToken()));
    $this->decoration = fn (int $price) => ['type' => 'decoration', 'data' => ['decorations' => [['name' => 'Logo', 'position' => 'back', 'method' => 'print']],
        'applies' => [['product_id' => $this->product, 'decoration' => 'Logo', 'mandatory' => true, 'price_cents' => $price]], 'lead_time_days' => 0, 'no_change_of_mind_returns' => true, 'employer_always_pays' => false]];
});

describe('freight', function () {
    it('refuses to publish freight that someone pays, whoever pays', function (string $mode) {
        completeContract($this->by, ['delivery' => [
            ['type' => 'delivery', 'data' => ['destinations' => ['branch'], 'default_destination' => 'branch']],
            ['type' => 'freight', 'data' => ['mode' => $mode, 'charge_basis' => 'flat_per_order', 'flat_cents' => 1500]],
        ]]);

        expect(fn () => ($this->publish)())->toThrow(ContractRulesRefused::class, 'Freight that someone pays')
            ->and(ContractVersion::query()->count())->toBe(0)
            ->and($this->contract->fresh()->status)->toBe(ContractStatus::Draft);
    })->with(['employer', 'employee']);

    it('publishes free freight and freight included in the item price', function (string $mode) {
        completeContract($this->by, ['delivery' => [
            ['type' => 'delivery', 'data' => ['destinations' => ['branch'], 'default_destination' => 'branch']],
            ['type' => 'freight', 'data' => ['mode' => $mode]],
        ]]);

        expect(($this->publish)())->toBeInstanceOf(ContractVersion::class);
    })->with(['free', 'included']);
});

describe('decoration', function () {
    it('refuses to publish a decoration price, even a small one', function () {
        completeContract($this->by, ['products_prices' => [['type' => 'products', 'data' => []], ($this->decoration)(1)]]);

        expect(fn () => ($this->publish)())->toThrow(ContractRulesRefused::class, 'decoration price')
            ->and(ContractVersion::query()->count())->toBe(0);
    });

    it('publishes decoration whose price is included in the item price', function () {
        completeContract($this->by, ['products_prices' => [['type' => 'products', 'data' => []], ($this->decoration)(0)]]);

        expect(($this->publish)())->toBeInstanceOf(ContractVersion::class);
    });
});

it('says in the builder which blocks are not active yet', function () {
    $registry = app(BlockRegistry::class);

    foreach ([[ContractPartName::Delivery, 'freight'], [ContractPartName::ProductsPrices, 'decoration']] as [$part, $type]) {
        expect($registry->find($part, $type)->description())->toContain('Not active yet');
    }

    // Piece 2: people now pick their department, job title and employment type from these lists, so it no longer says so.
    expect($registry->find(ContractPartName::PeopleAccounts, 'staff_details')->description())->not->toContain('Not active yet')->toContain('picked from these lists');
});

it('no longer keeps a price_display setting', function () {
    $data = app(BlockRegistry::class)->find(ContractPartName::ProductsPrices, 'products')->validate(['price_display' => 'hide']);

    expect($data)->toBe([]);
});
