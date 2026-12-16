<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\Models\AllowanceRule;

/**
 * Do the Allowance card and the real allowance rules say the same thing? The card's "Items per year" answer (`vary_by`) is only a
 * draft answer: the amounts live in `allowance_rules`, saved in Allowance set-up, and stay there. At publish the two must agree:
 * - "Same for everyone": no rule may set a dimension;
 * - "Different for each X": no rule may set another dimension, and a rule's X value must be one of that list's choices (a choice with
 *   no rule is fine; an empty list has no choices to check);
 * - "Set in Allowance set-up" (two dimensions or more): no dimension check, only the "value is a choice" check for each list that has choices.
 * With no stored Allowance card there is nothing to check, so existing contracts publish as they do today.
 *
 * @phpstan-import-type Blocks from \App\ContractEngine\ContractSettings
 */
final class AllowanceDrift
{
    private const LABELS = ['department' => 'department', 'employment_type' => 'employment type', 'job_role' => 'job title', 'account_id' => 'site'];

    /**
     * @param  array<string, Blocks>  $parts
     * @return list<string> plain reasons; empty when the card and the rules agree
     */
    public static function problems(array $parts): array
    {
        $cards = [];
        $engineData = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                $engineData[$block['type']] ??= $block['data'];

                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[$block['key']] = $block;
                }
            }
        }

        $field = null;

        foreach ($cards as $card) {
            if (($card['data']['component'] ?? null) === 'allowance') {
                $field = self::fieldWhere($card['data']['fields'], fn (array $candidate): bool => ($candidate['engine'] ?? null) === 'items_per_year');

                break;
            }
        }

        if ($field === null) {
            return [];
        }

        $rules = AllowanceRule::query()->get(['department', 'employment_type', 'job_role', 'account_id']);
        $vary = $field['vary_by'] ?? null;
        $problems = [];

        if ($vary === null) {
            foreach (array_keys(self::LABELS) as $dimension) {
                if ($rules->contains(fn (AllowanceRule $rule): bool => $rule->getAttribute($dimension) !== null)) {
                    $problems[] = 'Allowance is the same for everyone, but Allowance set-up has amounts for each '.self::LABELS[$dimension].'. Change one of them.';
                }
            }

            return $problems;
        }

        $only = null;

        if (! isset($vary['set_in'])) {
            $target = $cards[$vary['block']] ?? null;
            $targetField = self::fieldWhere($target['data']['fields'] ?? [], fn (array $candidate): bool => $candidate['key'] === $vary['field']);
            $only = $target === null || $targetField === null ? null : ComponentCatalogue::dimensionOf($target['data']['component'] ?? null, $targetField['engine'] ?? null);

            if ($only === null) {
                return [];
            }

            foreach (array_diff(array_keys(self::LABELS), [$only]) as $other) {
                if ($rules->contains(fn (AllowanceRule $rule): bool => $rule->getAttribute($other) !== null)) {
                    $problems[] = 'Allowance is different for each '.self::LABELS[$only].', but Allowance set-up has amounts for each '.self::LABELS[$other].'. Change one of them.';
                }
            }
        }

        foreach (array_filter(array_keys(self::LABELS), fn (string $dimension): bool => $dimension !== 'account_id' && ($only === null || $dimension === $only)) as $dimension) {
            $choices = self::choices($dimension, $engineData);

            if ($choices === []) {
                continue;
            }

            foreach ($rules->pluck($dimension)->filter()->unique() as $value) {
                if (! in_array(mb_strtolower((string) $value), array_map('mb_strtolower', $choices), true)) {
                    $problems[] = 'Allowance set-up has an amount for '.self::LABELS[$dimension]." “{$value}”, which isn’t one of the choices on the Staff details card. Change one of them.";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  callable(array<string, mixed>): bool  $match
     * @return array<string, mixed>|null
     */
    private static function fieldWhere(array $fields, callable $match): ?array
    {
        foreach ($fields as $field) {
            if ($match($field)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The choices a rule dimension's list holds (the Staff details block's list).
     *
     * @param  array<string, array<string, mixed>>  $engineData  the first engine block of each type
     * @return list<string>
     */
    private static function choices(string $dimension, array $engineData): array
    {
        $key = array_search($dimension, ComponentCatalogue::ALLOWANCE_DIMENSIONS, true);

        if (! is_string($key)) {
            return [];
        }

        [$component, $engine] = explode('.', $key);
        $sync = ComponentCatalogue::engineFields($component)[$engine]['sync'] ?? null;
        $held = $sync === null ? null : ($engineData[ComponentCatalogue::find($component)['block'] ?? ''][$sync] ?? null);

        return is_array($held) ? array_values(array_filter($held, 'is_string')) : [];
    }
}
