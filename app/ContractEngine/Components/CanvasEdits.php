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
 * - Undo is a restore of the parts as they were (restore()): what has gone from the contract comes back under a new reference.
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

    /** @var list<string> the cards whose position an Undo has to bring back */
    private array $affected = [];

    /**
     * @param  array<string, Blocks>  $parts  part name => blocks, derived cards already added
     * @param  array<string, array{x: int, y: int}>  $positions  where the cards sit now (derived references included)
     * @param  int  $next  the next free `tmp:<n>` number
     * @param  array<string, string>  $alias  reference => key, for the derived cards that were stored just before this change
     */
    public function __construct(private array $parts, private readonly array $positions, private int $next, private readonly array $alias = []) {}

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

    /** @return list<string> */
    public function affected(): array
    {
        return $this->affected;
    }

    /**
     * Puts a ready-made card on the canvas, with its engine block when the part has none (and a valid default exists).
     *
     * @throws ContractRulesRefused
     */
    public function addComponent(string $component, ?int $x, ?int $y): string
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

        if (! $has && $engine === null) {
            throw new ContractRulesRefused("“{$definition['label']}” needs its set-up first, so it can’t be added by hand yet.");
        }

        $card = ComponentCatalogue::card($component);
        $card['ref'] = $this->ref();

        foreach ($card['data']['fields'] as $row => $field) {
            $card['data']['fields'][$row]['ref'] = $this->ref();
        }

        if (! $has) {
            $this->parts[$part][] = $engine;
        }

        $this->parts[$part][] = $card;
        $this->touched[] = $part;
        $this->place($card['ref'], $x, $y);

        return $definition['label'];
    }

    /**
     * "+ New component": a card for this contract only, with no fields yet.
     *
     * @throws ContractRulesRefused
     */
    public function addCard(string $name, ?int $x, ?int $y): string
    {
        $name = trim($name);

        if ($name === '') {
            throw new ContractRulesRefused('Give the component a name.');
        }

        $ref = $this->ref();
        $this->parts[self::CUSTOM_PART->value][] = ['type' => BlueprintBlock::TYPE, 'key' => null, 'ref' => $ref, 'data' => ['name' => $name, 'icon' => 'tag', 'fields' => []]];
        $this->touched[] = self::CUSTOM_PART->value;
        $this->place($ref, $x, $y);

        return $name;
    }

    /**
     * Adds a field to a card, or changes one. The answers come from the dialog's plain questions:
     * - a pick list: its choices are typed (`choices`), or come `from` another card's field;
     * - a number, money or yes or no: it is the same for everyone, or `vary` for each choice of a pick list.
     * Only what the dialog may set is taken. A built-in field keeps its name and type; only its choices (a typed list) and its answer change.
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
        }

        $type = CanvasBoard::typeOf($field);
        $mode = (string) ($input['mode'] ?? 'keep');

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

        if (($field['engine'] ?? null) !== null) {
            throw new ContractRulesRefused("“{$field['label']}” is built in, so it can’t be removed.");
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

        if ($definition !== null && $definition['required']) {
            throw new ContractRulesRefused("“{$definition['label']}” is needed by every contract, so it can’t be removed.");
        }

        array_splice($this->parts[$part], $at, 1);

        if ($definition !== null && $definition['block'] !== null) {
            $this->parts[$part] = array_values(array_filter($this->parts[$part], fn (array $other): bool => $other['type'] !== $definition['block']));
        }

        $this->touched[] = $part;
        $this->affected[] = $block['key'] ?? $cardId;

        return (string) $block['data']['name'];
    }

    /**
     * @throws ContractRulesRefused
     */
    public function moveCard(string $cardId, int $x, int $y): void
    {
        $this->locateCard($cardId);
        $cardId = $this->alias[$cardId] ?? $cardId;
        $this->layout[$cardId] = ['x' => $this->clamp($x), 'y' => $this->clamp($y)];
        $this->affected[] = $cardId;
    }

    /**
     * Puts the parts back as a snapshot held them. A card or block that has gone since gets a new key (a reference); a field in a
     * card that is still there is brought back too. Answers that named something that came back are pointed at its new reference.
     *
     * @param  array<string, Blocks>  $snapshot  the parts as they were before the change being undone
     * @param  array<string, array{x: int, y: int}>  $positions  card key => where it sat before the change
     */
    public function restore(array $snapshot, array $positions): void
    {
        $held = [];

        foreach ($this->parts as $blocks) {
            foreach ($blocks as $block) {
                $held[$block['key'] ?? ''] = array_column($block['data']['fields'] ?? [], null, 'key');
            }
        }

        $map = [];

        foreach ($snapshot as $part => $blocks) {
            foreach ($blocks as $index => $block) {
                $isCard = $block['type'] === BlueprintBlock::TYPE;
                $back = ! isset($held[$block['key']]);

                if ($back) {
                    $old = $block['key'];
                    $snapshot[$part][$index]['key'] = null;

                    if ($isCard) {
                        $snapshot[$part][$index]['ref'] = $map[$old] = $this->ref();
                    }
                }

                foreach ($isCard ? $block['data']['fields'] : [] as $row => $field) {
                    if ($back || ! isset($held[$block['key']][$field['key']])) {
                        $snapshot[$part][$index]['data']['fields'][$row]['key'] = null;
                        $snapshot[$part][$index]['data']['fields'][$row]['ref'] = $map[$field['key']] = $this->ref();
                    }
                }
            }
        }

        foreach ($snapshot as $part => $blocks) {
            foreach ($blocks as $index => $block) {
                foreach ($block['type'] === BlueprintBlock::TYPE ? $block['data']['fields'] : [] as $row => $field) {
                    foreach (['from', 'vary_by'] as $answer) {
                        foreach (['block', 'field'] as $side) {
                            $value = $field[$answer][$side] ?? null;

                            if (is_string($value) && isset($map[$value])) {
                                $snapshot[$part][$index]['data']['fields'][$row][$answer][$side] = $map[$value];
                            }
                        }
                    }
                }
            }

            $this->parts[$part] = $snapshot[$part];
            $this->touched[] = $part;
        }

        $kept = array_flip(array_filter(array_column($this->cards(), 'key')));

        foreach ($positions as $key => $position) {
            if (isset($map[$key])) {
                $this->layout[$map[$key]] = $position;
            } elseif (isset($kept[$key])) {
                $this->layout[$key] = $position;
            }
        }
    }

    /**
     * The next free place for a card the person added without a position (a keyboard add).
     *
     * @return array{x: int, y: int}
     */
    public function freeSlot(): array
    {
        return CanvasLayout::freeSlots([...$this->positions, ...$this->layout], 1)[0];
    }

    private function place(string $ref, ?int $x, ?int $y): void
    {
        $this->layout[$ref] = $x === null || $y === null ? $this->freeSlot() : ['x' => $this->clamp($x), 'y' => $this->clamp($y)];
    }

    private function clamp(int $value): int
    {
        return max(0, min(CanvasLayout::MAX_COORDINATE, $value));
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
     * @return array{block: string, field: string}
     *
     * @throws ContractRulesRefused
     */
    private function target(mixed $source, string $ownCard): array
    {
        $card = is_array($source) ? (string) ($source['card'] ?? '') : '';
        $field = is_array($source) ? (string) ($source['field'] ?? '') : '';
        $card = $this->alias[$card] ?? $card;
        $field = $this->alias[$field] ?? $field;
        $ownCard = $this->alias[$ownCard] ?? $ownCard;
        [$part, $at] = $this->locateCard($card);
        $this->locateField($this->parts[$part][$at], $field);

        if ($card === $ownCard) {
            throw new ContractRulesRefused('A field can’t take its answer from its own component. Pick a field of another component.');
        }

        return ['block' => $card, 'field' => $field];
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
            $field['from'] = $this->target($input['source'] ?? null, $cardId);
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
