<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Lunar\Models\ProductVariant;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property int $id
 * @property int $contract_id
 * @property int $product_id
 * @property int $product_variant_id
 */
final class ContractProductVariant extends Model implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    protected function validateCatalogueWrite(): void
    {
        if (($this->exists && $this->isDirty(['product_id', 'product_variant_id']))
            || ! ContractProduct::query()->where('product_id', $this->product_id)->exists()
            || ! ProductVariant::query()->whereKey($this->product_variant_id)->where('product_id', $this->product_id)->exists()) {
            throw new ContractMismatch;
        }
    }
}
