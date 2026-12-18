<?php

use App\Allowances\Allowances;
use App\Allowances\Balance;
use App\Allowances\OrderLines;
use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractVersions;
use App\Enums\Payer;
use App\Models\AllowanceAccount;
use App\Models\AllowanceGroup;
use App\Models\AllowanceGroupProduct;
use App\Models\AllowanceRule;
use App\Models\ClientRole;
use App\Models\ContractVersion;
use App\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\StubOrderLines;

/*
 * Allowances (Task 12A).
 */

/** Uses the stub order lines (13A builds the real ones) for this test. */
function useStubOrderLines(): void
{
    StubOrderLines::$covered = [];
    StubOrderLines::$failCover = false;
    app()->bind(OrderLines::class, StubOrderLines::class);
}

/**
 * An allowance group in the current contract, saved directly (set-up permissions are tested
 * through AllowanceRules itself), with its products and rules.
 *
 * @param  list<int>  $productIds
 * @param  list<array<string, mixed>>  $rules
 */
function allowanceGroup(string $name, array $productIds = [], array $rules = [['kind' => 'replacement', 'quantity' => 3]]): AllowanceGroup
{
    $group = new AllowanceGroup;
    $group->forceFill(['name' => $name])->save();

    foreach ($productIds as $productId) {
        $link = new AllowanceGroupProduct;
        $link->forceFill(['allowance_group_id' => $group->id, 'product_id' => $productId])->save();
    }

    foreach ($rules as $rule) {
        $model = new AllowanceRule;
        $model->forceFill(['allowance_group_id' => $group->id, ...$rule])->save();
    }

    return $group;
}

/**
 * A money limit in the current contract, saved directly (set-up permissions are tested through AllowanceRules itself): one group counted in
 * dollars, covering every product, with a rule of $cents for everyone unless other rules are given (each: kind, amount_cents and a dimension).
 *
 * @param  list<array<string, mixed>>|null  $rules
 */
function moneyLimit(int $cents = 5000, ?array $rules = null, string $name = 'Spending limit'): AllowanceGroup
{
    $group = new AllowanceGroup;
    $group->forceFill(['name' => $name, 'unit' => AllowanceGroup::MONEY])->save();

    foreach ($rules ?? [['kind' => 'replacement', 'amount_cents' => $cents]] as $rule) {
        $model = new AllowanceRule;
        $model->forceFill(['allowance_group_id' => $group->id, 'quantity' => 0, ...$rule])->save();
    }

    return $group;
}

/**
 * Sets the current contract's allowance settings the one way the engine reads them: publishes a new
 * version, starting today, whose `allowance` block holds them. Keys: reset_basis, anchor_date,
 * period_months, cover_window_days. Every other block stays as the live version has it.
 *
 * @param  array<string, mixed>  $attributes
 */
function allowanceSettings(array $attributes): ContractVersion
{
    $parts = [];

    foreach (app(ContractVersions::class)->live()?->snapshot['parts'] ?? [] as $part => $blocks) {
        $parts[$part] = array_values(array_map(
            fn (array $block): array => ['type' => $block['type'], 'data' => $block['data']],
            array_filter($blocks, fn (array $block): bool => $block['type'] !== 'allowance'),
        ));
    }

    $parts['ordering'][] = ['type' => 'allowance', 'data' => [
        'period_months' => $attributes['period_months'] ?? 12,
        'reset_basis' => $attributes['reset_basis'] ?? 'anniversary',
        'fixed_reset_date' => $attributes['anchor_date'] ?? null,
        'cover_days' => $attributes['cover_window_days'] ?? 60,
    ]];

    return publishContractVersion($parts, withDefaults: true);
}

function allowanceAccount(Membership $person, AllowanceGroup $group): AllowanceAccount
{
    return AllowanceAccount::query()->where('membership_id', $person->id)->where('allowance_group_id', $group->id)->firstOrFail();
}

function balanceOf(Membership $person, AllowanceGroup $group): Balance
{
    $id = allowanceAccount($person, $group)->id;

    return app(Allowances::class)->balances([$id])[$id];
}

/** [available, reserved, used] for a person and group. */
function figures(Membership $person, AllowanceGroup $group): array
{
    $balance = balanceOf($person, $group);

    return [$balance->available, $balance->reserved, $balance->used];
}

/** Every allowance row and the audit count, unscoped, to prove a refused action changed nothing. */
function allowanceData(): string
{
    return json_encode([
        DB::table('allowance_entries')->orderBy('id')->get(),
        DB::table('allowance_accounts')->orderBy('id')->get(),
        DB::table('allowance_adjustment_requests')->orderBy('id')->get(),
        DB::table('allowance_rules')->orderBy('id')->get(),
        DB::table('allowance_groups')->orderBy('id')->get(),
        DB::table('audits')->count(),
    ]);
}

/** A client admin in the east branch (level 40) who may see their team and their allowances, and request changes. */
function allowanceAdmin(array $w): Membership
{
    $role = ClientRole::factory()->create(['name' => 'Allowance admin '.Str::random(4), 'level' => 40, 'permissions' => [P::VIEW_PEOPLE, P::VIEW_ALLOWANCES, P::REQUEST_ALLOWANCES]]);

    return clientMember($w['east'], $role);
}

/*
 * Payer split, approvals and order states (Task 12B).
 */

/** The stub order lines for allowances (12A) and the same lines as 12B reads them (13A builds the real ones). */
function useStubOrders(): void
{
    useStubOrderLines();
}
