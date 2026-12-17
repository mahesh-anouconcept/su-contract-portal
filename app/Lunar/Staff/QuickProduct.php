<?php

namespace App\Lunar\Staff;

use App\Lunar\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Models\ProductType;

/**
 * Quick add: the smallest product a person can sell, in the global catalogue. A name, a SKU, a catalogue price and optional care instructions become one product with one
 * variant and its reference price, in one transaction, through the audited writers (ProductWrites, VariantWrites, PriceWrites), each of which
 * checks its own permission. It has no category: grouping belongs to the contract (ContractProductGroups).
 */
final class QuickProduct
{
    use ActsAsStaff;

    public function __construct(private readonly ProductWrites $products, private readonly VariantWrites $variants, private readonly PriceWrites $prices) {}

    public function create(string $name, string $sku, int $baseCents, string $care = ''): Product
    {
        $this->actor('Create:Product');
        $this->validated(['name' => trim($name), 'sku' => trim($sku), 'care' => $care], ['name' => ['required', 'string', 'max:255'], 'sku' => ['required', 'string', 'max:255'], 'care' => ['nullable', 'string', 'max:5000']]);
        $type = ProductType::query()->orderBy('id')->value('id') ?? throw ValidationException::withMessages(['name' => 'Add a product type in the catalogue settings before adding products.']);

        return DB::transaction(function () use ($name, $sku, $baseCents, $type, $care): Product {
            $product = $this->products->create(['name' => trim($name), 'description' => trim($care), 'status' => 'published', 'product_type_id' => (int) $type]);
            $variant = $this->variants->create($product, ['sku' => trim($sku)]);
            $this->prices->setVariantPrice($variant, $baseCents);

            return $product;
        });
    }
}
