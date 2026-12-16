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
 *   and removes client data first: pick-list choices, and contract keys (the library is global and
 *   seen across clients). Names, types and Required are kept. A field's answers (`from`, `vary_by`)
 *   are kept by name, for example {component: "Sites", field: "Site name"}. Built-in fields stay with
 *   their component, and a ready-made card saves only the fields added to it.
 * - entry() turns those names back into keys, but only for cards already on this contract; an answer whose
 *   card is not here is left out (the pick list is typed, the number is the same for everyone).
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

        $cards = $this->cards();

        return [
            'type' => BlueprintBlock::TYPE,
            'key' => null,
            'data' => [
                'name' => $block->name,
                'icon' => $block->icon,
                'source' => ['library_block_id' => $block->getKey(), 'version' => $saved->number],
                'fields' => array_map(fn (array $field): array => [...$this->resolved($field, $cards), 'key' => null], $saved->fields),
            ],
        ];
    }

    /**
     * Every card of the current contract: key, name and fields.
     *
     * @return list<array{key: string, name: string, fields: array<string, string>}>
     */
    private function cards(): array
    {
        $cards = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $cards[] = ['key' => $block['key'], 'name' => (string) $block['data']['name'], 'fields' => array_column($block['data']['fields'], 'label', 'key')];
                }
            }
        }

        return $cards;
    }

    /**
     * A library field's answers by name become keys of this contract's cards, or are left out.
     *
     * @param  array<string, mixed>  $field
     * @param  list<array{key: string, name: string, fields: array<string, string>}>  $cards
     * @return array<string, mixed>
     */
    private function resolved(array $field, array $cards): array
    {
        foreach (['from', 'vary_by'] as $answer) {
            $named = $field[$answer] ?? null;
            unset($field[$answer]);

            if (! is_array($named) || ! is_string($named['component'] ?? null) || ! is_string($named['field'] ?? null)) {
                continue;
            }

            foreach ($cards as $card) {
                $key = mb_strtolower($card['name']) === mb_strtolower($named['component']) ? array_search(mb_strtolower($named['field']), array_map('mb_strtolower', $card['fields']), true) : false;

                if ($key !== false) {
                    $field[$answer] = ['block' => $card['key'], 'field' => (string) $key];

                    break;
                }
            }
        }

        return $field;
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
        app(BlueprintEditing::class)->require($by);

        if (! $this->context->has()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $stored = ContractPart::query()->where('part', $part->value)->first()->blocks ?? [];
        $block = collect($stored)->first(fn (array $block): bool => $block['type'] === BlueprintBlock::TYPE && $block['key'] === $blockKey)
            ?? throw new ContractRulesRefused('That block isn’t in this contract.');
        $component = $block['data']['component'] ?? null;
        $names = [];

        foreach ($this->cards() as $card) {
            $names[$card['key']] = $card;
        }

        // A ready-made card saves only the fields added to it: the built-in ones stay with their component.
        $kept = array_filter($block['data']['fields'], fn (array $field): bool => ($field['engine'] ?? null) === null && ($component === null || ($field['own'] ?? false) === true));
        $fields = array_values(array_map(function (array $field) use ($names): array {
            $saved = ['label' => $field['label'], 'type' => $field['type'], 'required' => $field['required'], 'filled_by' => $field['filled_by'], 'shows_on' => $field['shows_on'], 'choices' => [], ...(isset($field['unit']) ? ['unit' => $field['unit']] : [])];

            foreach (['from', 'vary_by'] as $answer) {
                $target = $field[$answer] ?? null;
                $card = is_array($target) ? ($names[$target['block'] ?? ''] ?? null) : null;

                if ($card !== null && isset($card['fields'][$target['field']])) {
                    $saved[$answer] = ['component' => $card['name'], 'field' => $card['fields'][$target['field']]];
                }
            }

            return $saved;
        }, $kept));

        if ($into !== null && $into->component !== $component) {
            throw new ContractRulesRefused('That library block belongs to a different component.');
        }

        return DB::transaction(function () use ($into, $block, $fields, $by, $component): LibraryBlockVersion {
            if ($into === null) {
                $library = new LibraryBlock(['name' => $block['data']['name'], 'icon' => $block['data']['icon'], 'component' => $component]);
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
