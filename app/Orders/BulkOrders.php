<?php

namespace App\Orders;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\DeliveryRules;
use App\Enums\OrderState;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Models\Membership;
use App\Models\OrderBatch;
use App\Models\OrderDetail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Exceptions\Carts\CartException;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * One product list ordered for several people at once: one order per wearer, each placed through
 * the ordinary checkout (Checkout::place), so each person's allowance, delivery address, approval
 * and the contract's rules apply on their own. Nothing here prices, splits or decides: the
 * buyer's cart is filled through ContractCart (today's prices and availability), checked out for
 * one wearer, and the next wearer starts with an empty cart. Each wearer runs under the buyer's membership lock and
 * re-checks the cart is empty, so a line added elsewhere is refused, never placed on the wrong person.
 *
 * A wearer's order is its own transaction: if one is refused (no address, over a rule), the
 * others still go through, and the result says which. A repeated submit with the same batch key
 * places nothing twice: each wearer's checkout key is derived from the batch key and the wearer.
 *
 * @phpstan-type Item array{variant_id: int, quantity: int}
 * @phpstan-type Row array{wearer_id: int, items: list<Item>}
 * @phpstan-type Result array{wearer: string, ok: bool, order_id: int|null, message: string, needs_payment: bool}
 */
final class BulkOrders
{
    public const MAX_WEARERS = 50;

    public const MAX_ITEMS = 20;

    public function __construct(
        private readonly ClientAccess $access,
        private readonly OrderViews $views,
        private readonly ContractCart $cart,
        private readonly Checkout $checkout,
        private readonly ContractVersions $versions,
        private readonly DeliveryRules $delivery,
        private readonly WhoMayOrder $whoMayOrder,
    ) {}

    /**
     * @param  list<Row>  $rows
     * @param  array<mixed>  $fields  the contract's checkout field values, the same for every order
     * @return list<Result>
     *
     * @throws AuthorizationException when the person may not order for others
     * @throws OrderRefused|CartRefused when the request as a whole is refused (nothing is placed)
     */
    public function place(array $rows, array $fields, string $batchKey): array
    {
        $me = $this->access->current();
        $visible = $this->views->visibleIds($me, ClientPermissions::ORDER_FOR_OTHERS);

        if ($me === null || $visible === []) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $live = $this->versions->live() ?? throw new OrderRefused('Your contract isn’t ready for orders yet.');
        $this->whoMayOrder->assertBlockAllows($live, forOthers: true);

        if (preg_match('/^[0-9a-f-]{36}$/', $batchKey) !== 1) {
            throw new OrderRefused('This page is no longer valid. Reload it and try again.');
        }

        $rows = $this->checked($rows, $visible);

        if (($this->cart->view()?->lines->count() ?? 0) > 0) {
            throw new OrderRefused('Your cart has items in it. Check out or empty your cart first, then place the bulk order.');
        }

        $results = [];

        foreach ($rows as $row) {
            $results[] = $this->placeFor($me, $row, $fields, $batchKey);
        }

        return $results;
    }

    /**
     * @param  list<Row>  $rows
     * @param  list<int>  $visible
     * @return list<Row>
     */
    private function checked(array $rows, array $visible): array
    {
        if ($rows === [] || count($rows) > self::MAX_WEARERS) {
            throw new OrderRefused('Choose between 1 and '.self::MAX_WEARERS.' people.');
        }

        $seen = [];

        foreach ($rows as $row) {
            if (! in_array($row['wearer_id'], $visible, true)) {
                throw new AuthorizationException('You don’t have permission to do that.');
            }

            if (in_array($row['wearer_id'], $seen, true)) {
                throw new OrderRefused('Each person can only be listed once.');
            }

            $seen[] = $row['wearer_id'];

            if ($row['items'] === [] || count($row['items']) > self::MAX_ITEMS) {
                throw new OrderRefused('Each person needs between 1 and '.self::MAX_ITEMS.' items.');
            }

            foreach ($row['items'] as $item) {
                if ($item['variant_id'] < 1 || $item['quantity'] < 1 || $item['quantity'] > 99) {
                    throw new OrderRefused('Each item needs a quantity from 1 to 99.');
                }
            }
        }

        return $rows;
    }

