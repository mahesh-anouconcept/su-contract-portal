<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;

/**
 * One change on the canvas, worked out on a copy of the stored parts. Nothing here saves: the page hands the result to
 * ContractParts::saveMany(), which checks the person, the stale tokens, the rules and the answers between cards.
 * - A new card or field carries a `tmp:<n>` reference and no key (CanvasRefs). Derived cards (DerivedCards) already carry one.
 * - The browser names cards and fields by id only (a key, or a reference). An id the contract does not hold is refused.
 * - The browser never sets `component`, `engine` or `own`: ComponentCatalogue::seal does, from what is stored.
 * - A card's place is its order in the list (CanvasLayout): a new component goes to the end, and reorder() renumbers them all.
 *
 * @phpstan-import-type Blocks from ComponentCatalogue
 */
final class CanvasEdits
{
    /** Cards a person adds on this screen sit in one hidden group (the plan: KISS). */
    private const CUSTOM_PART = ContractPartName::Ordering;

    /** @var list<string> */
    private array $touched = [];

    /** @var array<string, array{x: int, y: int}> */
    private array $layout = [];

    /**
     * @param  array<string, Blocks>  $parts  part name => blocks, derived cards already added
     * @param  array<string, array{x: int, y: int}>  $positions  where the cards sit now (derived references included)
     * @param  int  $next  the next free `tmp:<n>` number
     * @param  array<string, string>  $alias  reference => key, for the derived cards that were stored just before this change
     * @param  array<string, string>  $libraryNames  the library's component names, lower case => as written: what a relation or component field may point at
     * @param  list<string>  $optional  ready-made components this contract has made optional (FieldGroupControls), so they can be removed
     */
    public function __construct(private array $parts, private readonly array $positions, private int $next, private readonly array $alias = [], private readonly array $libraryNames = [], private readonly array $optional = [], private readonly bool $mayRemoveBuiltIn = false) {}

    /** @return array<string, Blocks> */
    public function parts(): array
    {
        return $this->parts;
    }

    /** @return list<string> the parts the change touched */
    public function touched(): array
    {
        return array_values(array_unique($this->touched));
    }

    /** @return array<string, array{x: int, y: int}> */
    public function layout(): array
    {
        return $this->layout;
    }

    /**
     * Puts a ready-made card at the end of the contract, with its engine block when the part has none (and a valid default exists), and the
     * fields people added to it in the library (`$extra`, ComponentLibrary::extras()).
     *
     * @param  list<array<string, mixed>>  $extra
     *
     * @throws ContractRulesRefused
     */
    public function addComponent(string $component, array $extra = [], bool $structureOnly = false): string
    {
        $definition = ComponentCatalogue::find($component);

        if ($definition === null) {
            throw new ContractRulesRefused('That component isn’t one the portal knows.');
        }

        if (! $definition['placeable']) {
            throw new ContractRulesRefused("“{$definition['label']}” is coming later.");
        }

        foreach ($this->cards() as $card) {
            if (($card['data']['component'] ?? null) === $component) {
                throw new ContractRulesRefused("“{$definition['label']}” is already on this contract.");
            }
        }

        $part = $definition['part']->value;
        $engine = ComponentCatalogue::engineBlock($component);
        $has = $definition['block'] === null || collect($this->parts[$part] ?? [])->contains(fn (array $block): bool => $block['type'] === $definition['block']);

        if (! $has && $engine === null && ! $structureOnly) {
            throw new ContractRulesRefused("“{$definition['label']}” needs its set-up first, so it can’t be added by hand yet.");
        }

        $card = ComponentCatalogue::card($component);
        $card['ref'] = $this->ref();

        foreach ($card['data']['fields'] as $row => $field) {
            $card['data']['fields'][$row]['ref'] = $this->ref();
        }

        if (! $has && $engine !== null) {
            $this->parts[$part][] = $engine;
        }

        foreach ($extra as $field) {
            $card['data']['fields'][] = [...$field, 'ref' => $this->ref()];
        }

        $this->append($card['ref']);
        $this->parts[$part][] = $card;
        $this->touched[] = $part;

        return $definition['label'];
    }

    /**
     * Adds a copy of a library component (BlockLibrary::entry()) to the end of the contract. A second copy of one library component is refused.
     *
     * @param  array{type: string, key: null, data: array<string, mixed>}  $entry
     *
     * @throws ContractRulesRefused
     */
    public function addEntry(array $entry): string
    {
        $name = (string) $entry['data']['name'];
        $from = $entry['data']['source']['library_block_id'] ?? null;

        foreach ($this->cards() as $card) {
            if ($from !== null && ($card['data']['source']['library_block_id'] ?? null) === $from) {
                throw new ContractRulesRefused("“{$name}” is already on this contract.");
            }
        }

        $entry['ref'] = $this->ref();

        foreach ($entry['data']['fields'] as $row => $field) {
            $entry['data']['fields'][$row]['ref'] = $this->ref();
        }

        $this->append($entry['ref']);
        $this->parts[self::CUSTOM_PART->value][] = $entry;
        $this->touched[] = self::CUSTOM_PART->value;

        return $name;
    }

