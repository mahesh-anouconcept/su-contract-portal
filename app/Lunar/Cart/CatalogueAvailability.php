<?php

namespace App\Lunar\Cart;

use App\Lunar\Catalogue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Lunar\Base\Purchasable;
use Lunar\Models\ProductVariant;
use Lunar\Validation\BaseValidator;

/**
 * Replaces Lunar's CartLineAvailability (customer-group and channel pivots) with the contract
 * catalogue: the variant must be selected by the contract, its product published, and priced
 * for the contract's group.
 */
final class CatalogueAvailability extends BaseValidator
{
    public function validate(): bool
    {
        $purchasable = $this->parameters['purchasable'] ?? null;

        if (! $purchasable instanceof Purchasable) {
            $cart = $this->parameters['cart'] ?? null;
            $lineId = $this->parameters['cartLineId'] ?? null;
            $purchasable = $cart?->lines->first(fn ($line): bool => $line->id === $lineId)?->purchasable;
        }

        try {
            $available = $purchasable instanceof ProductVariant && app(Catalogue::class)->unitPrice($purchasable->id) !== null;
        } catch (ModelNotFoundException) {
            $available = false;
        }

        return $available ? $this->pass() : $this->fail('purchasable', 'This item is not available to your contract.');
    }
}
