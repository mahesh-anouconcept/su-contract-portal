<?php

use App\ContractEngine\Blocks\ContractProductOptions;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Language;

/** A contract price for a variant, saved through the audited model in the current contract. */
function cataloguePrice(int $variant, int $group, int $currency, int $cents): Price
{
    $price = new Price(['price' => $cents]);
    $price->forceFill([
        'priceable_type' => ProductVariant::morphName(),
        'priceable_id' => $variant,
        'customer_group_id' => $group,
        'currency_id' => $currency,
    ])->save();

    return $price;
}

function catalogueSelection(ProductVariant $variant): ContractProductVariant
{
    $product = ContractProduct::query()->where('product_id', $variant->product_id)->first();
    if ($product === null) {
        $product = new ContractProduct;
        $product->product_id = $variant->product_id;
        $product->save();
    }

    $selection = new ContractProductVariant;
    $selection->forceFill(['product_id' => $product->product_id, 'product_variant_id' => $variant->id])->save();

    return $selection;
}

/** A product in the current contract (task 6A's contract_products), returning the product id. */
function builderProduct(string $name = 'Chef jacket'): int
{
    Language::query()->firstOr(fn () => Language::factory()->create(['code' => 'en', 'default' => true]));
    $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => $name]))])]);
    $selection = new ContractProduct;
    $selection->product_id = $product->id;
    $selection->save();
    app()->forgetInstance(ContractProductOptions::class);

    return $product->id;
}

/** A published Lunar product that the current contract sells. Returns the product id. */
function contractProduct(): int
{
    if (! Language::query()->where('default', true)->exists()) {
        Language::factory()->create(['code' => 'en', 'default' => true]);
    }

    $product = Product::factory()->create(['status' => 'published']);
    $selection = new ContractProduct;
    $selection->product_id = $product->id;
    $selection->save();

    return $product->id;
}
