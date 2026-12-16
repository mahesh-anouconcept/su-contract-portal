<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The only way a contract and the global block library exchange blocks.
 * - addToPart() copies a library block into the current contract. The copy is the contract's own: the
 *   server issues new keys (the registry gives every block and field with no key a fresh ULID), and
 *   it records the library block and version it came from. A later library edit never touches it.
 * - saveBack() keeps a contract's block in the library as a new version. It needs Manage:BlockLibrary
 *   and removes client data first: pick-list choices and relations (the library is global and
 *   seen across clients). Names, types and Required are kept.
 *
 * @phpstan-import-type Blocks from ContractSettings
 */
final class BlockLibrary
{
    public const PERMISSION = 'Manage:BlockLibrary';

    public function __construct(private readonly ContractParts $parts, private readonly ContractContext $context) {}

    /**
     * A block of the library as a blueprint block of a contract: no keys yet, so the save issues new ones.
     *
     * @return array{type: string, key: null, data: array<string, mixed>}
     *
     * @throws ContractRulesRefused
     */
    public function entry(LibraryBlock $block, ?int $version = null): array
    {
        $block = LibraryBlock::query()->findOrFail($block->getKey());

        if ($block->retired_at !== null) {
            throw new ContractRulesRefused('This library block is retired, so it can’t be added to a contract.');
        }

        $saved = ($version === null ? $block->versions()->reorder()->orderByDesc('number') : $block->versions()->where('number', $version))->first()
            ?? throw new ContractRulesRefused('That version of the library block doesn’t exist.');

        return [
            'type' => BlueprintBlock::TYPE,
            'key' => null,
            'data' => [
                'name' => $block->name,
                'icon' => $block->icon,
                'source' => ['library_block_id' => $block->getKey(), 'version' => $saved->number],
                'fields' => array_map(fn (array $field): array => [...$field, 'key' => null], $saved->fields),
            ],
        ];
    }

    /**
     * @throws ContractRulesRefused
     */
    public function addToPart(LibraryBlock $block, ContractPartName $part, Staff $by, string $loaded, ?int $version = null): ContractPart
    {
        $current = ContractPart::query()->where('part', $part->value)->first()->blocks ?? [];

        // The screen's token decides: ContractParts::save() locks the part and refuses if it changed since the screen loaded it.
        return $this->parts->save($part, [...$current, $this->entry($block, $version)], $by, $loaded, blueprint: true);
    }

    /**
     * Saves a block of the current contract into the library: a new library block (version 1), or a new
     * version of `$into`.
     *
     * @throws ContractRulesRefused
     */
    public function saveBack(ContractPartName $part, string $blockKey, Staff $by, ?LibraryBlock $into = null): LibraryBlockVersion
    {
        StaffActor::require($by, self::PERMISSION);
        StaffActor::require($by, 'ViewAny:Contract');

        if (! $this->context->has()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $stored = ContractPart::query()->where('part', $part->value)->first()->blocks ?? [];
        $block = collect($stored)->first(fn (array $block): bool => $block['type'] === BlueprintBlock::TYPE && $block['key'] === $blockKey)
            ?? throw new ContractRulesRefused('That block isn’t in this contract.');
        $fields = array_values(array_map(
            fn (array $field): array => ['label' => $field['label'], 'type' => $field['type'], 'required' => $field['required'], 'filled_by' => $field['filled_by'], 'shows_on' => $field['shows_on'], 'choices' => [], ...(isset($field['unit']) ? ['unit' => $field['unit']] : [])],
            array_filter($block['data']['fields'], fn (array $field): bool => $field['type'] !== BlueprintBlock::RELATION),
        ));

        return DB::transaction(function () use ($into, $block, $fields, $by): LibraryBlockVersion {
            if ($into === null) {
                $library = new LibraryBlock(['name' => $block['data']['name'], 'icon' => $block['data']['icon']]);
                $library->save();
            } else {
                $library = LibraryBlock::query()->whereKey($into->getKey())->lockForWrite()->firstOrFail();

                if ($library->retired_at !== null) {
                    throw new ContractRulesRefused('This library block is retired, so it can’t get a new version.');
                }

                $library->fill(['name' => $block['data']['name'], 'icon' => $block['data']['icon']])->save();
            }

            $next = ((int) LibraryBlockVersion::query()->where('library_block_id', $library->getKey())->max('number')) + 1;
            $version = new LibraryBlockVersion(['library_block_id' => $library->getKey(), 'number' => $next, 'fields' => $fields, 'created_by' => $by->getKey()]);
            $version->save();

            return $version;
        });
    }
}
