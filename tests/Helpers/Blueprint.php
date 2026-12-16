<?php

use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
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
