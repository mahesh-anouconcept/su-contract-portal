<?php

namespace App\Lunar\Models;

use App\Lunar\Staff\StockWrites;
use App\Models\Concerns\AuditedWrites;
use Database\Factories\CatalogueProductVariantFactory;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;
use Lunar\Models\ProductVariant as LunarProductVariant;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** Lunar's variant with every write audited. Variants (and their stock) are shared by all contracts. */
final class ProductVariant extends LunarProductVariant implements AuditableContract
{
    use Auditable, AuditedWrites;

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

    protected static function newFactory(): CatalogueProductVariantFactory
    {
        return CatalogueProductVariantFactory::new();
    }
}
