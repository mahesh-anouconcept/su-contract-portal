<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\CanvasLayout;
use Illuminate\Support\Str;

/**
 * What the Contract builder page shows: one plain array for the screen, worked out from the stored parts, the cards derived for a
 * contract saved before BP2 (DerivedCards), and the order of the components. Nothing here writes. A card or field is named by its key,
 * or by its `tmp:<n>` reference while it is only derived. Labels and choices are data; the screen shows them as text only.
 *
 * @phpstan-import-type Blocks from ComponentCatalogue
 */
final class CanvasBoard
{
    /**
     * The field types of the type grid, in the owner-approved mock's order: key, name, what it holds, colour.
     * The page shows each with its heroicon (resources/views/filament/staff/builder/type-icon.blade.php).
     */
    public const TYPES = [
        ['text', 'Text', 'A short line of text', '#328048'],
        ['long_text', 'Long text', 'Several lines of text', '#328048'],
        ['phone', 'Phone', 'An Australian phone number', '#d02b20'],
        ['file', 'File upload', 'Documents or images, with allowed types and size', '#9736e8'],
        ['colour', 'Colour', 'A colour', '#d9822f'],
        ['choice', 'Pick list', 'Choices: pick one or several', '#7b79ff'],
        ['number', 'Number', 'Whole or decimal numbers', '#d02b20'],
        ['money', 'Money', 'A dollar amount', '#328048'],
        ['date', 'Date', 'A date', '#d9822f'],
        ['yes_no', 'Yes or no', 'A tick box', '#328048'],
        ['email', 'Email', 'An email address', '#d02b20'],
        ['relation', 'Relation', 'Links to another component', '#4945ff'],
        ['component', 'Component', 'A group of fields you can reuse', '#666687'],
    ];

