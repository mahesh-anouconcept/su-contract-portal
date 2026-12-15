<?php

use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\PriceWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use App\Orders\Checkout;
use App\Orders\OrderExits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * G1: the global lock order, proved from the row-lock statements themselves.
 * Staff writes: product, then audit head, then variants. Orders: people, then audit head, then allowance
 * accounts, then variants. No path may take them the other way round (that is how two of them deadlock).
 */

const LOCK_LABELS = [
    'lunar_products' => 'product', 'audit_chain_head' => 'head', 'lunar_product_variants' => 'variants',
    'allowance_accounts' => 'accounts', 'contract_user' => 'people', 'order_details' => 'order',
];

/**
 * The first position of each kind of row lock a callback takes, in order.
 *
 * @return list<string> labels in order of first lock
 */
function locksTaken(Closure $callback): array
{
    $seen = [];
    DB::listen(function ($query) use (&$seen) {
        $sql = strtolower($query->sql);

        if (! str_contains($sql, ' for update') && ! str_contains($sql, ' for no key update')) {
            return;
        }

        if (preg_match('/from "(\w+)"/', $sql, $table) === 1 && isset(LOCK_LABELS[$table[1]])) {
            $seen[] = LOCK_LABELS[$table[1]];
        }
    });
    $callback();

    return array_values(array_unique($seen));
}

/** Asserts the labels appear in this order (others may appear between). */
function expectLockOrder(array $taken, array $expected): void
{
    $positions = array_map(fn (string $label) => array_search($label, $taken, true), $expected);

    expect($positions)->each->not->toBeFalse();
    expect($positions)->toBe(collect($positions)->sort()->values()->all(), 'locks taken in the order '.implode(', ', $taken));
}

beforeEach(function () {
    $this->w = shopWorld();
    $this->person = $this->w['eastUser'];
    $this->staff = fn () => signedIn(staffWith(['Cancel:Order', 'Update:Product', 'Update:ProductVariant', 'Update:ProductStock']));
});

it('takes the audit head before the variant when staff set a stock count', function () {
    ($this->staff)();
    $variant = ProductVariant::query()->findOrFail($this->w['tops']->id);

    expectLockOrder(locksTaken(fn () => app(StockWrites::class)->set($variant, 50, 'Count')), ['head', 'variants']);
});

it('takes the audit head before the variant when staff edit a variant', function () {
    ($this->staff)();
    $variant = ProductVariant::query()->findOrFail($this->w['tops']->id);

    expectLockOrder(locksTaken(fn () => app(VariantWrites::class)->update($variant, ['sku' => $variant->sku, 'unavailable' => true])), ['head', 'variants']);
});

it('takes the product, then the audit head, then the variants when staff set a base price', function () {
    ($this->staff)();
    $product = Product::query()->findOrFail($this->w['topsProduct']);

    expectLockOrder(locksTaken(fn () => app(PriceWrites::class)->setBasePrice($product, 1234)), ['product', 'head', 'variants']);
});

it('takes the audit head before the variant when staff set one size price', function () {
    ($this->staff)();
    $variant = ProductVariant::query()->findOrFail($this->w['tops']->id);

    expectLockOrder(locksTaken(fn () => app(PriceWrites::class)->setVariantPrice($variant, 1234)), ['head', 'variants']);
});

it('locks the variants inside checkout, after the people, the audit head and the allowance accounts', function () {
    stockCart($this->person, $this->w['tops'], 1);
    actAs($this->person);

    $taken = locksTaken(fn () => app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid()));

    expect($taken)->toContain('variants');
    expectLockOrder($taken, ['people', 'head', 'accounts', 'variants']);
});

it('takes the audit head before the accounts and the variants when the rest of an order is cancelled', function () {
    $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 2);
    forceState($order->order_id, 'partially_shipped');
    DB::table('lunar_order_lines')->where('order_id', $order->order_id)->update(['shipped' => 1]);
    ($this->staff)();

    $taken = locksTaken(fn () => app(OrderExits::class)->cancelRest($order->order_id, signedIn(staffWith(['Cancel:Order'])), 'Rest not needed'));

    expect($taken)->toContain('order');
    expectLockOrder($taken, ['head', 'accounts', 'variants']);
});
