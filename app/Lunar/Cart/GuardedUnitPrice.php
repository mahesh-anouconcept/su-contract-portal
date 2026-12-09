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
 * whose catalogue link or price has gone is refused, never priced from a fallback.
 */
final class GuardedUnitPrice
{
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

        $price->setRelation('priceable', $purchasable);
        $unitQuantity = $purchasable->getUnitQuantity();
        $line->unitPrice = new Price((int) $price->getRawOriginal('price'), $currency, $unitQuantity);
        $line->unitPriceInclTax = new Price($price->priceIncTax($taxZone instanceof TaxZone ? $taxZone : null)->value, $currency, $unitQuantity);

        return $next($line);
    }
}
