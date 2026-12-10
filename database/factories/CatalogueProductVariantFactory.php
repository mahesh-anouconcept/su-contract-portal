<?php

namespace Database\Factories;

use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use Lunar\Database\Factories\ProductVariantFactory;

/** Lunar's variant factory, building audited variants of audited products. */
class CatalogueProductVariantFactory extends ProductVariantFactory
{
    protected $model = ProductVariant::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [...parent::definition(), 'product_id' => Product::factory()];
    }
}
