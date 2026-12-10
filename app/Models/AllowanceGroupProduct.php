<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lunar\Models\Product;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A contract product that counts against an allowance group. A product counts in one group only,
 * and only this contract's products can be linked (composite foreign key to contract_products).
 *
 * @property int $id
 * @property int $contract_id
 * @property int $allowance_group_id
 * @property int $product_id
 */
class AllowanceGroupProduct extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /** @return BelongsTo<AllowanceGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AllowanceGroup::class, 'allowance_group_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
