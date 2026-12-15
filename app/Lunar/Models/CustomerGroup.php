<?php

namespace App\Lunar\Models;

use App\ContractEngine\ClientIdentity;
use App\Enums\ContractStatus;
use App\Exceptions\ContractMismatch;
use App\Models\Contract;
use App\Models\Contracts\ContractOwned;
use App\Support\ContractContext;
use Lunar\Models\CustomerGroup as LunarCustomerGroup;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** @property int $contract_id */
final class CustomerGroup extends LunarCustomerGroup implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var list<string> */
    protected $fillable = ['name', 'handle'];

    public static function provisionFor(Contract $contract): void
    {
        if ($contract->status === ContractStatus::Archived) {
            return;
        }

        app(ContractContext::class)->run($contract, fn () => self::query()->firstOrCreate([], [
            'name' => app(ClientIdentity::class)->legalName($contract),
            'handle' => 'contract-'.$contract->id,
        ]));
    }

    public function initializeOwnedCatalogueRecord(): void
    {
        $this->disableLogging();
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->default) {
            throw new ContractMismatch('A contract group cannot be the default Lunar group.');
        }
    }
}