    /**
     * @param  array<string, Blocks>  $parts  part name => the part's blocks, derived cards already added
     * @param  array<string, array{x: int, y: int}>  $positions  card id => order (`y`), for stored keys and derived references
     * @param  list<array<string, mixed>>  $library  what the "Add a component" grid may offer (ComponentLibrary::all())
     * @return array<string, mixed>
     */
    public static function build(array $parts, array $positions, bool $canEdit, array $library = []): array
    {
        $cards = [];

        foreach ($parts as $part => $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[] = ['part' => (string) $part, 'block' => $block, 'siblings' => $blocks];
                }
            }
        }

        $orders = self::orders($parts, $positions);
        $out = [];

        foreach ($cards as $at => $card) {
            $out[] = ['order' => $orders[self::idOf($card['block'])], 'at' => $at, 'card' => self::card($card['block'], $card['siblings'], $card['part'])];
        }

        usort($out, fn (array $a, array $b): int => [$a['order'], $a['at']] <=> [$b['order'], $b['at']]);

        return [
            'cards' => self::nest(array_column($out, 'card')),
            'library' => self::library($cards, $library),
            'types' => array_map(fn (array $type): array => ['key' => $type[0], 'name' => $type[1], 'about' => $type[2], 'color' => $type[3]], self::TYPES),
            'canEdit' => $canEdit,
        ];
    }

    /**
     * A card that sits inside another (Sites inside People and places) follows it straight after, with `within` naming it, so the two read
     * as one section. With no such card on the contract it stands on its own.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    private static function nest(array $cards): array
    {
        $idOf = [];

        foreach ($cards as $card) {
            $card['component'] === null || $idOf[$card['component']] ??= $card['id'];
        }

        $inner = [];
        $top = [];

        foreach ($cards as $card) {
            $parent = $idOf[ComponentCatalogue::within($card['component']) ?? ''] ?? null;
            $card['within'] = $parent;
            $parent === null ? $top[] = $card : $inner[$parent][] = $card;
        }

        $out = [];

        foreach ($top as $card) {
            $out[] = $card;
            array_push($out, ...($inner[$card['id']] ?? []));
        }

        return $out;
    }

    /**
     * The order of every card of a contract: the stored one, or (for a card nothing is stored for) its place by stage.
     *
     * @param  array<string, Blocks>  $parts
     * @param  array<string, array{x: int, y: int}>  $positions
     * @return array<string, int> card id => order
     */
    public static function orders(array $parts, array $positions): array
    {
        $orders = [];
        $at = 0;

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $id = self::idOf($block);
                    $stage = ComponentCatalogue::stageOf($block['data']['component'] ?? null);
                    $orders[$id] = $positions[$id]['y'] ?? CanvasLayout::defaultOrder(ComponentCatalogue::stageRank($stage), $at);
                    $at++;
                }
            }
        }

        return $orders;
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
     * @return array<string, mixed>
     */
    private static function card(array $block, array $siblings, string $part): array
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
                'pickable' => ComponentCatalogue::isPickSource($component, $engine, self::typeOf($field)),
                'varyOnly' => $setting !== null && isset($setting['varies_by']),
                'fixed' => $setting !== null && ! isset($setting['sync']) && ($field['type'] ?? null) === 'choice',
                'choices' => array_values($choices),
                'links' => $engine === null ? [] : ComponentCatalogue::linkSentences($component, $engine),
                'from' => isset($field['from']) ? ['card' => $field['from']['block'], 'field' => $field['from']['field']] : null,
                'vary' => is_array($vary) && isset($vary['block']) ? ['card' => $vary['block'], 'field' => $vary['field']] : null,
                'varySetIn' => is_array($vary) && isset($vary['set_in']),
                'required' => ($field['required'] ?? false) === true,
                'hidden' => ($field['hidden'] ?? false) === true,
                'tip' => (string) ($field['tip'] ?? ''),
                'original' => (string) ($setting['label'] ?? $field['label']),
                'optional' => BuiltInFields::optional($component, $engine),
                'requireWhy' => $engine === null ? null : BuiltInFields::requireReason($component, $engine),
                'hideWhy' => $engine === null ? null : BuiltInFields::hideReason($component, $engine),
                'unique' => ($field['unique'] ?? false) === true,
                'private' => ($field['private'] ?? false) === true,
                'filledBy' => (string) ($field['filled_by'] ?? ''),
                'showsOn' => array_values((array) ($field['shows_on'] ?? [])),
                'settings' => (object) ($field['settings'] ?? []),
            ];
        }

        $source = $block['data']['source']['library_block_id'] ?? null;

        return [
            'id' => self::idOf($block),
            'name' => (string) $block['data']['name'],
            'stage' => $definition !== null ? ComponentCatalogue::STAGES[$definition['stage']] : ($source !== null ? ComponentCatalogue::STAGES[ComponentCatalogue::SHARED] : 'This contract only'),
            'part' => $part,
            'component' => $component,
            'source' => $source,
            'derived' => ($block['key'] ?? null) === null,
            'locked' => $definition !== null && $definition['required'],
            'renamable' => $component === null,
            'renameWhy' => $component === null ? null : ComponentLibrary::KEEPS_NAME,
            'about' => ComponentCatalogue::about($component),
            'listWord' => $component === 'sites' ? Str::plural((string) (($engineData['label'] ?? '') ?: 'Branch')) : null,
            'fields' => $fields,
        ];
    }

    /**
     * The grid of "Add a component": every library component, with whether this contract already has it.
     *
     * @param  list<array{part: string, block: array<string, mixed>, siblings: Blocks}>  $cards
     * @param  list<array<string, mixed>>  $library
     * @return list<array<string, mixed>>
     */
    private static function library(array $cards, array $library): array
    {
        $ready = [];
        $shared = [];
        $hasBlock = [];

        foreach ($cards as $card) {
            $ready[(string) ($card['block']['data']['component'] ?? '')] = true;
            $shared[(int) ($card['block']['data']['source']['library_block_id'] ?? 0)] = true;

            foreach ($card['siblings'] as $sibling) {
                $hasBlock[$sibling['type']] = true;
            }
        }

        $items = [];

        foreach ($library as $entry) {
            $definition = ComponentCatalogue::find($entry['key']);
            $needsSetup = $entry['kind'] === 'ready' && $definition !== null && $definition['placeable'] && $definition['defaults'] === null && $definition['block'] !== null && ! isset($hasBlock[$definition['block']]);
            $used = $entry['kind'] === 'ready' ? isset($ready[$entry['key']]) : isset($shared[(int) $entry['id']]);

            $items[] = [
                'ref' => $entry['ref'], 'name' => $entry['name'], 'stage' => $entry['stageName'], 'count' => $entry['count'], 'used' => $used, 'required' => $entry['kind'] === 'ready' && in_array($entry['key'], RequiredFieldGroups::keys(), true),
                'disabled' => ! $entry['placeable'] || $needsSetup || ($entry['disabled'] && ! $used),
                'hint' => ! $entry['placeable'] ? 'Coming later' : ($entry['disabled'] ? 'Disabled' : ($needsSetup ? 'Needs set-up first' : '')),
            ];
        }

        return $items;
    }
}