    /**
     * Renames a field group of this contract, ready-made or its own. Only this contract's copy is renamed (the engine finds a ready-made
     * group by its component, never by its name).
     *
     * @throws ContractRulesRefused
     */
    public function renameCard(string $cardId, string $name): string
    {
        [$part, $at] = $this->locateCard($cardId);
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 60) {
            throw new ContractRulesRefused('Give the component a name of up to 60 characters.');
        }

        $this->parts[$part][$at]['data']['name'] = $name;
        $this->touched[] = $part;

        return $name;
    }

    /**
     * Puts the fields of a component in a new order. Every field must be named once.
     *
     * @param  list<string>  $ids
     *
     * @throws ContractRulesRefused
     */
    public function reorderFields(string $cardId, array $ids): void
    {
        [$part, $at] = $this->locateCard($cardId);
        $fields = $this->parts[$part][$at]['data']['fields'];
        $rows = array_map(fn (string $id): int => $this->locateField($this->parts[$part][$at], $id), $ids);

        if (count($rows) !== count($fields) || count(array_unique($rows)) !== count($fields)) {
            throw new ContractRulesRefused('That order isn’t this component’s fields. Reload and try again.');
        }

        $this->parts[$part][$at]['data']['fields'] = array_map(fn (int $row): array => $fields[$row], $rows);
        $this->touched[] = $part;
    }

    /**
     * Adds a field to a card, or changes one. The answers come from the dialog's plain questions:
     * - a pick list: its choices are typed (`choices`), or come `from` another card's field;
     * - a number, money or yes or no: it is the same for everyone, or `vary` for each choice of a pick list.
     * Only what the dialog may set is taken. A built-in field keeps its type; it may be renamed, hidden, required and given a help tip (BuiltInFields), and its choices (a typed list) and its answer change.
     *
     * @param  array<string, mixed>  $input  `type`, `label`, `mode` (`type`, `from`, `same`, `vary`, `keep`), `choices` (text, a line each), `source` ({card, field})
     *
     * @throws ContractRulesRefused
     */
    public function saveField(string $cardId, ?string $fieldId, array $input): string
    {
        [$part, $at] = $this->locateCard($cardId);
        $block = $this->parts[$part][$at];
        $isNew = $fieldId === null || $fieldId === '';
        $row = $isNew ? null : $this->locateField($block, $fieldId);
        $field = $isNew ? $this->blank((string) ($input['type'] ?? ''), $block) : $block['data']['fields'][$row];
        $builtIn = ! $isNew && ($field['engine'] ?? null) !== null;
        $label = trim((string) ($input['label'] ?? ''));

        if (! $builtIn) {
            if ($label === '') {
                throw new ContractRulesRefused('Give the field a name.');
            }

            $field['label'] = $label;
        } elseif (isset($block['data']['component'])) {
            // A built-in field can be renamed, hidden, required and given a help tip. Its type and its place in the engine never change.
            $field = BuiltInFields::apply($field, $input, (string) $block['data']['component'], $this->parts);
            $label = (string) $field['label'];
        }

        $type = CanvasBoard::typeOf($field);
        $mode = (string) ($input['mode'] ?? 'keep');

        if (! $builtIn) {
            $field = $this->withTarget(FieldSettings::apply($field, $input), $type);
        }

        if ($type === 'choice') {
            $field = $this->withChoices($field, $mode, $input, $cardId, $builtIn);
        } elseif (in_array($type, ['number', 'money', 'yes_no'], true)) {
            $field = $this->withVary($field, $mode, $input, $cardId);
        }

        if ($isNew) {
            $field['ref'] = $this->ref();
            $this->parts[$part][$at]['data']['fields'][] = $field;
        } else {
            $this->parts[$part][$at]['data']['fields'][$row] = $field;
        }

        $this->touched[] = $part;

        return $label === '' ? (string) $field['label'] : $label;
    }

    /**
     * @throws ContractRulesRefused
     */
    public function removeField(string $cardId, string $fieldId): string
    {
        [$part, $at] = $this->locateCard($cardId);
        $row = $this->locateField($this->parts[$part][$at], $fieldId);
        $field = $this->parts[$part][$at]['data']['fields'][$row];

        if (($field['engine'] ?? null) !== null && ! $this->mayRemoveBuiltIn) {
            throw new ContractRulesRefused("“{$field['label']}” is built in. Only someone who controls field groups can remove it.");
        }

        array_splice($this->parts[$part][$at]['data']['fields'], $row, 1);
        $this->touched[] = $part;

        return (string) $field['label'];
    }

    /**
     * Takes a card off the contract. A ready-made card goes with its settings, unless every contract needs them.
     *
     * @throws ContractRulesRefused
     */
    public function removeCard(string $cardId): string
    {
        [$part, $at] = $this->locateCard($cardId);
        $block = $this->parts[$part][$at];
        $component = $block['data']['component'] ?? null;
        $definition = ComponentCatalogue::find($component);

        if ($definition !== null && $definition['required'] && ! in_array($component, $this->optional, true) && ! $this->mayRemoveBuiltIn) {
            throw new ContractRulesRefused("“{$definition['label']}” is needed by every contract. Only someone who controls field groups can remove it.");
        }

        array_splice($this->parts[$part], $at, 1);

        if ($definition !== null && $definition['block'] !== null) {
            $this->parts[$part] = array_values(array_filter($this->parts[$part], fn (array $other): bool => $other['type'] !== $definition['block']));
        }

        $this->touched[] = $part;

        return (string) $block['data']['name'];
    }

    /**
     * Puts the components in a new order. Every component of the contract must be named once.
     *
     * @param  list<string>  $ids
     *
     * @throws ContractRulesRefused
     */
    public function reorder(array $ids): void
    {
        $ids = array_map(fn (string $id): string => $this->alias[$id] ?? $id, $ids);
        $held = array_map(fn (array $card): string => CanvasBoard::idOf($card), $this->cards());
        sort($held);
        $given = $ids;
        sort($given);

        if ($held !== $given) {
            throw new ContractRulesRefused('That order isn’t this contract’s components. Reload and try again.');
        }

        foreach ($ids as $order => $id) {
            $this->layout[$id] = ['x' => 0, 'y' => $order];
        }
    }

    /**
     * Moves the named ready-made cards to their natural place: just before the first ready-made card that comes later in the catalogue,
     * so a field group added to an older contract does not land at the end. Other cards keep their order.
     *
     * @param  list<string>  $ids
     */
    public function placeInCatalogueOrder(array $ids): void
    {
        $orders = CanvasBoard::orders($this->parts, [...$this->positions, ...$this->layout]);
        asort($orders);
        $list = array_map('strval', array_keys($orders));
        $rank = array_flip(array_keys(ComponentCatalogue::all()));
        $componentOf = [];

        foreach ($this->cards() as $card) {
            $componentOf[CanvasBoard::idOf($card)] = $card['data']['component'] ?? null;
        }

        $rankOf = fn (string $id): ?int => $rank[$componentOf[$id] ?? ''] ?? null;

        foreach ($ids as $id) {
            $mine = $rankOf($id);

            if ($mine === null || ! in_array($id, $list, true)) {
                continue;
            }

            $list = array_values(array_diff($list, [$id]));
            $at = count($list);

            foreach ($list as $index => $other) {
                $theirs = $rankOf($other);

                if ($theirs !== null && $theirs > $mine) {
                    $at = $index;
                    break;
                }
            }

            array_splice($list, $at, 0, [$id]);
        }

        $this->reorder($list);
    }

    /**
     * Brings a stored ready-made card up to date with the catalogue: a name the catalogue used before (`former`) becomes today's name, and
     * a built-in field the catalogue gained later (`added_later`) is added. A name a person chose, and every field already there, stay.
     *
     * @return bool true if the card changed
     */
    public function bringUpToDate(string $component): bool
    {
        $definition = ComponentCatalogue::find($component);

        foreach ($this->parts as $part => $blocks) {
            foreach ($blocks as $at => $block) {
                if ($block['type'] !== BlueprintBlock::TYPE || ($block['data']['component'] ?? null) !== $component || $definition === null) {
                    continue;
                }

                $changed = false;

                if (in_array($block['data']['name'] ?? null, $definition['former'] ?? [], true)) {
                    $this->parts[$part][$at]['data']['name'] = $definition['label'];
                    $changed = true;
                }

                // A built-in field the catalogue moved elsewhere (`retired`) comes off the card; its value is carried over separately (carryOver).
                $kept = array_values(array_filter($block['data']['fields'], fn (array $field): bool => ! in_array($field['engine'] ?? null, $definition['retired'] ?? [], true)));

                if (count($kept) !== count($block['data']['fields'])) {
                    $this->parts[$part][$at]['data']['fields'] = $kept;
                    $changed = true;
                }

                $has = array_column($kept, 'engine');

                foreach (ComponentCatalogue::card($component)['data']['fields'] as $field) {
                    if (isset($field['engine']) && (ComponentCatalogue::engineFields($component)[$field['engine']]['added_later'] ?? false) && ! in_array($field['engine'], $has, true)) {
                        $this->parts[$part][$at]['data']['fields'][] = [...$field, 'ref' => $this->ref()];
                        $changed = true;
                    }
                }

                $changed && $this->touched[] = $part;

                return $changed;
            }
        }

        return false;
    }

    /**
     * Carries a value from one engine block to another when the catalogue moved its question (piece 2: who_orders from Who can order to
     * People and places). Only fills a target that has no allowed value yet, so a second run changes nothing; a source with no allowed
     * value is left alone, and the person answers it.
     *
     * @param  list<string>  $allowed
     */
    public function carryOver(string $fromType, string $toType, string $key, array $allowed): bool
    {
        $value = null;

        foreach ($this->parts as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === $fromType && in_array($block['data'][$key] ?? null, $allowed, true)) {
                    $value = $block['data'][$key];
                }
            }
        }

        foreach ($this->parts as $part => $blocks) {
            foreach ($blocks as $at => $block) {
                if ($block['type'] !== $toType || in_array($block['data'][$key] ?? null, $allowed, true) || $value === null) {
                    continue;
                }

                $this->parts[$part][$at]['data'][$key] = $value;
                $this->touched[] = $part;

                return true;
            }
        }

        return false;
    }

    /** The id (key, or `tmp:<n>` reference) of the card of a ready-made component, or null. */
    public function idOfComponent(string $component): ?string
    {
        foreach ($this->cards() as $card) {
            if (($card['data']['component'] ?? null) === $component) {
                return CanvasBoard::idOf($card);
            }
        }

        return null;
    }

    /** A new component goes to the end: one past the highest order on the list. */
    private function append(string $ref): void
    {
        $orders = CanvasBoard::orders($this->parts, [...$this->positions, ...$this->layout]);
        $this->layout[$ref] = ['x' => 0, 'y' => CanvasLayout::nextOrder(array_map(fn (int $order): array => ['x' => 0, 'y' => $order], $orders))];
    }

    private function ref(): string
    {
        return 'tmp:'.$this->next++;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cards(): array
    {
        $cards = [];

        foreach ($this->parts as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[] = $block;
                }
            }
        }

        return $cards;
    }

    /**
     * @return array{0: string, 1: int} the part and the index of the card
     *
     * @throws ContractRulesRefused
     */
    private function locateCard(string $id): array
    {
        $id = $this->alias[$id] ?? $id;

        foreach ($this->parts as $part => $blocks) {
            foreach ($blocks as $at => $block) {
                if ($block['type'] === BlueprintBlock::TYPE && $id !== '' && CanvasBoard::idOf($block) === $id) {
                    return [$part, $at];
                }
            }
        }

        throw new ContractRulesRefused('That component isn’t in this contract.');
    }

    /**
     * @param  array<string, mixed>  $block
     *
     * @throws ContractRulesRefused
     */
    private function locateField(array $block, string $id): int
    {
        $id = $this->alias[$id] ?? $id;

        foreach ($block['data']['fields'] as $row => $field) {
            if ($id !== '' && CanvasBoard::idOf($field) === $id) {
                return $row;
            }
        }

        throw new ContractRulesRefused('That field isn’t on this component.');
    }

    /**
     * The card and the field an answer names. Both must be in this contract, and the card must not be the field's own.
     *
     * With $pickOnly, only a list of people or places, or a pick list of this contract, is accepted (or the one the field already has, $keep).
     *
     * @param  array<string, mixed>|null  $keep
     * @return array{block: string, field: string}
     *
     * @throws ContractRulesRefused
     */
    private function target(mixed $source, string $ownCard, ?array $keep = null, bool $pickOnly = false): array
    {
        $card = is_array($source) ? (string) ($source['card'] ?? '') : '';
        $field = is_array($source) ? (string) ($source['field'] ?? '') : '';
        $card = $this->alias[$card] ?? $card;
        $field = $this->alias[$field] ?? $field;
        $ownCard = $this->alias[$ownCard] ?? $ownCard;

        // A list the engine reads itself (the contract's products, sites or cost centres) is not a field of any card.
        if ($card === AddFieldWindow::ENGINE) {
            $hasCostCentres = collect($this->cards())->contains(fn (array $each): bool => ($each['data']['component'] ?? null) === 'cost_centre');

            if (! $pickOnly || ! isset(AddFieldWindow::ENGINE_LISTS[$field]) || ($field === 'cost_centres' && ! $hasCostCentres)) {
                throw new ContractRulesRefused('A field can only take its choices from a list of this contract.');
            }

            return ['block' => $card, 'field' => $field];
        }

        [$part, $at] = $this->locateCard($card);
        $row = $this->locateField($this->parts[$part][$at], $field);

        if ($pickOnly) {
            $held = $keep !== null && ($keep['block'] ?? null) === $card && ($keep['field'] ?? null) === $field;
            $target = $this->parts[$part][$at]['data']['fields'][$row];

            if (! $held && ! ComponentCatalogue::isPickSource($this->parts[$part][$at]['data']['component'] ?? null, $target['engine'] ?? null, CanvasBoard::typeOf($target))) {
                throw new ContractRulesRefused('A field can only take its choices from a list of this contract.');
            }
        }

        if ($card === $ownCard) {
            throw new ContractRulesRefused('A field can’t take its answer from its own component. Pick a field of another component.');
        }

        return ['block' => $card, 'field' => $field];
    }

    /**
     * A relation or component field points at a component of the library, by its name.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     *
     * @throws ContractRulesRefused
     */
    private function withTarget(array $field, string $type): array
    {
        if (! in_array($type, ['relation', 'component'], true)) {
            return $field;
        }

        $target = mb_strtolower(trim((string) ($field['settings']['target'] ?? '')));

        if ($target === '' || ! isset($this->libraryNames[$target])) {
            throw new ContractRulesRefused('Pick a component of the library.');
        }

        $field['settings']['target'] = $this->libraryNames[$target];

        return $field;
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     *
     * @throws ContractRulesRefused
     */
    private function blank(string $type, array $block): array
    {
        $known = array_column(CanvasBoard::TYPES, 0);

        if (! in_array($type, $known, true)) {
            throw new ContractRulesRefused('Pick one of the field types.');
        }

        $component = ComponentCatalogue::find($block['data']['component'] ?? null);

        return [
            'key' => null, 'label' => '', 'type' => $type === 'money' ? 'number' : $type, 'required' => false,
            'filled_by' => $component['filled_by'] ?? 'orderer', 'shows_on' => $component['shows_on'] ?? ['order_form'], 'choices' => [],
            ...($type === 'money' ? ['unit' => BlueprintBlock::MONEY_UNIT] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withChoices(array $field, string $mode, array $input, string $cardId, bool $builtIn): array
    {
        if ($builtIn) {
            $setting = ComponentCatalogue::engineFields($this->componentOf($cardId))[$field['engine']] ?? [];

            // Typed lists of a ready-made card are held by its engine block (an empty text clears them); fixed lists are not editable.
            if (isset($setting['sync']) && array_key_exists('choices', $input)) {
                $lines = self::lines($input['choices']);
                $field['choices'] = $lines === [] ? null : $lines;
            }

            return $field;
        }

        if ($mode === 'from') {
            $field['from'] = $this->target($input['source'] ?? null, $cardId, $field['from'] ?? null, true);
            $field['choices'] = [];

            return $field;
        }

        if ($mode === 'type') {
            unset($field['from']);
            $field['choices'] = self::lines($input['choices'] ?? '');
        }

        return $field;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withVary(array $field, string $mode, array $input, string $cardId): array
    {
        if ($mode === 'vary') {
            $field['vary_by'] = $this->target($input['source'] ?? null, $cardId);
        } elseif ($mode === 'same') {
            unset($field['vary_by']);
        }

        return $field;
    }

    private function componentOf(string $cardId): ?string
    {
        [$part, $at] = $this->locateCard($cardId);

        return $this->parts[$part][$at]['data']['component'] ?? null;
    }

    /**
     * @return list<string> one choice a line, empty lines dropped
     */
    private static function lines(mixed $text): array
    {
        $lines = is_string($text) ? preg_split('/\R/u', $text) : [];

        return array_values(array_filter(array_map('trim', $lines ?: []), fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  array<string, Blocks>  $parts
     * @return int the highest `tmp:<n>` number a set of parts already uses
     */
    public static function highestRef(array $parts): int
    {
        $highest = 0;

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                foreach ([$block, ...($block['data']['fields'] ?? [])] as $item) {
                    if (is_array($item) && isset($item['ref']) && preg_match('/^tmp:(\d+)$/', (string) $item['ref'], $found) === 1) {
                        $highest = max($highest, (int) $found[1]);
                    }
                }
            }
        }

        return $highest;
    }
}
