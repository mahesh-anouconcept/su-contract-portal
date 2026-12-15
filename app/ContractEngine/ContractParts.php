<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlockRegistry;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Audit;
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
 * The cached settings are cleared by ContractPart's own saved hook, after commit.
 */
final class ContractParts
{
    public const UPDATE_PERMISSION = 'Update:Contract';

    public function __construct(private readonly ContractContext $context, private readonly BlockRegistry $registry) {}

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

    /**
     * What one block holds right now, as a fingerprint worked out on the server only: sha1 of the canonical
     * JSON of `{type, key, data}` (keys sorted at every level, a fixed set of encoding flags). A block that
     * is not saved yet has its own token, so a second person creating the same block is caught too.
     */
    public function blockToken(ContractPartName $name, ?string $blockKey, string $type): string
    {
        $part = ContractPart::query()->where('part', $name->value)->first();

        return self::tokenOfBlock($part === null ? null : $this->findBlock($part->blocks, $blockKey, $type), $type, $blockKey);
    }

    /**
     * @param  array{type: string, key: string, data: array<string, mixed>}|null  $block
     */
    private static function tokenOfBlock(?array $block, string $type, ?string $key): string
    {
        if ($block === null) {
            return sha1("absent|{$type}|".($key ?? ''));
        }

        return sha1(self::canonical(['type' => $block['type'], 'key' => $block['key'], 'data' => $block['data']]));
    }

    private static function canonical(mixed $value): string
    {
        return (string) json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sorted(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * The block addressed by its key. With no key, the part's one block of that type (a singleton).
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     * @return array{type: string, key: string, data: array<string, mixed>}|null
     */
    private function findBlock(array $blocks, ?string $key, string $type): ?array
    {
        foreach ($blocks as $block) {
            if ($key !== null ? $block['key'] === $key : $block['type'] === $type) {
                return $block;
            }
        }

        return null;
    }

    /**
     * Saves one block of a part: the autosave of the contract editor. It locks the contract, then the part, refuses
     * when the block changed since the screen loaded it (ContractBlockChanged, with who saved last), replaces only that block
     * (addressed by its key; the type is used only to create a missing singleton), has the registry check the whole list, and
     * writes it. A save that changes nothing writes nothing, so it leaves no audit row.
     *
     * @param  array<string, mixed>  $data  the block's whole data
     * @param  string  $loaded  blockToken() when the person's screen loaded the block
     * @return array{key: string, token: string, data: array<string, mixed>} the stored block's key and token, read back from the row
     *
     * @throws ContractBlockChanged
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function saveBlock(Contract $for, ContractPartName $name, ?string $blockKey, string $type, array $data, Staff $by, string $loaded): array
    {
        return DB::transaction(function () use ($for, $name, $blockKey, $type, $data, $by, $loaded): array {
            StaffActor::require($by, self::UPDATE_PERMISSION);

            if ($for->getKey() !== $this->context->id()) {
                throw new ContractRulesRefused('That isn’t the contract that is open.');
            }

            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            if ($contract->status === ContractStatus::Archived) {
                throw new ContractRulesRefused('This contract is archived, so it can’t be changed.');
            }

            $definition = $this->registry->find($name, $type);
            $part = ContractPart::query()->where('part', $name->value)->lockForWrite()->first();
            $blocks = $part === null ? [] : $part->blocks;
            $current = $this->findBlock($blocks, $blockKey, $type);

            if ($blockKey !== null && $current === null) {
                throw $this->changed($part);
            }

            if (! hash_equals(self::tokenOfBlock($current, $type, $blockKey), $loaded)) {
                throw $this->changed($part);
            }

            $replaced = false;
            $list = array_map(function (array $block) use ($current, $data, &$replaced): array {
                if ($current !== null && $block['key'] === $current['key']) {
                    $replaced = true;

                    return [...$block, 'data' => $data];
                }

                return $block;
            }, $blocks);

            if (! $replaced) {
                $list[] = ['type' => $definition->type(), 'data' => $data];
            }

            $tidy = $this->registry->normalise($name, $list, $blocks);

            if ($part === null || self::canonical($tidy) !== self::canonical($blocks)) {
                $part ??= new ContractPart;
                $part->forceFill(['part' => $name, 'blocks' => $list])->save(); // the model tidies the list again, and gives a new block its key

                if ($name === ContractPartName::BasicInfo) {
                    $this->syncContract($contract, $part->blocks);
                }
            }

            $stored = $this->findBlock($part->blocks, $current['key'] ?? null, $type)
                ?? throw new ContractRulesRefused('The block could not be read back after it was saved.');

            return ['key' => $stored['key'], 'token' => self::tokenOfBlock($stored, $type, $stored['key']), 'data' => $stored['data']];
        });
    }

    private function changed(?ContractPart $part): ContractBlockChanged
    {
        $audit = $part === null ? null : Audit::query()->where('auditable_type', $part->getMorphClass())->where('auditable_id', $part->getKey())->latest('id')->first();
        $user = $audit?->user;
        $who = $user instanceof Staff ? $user->full_name : null;

        return new ContractBlockChanged($who, $audit?->created_at);
    }

    private static function tokenOf(?ContractPart $part): string
    {
        return sha1((string) json_encode($part === null ? [] : $part->blocks));
    }

    /**
     * @param  mixed  $blocks  list of `{type, key?, data}`; keys the part doesn't hold are refused
     * @param  string  $loaded  token() of the part when the person's screen loaded it
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function save(ContractPartName $name, mixed $blocks, Staff $by, string $loaded): ContractPart
    {
        return DB::transaction(function () use ($name, $blocks, $by, $loaded): ContractPart {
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

            $part ??= new ContractPart;
            $part->forceFill(['part' => $name, 'blocks' => $blocks])->save();

            if ($name === ContractPartName::BasicInfo) {
                $this->syncContract($contract, $part->blocks);
            }

            return $part;
        });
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
