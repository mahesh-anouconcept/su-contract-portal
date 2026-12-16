<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * Saves one part of the current contract. The only way the builder writes a part, so every save:
 * - is by active staff with MFA who hold "Update contracts" (re-read, not trusted from the page);
 * - runs in one transaction with the contract row locked, so a part and the contract columns it
 *   feeds (client name, end date) change together or not at all;
 * - is checked by the block registry (in ContractPart itself) and audited before and after;
 * - refused when the part changed since the screen loaded it (a stale token), so two people
 *   editing one tab never overwrite each other silently.
 * - leaves blueprint blocks alone unless the caller passes `blueprint: true` (only the Blueprint screen does), and checks
 *   the relations between blueprint blocks across the whole contract, under the same lock.
 * The cached settings are cleared by ContractPart's own saved hook, after commit.
 */
final class ContractParts
{
    public const UPDATE_PERMISSION = 'Update:Contract';

    public function __construct(private readonly ContractContext $context) {}

    /**
     * Every saved part of the current contract, keyed by part name.
     *
     * @return array<string, ContractPart>
     */
    public function all(): array
    {
        return ContractPart::query()->get()->keyBy(fn (ContractPart $part): string => $part->part->value)->all();
    }

    /**
     * What a part holds right now, as a short fingerprint. The builder keeps it from the moment it
     * fills a tab, and save() refuses if it has changed since.
     */
    public function token(ContractPartName $name): string
    {
        return self::tokenOf(ContractPart::query()->where('part', $name->value)->first());
    }

    /** One fingerprint for every part: what the publish dialog showed. */
    public function stateToken(): string
    {
        return sha1(implode('|', array_map(fn (ContractPartName $name): string => $this->token($name), ContractPartName::cases())));
    }

    private static function tokenOf(?ContractPart $part): string
    {
        return sha1((string) json_encode($part === null ? [] : $part->blocks));
    }

    /**
     * @param  mixed  $blocks  list of `{type, key?, data}`; keys the part doesn't hold are refused
     * @param  string  $loaded  token() of the part when the person's screen loaded it
     * @param  bool  $blueprint  false (the old page, set-up and the seeder): blueprint blocks in `$blocks` are ignored and the stored ones stay as they are
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function save(ContractPartName $name, mixed $blocks, Staff $by, string $loaded, bool $blueprint = false): ContractPart
    {
        return DB::transaction(function () use ($name, $blocks, $by, $loaded, $blueprint): ContractPart {
            StaffActor::require($by, self::UPDATE_PERMISSION);
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            // An ended contract's draft can still be edited: staff extend it by publishing a version with a later end date (G2).
            if ($contract->status === ContractStatus::Archived) {
                throw new ContractRulesRefused('This contract is archived, so it can’t be changed.');
            }

            $part = ContractPart::query()->where('part', $name->value)->lockForWrite()->first();

            if (! hash_equals(self::tokenOf($part), $loaded)) {
                throw new ContractRulesRefused('Someone else changed this tab. Reload to see their changes.');
            }

            if (! $blueprint) {
                $blocks = $this->keepStoredBlueprint($blocks, $part->blocks ?? []);
            }

            // Relations first: removing a linked field is reported as that, not as an incomplete part. The tidy copy is only for the check.
            $stored = array_map(fn (ContractPart $saved): array => $saved->blocks, $this->all());
            BlueprintRelations::check([...$stored, $name->value => app(BlockRegistry::class)->normalise($name, $blocks, $part->blocks ?? [])], $stored);

            $part ??= new ContractPart;
            $part->forceFill(['part' => $name, 'blocks' => $blocks])->save();
            BlueprintRelations::check(array_map(fn (ContractPart $saved): array => $saved->blocks, $this->all()));

            if ($name === ContractPartName::BasicInfo) {
                $this->syncContract($contract, $part->blocks);
            }

            return $part;
        });
    }

    /**
     * The old save path: payload blueprint blocks are dropped, and each stored one goes back at its stored
     * index (or the end of the list). A limit that the hidden blocks cause is refused by name.
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $stored
     *
     * @throws ContractRulesRefused
     */
    private function keepStoredBlueprint(mixed $given, array $stored): mixed
    {
        if (! is_array($given) || ! array_is_list($given)) {
            return $given;
        }

        $isBlueprint = fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === BlueprintBlock::TYPE;
        $merged = array_values(array_filter($given, fn (mixed $block): bool => ! $isBlueprint($block)));
        $kept = array_filter($stored, $isBlueprint);

        foreach ($kept as $index => $block) {
            array_splice($merged, min($index, count($merged)), 0, [$block]);
        }

        if ($kept === []) {
            return $merged;
        }

        $counted = [BlueprintBlock::TYPE, ContractSnapshot::CUSTOM_FIELDS_BLOCK];
        $fields = array_sum(array_map(fn (mixed $block): int => is_array($block) && in_array($block['type'] ?? null, $counted, true) && is_array($block['data']['fields'] ?? null) ? count($block['data']['fields']) : 0, $merged));
        $names = implode(', ', array_map(fn (array $block): string => '“'.(string) $block['data']['name'].'”', $kept));

        if (count($merged) > BlockRegistry::MAX_BLOCKS_PER_PART) {
            throw new ContractRulesRefused("This part is full: it holds blueprint blocks the old page can’t show ({$names}). Remove another block first.");
        }

        if ($fields > BlockRegistry::MAX_FIELDS_PER_PART) {
            throw new ContractRulesRefused("This part has too many fields: the blueprint blocks the old page can’t show ({$names}) count towards the limit of ".BlockRegistry::MAX_FIELDS_PER_PART.'.');
        }

        return $merged;
    }

    /**
     * Basic info feeds the contract's client name. The dates stay in the draft until a version is published
     * (ContractDates reads them from the live version).
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     */
    private function syncContract(Contract $contract, array $blocks): void
    {
        $data = array_column($blocks, 'data', 'type');

        $contract->forceFill([
            'client_name' => $data['client_details']['client_name'] ?? null,
        ])->save();
    }
}
