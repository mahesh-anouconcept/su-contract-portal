<?php

namespace App\Orders;

use App\Lunar\Models\OrderLine;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\StockWrites;
use Illuminate\Database\Eloquent\Collection;
use Lunar\Models\Product;

/**
 * Stock for the variants the portal tracks (`purchasable` = 'in_stock'). The warehouse holds the
 * stock of every other variant: nothing here reads or writes it, and no order is ever refused for it.
 *
 * - take(): inside the checkout transaction, locks the tracked variants, checks the count again and
 *   reduces it. Each order line remembers the units it holds (`stock_held`).
 * - restore(): inside a cancel, cancel-the-rest or completed return, gives back units, never more
 *   than the line still holds, so a repeat or an overlap cannot add stock twice.
 *
 * Lock order, as each path really takes it:
 * - Checkout::place (and OrderSubmission, BulkOrders): the contract row first, shared (OrderingWindow::lockAndAssertOpen, G2: "End now" takes
 *   the same row for write, and takes nothing else while it holds it), then the buyer and wearer rows (ascending id), then the audit chain head (the first audited
 *   write, the order itself), the allowance accounts (ascending id, OrderSubmission), then the variants (ascending id).
 * - A cancel, expiry or return: the order row and the audit head (the first audited write, or AuditChain::lockHead in
 *   cancelRest; the head is first on a staff cancel), the allowance accounts, then the variants.
 * - Staff stock, variant, size-price and archive writes: the audit head first (AuditChain::lockHead), then the variant.
 *   PriceWrites::setBasePrice locks the product first, then the audit head, then the variants.
 * The audit head always comes before any variant, and variants are always last, so no pair of these can wait on each other.
 * The global order is: product row, then audit head, then variants; and contract, then people, then audit head, then accounts, then variants.
 * (No checkout path locks a product; every staff product writer locks the product first, then audits.)
 * Every movement is a stock_movements row, as StockWrites writes. Units go back to a variant even if staff switched it
 * to warehouse-held after the order, because they physically return; each line gives back at most what it still holds.
 * Lines that are not variants (freight, decoration, adjustments) have no stock and are skipped.
 */
final class OrderStock
{
    public function __construct(private readonly StockWrites $writes) {}

    /**
     * Reduces the stock of the tracked variants on a just-written order.
     *
     * @throws OrderRefused when a tracked variant is withdrawn or has fewer units than the order needs
     */
    public function take(int $orderId): void
    {
        $lines = $this->variantLines($orderId)->sortBy('id');
        $trackedIds = ProductVariant::query()->whereIn('id', $lines->pluck('purchasable_id')->unique()->all())
            ->where('purchasable', ProductVariant::TRACKED)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($trackedIds === []) {
            return;
        }

        $variants = $this->lock($trackedIds);
        $needs = [];

        foreach ($lines as $line) {
            $variant = $variants->get($line->purchasable_id);

            if ($variant instanceof ProductVariant && $variant->tracksStock()) {
                $needs[$variant->getKey()] = ($needs[$variant->getKey()] ?? 0) + $line->quantity;
            }
        }

        foreach ($needs as $variantId => $units) {
            $variant = $variants->get($variantId);

            if ($variant->trashed() || $variant->isWithdrawn()) {
                throw new OrderRefused(self::name($variant).' is no longer available. Remove it from your cart to continue.');
            }

            if ((int) $variant->stock < $units) {
                throw new OrderRefused((int) $variant->stock <= 0
                    ? self::name($variant).' is out of stock. Remove it from your cart to continue.'
                    : "Only {$variant->stock} of ".self::name($variant).' left. Change your cart to continue.');
            }

            $this->writes->move($variant, -$units, "Order #{$orderId} placed");
        }

        foreach ($lines as $line) {
            if ($variants->get($line->purchasable_id)?->tracksStock() === true) {
                $line->forceFill(['stock_held' => $line->quantity])->save();
            }
        }
    }

    /**
     * Gives units back to the stock: $units maps an order line id to the units leaving the order.
     * A line gives back at most what it still holds.
     *
     * @param  array<int, int>  $units
     */
    public function restore(int $orderId, array $units, string $reason): void
    {
        $lines = $this->variantLines($orderId)->filter(fn (OrderLine $line): bool => $line->stock_held > 0 && ($units[$line->getKey()] ?? 0) > 0)->sortBy('id');

        if ($lines->isEmpty()) {
            return;
        }

        $variants = $this->lock($lines->pluck('purchasable_id')->unique()->map(fn (mixed $id): int => (int) $id)->all());
        $back = [];

        foreach ($lines as $line) {
            $give = min($units[$line->getKey()], $line->stock_held);
            $back[$line->purchasable_id] = ($back[$line->purchasable_id] ?? 0) + $give;
            $line->forceFill(['stock_held' => $line->stock_held - $give])->save();
        }

        foreach ($back as $variantId => $give) {
            $variant = $variants->get($variantId);

            if ($variant instanceof ProductVariant && $give > 0) {
                $this->writes->move($variant, $give, $reason);
            }
        }
    }

    /** @return Collection<int, OrderLine> the order's product lines that are variants, with a fresh read inside the transaction */
    private function variantLines(int $orderId): Collection
    {
        return OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')
            ->where('purchasable_type', (new ProductVariant)->getMorphClass())->whereNotNull('purchasable_id')->orderBy('id')->get();
    }

    /**
     * Locks the variants, in ascending id (archived ones too: units still go back).
     *
     * @param  list<int>  $ids
     * @return Collection<int, ProductVariant> keyed by id
     */
    private function lock(array $ids): Collection
    {
        sort($ids);

        return ProductVariant::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForWrite()->get()->keyBy('id');
    }

    private static function name(ProductVariant $variant): string
    {
        $product = $variant->product;
        $name = $product instanceof Product ? (string) ($product->translateAttribute('name') ?? 'This item') : 'This item';
        $option = $variant->getOption();

        return $option === '' ? $name : "{$name} ({$option})";
    }
}
