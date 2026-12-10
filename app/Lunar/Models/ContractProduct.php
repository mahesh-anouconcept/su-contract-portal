<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
use Lunar\Models\Product;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property int $id
 * @property int $contract_id
 * @property int $product_id
 */
final class ContractProduct extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }
    use RecycleBinRecord;

    public static function recycleTypeLabel(): string
    {
        return 'Contract product';
    }

    public function recycleLabel(): string
    {
        return "Product #{$this->product_id}";
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [Product::withTrashed()->find($this->product_id)];
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->exists && $this->isDirty('product_id')) {
            throw new ContractMismatch;
        }
    }
}
