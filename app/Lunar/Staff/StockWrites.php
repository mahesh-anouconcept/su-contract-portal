<?php

namespace App\Lunar\Staff;

use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * The only way staff set a stock count. The new quantity is written together with a movement row
 * (who, from what, to what, why), never as a silent overwrite, and both are audited. Allowance
 * reservations (task 12A) are read, not touched, here.
 */
final class StockWrites
{
    use ActsAsStaff;

    public const MAX_QUANTITY = 1_000_000;

    private static bool $writing = false;

    /** Is a stock count being set by this writer (which writes its own movement row)? */
    public static function isWriting(): bool
    {
        return self::$writing;
    }

    public function set(ProductVariant $variant, int|string $quantity, string $reason): StockMovement
    {
        $staff = $this->actor('Update:ProductStock');
        $clean = $this->validated(['quantity' => $quantity, 'reason' => $reason], [
            'quantity' => ['required', 'integer', 'min:0', 'max:'.self::MAX_QUANTITY],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        return DB::transaction(function () use ($variant, $clean, $staff): StockMovement {
            $variant = ProductVariant::query()->whereKey($variant->getKey())->lockForUpdate()->firstOrFail();
            $previous = (int) $variant->stock;
            $variant->stock = (int) $clean['quantity'];

            self::$writing = true;

            try {
                $variant->save();
            } finally {
                self::$writing = false;
            }

            $movement = new StockMovement;
            $movement->fill([
                'product_variant_id' => $variant->getKey(), 'staff_id' => $staff->getKey(),
                'previous_quantity' => $previous, 'new_quantity' => (int) $clean['quantity'], 'reason' => $clean['reason'],
            ])->save();

            return $movement;
        });
    }
}
