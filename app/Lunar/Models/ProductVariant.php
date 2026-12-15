<?php

namespace App\Lunar\Models;

use App\Lunar\Staff\StockWrites;
use App\Models\Concerns\AuditedWrites;
use Database\Factories\CatalogueProductVariantFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;
use Lunar\FieldTypes\Number;
use Lunar\Models\ProductVariant as LunarProductVariant;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lunar's variant with every write audited. Variants (and their stock) are shared by all contracts.
 *
 * Two staff settings (VariantWrites): whether the portal tracks the stock (Lunar's `purchasable`
 * column: 'in_stock' tracks it, 'always' leaves it to the warehouse, the default) and whether the
 * size is withdrawn (`unavailable_at`). A warehouse-held variant is never refused for its stock count.
 *
 * @property Carbon|null $unavailable_at
 */
final class ProductVariant extends LunarProductVariant implements AuditableContract
{
    use Auditable, AuditedWrites;

    /** The `purchasable` value of a variant whose stock the portal tracks. */
    public const TRACKED = 'in_stock';

    /** The `purchasable` value of a variant the warehouse holds (Lunar's default). */
    public const WAREHOUSE = 'always';

    /**
     * A stock change made anywhere but StockWrites (an order, a later feature, a console edit) still
     * leaves a movement row, so the count never changes without a record.
     */
    protected static function booted(): void
    {
        self::updated(function (self $variant): void {
            if (! $variant->wasChanged('stock') || StockWrites::isWriting()) {
                return;
            }

            $actor = Auth::guard('staff')->user();
            $movement = new StockMovement;
            $movement->fill([
                'product_variant_id' => $variant->getKey(),
                'staff_id' => $actor instanceof Staff ? $actor->getKey() : null,
                'previous_quantity' => (int) ($variant->getPrevious()['stock'] ?? 0),
                'new_quantity' => (int) $variant->stock,
                'reason' => 'Changed outside the stock screen',
            ])->save();
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['unavailable_at' => 'datetime'];
    }

    /** Is this size withdrawn by staff? The shop hides it from sale and checkout refuses it. */
    public function isWithdrawn(): bool
    {
        return $this->unavailable_at !== null;
    }

    /** Does the portal count this variant's stock (checkout reduces it, cancels and returns add it back)? */
    public function tracksStock(): bool
    {
        return $this->purchasable === self::TRACKED;
    }

    /** Lunar asks this when an item is added or changed in a cart. A warehouse-held size never fails on a count. */
    public function canBeFulfilledAtQuantity(int $quantity): bool
    {
        if ($this->isWithdrawn()) {
            return false;
        }

        return ! $this->tracksStock() || $quantity <= (int) $this->stock;
    }

    /** Optional catalogue reference price. The storefront continues to require a contract price. */
    public function basePriceCents(): ?int
    {
        $attribute = $this->attribute_data?->get('base_price_cents');
        $value = $attribute instanceof Number ? $attribute->getValue() : null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    protected static function newFactory(): CatalogueProductVariantFactory
    {
        return CatalogueProductVariantFactory::new();
    }
}
