<?php

namespace App\Returns;

use App\ContractEngine\TimeWindows;
use App\Lunar\Models\OrderLine;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Models\OrderStateChange;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use Carbon\CarbonImmutable;

/**
 * What a contract's return rules allow for one order, read from the contract version the order was
 * placed under (its snapshot), never from today's contract. Every read runs inside the order's
 * contract. Time is Australia/Sydney for the window, and UTC when stored.
 *
 * - The window opens at once (a unit that shipped can come back before the order is delivered) and
 *   closes at the end of the Sydney day, `return_days` days after delivery.
 * - `return_days` of 0 blocks change-of-mind returns only; a faulty item can always be returned.
 * - Units that can be returned: shipped, less returned, less units in open returns (exchanged is 0
 *   until Task 16B-2).
 */
final class ReturnRules
{
    public const DEFAULT_REASON = 'Change of mind';

    public const FAULTY_REASON = 'Faulty item';

    public function __construct(private readonly PlacedLines $lines) {}

    /** The time the portal recorded delivery, or null before then. */
    public function deliveredAt(int $orderId): ?CarbonImmutable
    {
        $change = OrderStateChange::query()->where('order_id', $orderId)->where('to_state', 'delivered')->orderBy('created_at')->orderBy('id')->first();

        return $change === null ? null : CarbonImmutable::parse($change->created_at)->utc();
    }

    /**
     * @return array{days: int, closes_at: CarbonImmutable|null, closed: bool}
     */
    public function window(OrderDetail $order, ?CarbonImmutable $now = null): array
    {
        $windows = TimeWindows::of($order->version);
        $days = (int) ($windows->all()['return_days'] ?? 0);
        $delivered = $this->deliveredAt($order->order_id);
        $closes = $delivered === null ? null : $windows->returnClosesAt($delivered);

        return ['days' => $days, 'closes_at' => $closes, 'closed' => $closes !== null && ($now ?? CarbonImmutable::now())->greaterThan($closes)];
    }

    /**
     * The reasons a person can choose for a change-of-mind return (the contract's list).
     *
     * @return list<string>
     */
    public function reasons(OrderDetail $order): array
    {
        $reasons = [];

        foreach ((array) ($order->version->snapshot['parts']['returns'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'returns') {
                $reasons = array_values(array_filter(array_map(fn (mixed $reason): string => trim((string) $reason), (array) ($block['data']['reasons'] ?? []))));
            }
        }

        return $reasons === [] ? [self::DEFAULT_REASON] : $reasons;
    }

    /** True if the contract says a decorated item cannot come back for a change of mind. */
    public function refusesDecoratedChangeOfMind(OrderDetail $order): bool
    {
        foreach ((array) ($order->version->snapshot['parts']['products_prices'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'decoration') {
                return (bool) ($block['data']['no_change_of_mind_returns'] ?? false);
            }
        }

        return false;
    }

    /**
     * Units that can be put in a new return, per product line id: shipped, less returned, less open
     * returns. Lines with none are left out.
     *
     * @return array<int, int>
     */
    public function returnable(int $orderId): array
    {
        $open = $this->openUnits($orderId);
        $units = [];

        foreach (OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')->orderBy('id')->get() as $line) {
            $free = $line->shipped - $line->returned - ($open[$line->id] ?? 0);

            if ($free > 0) {
                $units[$line->id] = $free;
            }
        }

        return $units;
    }

    /**
     * Units in returns that are still open, per order line id.
     *
     * @return array<int, int>
     */
    public function openUnits(int $orderId): array
    {
        $returns = OrderReturn::query()->where('order_id', $orderId)->whereIn('status', OrderReturn::OPEN)->pluck('id');
        $open = [];

        foreach (OrderReturnLine::query()->whereIn('order_return_id', $returns)->get() as $line) {
            $open[$line->order_line_id] = ($open[$line->order_line_id] ?? 0) + $line->quantity;
        }

        return $open;
    }

    /** True if the product line carries a decoration line (same item, person and payer, linked or not: when in doubt, it is decorated). */
    public function isDecorated(PlacedLine $product, int $orderId): bool
    {
        return collect($this->lines->ofOrder($orderId))->contains(fn (PlacedLine $line): bool => $line->type === 'decoration' && $line->productId === $product->productId && $line->membershipId === $product->membershipId && $line->payer === $product->payer);
    }
}
