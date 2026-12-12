<?php

namespace App\Lunar\Models;

use App\Models\Concerns\AuditedWrites;
use Database\Factories\CatalogueProductFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Lunar\Models\Product as LunarProduct;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lunar's product with every write audited and refused if it skips model events. Products are
 * shared by all contracts, so their audit rows carry no contract id.
 */
final class Product extends LunarProduct implements AuditableContract
{
    use Auditable, AuditedWrites;

    /** What the item costs us: staff only, so it never leaves the model in an array, a JSON or an export. */
    protected $hidden = ['cost_cents'];

    protected static function newFactory(): CatalogueProductFactory
    {
        return CatalogueProductFactory::new();
    }

    /**
     * The order lines for this product. Order lines are contract-scoped, so a sum over them only
     * counts the signed-in contract's own orders.
     *
     * @return HasMany<OrderLine, $this>
     */
    public function orderLines(): HasMany
    {
        return $this->hasMany(OrderLine::class, 'product_id');
    }
}