    /**
     * @param  Row  $row
     * @param  array<mixed>  $fields
     * @return Result
     */
    private function placeFor(Membership $me, array $row, array $fields, string $batchKey): array
    {
        $wearer = Membership::query()->with('user')->findOrFail($row['wearer_id']);
        $name = (string) $wearer->user?->name;
        $key = Uuid::uuid5(Uuid::NAMESPACE_URL, "bulk-order:{$batchKey}:{$wearer->getKey()}")->toString();

        if (($existing = $this->placedAlready($me, $key)) !== null) {
            return $this->alreadyPlaced($name, $existing);
        }

        try {
            $version = $this->versions->live() ?? throw new ContractRulesRefused('Your contract isn’t ready for orders yet.');
            $choice = collect($this->delivery->choicesFor($wearer, $version))->first(fn ($choice): bool => ! $choice->needsAddress)
                ?? throw new OrderRefused("{$name} has no delivery address yet.");

            // One transaction per person, holding the buyer's lock (the one ContractCart takes): no cart
            // write from another tab can slip in between this person's lines and their checkout. A refusal
            // or failure rolls back the lines added here; Checkout::place nests as a savepoint.
            [$order, $again] = DB::transaction(function () use ($me, $row, $wearer, $choice, $fields, $key, $batchKey): array {
                app(OrderingWindow::class)->lockAndAssertOpen(); // the contract row comes first (G2)

                // The buyer and the wearer, in ascending id (the order Leavers locks them in).
                Membership::query()->whereKey([$me->getKey(), $wearer->getKey()])->orderBy('id')->lockForWrite()->get();

                // A repeated submit that waited on the lock finds the first one's order here.
                if (($existing = $this->placedAlready($me, $key)) !== null) {
                    return [$existing, true];
                }

                if (($this->cart->view()?->lines->count() ?? 0) > 0) {
                    throw new OrderRefused('Your cart changed while the bulk order ran, so this order was not placed. Empty your cart and try again.');
                }

                foreach ($row['items'] as $item) {
                    $this->cart->add($item['variant_id'], $item['quantity']);
                }

                $placed = $this->checkout->place($wearer->getKey(), $choice->key, $fields, $key);
                $this->stamp($placed, $me, $batchKey);

                return [$placed, false];
            });

            if ($again) {
                return $this->alreadyPlaced($name, $order);
            }

            $awaitingPayment = $order->state === OrderState::AwaitingPayment;

            return [
                'wearer' => $name, 'ok' => true, 'order_id' => $order->order_id, 'needs_payment' => $awaitingPayment,
                'message' => $awaitingPayment ? 'Placed – waiting for your card payment' : 'Order placed',
            ];
        } catch (ValidationException $invalid) {
            return $this->failed($name, $invalid->validator->errors()->first());
        } catch (CartRefused|OrderRefused|ContractRulesRefused|AuthorizationException|CartException $refused) {
            return $this->failed($name, $refused->getMessage());
        } catch (ModelNotFoundException) {
            return $this->failed($name, 'An item or person could not be found.');
        } catch (Throwable $unexpected) {
            report($unexpected);

            return $this->failed($name, 'This order could not be placed because of a problem on our side. Check My orders before trying again.');
        }
    }

    /** Puts the order in this submit's batch (made on the first order placed), so the whole batch shares one comment thread. */
    private function stamp(OrderDetail $order, Membership $me, string $batchKey): void
    {
        $batch = OrderBatch::query()->where('batch_key', $batchKey)->first();

        if ($batch === null) {
            $batch = new OrderBatch;
            $batch->forceFill(['placed_by_membership_id' => $me->getKey(), 'batch_key' => $batchKey])->save();
        }

        if ($batch->placed_by_membership_id !== $me->getKey()) {
            throw new OrderRefused('This page is no longer valid. Reload it and try again.');
        }

        $order->forceFill(['order_batch_id' => $batch->getKey()])->save();
    }

    /**
     * @return Result
     */
    private function failed(string $name, string $reason): array
    {
        return ['wearer' => $name, 'ok' => false, 'order_id' => null, 'message' => $reason, 'needs_payment' => false];
    }

    private function placedAlready(Membership $me, string $key): ?OrderDetail
    {
        return OrderDetail::query()->where('checkout_key', $key)->where('buyer_membership_id', $me->getKey())->first();
    }

    /**
     * @return Result
     */
    private function alreadyPlaced(string $name, OrderDetail $order): array
    {
        return [
            'wearer' => $name, 'ok' => true, 'order_id' => $order->order_id, 'message' => 'Already placed',
            'needs_payment' => $order->state === OrderState::AwaitingPayment,
        ];
    }
}
