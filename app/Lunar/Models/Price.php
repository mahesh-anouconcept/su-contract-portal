<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Contracts\ContractOwned;
use Lunar\Models\Price as LunarPrice;
use Lunar\Models\ProductVariant;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** @property int $contract_id */
final class Price extends LunarPrice implements AuditableContract, ContractOwned
{
    use Auditable, OwnedCatalogueRecord {
        OwnedCatalogueRecord::transformAudit insteadof Auditable;
    }

    /** @var list<string> */
    protected $fillable = ['price', 'compare_price'];

    /** @var array<string, mixed> */
    protected $attributes = ['min_quantity' => 1];

    /** Why staff changed the price (set by ContractCatalogueWrites); kept on the audit row as its tag. */
    public ?string $changeReason = null;

    /** @return list<string> */
    public function generateTags(): array
    {
        return $this->changeReason === null ? [] : [mb_substr('reason: '.$this->changeReason, 0, 250)];
    }

    protected function validateCatalogueWrite(): void
    {
        if ($this->priceable_type !== ProductVariant::morphName()
            || ! CustomerGroup::query()->whereKey($this->customer_group_id)->exists()
            || ! ContractProductVariant::query()->where('product_variant_id', $this->priceable_id)->exists()) {
            throw new ContractMismatch('The price must belong to this contract’s group and selected variant.');
        }
    }
}
