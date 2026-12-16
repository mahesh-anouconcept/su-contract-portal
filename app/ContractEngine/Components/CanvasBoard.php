<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\CanvasLayout;

/**
 * What the canvas shows: one plain array for the screen, worked out from the stored parts, the cards derived for a contract saved
 * before BP2 (DerivedCards), and where the cards sit. Nothing here writes. A card or field is named by its key, or by its `tmp:<n>`
 * reference while it is only derived. Labels and choices are data; the screen shows them as text only.
 *
 * @phpstan-import-type Blocks from ComponentCatalogue
 */
final class CanvasBoard
{
    /** The six field types people see, in the order of the palette: key, name, swatch text, swatch colour. */
    public const TYPES = [
        ['text', 'Text', 'Ab', '#4f46e5'],
        ['choice', 'Pick list', '☰', '#0891b2'],
        ['number', 'Number', '123', '#d97706'],
        ['money', 'Money', '$', '#16a34a'],
        ['date', 'Date', '📅', '#db2777'],
        ['yes_no', 'Yes or no', '✓', '#7c3aed'],
    ];

    /**
     * @param  array<string, Blocks>  $parts  part name => the part's blocks, derived cards already added
     * @param  array<string, array{x: int, y: int}>  $positions  card id => position (stored keys and derived references)
     * @return array<string, mixed>
     */
    public static function build(array $parts, array $positions, bool $canEdit, bool $canUndo): array
    {
        $cards = [];

        foreach ($parts as $part => $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[] = ['part' => (string) $part, 'block' => $block, 'siblings' => $blocks];
                }
            }
        }

        $slots = CanvasLayout::freeSlots($positions, count($cards));
        $out = [];

        foreach ($cards as $card) {
            $id = self::idOf($card['block']);
            $position = $positions[$id] ?? array_shift($slots);
            $out[] = self::card($card['block'], $card['siblings'], $position, $card['part']);
        }

        return [
            'cards' => $out,
            'palette' => self::palette($cards),
            'types' => array_map(fn (array $type): array => ['key' => $type[0], 'name' => $type[1], 'icon' => $type[2], 'color' => $type[3]], self::TYPES),
            'canEdit' => $canEdit,
            'canUndo' => $canUndo,
        ];
    }

    /**
     * The id of a card or field: its key, or its reference while it is only derived.
     *
     * @param  array<string, mixed>  $item
     */
    public static function idOf(array $item): string
    {
        return (string) (($item['key'] ?? null) ?: ($item['ref'] ?? ''));
    }

    /**
     * The type a person sees for a stored field.
     *
     * @param  array<string, mixed>  $field
     */
    public static function typeOf(array $field): string
    {
        return $field['type'] === 'number' && ($field['unit'] ?? null) === BlueprintBlock::MONEY_UNIT ? 'money' : (string) $field['type'];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Blocks  $siblings
     * @param  array{x: int, y: int}  $position
     * @return array<string, mixed>
     */
    private static function card(array $block, array $siblings, array $position, string $part): array
    {
        $component = $block['data']['component'] ?? null;
        $definition = ComponentCatalogue::find($component);
        $built = ComponentCatalogue::engineFields($component);
        $engineData = [];

        foreach ($siblings as $sibling) {
            if ($definition !== null && $sibling['type'] === $definition['block']) {
                $engineData = $sibling['data'];
            }
        }

        $fields = [];

        foreach ($block['data']['fields'] as $field) {
            $engine = $field['engine'] ?? null;
            $setting = $engine === null ? null : ($built[$engine] ?? null);
            $choices = $setting !== null && isset($setting['sync']) ? (array) ($engineData[$setting['sync']] ?? []) : (array) ($field['choices'] ?? []);

            if ($setting !== null && ! isset($setting['sync'])) {
                $choices = $setting['choices'] ?? $choices;
            }

            $vary = $field['vary_by'] ?? null;
            $fields[] = [
                'id' => self::idOf($field),
                'label' => (string) $field['label'],
                'type' => self::typeOf($field),
                'own' => ($field['own'] ?? false) === true,
                'engine' => $engine !== null,
                'list' => ComponentCatalogue::isList($component, $engine),
                'dimension' => ComponentCatalogue::dimensionOf($component, $engine) !== null,
                'varyOnly' => $setting !== null && isset($setting['varies_by']),
                'fixed' => $setting !== null && ! isset($setting['sync']) && ($field['type'] ?? null) === 'choice',
                'choices' => array_values($choices),
                'from' => isset($field['from']) ? ['card' => $field['from']['block'], 'field' => $field['from']['field']] : null,
                'vary' => is_array($vary) && isset($vary['block']) ? ['card' => $vary['block'], 'field' => $vary['field']] : null,
                'varySetIn' => is_array($vary) && isset($vary['set_in']),
            ];
        }

        return [
            'id' => self::idOf($block),
            'name' => (string) $block['data']['name'],
            'part' => $part,
            'component' => $component,
            'derived' => ($block['key'] ?? null) === null,
            'locked' => $definition !== null && $definition['required'],
            'settings' => $definition !== null && $definition['block'] !== null,
            'changed' => array_filter($fields, fn (array $field): bool => $field['own']) !== [],
            'x' => $position['x'],
            'y' => $position['y'],
            'fields' => $fields,
        ];
    }

    /**
     * @param  list<array{part: string, block: array<string, mixed>, siblings: Blocks}>  $cards
     * @return list<array<string, mixed>>
     */
    private static function palette(array $cards): array
    {
        $placed = [];

        foreach ($cards as $card) {
            $placed[(string) ($card['block']['data']['component'] ?? '')] = true;
        }

        $hasBlock = [];

        foreach ($cards as $card) {
            foreach ($card['siblings'] as $sibling) {
                $hasBlock[$sibling['type']] = true;
            }
        }

        $items = [];

        foreach (ComponentCatalogue::all() as $key => $component) {
            $fields = count(array_filter($component['fields'], fn (array $field): bool => ($field['reserved'] ?? false) !== true)) + count($component['starter'] ?? []);
            $needsSetup = $component['placeable'] && $component['defaults'] === null && $component['block'] !== null && ! isset($hasBlock[$component['block']]);

            $items[] = [
                'key' => $key,
                'label' => $component['label'],
                'count' => $fields,
                'placed' => isset($placed[$key]),
                'disabled' => ! $component['placeable'] || $needsSetup,
                'hint' => ! $component['placeable'] ? 'Coming later' : ($needsSetup ? 'Needs set-up first' : ''),
            ];
        }

        return $items;
    }
}
