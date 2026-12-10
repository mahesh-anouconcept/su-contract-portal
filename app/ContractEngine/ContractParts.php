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
 * - clears the cached settings only once the transaction has committed.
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
     * @param  mixed  $blocks  list of `{type, key?, data}`; keys the part doesn't hold are refused
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function save(ContractPartName $name, mixed $blocks, Staff $by): ContractPart
    {
        $contractId = $this->context->id();

        return DB::transaction(function () use ($name, $blocks, $by, $contractId): ContractPart {
            StaffActor::require($by, self::UPDATE_PERMISSION);
            $contract = Contract::query()->whereKey($contractId)->lockForUpdate()->firstOrFail();

            if (in_array($contract->status, [ContractStatus::Ended, ContractStatus::Archived], true)) {
                throw new ContractRulesRefused('This contract has ended, so it can’t be changed.');
            }

            $part = ContractPart::query()->where('part', $name->value)->lockForUpdate()->first() ?? new ContractPart;
            $part->forceFill(['part' => $name, 'blocks' => $blocks])->save();

            if ($name === ContractPartName::BasicInfo) {
                $this->syncContract($contract, $part->blocks);
            }

            DB::afterCommit(fn () => ContractSettings::forget($contractId));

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
            'ends_on' => $data['contract_dates']['ends_on'] ?? null,
        ])->save();
    }
}
