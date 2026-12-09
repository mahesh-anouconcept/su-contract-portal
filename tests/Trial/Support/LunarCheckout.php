<?php

namespace Tests\Trial\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Lunar\Models\Cart;
use Lunar\Models\Order;

final class LunarCheckout
{
    public const AWAITING_APPROVAL = 'awaiting-approval';

    public function quote(int $cartId): array
    {
        $amounts = [];
        $cart = $this->ownedCart()->findOrFail($cartId)->recalculate();

        foreach ($cart->lines->sortBy('id') as $line) {
            $sku = $line->purchasable->getIdentifier();
            $amounts[$sku] = ($amounts[$sku] ?? 0) + $line->total->value;
        }

        if (array_sum($amounts) !== $cart->total->value) {
            throw new LogicException('This trial has no allocation rule for non-line amounts.');
        }

        return $amounts;
    }

    public function split(int $cartId, array $coveredSkus, int $allowance): array
    {
        return (new PayerSplit)->allocate($this->quote($cartId), $coveredSkus, $allowance);
    }

    public function submit(int $cartId): Order
    {
        return DB::transaction(function () use ($cartId) {
            $cart = $this->ownedCart()->lockForUpdate()->findOrFail($cartId);

            return $cart->orders()->first() ?? $cart->createOrder();
        });
    }

    public function review(int $orderId, bool $approve): Order
    {
        Gate::authorize('review-lunar-trial-order');

        return DB::transaction(function () use ($orderId, $approve) {
            $order = Order::query()
                ->whereHas('customer.users', fn (Builder $users) => $users->whereKey($this->staffId()))
                ->lockForUpdate()
                ->findOrFail($orderId);

            if ($order->status !== self::AWAITING_APPROVAL) {
                throw new AuthorizationException('Only orders awaiting approval can be reviewed.');
            }

            $order->status = $approve ? 'approved' : 'rejected';
            $order->save();

            return $order;
        });
    }

    public function canProceed(int $orderId): bool
    {
        return Order::query()
            ->where('user_id', $this->staffId())
            ->whereHas('cart', fn (Builder $carts) => $carts->whereIn('id', $this->ownedCart()->select('id')))
            ->findOrFail($orderId)
            ->status === 'approved';
    }

    private function ownedCart(): Builder
    {
        $staffId = $this->staffId();

        return Cart::query()
            ->where('user_id', $staffId)
            ->whereHas('customer.users', fn (Builder $users) => $users->whereKey($staffId))
            ->has('customer.customerGroups', '=', 1);
    }

    private function staffId(): int
    {
        return Auth::id() ?? throw new AuthorizationException('A signed-in trial user is required.');
    }
}
