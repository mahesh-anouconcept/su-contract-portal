<?php

namespace App\ContractEngine;

use App\Auth\StaffContractGrants;
use App\Auth\StaffRoles;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Makes a draft contract: the contract row, its head office, the creator's access, and the required field groups. The one way a contract
 * is added, for Start blank and for the guided assistant. Everything runs in one transaction, so a contract never exists half made.
 */
final class NewContract
{
    /** The name as stored: control characters taken out, trimmed. */
    public static function cleanName(string $name): string
    {
        return trim(preg_replace('/\p{Cc}/u', '', $name) ?? '');
    }

    /**
     * @throws ContractRulesRefused when a contract already has this name (names are unique, whatever the capitals)
     */
    public function create(string $name, Staff $by, bool $blank = false): Contract
    {
        try {
            return $this->make($name, $by, $blank);
        } catch (UniqueConstraintViolationException) {
            throw new ContractRulesRefused('A contract with this name already exists. Use a different name, for example with the year.');
        }
    }

    private function make(string $name, Staff $by, bool $blank): Contract
    {
        return DB::transaction(function () use ($name, $by, $blank): Contract {
            $contract = new Contract(['name' => self::cleanName($name), 'status' => ContractStatus::Draft, 'started_blank' => $blank]);
            $contract->save();
            // Every contract has a head office from the start: the first person invited belongs to it.
            app(AccountTree::class)->createHeadOffice($contract);

            if (Auth::guard(StaffRoles::GUARD)->user() instanceof Staff) {
                app(StaffContractGrants::class)->grantToCreator($contract, $by);
            }

            // Every contract starts with the required field groups (Client details, Contract period, Main admin, Who pays and the rest),
            // except one started blank: that one is built by hand in Structure, with nothing added for it.
            if (! $blank && $by->can(ContractParts::UPDATE_PERMISSION)) {
                app(ContractContext::class)->run($contract, fn () => app(RequiredFieldGroups::class)->ensure($by));
            }

            return $contract;
        });
    }
}
