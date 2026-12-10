<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property int $id
 * @property int $contract_id
 * @property int $product_id
 */
final class ContractProduct extends Model implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->exists && $this->isDirty('product_id')) {
            throw new ContractMismatch;
        }
    }
}
