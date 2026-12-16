<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\CanvasRefs;
use App\Models\AllowanceRule;
use LogicException;

/**
 * Cards for contracts saved before BP2: an engine block that the catalogue maps and that has no card yet gets a derived card.
 * - It is only worked out here, never stored by a read, so a viewer without "Update contracts" never writes.
 * - The first change by an editor stores the cards: the caller adds `blocks` and `layout` to its saveMany() call. Every new card and
 *   field carries a `tmp:<n>` reference, so the same call can point answers at them. The reference doubles as the card's id on
 *   screen until it is stored.
 * - The Allowance card's "Different for each…" answer is copied from the real allowance rules: no dimension is "same for everyone"; one
 *   dimension is that dimension; two or more (or a dimension whose card is not on the canvas) is "set in Allowance set-up".
 * Frozen versions are never rewritten: rollback restores them with no cards, and the page derives the cards again.
 *
 * @phpstan-import-type Blocks from \App\ContractEngine\ContractSettings
 */
final class DerivedCards
{
    private const DIMENSIONS = ['department', 'employment_type', 'job_role', 'account_id'];

    public function __construct(private readonly CanvasLayout $layout) {}

    /**
     * @param  array<string, Blocks>  $parts  part name => the part's blocks as stored
     * @param  int  $firstRef  the first `tmp:<n>` number to use, when the caller has used some for its own cards
     * @return array{blocks: array<string, list<array<string, mixed>>>, layout: array<string, array{x: int, y: int}>} the cards to append to each part, and their positions
     */
    public function for(array $parts, int $firstRef = 1): array
    {
        $cards = [];
        $present = [];
        $engineBlocks = [];

        foreach ($parts as $part => $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[$block['key']] = $block;

                    if (($block['data']['component'] ?? null) !== null) {
                        $present[$block['data']['component']] = $block;
                    }
                } else {
                    $engineBlocks[$block['type']] ??= $part;
                }
            }
        }

        $next = $firstRef;
        $derived = [];

        foreach (ComponentCatalogue::all() as $key => $component) {
            if (! $component['placeable'] || $component['block'] === null || isset($present[$key]) || ! isset($engineBlocks[$component['block']])) {
                continue;
            }

            $card = ComponentCatalogue::card($key);
            $card['ref'] = 'tmp:'.$next++;

            foreach ($card['data']['fields'] as $row => $field) {
                $card['data']['fields'][$row]['ref'] = 'tmp:'.$next++;
            }

            $derived[$key] = ['part' => $engineBlocks[$component['block']], 'card' => $card];
        }

        if ($next - 1 > CanvasRefs::MAX) {
            throw new LogicException('Too many derived cards for one save.');
        }

        if (isset($derived['allowance'])) {
            $derived['allowance']['card'] = $this->withAllowanceAnswer($derived['allowance']['card'], $derived, $present);
        }

        $slots = CanvasLayout::freeSlots($this->layout->read(), count($derived));
        $blocks = [];
        $layout = [];

        foreach (array_values($derived) as $at => $entry) {
            $blocks[$entry['part']][] = $entry['card'];
            $layout[$entry['card']['ref']] = $slots[$at];
        }

        return ['blocks' => $blocks, 'layout' => $layout];
    }

    /**
     * @param  array<string, mixed>  $card  the derived Allowance card
     * @param  array<string, array{part: string, card: array<string, mixed>}>  $derived
     * @param  array<string, array<string, mixed>>  $present  stored cards by component
     * @return array<string, mixed>
     */
    private function withAllowanceAnswer(array $card, array $derived, array $present): array
    {
        $used = [];

        foreach (self::DIMENSIONS as $dimension) {
            if (AllowanceRule::query()->whereNotNull($dimension)->exists()) {
                $used[] = $dimension;
            }
        }

        if ($used === []) {
            return $card;
        }

        $target = count($used) === 1 ? $this->target($used[0], $derived, $present) : null;

        foreach ($card['data']['fields'] as $row => $field) {
            if ($field['engine'] === 'items_per_year') {
                $card['data']['fields'][$row]['vary_by'] = $target ?? ['set_in' => ComponentCatalogue::SET_IN];
            }
        }

        return $card;
    }

    /**
     * The card and field that stand for a rule dimension: a card derived in this call (by reference) or a stored one (by key).
     *
     * @param  array<string, array{part: string, card: array<string, mixed>}>  $derived
     * @param  array<string, array<string, mixed>>  $present
     * @return array{block: string, field: string}|null
     */
    private function target(string $dimension, array $derived, array $present): ?array
    {
        $at = array_search($dimension, ComponentCatalogue::ALLOWANCE_DIMENSIONS, true);

        if (! is_string($at)) {
            return null;
        }

        [$component, $engine] = explode('.', $at);
        $card = isset($derived[$component]) ? $derived[$component]['card'] : ($present[$component] ?? null);

        foreach ($card['data']['fields'] ?? [] as $field) {
            if (($field['engine'] ?? null) === $engine) {
                return ['block' => (string) ($card['ref'] ?? $card['key']), 'field' => (string) ($field['ref'] ?? $field['key'])];
            }
        }

        return null;
    }
}
