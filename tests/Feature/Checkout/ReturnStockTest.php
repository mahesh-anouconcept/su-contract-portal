<?php

use App\Lunar\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Lunar\Models\TaxClass;

/*
 * G1: a completed return puts the accepted units of a tracked variant back on the shelf. Faulty units
 * do not go back (staff count them by hand), and a warehouse-held variant is never touched.
 */

/** Gives the card line of the return world a variant: tracked with $stock and the units it holds, or warehouse-held. */
function returnVariant(int $lineId, bool $tracked, int $stock = 7): ProductVariant
{
    $t = test();
    $variant = ProductVariant::factory()->create([
        'product_id' => $t->w['product'], 'tax_class_id' => (TaxClass::query()->first() ?? TaxClass::factory()->create())->id,
        'sku' => 'RET-'.$lineId, 'stock' => $stock, 'purchasable' => $tracked ? 'in_stock' : 'always',
    ]);
    DB::table('lunar_order_lines')->where('id', $lineId)->update([
        'purchasable_type' => 'product_variant', 'purchasable_id' => $variant->id, 'stock_held' => $tracked ? DB::raw('quantity') : 0,
    ]);

    return $variant;
}

function shelf(ProductVariant $variant): int
{
    return (int) DB::table('lunar_product_variants')->where('id', $variant->id)->value('stock');
}

beforeEach(function () {
    $this->w = returnWorld();
    $this->order = $this->w['orderId'];
    $this->card = $this->w['card'];
    $this->buyer = $this->w['eastUser'];
});

it('puts the accepted units of a tracked variant back, and writes the movement', function () {
    $variant = returnVariant($this->card, tracked: true);

    $return = finishReturn($this->buyer, $this->order, [$this->card => 2]);

    expect(shelf($variant))->toBe(9)
        ->and(DB::table('stock_movements')->where('product_variant_id', $variant->id)->sole()->reason)->toBe("Return {$return->rma} completed")
        ->and((int) DB::table('lunar_order_lines')->where('id', $this->card)->value('stock_held'))->toBe(1);
});

it('never gives back more than the line holds, across two returns', function () {
    $variant = returnVariant($this->card, tracked: true);

    finishReturn($this->buyer, $this->order, [$this->card => 2]);
    finishReturn($this->buyer, $this->order, [$this->card => 1]);

    expect(shelf($variant))->toBe(10)->and((int) DB::table('lunar_order_lines')->where('id', $this->card)->value('stock_held'))->toBe(0);
});

it('does not put faulty units back on the shelf', function () {
    $variant = returnVariant($this->card, tracked: true);

    finishReturn($this->buyer, $this->order, [$this->card => 2], [$this->card => ['received' => 2, 'condition' => 'faulty']], 'faulty');

    expect(shelf($variant))->toBe(7)->and(DB::table('stock_movements')->where('product_variant_id', $variant->id)->count())->toBe(0);
});

it('leaves a warehouse-held variant alone', function () {
    $variant = returnVariant($this->card, tracked: false, stock: 0);

    finishReturn($this->buyer, $this->order, [$this->card => 2]);

    expect(shelf($variant))->toBe(0)->and(DB::table('stock_movements')->where('product_variant_id', $variant->id)->count())->toBe(0);
});
