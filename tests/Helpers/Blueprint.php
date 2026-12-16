<?php

use App\Auth\StepUp;
use App\ContractEngine\BlueprintEditing;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Cache;
use Lunar\Admin\Models\Staff;

/**
 * A text field of a blueprint block, as the Blueprint screen sends it. Keys are left out: the server issues them.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function bpField(string $label = 'Cost centre', string $type = 'text', array $extra = []): array
{
    return ['label' => $label, 'type' => $type, 'required' => false, 'filled_by' => 'orderer', 'shows_on' => ['order_form'], ...$extra];
}

/**
 * A pick list whose choices come from another card's field ("From another component › field").
 *
 * @return array<string, mixed>
 */
function bpFrom(string $label, string $block, string $field): array
{
    return bpField($label, 'choice', ['from' => ['block' => $block, 'field' => $field]]);
}

/**
 * A number (or any type that can vary) that is different for each choice of another card's pick list.
 *
 * @return array<string, mixed>
 */
function bpVary(string $label, string $block, string $field, string $type = 'number'): array
{
    return bpField($label, $type, ['vary_by' => ['block' => $block, 'field' => $field]]);
}

/**
 * A pick list with typed choices: what an answer can point at.
 *
 * @param  list<string>  $choices
 * @return array<string, mixed>
 */
function bpList(string $label = 'Site code', array $choices = ['A', 'B']): array
{
    return bpField($label, 'choice', ['choices' => $choices]);
}

/**
 * A blueprint block entry for a part's block list.
 *
 * @param  list<array<string, mixed>>|null  $fields
 * @return array{type: string, key: string|null, data: array<string, mixed>}
 */
function bpBlock(string $name = 'Cost centre', ?array $fields = null, ?string $key = null): array
{
    return ['type' => 'blueprint_block', 'key' => $key, 'data' => ['name' => $name, 'icon' => 'tag', 'fields' => $fields ?? [bpField($name)]]];
}

/**
 * Saves a part of the current contract the way the Blueprint screen does (blueprint: true).
 *
 * @param  array<mixed>  $blocks
 */
function saveBlueprintPart(string $part, array $blocks, Staff $by, ?string $loaded = null): ContractPart
{
    $name = ContractPartName::from($part);

    return asStaff($by, fn () => app(ContractParts::class)->save($name, $blocks, $by, $loaded ?? app(ContractParts::class)->token($name), blueprint: true));
}

/**
 * Adds one blueprint block to a part, keeping what the part already holds. Returns the block as stored.
 *
 * @param  list<array<string, mixed>>|null  $fields
 * @return array{type: string, key: string, data: array<string, mixed>}
 */
function addBlueprintBlock(string $part, string $name, ?array $fields, Staff $by): array
{
    $stored = ContractPart::query()->where('part', $part)->first()?->blocks ?? [];
    $saved = saveBlueprintPart($part, [...$stored, bpBlock($name, $fields)], $by);

    return collect($saved->blocks)->last();
}

/**
 * Places a ready-made card on the canvas the way the canvas does: the card, and its engine block when the part has none yet.
 * Returns the card as stored.
 *
 * @return array{type: string, key: string, data: array<string, mixed>}
 */
function addComponent(string $component, Staff $by): array
{
    $definition = ComponentCatalogue::find($component);
    $part = $definition['part']->value;
    $stored = ContractPart::query()->where('part', $part)->first()?->blocks ?? [];
    $engine = ComponentCatalogue::engineBlock($component);
    $hasEngine = $engine === null || collect($stored)->contains(fn (array $block): bool => $block['type'] === $engine['type']);
    $saved = saveBlueprintPart($part, [...$stored, ...($hasEngine ? [] : [$engine]), ComponentCatalogue::card($component)], $by);

    return collect($saved->blocks)->last();
}

/**
 * A field of a stored card, found by its label.
 *
 * @param  array<string, mixed>  $card
 * @return array<string, mixed>
 */
function cardField(array $card, string $label): array
{
    return collect($card['data']['fields'])->firstWhere('label', $label);
}

/**
 * The stored card, as stored now.
 *
 * @return array{type: string, key: string, data: array<string, mixed>}
 */
function storedCard(string $part, string $key): array
{
    return collect(ContractPart::query()->where('part', $part)->sole()->blocks)->firstWhere('key', $key);
}

/**
 * Saves several parts and the layout in one call, as the canvas does. Each part's token is the one the screen loaded: now, unless given.
 *
 * @param  array<string, mixed>  $blocksByPart  part name => blocks
 * @param  array<mixed>  $layout
 * @param  array<string, string>  $tokens  part name => a token to send instead (a stale one)
 * @return array<string, ContractPart>
 */
function saveManyParts(array $blocksByPart, array $layout, Staff $by, array $tokens = []): array
{
    $changes = [];

    foreach ($blocksByPart as $part => $blocks) {
        $changes[$part] = [$blocks, $tokens[$part] ?? app(ContractParts::class)->token(ContractPartName::from($part))];
    }

    return asStaff($by, fn () => app(ContractParts::class)->saveMany($changes, $layout, $by));
}

/**
 * Opens a blueprint editing session for the staff member on a contract (the current one unless given), without a code: it stores the same
 * grant StepUp::confirm() stores, for this session. The real code path is tested in BlueprintEditingTest.
 */
function unlockBlueprint(Staff $by, ?int $contractId = null, int $seconds = 900): void
{
    $key = (new ReflectionMethod(StepUp::class, 'grantKey'))->invoke(app(StepUp::class), 'staff', $by, BlueprintEditing::ACTION, (string) ($contractId ?? app(ContractContext::class)->id()));
    Cache::put($key, true, $seconds);
}

/**
 * Runs the callback with the test helpers' automatic editing grant switched off, so a write must be refused for want of a grant.
 */
function withoutBlueprintGrant(Closure $callback): mixed
{
    $GLOBALS['blueprint_no_auto_grant'] = true;

    try {
        return $callback();
    } finally {
        unset($GLOBALS['blueprint_no_auto_grant']);
    }
}

/** The helpers that sign staff in grant an editing session to staff who hold the permission, as the person would after entering a code. */
function autoUnlockBlueprint(Staff $by): void
{
    if (isset($GLOBALS['blueprint_no_auto_grant']) || ! app(ContractContext::class)->has() || ! $by->can(BlueprintEditing::PERMISSION)) {
        return;
    }

    unlockBlueprint($by);
}
