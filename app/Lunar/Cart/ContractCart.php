<?php

namespace App\Lunar\Cart;

use App\Auth\ClientAccess;
use App\Lunar\Catalogue;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Models\Membership;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\ProductVariant;

/**
 * The signed-in member's cart in the current contract: view it, add a variant, change a line's
 * quantity, remove a line. Each action checks CartPolicy, finds the cart by contract and
 * membership and the line only inside that cart, and recalculates every line on the server
 * through Lunar's cart pipeline (priced by GuardedUnitPrice). A refused recalculation rolls the
 * change back. There are no guest carts, session carts, merges or discounts on this path.
 */
final class ContractCart
{
    public function __construct(private readonly ClientAccess $access, private readonly Catalogue $catalogue) {}

    /** The member's cart, freshly priced, or null if they have none yet. */
    public function view(): ?Cart
    {
        $cart = $this->find($this->member());

        return $cart === null ? null : $this->calculate($cart);
    }

    public function add(int $variantId, int $quantity): Cart
    {
        return DB::transaction(function () use ($variantId, $quantity): Cart {
            $membership = $this->member(lock: true);
            $variant = ProductVariant::query()->findOrFail($this->catalogue->variant($variantId)['id']);
            $cart = $this->find($membership, lock: true) ?? $this->open($membership);
            $line = $cart->lines()->where('purchasable_type', $variant->getMorphClass())
                ->where('purchasable_id', $variant->getKey())->lockForUpdate()->first();

            if ($quantity < 1) {
                throw new CartRefused('Add at least one.');
            }

            $total = ($line->quantity ?? 0) + $quantity;
            $this->validate('add_to_cart', $cart, $variant, $total);

            if ($line === null) {
                $line = new CartLine;
                $line->forceFill(['cart_id' => $cart->getKey(), 'purchasable_type' => $variant->getMorphClass(), 'purchasable_id' => $variant->getKey()]);
            }

            $line->forceFill(['quantity' => $total])->save();

            return $this->calculate($cart);
        });
    }

    public function setQuantity(int $lineId, int $quantity): Cart
    {
        return DB::transaction(function () use ($lineId, $quantity): Cart {
            [$cart, $line] = $this->lockedLine($lineId);
            $variant = $line->purchasable;

            if (! $variant instanceof ProductVariant) {
                throw new CartRefused('This item is no longer available. Remove it to continue.');
            }

            $this->validate('update_cart_line', $cart, $variant, $quantity, $line->getKey());
            $line->forceFill(['quantity' => $quantity])->save();

            return $this->calculate($cart);
        });
    }

    public function remove(int $lineId): Cart
    {
        return DB::transaction(function () use ($lineId): Cart {
            [$cart, $line] = $this->lockedLine($lineId);
            $line->delete();

            return $this->calculate($cart);
        });
    }

    public static function assertAud(Cart $cart): Currency
    {
        $currency = $cart->currency;

        if (! $currency instanceof Currency || $currency->code !== 'AUD' || $currency->decimal_places !== 2) {
            throw new CartRefused('Carts are priced in Australian dollars only.');
        }

        return $currency;
    }

    /** The signed-in member, allowed to order (CartPolicy). In a write, their row stays locked. */
    private function member(bool $lock = false): Membership
    {
        Catalogue::requireContract();
        $membership = $this->access->current();

        if ($membership !== null && $lock) {
            $membership = Membership::query()->whereKey($membership->getKey())->lockForUpdate()->first();
        }

        Gate::forUser(Auth::guard(ClientAccess::GUARD)->user())->authorize('use', Cart::class);

        return $membership ?? throw new ModelNotFoundException;
    }

    private function find(Membership $membership, bool $lock = false): ?Cart
    {
        $cart = Cart::query()->where('membership_id', $membership->getKey())->whereNull('completed_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $cart?->assertMemberOnly();

        return $cart;
    }

    private function open(Membership $membership): Cart
    {
        $currency = Currency::query()->where('code', 'AUD')->where('decimal_places', 2)->first();
        $channel = Channel::getDefault();

        if ($currency === null || $channel === null) {
            throw new CartRefused('Ordering is not set up yet. Contact Southern Uniforms.');
        }

        $cart = new Cart;
        $cart->forceFill([
            'membership_id' => $membership->getKey(),
            'currency_id' => $currency->getKey(),
            'channel_id' => $channel->getKey(),
        ])->save();

        return $cart;
    }

    /** @return array{Cart, CartLine} */
    private function lockedLine(int $lineId): array
    {
        $cart = $this->find($this->member(lock: true), lock: true) ?? throw (new ModelNotFoundException)->setModel(CartLine::class, [$lineId]);
        /** @var CartLine $line */
        $line = $cart->lines()->whereKey($lineId)->lockForUpdate()->firstOrFail();

        return [$cart, $line];
    }

    /** Lunar's configured validators: quantity, stock and the contract catalogue. */
    private function validate(string $action, Cart $cart, ProductVariant $variant, int $quantity, ?int $lineId = null): void
    {
        foreach (config("lunar.cart.validators.{$action}", []) as $validator) {
            app($validator)->using(cart: $cart, purchasable: $variant, quantity: $quantity, cartLineId: $lineId)->validate();
        }
    }

    /** Reloads the cart and every line, then prices them all again. */
    private function calculate(Cart $cart): Cart
    {
        $fresh = Cart::query()->with(config('lunar.cart.eager_load', []))->findOrFail($cart->getKey());
        $fresh->assertMemberOnly();
        self::assertAud($fresh);

        $fresh->recalculate();

        return $fresh;
    }
}
