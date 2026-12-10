<?php

namespace App\Orders;

use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\OrderLine;
use App\Models\Membership;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Lunar\Exceptions\Carts\CartException;

/**
 * "Reorder": puts the product lines of one of the person's own orders back in their cart, through
 * the cart service, so today's prices, availability and rules apply. Nothing is ordered. An item
 * that is no longer on offer is skipped and named.
 */
final class Reorder
{
    public function __construct(private readonly ContractCart $cart, private readonly OrderViews $views) {}

    /**
     * @return array{added: int, skipped: list<string>}
     *
     * @throws ModelNotFoundException when the order is not the person's own
     */
    public function toCart(Membership $me, int $orderId): array
    {
        $this->views->mine($me)->where('order_id', $orderId)->firstOrFail();

        $wanted = [];

        foreach (OrderLine::query()->where('order_id', $orderId)->where('line_type', OrderWriter::PRODUCT)->whereNotNull('purchasable_id')->orderBy('id')->get() as $line) {
            $wanted[$line->purchasable_id] ??= ['label' => (string) $line->description, 'quantity' => 0];
            $wanted[$line->purchasable_id]['quantity'] += $line->quantity;
        }

        $added = 0;
        $skipped = [];

        foreach ($wanted as $variantId => $item) {
            try {
                $this->cart->add((int) $variantId, $item['quantity']);
                $added++;
            } catch (CartRefused|CartException|ModelNotFoundException) {
                $skipped[] = $item['label'];
            }
        }

        return ['added' => $added, 'skipped' => $skipped];
    }
}
