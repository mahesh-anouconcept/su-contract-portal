<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;

/**
 * The checks on relations between blueprint blocks, across the whole contract (every part).
 * ContractParts runs them after each save, under the contract lock; the publisher runs them on
 * publish and on rollback. A relation is valid when:
 * - the block and field it links to are in this contract (so a key from another contract is
 *   refused, and removing a target is refused: the message lists everything that links to it);
 * - it does not link a block to itself;
 * - the blocks do not link in a circle.
 *
 * @phpstan-import-type Blocks from ContractSettings
 */
final class BlueprintRelations
{
    /**
     * @param  array<string, Blocks>  $parts  part name => the part's blocks
     *
     * @throws ContractRulesRefused
     */
    public static function check(array $parts): void
    {
        $known = [];
        $links = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] !== BlueprintBlock::TYPE) {
                    continue;
                }

                $known[$block['key']] = array_column($block['data']['fields'], 'key');

                foreach ($block['data']['fields'] as $field) {
                    if (($field['relation'] ?? null) !== null) {
                        $links[] = ['from' => $block['key'], 'block' => (string) $block['data']['name'], 'label' => (string) $field['label'], 'relation' => $field['relation']];
                    }
                }
            }
        }

        $gone = array_filter($links, fn (array $link): bool => ! in_array($link['relation']['field'], $known[$link['relation']['block']] ?? [], true));

        if ($gone !== []) {
            $users = implode(', ', array_map(fn (array $link): string => "“{$link['label']}” in “{$link['block']}”", $gone));

            throw new ContractRulesRefused("A link points at a block or field that isn’t in this contract: {$users}. Remove or change the link first.");
        }

        $edges = [];

        foreach ($links as $link) {
            if ($link['relation']['block'] === $link['from']) {
                throw new ContractRulesRefused("“{$link['label']}” in “{$link['block']}” links the block to itself.");
            }

            $edges[$link['from']][] = $link['relation']['block'];
        }

        foreach (array_keys($edges) as $start) {
            if (self::reaches($edges, $start, $start)) {
                throw new ContractRulesRefused('Blueprint blocks can’t link in a circle. Break the circle by removing one link.');
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $edges
     * @param  array<string, true>  $seen
     */
    private static function reaches(array $edges, string $from, string $target, array $seen = []): bool
    {
        foreach ($edges[$from] ?? [] as $next) {
            if ($next === $target) {
                return true;
            }

            if (! isset($seen[$next]) && self::reaches($edges, $next, $target, $seen + [$next => true])) {
                return true;
            }
        }

        return false;
    }
}
