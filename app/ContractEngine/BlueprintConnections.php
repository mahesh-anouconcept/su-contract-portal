<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Components\AddFieldWindow;
use App\ContractEngine\Components\ComponentCatalogue;
use App\Enums\CheckoutFieldType;

/**
 * The checks on the answers between cards, across the whole contract (every part). ContractParts runs
 * them after each save, under the contract lock; the publisher runs them on publish and on rollback.
 * An answer is a field's `from` (its choices come from another field) or `vary_by` (it differs for each
 * choice of another field). The checks:
 * - the target card and field are in this contract (a key from another contract is refused, and removing a
 *   target is refused: the message names who uses it);
 * - the target is a pick list, or a built-in list such as Sites › Site name;
 * - no card points at itself, and the cards do not depend on each other in a circle;
 * - a built-in field is only different for each of what its engine supports (Allowance: the four rule dimensions);
 * - one way, card to block: a card that names a component has that component's engine block in its part, and all of the
 *   component's built-in fields. An engine block with no card is valid.
 *
 * @phpstan-import-type Blocks from ContractSettings
 */
final class BlueprintConnections
{
    /**
     * @param  array<string, Blocks>  $parts  part name => the part's blocks
     * @param  array<string, Blocks>  $before  the parts as stored before this change, so a removed field can be named
     * @param  bool  $frozen  the parts are an old frozen snapshot (rollback): a catalogue that changed since never refuses it, so the built-in
     *                        field and unknown-component checks are skipped
     *
     * @throws ContractRulesRefused
     */
    public static function check(array $parts, array $before = [], bool $frozen = false): void
    {
        $cards = [];

        foreach ($parts as $part => $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[$block['key']] = ['part' => $part, 'blocks' => $blocks, 'block' => $block, 'fields' => array_column($block['data']['fields'], null, 'key')];
                }
            }
        }

        self::checkBindings($cards, $frozen, $before);
        $edges = self::checkAnswers($cards, self::labels($before));
        $state = [];

        foreach (array_keys($edges) as $start) {
            if (self::circles($edges, $start, $state)) {
                throw new ContractRulesRefused('Components can’t depend on each other in a circle. Change one of the answers to break the circle.');
            }
        }
    }

    /**
     * One way, card to block: the engine block and every built-in field must be there.
     *
     * @param  array<string, array{part: string, blocks: Blocks, block: array<string, mixed>, fields: array<string, array<string, mixed>>}>  $cards
     * @param  array<string, Blocks>  $before  the parts as stored before this change
     *
     * @throws ContractRulesRefused
     */
    private static function checkBindings(array $cards, bool $frozen, array $before = []): void
    {
        $seen = [];

        foreach ($cards as $card) {
            $name = (string) $card['block']['data']['name'];
            $component = $card['block']['data']['component'] ?? null;
            $definition = ComponentCatalogue::find($component);

            // At most one card per component that has an engine block (the block holds one set of settings).
            if ($definition !== null && $definition['block'] !== null) {
                if (isset($seen[$component])) {
                    throw new ContractRulesRefused("A contract can have only one “{$definition['label']}” card. Remove the second one.");
                }

                $seen[$component] = true;
            }

            if ($component !== null && $definition === null) {
                if ($frozen) {
                    continue;
                }

                throw new ContractRulesRefused("“{$name}” has lost its settings. Undo, or remove the card.");
            }

            // A required field group may be structure only: its values (the engine block) come later, and the publisher lists them as missing.
            // Once the engine block exists it cannot be taken away from under the card.
            $hadBlock = in_array($definition['block'] ?? null, array_column($before[$card['part']] ?? [], 'type'), true);

            if ($definition !== null && $definition['block'] !== null && (! $definition['required'] || $hadBlock) && ! in_array($definition['block'], array_column($card['blocks'], 'type'), true)) {
                throw new ContractRulesRefused("“{$name}” has lost its settings. Undo, or remove the card.");
            }

            if ($frozen) {
                continue;
            }

            $built = ComponentCatalogue::engineFields($component);
            $retired = ComponentCatalogue::find($component)['retired'] ?? [];
            $present = [];

            foreach ($card['block']['data']['fields'] as $field) {
                $engine = $field['engine'] ?? null;

                // A built-in field the catalogue moved elsewhere stays on a card stored before the move until RequiredFieldGroups::ensure takes it off.
                if ($engine === null || in_array($engine, $retired, true)) {
                    continue;
                }

                $locked = $built[$engine] ?? null;

                if ($locked === null || ($locked['reserved'] ?? false) || isset($present[$engine]) || $locked['type'] !== $field['type']) {
                    throw new ContractRulesRefused("“{$name} › {$field['label']}” is built in, so it can’t be changed like this.");
                }

                $present[$engine] = true;
            }

            // A built-in field the catalogue gained later may be missing from a card stored before it: RequiredFieldGroups::ensure adds it.
            foreach ($built as $key => $locked) {
                if (! ($locked['reserved'] ?? false) && ! ($locked['added_later'] ?? false) && ! isset($present[$key])) {
                    throw new ContractRulesRefused("“{$name} › {$locked['label']}” is built in, so it can’t be removed.");
                }
            }
        }
    }

    /**
     * @param  array<string, array{part: string, blocks: Blocks, block: array<string, mixed>, fields: array<string, array<string, mixed>>}>  $cards
     * @param  array<string, string>  $labels  `block|field` => label, as stored before this change
     * @return array<string, list<string>> card => the cards its answers point at
     *
     * @throws ContractRulesRefused
     */
    private static function checkAnswers(array $cards, array $labels): array
    {
        $edges = [];

        foreach ($cards as $key => $card) {
            $name = (string) $card['block']['data']['name'];
            $component = $card['block']['data']['component'] ?? null;

            foreach ($card['block']['data']['fields'] as $field) {
                $asked = ['from' => $field['from'] ?? null, 'vary_by' => $field['vary_by'] ?? null];
                $here = "“{$name} › {$field['label']}”";

                foreach ($asked as $answer => $target) {
                    if ($target === null) {
                        continue;
                    }

                    if (isset($target['set_in'])) {
                        if ($component !== 'allowance' || ($field['engine'] ?? null) !== 'items_per_year') {
                            throw new ContractRulesRefused("{$here} can’t be set in Allowance set-up.");
                        }

                        continue;
                    }

                    if ($target['block'] === AddFieldWindow::ENGINE) {
                        continue;
                    }

                    $found = $cards[$target['block']]['fields'][$target['field']] ?? null;

                    if ($found === null) {
                        $was = $labels[$target['block'].'|'.$target['field']] ?? null;

                        throw new ContractRulesRefused($was !== null
                            ? "“{$was}” is used by {$here}. Change that answer first."
                            : "{$here}: This answer points at a field that isn’t in this contract.");
                    }

                    $targetCard = $cards[$target['block']];
                    $targetComponent = $targetCard['block']['data']['component'] ?? null;

                    if ($target['block'] === $key) {
                        throw new ContractRulesRefused("{$here} points at a field on its own card.");
                    }

                    if ($found['type'] !== CheckoutFieldType::Choice->value && ! ComponentCatalogue::isList($targetComponent, $found['engine'] ?? null)) {
                        throw new ContractRulesRefused("{$here}: Choices can come only from a pick list or a list like Sites.");
                    }

                    if ($answer === 'vary_by' && ($field['engine'] ?? null) !== null) {
                        self::checkEngineVaryBy($component, $field, $found, $targetComponent, $here);
                    }

                    $edges[$key][] = $target['block'];
                }
            }
        }

        return $edges;
    }

    /**
     * A built-in field is only different for each of what its engine supports.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $found  the target field
     *
     * @throws ContractRulesRefused
     */
    private static function checkEngineVaryBy(?string $component, array $field, array $found, ?string $targetComponent, string $here): void
    {
        $supported = ComponentCatalogue::engineFields($component)[$field['engine']]['varies_by'] ?? null;

        if ($supported === null) {
            throw new ContractRulesRefused("{$here} can’t be different for each… because it is built in.");
        }

        if (! in_array($targetComponent.'.'.($found['engine'] ?? ''), $supported, true)) {
            throw new ContractRulesRefused('Allowance can be different for each Department, Employment type, Job title or Site only.');
        }
    }

    /**
     * @param  array<string, Blocks>  $parts
     * @return array<string, string> `block|field` => label
     */
    private static function labels(array $parts): array
    {
        $labels = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                foreach ($block['type'] === BlueprintBlock::TYPE ? $block['data']['fields'] : [] as $field) {
                    $labels[$block['key'].'|'.$field['key']] = (string) $field['label'];
                }
            }
        }

        return $labels;
    }

    /**
     * Depth-first search with one visited set for the whole check (1 = on the current path, 2 = finished), so each card is
     * visited once, however many paths lead to it.
     *
     * @param  array<string, list<string>>  $edges
     * @param  array<string, int>  $state
     */
    private static function circles(array $edges, string $node, array &$state): bool
    {
        if (($state[$node] ?? 0) === 1) {
            return true;
        }

        if (isset($state[$node])) {
            return false;
        }

        $state[$node] = 1;

        foreach ($edges[$node] ?? [] as $next) {
            if (self::circles($edges, $next, $state)) {
                return true;
            }
        }

        $state[$node] = 2;

        return false;
    }
}
