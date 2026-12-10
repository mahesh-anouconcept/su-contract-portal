<?php

namespace App\ContractEngine;

use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Cache;

/**
 * The one way engines read the contract's settings from the builder: the blocks of each part in
 * the current contract, cached per contract and cleared after every save commits.
 *
 * This is the contract's working copy, as the builder shows it. Rules that must stay fixed for an
 * order already placed come from that order's published version (ContractVersions::forOrder)
 * instead.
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
