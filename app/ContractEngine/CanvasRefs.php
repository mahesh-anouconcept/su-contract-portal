<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;
use Illuminate\Support\Str;

/**
 * Temporary references for new cards and fields (`tmp:<n>`) in one ContractParts::saveMany() call.
 * The registry mints a block's or field's key during the save, and refuses any key the part does not
 * hold, so the caller cannot name a new key beforehand. A new card or field therefore carries
 * `ref: "tmp:<n>"` and no key, and `from`, `vary_by` and the layout name the same reference. Under
 * the lock, mint() gives each reference a fresh ULID and strips `ref`, and rewrite() swaps the
 * references for those keys. An undefined or doubly defined reference is refused. A `ref` never
 * reaches storage, a snapshot or the audit.
 */
final class CanvasRefs
{
    public const MAX = 500;

    private const PATTERN = '/^tmp:([1-9][0-9]{0,2})$/';

    /**
     * Single-part save() takes no references.
     *
     * @throws ContractRulesRefused
     */
    public static function refuse(mixed $blocks): void
    {
        foreach (self::cards($blocks) as $block) {
            if (array_key_exists('ref', $block) || self::isRef($block['key'] ?? null)) {
                throw new ContractRulesRefused('A temporary reference can only be used when several parts are saved together.');
            }

            foreach (self::fields($block) as $field) {
                if (array_key_exists('ref', $field) || self::isRef($field['key'] ?? null) || array_filter(self::targets($field), self::isRef(...)) !== []) {
                    throw new ContractRulesRefused('A temporary reference can only be used when several parts are saved together.');
                }
            }
        }
    }

    /**
     * Gives every card and field that carries a reference a fresh key, and strips the reference.
     *
     * @param  array<string, string>  $map  reference => minted key, shared by every part of the call
     * @param  list<string>  $issued  every key minted for this part
     *
     * @throws ContractRulesRefused
     */
    public static function mint(mixed $blocks, array &$map, array &$issued): mixed
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return $blocks;
        }

        foreach ($blocks as $index => $block) {
            if (! is_array($block)) {
                continue;
            }

            $blocks[$index] = self::define($block, $map, $issued);

            if (($block['type'] ?? null) !== BlueprintBlock::TYPE || ! is_array($block['data']['fields'] ?? null) || ! array_is_list($block['data']['fields'])) {
                continue;
            }

            foreach ($block['data']['fields'] as $row => $field) {
                if (is_array($field)) {
                    $blocks[$index]['data']['fields'][$row] = self::define($field, $map, $issued);
                }
            }
        }

        return $blocks;
    }

    /**
     * Swaps every reference in `from` and `vary_by` for its minted key.
     *
     * @param  array<string, string>  $map
     *
     * @throws ContractRulesRefused
     */
    public static function rewrite(mixed $blocks, array $map): mixed
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return $blocks;
        }

        foreach ($blocks as $index => $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== BlueprintBlock::TYPE || ! is_array($block['data']['fields'] ?? null) || ! array_is_list($block['data']['fields'])) {
                continue;
            }

            foreach ($block['data']['fields'] as $row => $field) {
                foreach (['from', 'vary_by'] as $answer) {
                    foreach (['block', 'field'] as $part) {
                        if (is_array($field) && is_array($field[$answer] ?? null) && isset($field[$answer][$part])) {
                            $blocks[$index]['data']['fields'][$row][$answer][$part] = self::resolve($field[$answer][$part], $map);
                        }
                    }
                }
            }
        }

        return $blocks;
    }

    /**
     * A key, or a reference swapped for its minted key.
     *
     * @param  array<string, string>  $map
     *
     * @throws ContractRulesRefused
     */
    public static function resolve(mixed $value, array $map): mixed
    {
        if (! is_string($value) || ! Str::startsWith($value, 'tmp:')) {
            return $value;
        }

        return $map[$value] ?? throw new ContractRulesRefused('A new card or field is used before it is defined.');
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $map
     * @param  list<string>  $issued
     * @return array<string, mixed>
     *
     * @throws ContractRulesRefused
     */
    private static function define(array $item, array &$map, array &$issued): array
    {
        if (! array_key_exists('ref', $item)) {
            return $item;
        }

        $ref = $item['ref'];
        $number = is_string($ref) && preg_match(self::PATTERN, $ref, $found) === 1 ? (int) $found[1] : 0;

        if ($number < 1 || $number > self::MAX) {
            throw new ContractRulesRefused('A temporary reference must be tmp: followed by a number from 1 to '.self::MAX.'.');
        }

        if (($item['key'] ?? null) !== null && $item['key'] !== '') {
            throw new ContractRulesRefused('A new card or field can’t come with a key.');
        }

        if (isset($map[$ref])) {
            throw new ContractRulesRefused('Each new card or field needs its own temporary reference.');
        }

        unset($item['ref']);
        $item['key'] = $map[$ref] = (string) Str::ulid();
        $issued[] = $item['key'];

        return $item;
    }

    private static function isRef(mixed $value): bool
    {
        return is_string($value) && Str::startsWith($value, 'tmp:');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function cards(mixed $blocks): array
    {
        return is_array($blocks) && array_is_list($blocks) ? array_values(array_filter($blocks, 'is_array')) : [];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return list<array<string, mixed>>
     */
    private static function fields(array $block): array
    {
        $fields = ($block['type'] ?? null) === BlueprintBlock::TYPE ? ($block['data']['fields'] ?? null) : null;

        return is_array($fields) && array_is_list($fields) ? array_values(array_filter($fields, 'is_array')) : [];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private static function targets(array $field): array
    {
        $values = [];

        foreach (['from', 'vary_by'] as $answer) {
            foreach (is_array($field[$answer] ?? null) ? $field[$answer] : [] as $value) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
