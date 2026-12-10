<?php

namespace App\Lunar\Cart;

use App\Exceptions\ContractMismatch;
use App\Lunar\Catalogue;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use Closure;
use Lunar\DataTypes\Price;
use Lunar\Models\Contracts\CartLine as CartLineContract;
use Lunar\Models\ProductVariant;
use Lunar\Models\TaxZone;

/**
 * Replaces Lunar's GetUnitPrice in lunar.cart.pipelines.cart_lines. Every line is priced from the
 * contract group's AUD price for a variant the contract still sells (App\Lunar\Catalogue), on
 * every calculation. Nothing stored on the line or sent by the browser is used as a price. A line
 * whose catalogue link or price has gone, or a variant sold in packs (unit_quantity above 1), is
 * refused, never priced from a fallback. ContractCart leaves such lines out before pricing.
 */
final class GuardedUnitPrice
{
    /**
     * Lunar works out a pack line as (int) round(cents / unit_quantity * quantity, 2), and the (int)
     * cast drops cents. Pack variants are refused until pack pricing is built on whole cents.
     */
    public const PACK_REFUSED = 'Pack pricing is not supported yet.';

    public function __construct(private readonly Catalogue $catalogue) {}

    /** @param Closure(CartLineContract): mixed $next */
    public function handle(CartLineContract $line, Closure $next): mixed
    {
        $cart = $line instanceof CartLine ? $line->cart : null;

        if (! $line instanceof CartLine || ! $cart instanceof Cart || $line->purchasable_type !== ProductVariant::morphName()) {
            throw new ContractMismatch('Only contract cart lines for variants can be priced.');
        }

        $line->assertInCurrentContract();
        $cart->assertMemberOnly();
        $currency = ContractCart::assertAud($cart);
        $taxZone = $cart->taxZone;

        $price = $this->catalogue->price((int) $line->purchasable_id)
            ?? throw new CartRefused('An item in your cart has no price for your contract. Remove it to continue.');
        $purchasable = $line->purchasable;

        if (! $purchasable instanceof ProductVariant || $purchasable->getKey() !== $price->priceable_id) {
            throw new ContractMismatch;
        }

        if ($purchasable->getUnitQuantity() !== 1) {
            throw new CartRefused(self::PACK_REFUSED);
        }

        GstRate::require($purchasable, $taxZone instanceof TaxZone ? $taxZone : null);
        $price->setRelation('priceable', $purchasable);
        $line->unitPrice = new Price((int) $price->getRawOriginal('price'), $currency, 1);
        $line->unitPriceInclTax = new Price($price->priceIncTax($taxZone instanceof TaxZone ? $taxZone : null)->value, $currency, 1);

        return $next($line);
    }
}
