<?php

namespace Tests\Support;

use App\Enums\OrderPaymentPosition;
use App\Payments\Data\OrderRef;
use App\Payments\Data\PayableOrder;
use App\Payments\Ports\PayableOrders;
use Carbon\CarbonImmutable;

/** In-memory orders for Task 14's tests (the real ones arrive in 13A). */
class StubPayableOrders implements PayableOrders
{
    /** @var array<int, array{contract: int, position: OrderPaymentPosition, total: int, intent: ?string, since: ?CarbonImmutable, lines: array<int, int>}> */
    public array $orders = [];

    /** @var list<string> */
    public array $log = [];

    /**
     * @param  array<int, int>  $lines  line id => card cents
     */
    public function add(int $id, int $contractId, int $total, OrderPaymentPosition $position = OrderPaymentPosition::AwaitingPayment, ?string $intent = null, ?CarbonImmutable $since = null, array $lines = []): void
    {
        $this->orders[$id] = ['contract' => $contractId, 'position' => $position, 'total' => $total, 'intent' => $intent, 'since' => $since ?? CarbonImmutable::now(), 'lines' => $lines];
    }

    public function position(int $id): OrderPaymentPosition
    {
        return $this->orders[$id]['position'];
    }

    /** @var (callable(): void)|null */
    public $onLock = null;

    public function lockForPayment(int $contractId, int $orderId): ?PayableOrder
    {
        if ($this->onLock !== null) {
            ($this->onLock)();
        }

        $o = $this->orders[$orderId] ?? null;

        if ($o === null || $o['contract'] !== $contractId) {
            return null;
        }

        return new PayableOrder($orderId, $contractId, $o['position'], $o['total'], $o['intent'], $o['since']);
    }

    public function recordPaymentIntent(PayableOrder $order, string $intentId): void
    {
        $this->orders[$order->id]['intent'] = $intentId;
    }

    public function markPaid(PayableOrder $order, string $intentId, int $amountCents): void
    {
        $this->log[] = "paid:{$order->id}:{$amountCents}";
        $this->orders[$order->id]['position'] = OrderPaymentPosition::Paid;
    }

    public function expire(PayableOrder $order): void
    {
        $this->log[] = "expired:{$order->id}";
        $this->orders[$order->id]['position'] = OrderPaymentPosition::Exited;
    }

    public function refundLatePayment(PayableOrder $order): void
    {
        $this->log[] = "late_refund:{$order->id}";
    }

    public function staleAwaitingPayment(CarbonImmutable $cutoff): array
    {
        $refs = [];
        foreach ($this->orders as $id => $o) {
            if ($o['position'] === OrderPaymentPosition::AwaitingPayment && $o['since'] !== null && $o['since']->lt($cutoff)) {
                $refs[] = new OrderRef($o['contract'], $id);
            }
        }

        return $refs;
    }
}
