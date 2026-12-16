<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\CanvasLayout;
use App\ContractEngine\ContractParts;
use App\Models\ContractPart;

/**
 * Reads the Contract builder's board of the contract in context: the stored parts, the cards derived for a contract saved before
 * the builder, and their order. Nothing here writes. The caller has set the contract context and checked that the person may see it.
 *
 * @phpstan-import-type Blocks from ComponentCatalogue
 */
final class ContractBoards
{
    public function __construct(private readonly ContractParts $parts, private readonly CanvasLayout $layout, private readonly DerivedCards $derived) {}

    /**
     * The stored blocks of every part of this contract (read fresh each time).
     *
     * @return array<string, Blocks>
     */
    public function stored(): array
    {
        return array_map(fn (ContractPart $part): array => $part->blocks, $this->parts->all());
    }

    /**
     * @param  array<string, Blocks>  $stored
     * @return array{blocks: array<string, Blocks>, layout: array<string, array{x: int, y: int}>}
     */
    public function derived(array $stored): array
    {
        return $this->derived->for($stored);
    }

    /**
     * Stored parts with the derived cards added.
     *
     * @param  array<string, Blocks>  $stored
     * @param  array<string, Blocks>  $derived
     * @return array<string, Blocks>
     */
    public static function merge(array $stored, array $derived): array
    {
        foreach ($derived as $part => $cards) {
            $stored[$part] = [...($stored[$part] ?? []), ...$cards];
        }

        return $stored;
    }

    /**
     * The board of the contract in context.
     *
     * @param  list<array<string, mixed>>  $library
     * @return array<string, mixed>
     */
    public function board(bool $canEdit, array $library = []): array
    {
        $stored = $this->stored();
        $derived = $this->derived($stored);

        return CanvasBoard::build(self::merge($stored, $derived['blocks']), [...$this->layout->read(), ...$derived['layout']], $canEdit, $library);
    }
}
