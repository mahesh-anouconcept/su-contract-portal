<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractSnapshot;
use App\Enums\ContractPartName;
use Lunar\Admin\Models\Staff;

/**
 * The old "custom fields" block was a second field builder. A contract that still holds one gets its fields moved into a field group of
 * the same part as added fields, with the same keys, so checkout reads them as before (ContractSnapshot::customFields reads both). The
 * move goes through ContractParts::saveMany (the contract lock, the permission check, the rules and the audit rows of a normal edit), only
 * touches the draft side (a published version keeps its own copy of the block), and does nothing the second time.
 *
 * The target is, in order: a field group of the part that has no built-in block (such as Cost centre), the part's first ready-made field
 * group, the part's first field group, or a new field group named "Fields you added".
 */
final class RetiredCustomFields
{
    public const NEW_GROUP_NAME = 'Fields you added';

    public function __construct(private readonly ContractParts $parts, private readonly ContractBoards $boards) {}

    /** Does this contract still hold an old custom fields block? Reads only. */
    public function pending(): bool
    {
        foreach ($this->boards->stored() as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === ContractSnapshot::CUSTOM_FIELDS_BLOCK) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return int how many fields were moved
     */
    public function move(Staff $by): int
    {
        // The tokens are read before the parts, so a change made by someone else in between makes the save refuse rather than be overwritten.
        $tokens = [];

        foreach (ContractPartName::cases() as $name) {
            $tokens[$name->value] = $this->parts->token($name);
        }

        $changes = [];
        $moved = 0;
        $ref = 1;

        foreach ($this->boards->stored() as $part => $blocks) {
            $fields = [];
            $kept = [];

            foreach ($blocks as $block) {
                $block['type'] === ContractSnapshot::CUSTOM_FIELDS_BLOCK ? array_push($fields, ...array_values($block['data']['fields'] ?? [])) : $kept[] = $block;
            }

            if (count($kept) === count($blocks)) {
                continue;
            }

            $moved += count($fields);
            $changes[$part] = [$fields === [] ? $kept : $this->into($kept, $fields, $part, $ref), $tokens[$part]];
        }

        if ($changes === []) {
            return 0;
        }

        $this->parts->saveMany($changes, [], $by);

        return $moved;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function into(array $blocks, array $fields, string $part, int &$ref): array
    {
        $added = array_map(fn (array $field): array => [
            'key' => $field['key'] ?? null, 'label' => $field['label'], 'type' => $field['type'], 'required' => (bool) ($field['required'] ?? false),
            'filled_by' => $field['filled_by'], 'shows_on' => $field['shows_on'] ?? [], 'choices' => $field['choices'] ?? [],
        ], $fields);

        $at = $this->target($blocks);

        if ($at === null) {
            return [...$blocks, ['type' => BlueprintBlock::TYPE, 'key' => null, 'ref' => 'tmp:'.$ref++, 'data' => ['name' => self::NEW_GROUP_NAME, 'icon' => 'tag', 'fields' => $added]]];
        }

        $blocks[$at]['data']['fields'] = [...$blocks[$at]['data']['fields'], ...$added];

        return $blocks;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    private function target(array $blocks): ?int
    {
        $cards = array_filter($blocks, fn (array $block): bool => $block['type'] === BlueprintBlock::TYPE);
        $component = fn (array $block): ?array => ComponentCatalogue::find((string) ($block['data']['component'] ?? ''));

        foreach ([
            fn (array $block): bool => $component($block) !== null && $component($block)['block'] === null,
            fn (array $block): bool => $component($block) !== null,
            fn (array $block): bool => true,
        ] as $wanted) {
            foreach ($cards as $at => $block) {
                if ($wanted($block)) {
                    return $at;
                }
            }
        }

        return null;
    }
}
