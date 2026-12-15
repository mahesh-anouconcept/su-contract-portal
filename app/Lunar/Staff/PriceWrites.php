<?php

namespace App\Lunar\Staff;

use App\Audit\AuditChain;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\FieldTypes\Number;

/**
 * The only way staff change the catalogue reference price of a variant, the base price of a whole
 * product, and what a product costs us. All money is integer cents. Each call checks the
 * permission, validates, and writes in one transaction through the audited models. The cost is
 * staff only: it is on the product's hidden attributes and no client page reads it.
 */
final class PriceWrites
{
    use ActsAsStaff;

    public const MAX_CENTS = 100_000_000;

    /**
     * Set the base price: the cheapest variant takes the new price and every other variant moves by
     * the same amount, so size surcharges are kept. Variants with no price take the new price.
     */
    public function setBasePrice(Product $product, int $cents): void
    {
        $this->actor('Update:Product');
        $this->actor('Update:ProductVariant');
        $clean = $this->validated(['cents' => $cents], ['cents' => ['required', 'integer', 'min:1', 'max:'.self::MAX_CENTS]]);

        DB::transaction(function () use ($product, $clean): void {
            // Audit head before any variant lock, the order an order takes them in (see OrderStock).
            app(AuditChain::class)->lockHead();
            $product = Product::query()->whereKey($product->getKey())->lockForWrite()->firstOrFail();
            $variants = ProductVariant::query()->where('product_id', $product->getKey())->orderBy('id')->lockForWrite()->get();
            $priced = $variants->map(fn (ProductVariant $variant): ?int => $variant->basePriceCents())->filter()->all();
            $shift = $priced === [] ? 0 : $clean['cents'] - min($priced);

            foreach ($variants as $variant) {
                $current = $variant->basePriceCents();
                $new = $current === null ? $clean['cents'] : $current + $shift;
                if ($new < 1 || $new > self::MAX_CENTS) {
                    throw ValidationException::withMessages(['price' => 'That price would put a size outside the allowed range.']);
                }
                if ($new !== $current) {
                    $this->store($variant, $new);
                }
            }
        });
    }

    public function setVariantPrice(ProductVariant $variant, int $cents): void
    {
        $this->actor('Update:ProductVariant');
        $clean = $this->validated(['cents' => $cents], ['cents' => ['required', 'integer', 'min:1', 'max:'.self::MAX_CENTS]]);

        DB::transaction(function () use ($variant, $clean): void {
            app(AuditChain::class)->lockHead();
            $this->store(ProductVariant::query()->whereKey($variant->getKey())->lockForWrite()->firstOrFail(), $clean['cents']);
        });
    }

    /** What one item costs us, or null to clear it. */
    public function setCost(Product $product, ?int $cents): void
    {
        $this->actor('Update:Product');
        $clean = $this->validated(['cents' => $cents], ['cents' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_CENTS]]);

        DB::transaction(function () use ($product, $clean): void {
            $product = Product::query()->whereKey($product->getKey())->lockForWrite()->firstOrFail();
            $product->forceFill(['cost_cents' => $clean['cents']])->save();
        });
    }

    private function store(ProductVariant $variant, int $cents): void
    {
        $variant->attribute_data = ($variant->attribute_data ?? collect())->put('base_price_cents', new Number($cents));
        $variant->save();
    }
}
