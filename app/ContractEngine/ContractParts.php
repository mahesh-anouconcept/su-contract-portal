<?php

namespace App\ContractEngine;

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
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function save(ContractPartName $name, mixed $blocks, Staff $by, string $loaded): ContractPart
    {
        return DB::transaction(function () use ($name, $blocks, $by, $loaded): ContractPart {
            StaffActor::require($by, self::UPDATE_PERMISSION);
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            // An ended contract may still get a new end date (Basic info), which brings it back to Live.
            $mayExtend = $contract->status === ContractStatus::Ended && $name === ContractPartName::BasicInfo;

            if ($contract->status === ContractStatus::Archived || ($contract->status === ContractStatus::Ended && ! $mayExtend)) {
                throw new ContractRulesRefused('This contract has ended, so it can’t be changed.');
            }

            $part = ContractPart::query()->where('part', $name->value)->lockForWrite()->first();

            if (! hash_equals(self::tokenOf($part), $loaded)) {
                throw new ContractRulesRefused('Someone else changed this tab. Reload to see their changes.');
            }

            $part ??= new ContractPart;
            $part->forceFill(['part' => $name, 'blocks' => $blocks])->save();

            if ($name === ContractPartName::BasicInfo) {
                $this->syncContract($contract, $part->blocks);
                // A new end date takes effect now: Ending or Ended go back to Live (Task G2).
                app(ContractLifecycle::class)->apply($contract);
            }

            return $part;
        });
    }

    /**
     * Basic info feeds two contract columns: the client's name and the end date (empty means the
     * contract continues).
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     */
    private function syncContract(Contract $contract, array $blocks): void
    {
        $data = array_column($blocks, 'data', 'type');

        $contract->forceFill([
            'client_name' => $data['client_details']['client_name'] ?? null,
            'starts_on' => $data['contract_dates']['starts_on'] ?? null,
            'ends_on' => $data['contract_dates']['ends_on'] ?? null,
        ])->save();
    }
}
