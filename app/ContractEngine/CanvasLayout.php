<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\Models\Contract;
use App\Models\ContractCanvasLayout;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The order of the components on the current contract's page (BP2b: the Strapi-style Contract builder). A component's order is the `y` of its
 * stored position (`x` is always 0); the page lists them by `y`. It is still one audited row per contract, kept apart from the parts.
 * - A write names only the cards that moved, and merges them into the stored row under a row lock,
 *   so two editors who move different cards never overwrite each other.
 * - A write that names a card the contract does not hold is refused. A read drops stored positions
 *   of cards that have been removed.
 * - A layout is not contract behaviour: it is never part of a version, and moving a card never
 *   changes a part's stale token.
 */
final class CanvasLayout
{
    public const MAX_CARDS = 200;

    public const MAX_COORDINATE = 20_000;

    public function __construct(private readonly ContractContext $context) {}

    /**
     * Positions of the cards the contract holds now.
     *
     * @return array<string, array{x: int, y: int}>
     */
    public function read(): array
    {
        $row = ContractCanvasLayout::query()->first();

        return array_intersect_key($row->cards ?? [], array_flip(self::cardKeys()));
    }

    /**
     * Moves cards. A move changes only the cards named.
     *
     * @param  array<mixed>  $entries  card key => {x, y}
     *
     * @throws ContractRulesRefused
     */
    public function move(array $entries, Staff $by): void
    {
        DB::transaction(function () use ($entries, $by): void {
            StaffActor::require($by, ContractParts::UPDATE_PERMISSION);
            Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
            $this->merge($entries, self::cardKeys());
        });
    }

    /**
     * Merges positions into the stored row. Call it inside a transaction that holds the contract lock.
     *
     * @param  array<mixed>  $entries  card key => {x, y}
     * @param  list<string>  $cardKeys  the cards the contract holds after the save in progress
     *
     * @throws ContractRulesRefused
     */
    public function merge(array $entries, array $cardKeys): void
    {
        if (count($entries) > self::MAX_CARDS) {
            throw new ContractRulesRefused('A canvas holds at most '.self::MAX_CARDS.' cards.');
        }

        $clean = [];

        foreach ($entries as $key => $position) {
            if (! is_string($key) || ! in_array($key, $cardKeys, true)) {
                throw new ContractRulesRefused('That card isn’t in this contract.');
            }

            $clean[$key] = self::position($position);
        }

        $row = ContractCanvasLayout::query()->lockForWrite()->first() ?? new ContractCanvasLayout;
        $cards = [...array_intersect_key($row->cards ?? [], array_flip($cardKeys)), ...$clean];

        if (count($cards) > self::MAX_CARDS) {
            throw new ContractRulesRefused('A canvas holds at most '.self::MAX_CARDS.' cards.');
        }

        if (! $row->exists || $cards != ($row->cards ?? [])) {
            $row->forceFill(['cards' => $cards])->save();
        }
    }

    /**
     * Every card key in the contract's stored parts.
     *
     * @return list<string>
     */
    public static function cardKeys(): array
    {
        $keys = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $keys[] = $block['key'];
                }
            }
        }

        return $keys;
    }

    /**
     * The order a card gets when it goes to the end of the list: one past the highest order held.
     *
     * @param  array<string, array{x: int, y: int}>  $taken
     */
    public static function nextOrder(array $taken): int
    {
        return min(self::MAX_COORDINATE, $taken === [] ? 0 : max(array_column($taken, 'y')) + 1);
    }

    /**
     * Where a component sits when nothing is stored for it yet: after every stored one, by stage, then in the order given.
     */
    public static function defaultOrder(int $stageRank, int $index): int
    {
        return 1000 + $stageRank * 100 + $index;
    }

    /**
     * @return array{x: int, y: int}
     *
     * @throws ContractRulesRefused
     */
    private static function position(mixed $position): array
    {
        $x = is_array($position) ? ($position['x'] ?? null) : null;
        $y = is_array($position) ? ($position['y'] ?? null) : null;
        $range = ['options' => ['min_range' => 0, 'max_range' => self::MAX_COORDINATE]];

        if (! is_array($position) || count($position) !== 2 || is_float($x) || is_float($y)
            || filter_var($x, FILTER_VALIDATE_INT, $range) === false || filter_var($y, FILTER_VALIDATE_INT, $range) === false) {
            throw new ContractRulesRefused('A card’s position is a whole number from 0 to '.self::MAX_COORDINATE.', across and down.');
        }

        return ['x' => (int) $x, 'y' => (int) $y];
    }
}
