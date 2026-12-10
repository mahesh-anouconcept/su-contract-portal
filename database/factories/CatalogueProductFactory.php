<?php

namespace Database\Factories;

use App\Lunar\Models\Product;
use Lunar\Database\Factories\ProductFactory;

/** Lunar's product factory, building the audited product class (base-class writes are refused). */
class CatalogueProductFactory extends ProductFactory
{
    protected $model = Product::class;
}
