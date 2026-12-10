<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use Lunar\Models\CartLine as LunarCartLine;
use Lunar\Models\ProductVariant;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One variant in a contract cart. Its price is never stored: App\Lunar\Cart\GuardedUnitPrice
 * prices it on every calculation.
 *
 * @property int $contract_id
 */
final class CartLine extends LunarCartLine implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var list<string> */
    protected $fillable = ['quantity'];

    /** @var list<string> */
    protected $guarded = ['*'];

    /** Why the line is left out of the cart's totals, or null while the contract still sells and prices it. */
    public ?string $unavailableReason = null;

    public function initializeOwnedCatalogueRecord(): void
    {
        $this->disableLogging();
    }

    protected function validateCatalogueWrite(): void
    {
        if (($this->exists && $this->isDirty(['cart_id', 'purchasable_type', 'purchasable_id']))
            || $this->purchasable_type !== ProductVariant::morphName()
            || ! Cart::query()->whereKey($this->cart_id)->exists()
            || ! ContractProductVariant::query()->where('product_variant_id', $this->purchasable_id)->exists()) {
            throw new ContractMismatch;
        }
    }
}
