<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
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
final class ContractProductVariant extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }
    use RecycleBinRecord;

    public static function recycleTypeLabel(): string
    {
        return 'Contract variant';
    }

    public function recycleLabel(): string
    {
        $sku = ProductVariant::withTrashed()->whereKey($this->product_variant_id)->value('sku');

        return 'Variant '.(filled($sku) ? $sku : "#{$this->product_variant_id}");
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [
            ContractProduct::withTrashed()->where('product_id', $this->product_id)->first(),
            ProductVariant::withTrashed()->find($this->product_variant_id),
        ];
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
