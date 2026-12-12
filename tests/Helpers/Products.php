<?php

use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\OptionWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use Lunar\FieldTypes\Number;
use Lunar\FieldTypes\Text;
use Lunar\Models\Collection as ProductGroup;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\ProductType;

/**
 * A scrub top with a size by colour grid through the audited writers, as the product editor shows it.
 * Needs a signed-in staff member holding the catalogue permissions (a super admin does).
 *
 * @param  list<string>  $sizes
 * @param  list<string>  $colours
 * @return array{product: Product, variants: array<string, ProductVariant>}
 */
function editorProduct(string $name = 'Scrub top · Navy', array $sizes = ['XS', 'S', 'M'], array $colours = ['Navy', 'Black']): array
{
    $options = app(OptionWrites::class);
    $size = ProductOption::query()->where('handle', 'size')->first() ?? $options->addOption('Size', 'size');
    $colour = ProductOption::query()->where('handle', 'colour')->first() ?? $options->addOption('Colour', 'colour');
    $valueId = fn (ProductOption $option, string $label): int => (int) (ProductOptionValue::query()->where('product_option_id', $option->getKey())->get()
        ->first(fn (ProductOptionValue $value): bool => $value->translate('name') === $label)?->getKey() ?? $options->addValue((int) $option->getKey(), $label)->getKey());
    $sizeIds = collect($sizes)->mapWithKeys(fn (string $label): array => [$label => $valueId($size, $label)]);
    $colourIds = collect($colours)->mapWithKeys(fn (string $label): array => [$label => $valueId($colour, $label)]);

    $product = app(ProductWrites::class)->create([
        'name' => $name, 'description' => 'Four-way stretch scrub top.', 'status' => 'published',
        'product_type_id' => ProductType::query()->firstOrFail()->getKey(),
    ]);
    $variants = [];

    foreach ($sizes as $sizeLabel) {
        foreach ($colours as $colourLabel) {
            $variant = app(VariantWrites::class)->create($product, ['sku' => 'ST-'.strtoupper($colourLabel).'-'.$sizeLabel, 'option_value_ids' => [$sizeIds[$sizeLabel], $colourIds[$colourLabel]]]);
            app(StockWrites::class)->set($variant, 20, 'Opening count');
            $variant->attribute_data = ($variant->attribute_data ?? collect())->put('base_price_cents', new Number(4200));
            $variant->save();
            $variants[$colourLabel.' '.$sizeLabel] = $variant->refresh();
        }
    }

    return ['product' => $product->refresh(), 'variants' => $variants];
}

function productGroup(string $name): ProductGroup
{
    return ProductGroup::factory()->create(['attribute_data' => collect(['name' => new Text($name)])]);
}
