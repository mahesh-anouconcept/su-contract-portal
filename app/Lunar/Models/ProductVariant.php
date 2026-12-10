<?php

namespace App\Lunar\Models;

use App\Models\Concerns\AuditedWrites;
use Database\Factories\CatalogueProductVariantFactory;
use Lunar\Models\ProductVariant as LunarProductVariant;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** Lunar's variant with every write audited. Variants (and their stock) are shared by all contracts. */
final class ProductVariant extends LunarProductVariant implements AuditableContract
{
    use Auditable, AuditedWrites;

    protected static function newFactory(): CatalogueProductVariantFactory
    {
        return CatalogueProductVariantFactory::new();
    }
}
