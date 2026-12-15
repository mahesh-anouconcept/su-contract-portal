<?php

use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;

/*
 * B4a decision 8: publishing freezes each block's cleaned data, not whatever was stored. A hand-written
 * "36" in the stored part becomes the integer 36 in the version, windows included, so the engine never
 * reads a string where it expects a number.
 */

it('freezes the normalised block data, not the raw stored data', function () {
    $contract = Contract::factory()->create(['status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($contract);
    $by = builderStaff();
    completeContract($by);

    $blocks = json_decode((string) DB::table('contract_parts')->where('part', 'ordering')->value('blocks'), true);
    $blocks = array_map(fn (array $block): array => $block['type'] === 'who_can_order' ? [...$block, 'data' => [...$block['data'], 'order_edit_hours' => '36']] : $block, $blocks);
    DB::table('contract_parts')->where('part', 'ordering')->update(['blocks' => json_encode($blocks)]);

    ensurePublishable();
    $version = asStaff($by, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken()));
    $block = collect($version->snapshot['parts']['ordering'])->firstWhere('type', 'who_can_order');

    expect($block['data']['order_edit_hours'])->toBe(36)
        ->and($version->snapshot['windows']['order_edit_hours'])->toBe(36);
});
