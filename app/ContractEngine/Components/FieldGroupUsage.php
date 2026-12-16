<?php

namespace App\ContractEngine\Components;

use App\Auth\StaffContracts;
use App\Support\ContractContext;

/**
 * Which contracts use each field group of the library. Only the contracts the signed-in person may see are counted (StaffContracts),
 * and each is read inside its own contract context. A ready-made field group is used when a card names its component; one of the
 * library's own when a card was copied from it. Nothing here writes.
 */
final class FieldGroupUsage
{
    public function __construct(private readonly ContractContext $context, private readonly ContractBoards $boards) {}

    /**
     * @return array<string, list<array{name: string, slug: string, status: string}>> library entry ref (`c:<key>` or `l:<slug>`) => the contracts that use it
     */
    public function all(): array
    {
        $entries = app(ComponentLibrary::class)->all();
        $ready = [];
        $shared = [];

        foreach ($entries as $entry) {
            $entry['kind'] === 'ready' ? $ready[(string) $entry['key']] = $entry['ref'] : $shared[(int) $entry['id']] = $entry['ref'];
        }

        $used = [];

        foreach (StaffContracts::query()->orderBy('name')->get() as $contract) {
            $refs = $this->context->run($contract, function () use ($ready, $shared): array {
                $found = [];

                foreach ($this->boards->board(false)['cards'] as $card) {
                    $ref = ($card['component'] !== null ? ($ready[$card['component']] ?? null) : null) ?? ($card['source'] !== null ? ($shared[(int) $card['source']] ?? null) : null);

                    if ($ref !== null) {
                        $found[$ref] = true;
                    }
                }

                return array_keys($found);
            });

            foreach ($refs as $ref) {
                $used[$ref][] = ['name' => (string) $contract->name, 'slug' => (string) $contract->slug, 'status' => $contract->status->label()];
            }
        }

        return $used;
    }
}
