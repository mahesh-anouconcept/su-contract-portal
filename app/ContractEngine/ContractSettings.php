<?php

namespace App\ContractEngine;

use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Cache;

/**
 * The builder's working copy: the blocks of each part in the current contract, cached per
 * contract and cleared after any save or delete of a part commits (a ContractPart model hook).
 *
 * For the builder and staff screens ONLY. It holds unpublished edits, so anything that decides
 * money or access for clients (prices, freight, decoration, who may do what, checkout fields,
 * time windows) must read the published version instead: ContractVersions::live()->snapshot for
 * new carts and orders, ContractVersions::forOrder()->snapshot for an order already placed.
 *
 * @phpstan-type Blocks list<array{type: string, key: string, data: array<string, mixed>}>
 */
final class ContractSettings
{
    private const TTL_SECONDS = 3600;

    public function __construct(private readonly ContractContext $context) {}

    /**
     * Every part's blocks, in reading order (a part nobody has saved is an empty list).
     *
     * @return array<string, Blocks>
     */
    public function parts(): array
    {
        return Cache::remember(self::key($this->context->id()), self::TTL_SECONDS, function (): array {
            $stored = ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks]);
            $parts = [];

            foreach (ContractPartName::cases() as $name) {
                $parts[$name->value] = $stored->get($name->value, []);
            }

            return $parts;
        });
    }

    /** @return Blocks */
    public function blocks(ContractPartName $part): array
    {
        return $this->parts()[$part->value];
    }

    /**
     * The data of the first block of this type in the contract, or null if the contract has none.
     * Not for custom fields, which a contract may hold in every part: use blocks().
     *
     * @return array<string, mixed>|null
     */
    public function block(string $type): ?array
    {
        foreach ($this->parts() as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === $type) {
                    return $block['data'];
                }
            }
        }

        return null;
    }

    public static function forget(int $contractId): void
    {
        Cache::forget(self::key($contractId));
    }

    private static function key(int $contractId): string
    {
        return "contract-settings:{$contractId}";
    }
}
