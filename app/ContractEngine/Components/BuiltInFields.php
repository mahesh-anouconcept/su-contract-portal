<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\ContractRulesRefused;
use App\Models\AllowanceRule;
use App\Models\ContractPart;

/**
 * What a contract may change on a built-in field, as Strapi lets you on its built-in User fields (plan 1b and 2): rename it, hide it, require it
 * and give it a help tip. It never deletes one or changes its type. The four settings are stored on the card's field (`label`, `hidden`,
 * `required`, `tip`), so they ride the same save path as every other Structure edit (locked, stale-checked, audited) and the same snapshot.
 *
 * - Hide: the field is not asked, not checked and not shown (Details, the Person record, the People import, Go live). Only fields the
 *   catalogue marks `hideable` can be hidden: every other one is read by the engine, which cannot run without it. A field the contract's
 *   allowance rules or "different for each" answers still use cannot be hidden either.
 * - Require: only a field the engine lets stay empty (`optional`). A required field must have a value for the step to be Done and for Go live.
 *   A hidden field is never required.
 * - Help tip: plain text of up to 300 characters, always printed escaped.
 */
final class BuiltInFields
{
    public const TIP_MAX = 300;

    public const ALWAYS_REQUIRED = 'The portal always needs a value in this field, so it is always required.';

    public const ESSENTIAL = 'The portal needs this field to run the contract, so it can’t be hidden.';

    /**
     * The settings of every built-in field in these blocks, by `component.engine`.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return array<string, array{label: string, original: string, hidden: bool, required: bool, tip: string|null}>
     */
    public static function in(array $blocks): array
    {
        $settings = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) !== BlueprintBlock::TYPE || ! isset($block['data']['component'])) {
                continue;
            }

            $component = (string) $block['data']['component'];
            $built = ComponentCatalogue::engineFields($component);

            foreach ((array) ($block['data']['fields'] ?? []) as $field) {
                $engine = $field['engine'] ?? null;

                if (! is_string($engine) || ! isset($built[$engine])) {
                    continue;
                }

                $hidden = ($field['hidden'] ?? false) === true && self::hideable($component, $engine);
                $settings["{$component}.{$engine}"] = [
                    'label' => (string) ($field['label'] ?? $built[$engine]['label']),
                    'original' => $built[$engine]['label'],
                    'hidden' => $hidden,
                    'required' => ! $hidden && ($built[$engine]['optional'] ?? false) && ($field['required'] ?? false) === true,
                    'tip' => is_string($field['tip'] ?? null) && $field['tip'] !== '' ? $field['tip'] : null,
                ];
            }
        }

        return $settings;
    }

    /**
     * The settings of the built-in fields of the contract in context (its stored side, which is the draft of a live contract).
     *
     * @return array<string, array{label: string, original: string, hidden: bool, required: bool, tip: string|null}>
     */
    public static function forContract(): array
    {
        $blocks = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ((array) $part->blocks as $block) {
                $blocks[] = $block;
            }
        }

        return self::in($blocks);
    }

    public static function hideable(?string $component, ?string $engine): bool
    {
        return $component !== null && $engine !== null && (ComponentCatalogue::engineFields($component)[$engine]['hideable'] ?? false) === true;
    }

    /** True when the engine lets this field stay empty, so a contract may require it. */
    public static function optional(?string $component, ?string $engine): bool
    {
        return $component !== null && $engine !== null && (ComponentCatalogue::engineFields($component)[$engine]['optional'] ?? false) === true;
    }

    /** Why a built-in field cannot be switched between required and optional, or null when it can. */
    public static function requireReason(?string $component, ?string $engine): ?string
    {
        return self::optional($component, $engine) ? null : self::ALWAYS_REQUIRED;
    }

    /** The name of the Details input that holds this field's value. */
    public static function formKey(string $component, string $engine): string
    {
        return ComponentCatalogue::engineFields($component)[$engine]['form'] ?? $engine;
    }

    /** Why a field cannot be hidden, or null when it can. */
    public static function hideReason(?string $component, ?string $engine): ?string
    {
        return self::hideable($component, $engine) ? null : self::ESSENTIAL;
    }

    /**
     * Applies what the dialog sent to a built-in field. Only the keys the dialog sent change; its name and type never do.
     *
     * @param  array<string, mixed>  $field  the stored field
     * @param  array<string, mixed>  $input
     * @param  array<string, list<array<string, mixed>>>  $parts  every part of the contract, to find what still uses the field
     * @return array<string, mixed>
     *
     * @throws ContractRulesRefused
     */
    public static function apply(array $field, array $input, string $component, array $parts): array
    {
        $engine = (string) $field['engine'];
        $built = ComponentCatalogue::engineFields($component)[$engine] ?? null;

        if ($built === null) {
            return $field;
        }

        if (array_key_exists('label', $input)) {
            $label = trim((string) $input['label']);

            if (mb_strlen($label) > 60) {
                throw new ContractRulesRefused('Give the field a name of up to 60 characters.');
            }

            $field['label'] = $label === '' ? $built['label'] : $label;
        }

        if (array_key_exists('tip', $input)) {
            $tip = trim((string) $input['tip']);

            if (mb_strlen($tip) > self::TIP_MAX || preg_match('/\p{Cc}/u', str_replace(["\r", "\n"], ' ', $tip)) === 1) {
                throw new ContractRulesRefused('A help tip is plain text of up to '.self::TIP_MAX.' characters.');
            }

            unset($field['tip']);
            $tip === '' || $field['tip'] = $tip;
        }

        if (array_key_exists('hidden', $input)) {
            if (filter_var($input['hidden'], FILTER_VALIDATE_BOOLEAN)) {
                $why = self::hideReason($component, $engine) ?? self::stillUsed($parts, $component, $engine);

                if ($why !== null) {
                    throw new ContractRulesRefused("“{$field['label']}” can’t be hidden. {$why}");
                }

                $field['hidden'] = true;
            } else {
                unset($field['hidden']);
            }
        }

        if (array_key_exists('required', $input) && self::optional($component, $engine)) {
            $field['required'] = filter_var($input['required'], FILTER_VALIDATE_BOOLEAN);
        }

        return $field;
    }

    /**
     * What the contract still does with the field, or null: another field is "different for each" of it, or an allowance rule matches on it.
     *
     * @param  array<string, list<array<string, mixed>>>  $parts
     */
    private static function stillUsed(array $parts, string $component, string $engine): ?string
    {
        $dimension = ComponentCatalogue::dimensionOf($component, $engine);

        if ($dimension === null) {
            return null;
        }

        $cardKey = null;

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                if (($block['data']['component'] ?? null) === $component) {
                    $cardKey = $block['key'] ?? null;
                }
            }
        }

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                foreach ((array) ($block['data']['fields'] ?? []) as $other) {
                    $vary = $other['vary_by'] ?? null;

                    if (is_array($vary) && $cardKey !== null && ($vary['block'] ?? null) === $cardKey && self::engineOf($parts, $cardKey, (string) ($vary['field'] ?? '')) === $engine) {
                        return "“{$other['label']}” is different for each of them. Change that first.";
                    }
                }
            }
        }

        if (in_array($dimension, AllowanceRule::DIMENSIONS, true) && AllowanceRule::query()->whereNotNull($dimension)->exists()) {
            return 'An allowance rule uses it. Change the rule first.';
        }

        return null;
    }

    /** @param  array<string, list<array<string, mixed>>>  $parts */
    private static function engineOf(array $parts, string $cardKey, string $fieldKey): ?string
    {
        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                if (($block['key'] ?? null) === $cardKey) {
                    foreach ((array) ($block['data']['fields'] ?? []) as $field) {
                        if (($field['key'] ?? null) === $fieldKey) {
                            return $field['engine'] ?? null;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * The built-in fields a contract made required but left empty, in the words of Go live: the field group and the field.
     *
     * @param  list<array<string, mixed>>  $blocks  the blocks of one part
     * @return list<array{group: string, text: string}>
     */
    public static function missing(array $blocks): array
    {
        $missing = [];
        $settings = self::in($blocks);

        foreach ($blocks as $card) {
            $component = $card['data']['component'] ?? null;
            $definition = ComponentCatalogue::find(is_string($component) ? $component : null);

            if (($card['type'] ?? null) !== BlueprintBlock::TYPE || $definition === null || $definition['block'] === null) {
                continue;
            }

            $engine = collect($blocks)->firstWhere('type', $definition['block']);

            if ($engine === null) {
                continue;
            }

            foreach ($definition['fields'] as $builtIn) {
                $key = $builtIn['key'];
                $set = $settings["{$component}.{$key}"] ?? null;

                if ($set === null || ! $set['required']) {
                    continue;
                }

                $value = $engine['data'][self::formKey($component, $key)] ?? null;

                if ($value === null || $value === '' || $value === []) {
                    $missing[] = ['group' => $definition['label'], 'text' => 'fill in '.$set['label']];
                }
            }
        }

        return $missing;
    }

    /**
     * Tidies a stored field's two settings for a field that is built in; used by the block and the snapshot.
     *
     * @param  array<string, mixed>  $field
     * @return array{hidden?: true, tip?: string}
     */
    public static function tidy(array $field): array
    {
        $tidy = [];

        if (($field['engine'] ?? null) !== null && ($field['hidden'] ?? false) === true) {
            $tidy['hidden'] = true;
        }

        if (($field['engine'] ?? null) !== null && is_string($field['tip'] ?? null) && $field['tip'] !== '') {
            $tidy['tip'] = $field['tip'];
        }

        return $tidy;
    }
}
