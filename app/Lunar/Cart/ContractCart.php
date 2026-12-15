<?php

namespace App\Lunar\Cart;

use App\Auth\ClientAccess;
use App\Exceptions\ContractMismatch;
use App\Lunar\Catalogue;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Lunar\Models\ProductVariant;
use App\Models\Membership;
use App\Orders\OrderingWindow;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\Product;
use Lunar\Models\TaxZone;

/**
 * The signed-in member's cart in the current contract: view it, add a variant, change a line's
 * quantity, remove a line. Each action checks CartPolicy, finds the cart by contract and
 * membership and the line only inside that cart, and recalculates every line on the server
 * through Lunar's cart pipeline (priced by GuardedUnitPrice). A refused recalculation rolls the
 * change back. There are no guest carts, session carts, merges or discounts on this path.
 */
final class ContractCart
{
    private const UNAVAILABLE = 'This item is no longer available.';

    public function __construct(private readonly ClientAccess $access, private readonly Catalogue $catalogue) {}

    /**
     * The member's cart, freshly priced, or null if they have none yet. Lines the contract no
     * longer sells or prices are in $cart->unavailableLines with a reason, left out of the totals
     * and never removed automatically.
     */
    public function view(): ?Cart
    {
        $cart = $this->find($this->member());

        return $cart === null ? null : $this->calculate($cart);
    }

    /** The priced cart for checkout. Refused while it is empty or still holds an unavailable line. */
    public function assertCheckoutReady(): Cart
    {
        $cart = $this->view();

        if ($cart !== null && $cart->unavailableLines !== []) {
            throw new CartRefused('Remove the unavailable items from your cart to continue.');
        }

        if ($cart === null || $cart->lines->isEmpty()) {
            throw new CartRefused('Your cart is empty.');
        }

        return $cart;
    }

    public function add(int $variantId, int $quantity): Cart
    {
        app(OrderingWindow::class)->assertOpen();

        return DB::transaction(function () use ($variantId, $quantity): Cart {
            $membership = $this->member(lock: true);
            $variant = ProductVariant::query()->findOrFail($this->catalogue->variant($variantId)['id']);
            $cart = $this->find($membership, lock: true) ?? $this->open($membership);
            $line = $cart->lines()->where('purchasable_type', $variant->getMorphClass())
                ->where('purchasable_id', $variant->getKey())->lockForWrite()->first();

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
            $priced = $this->calculate($cart);
            $unavailable = collect($priced->unavailableLines)->firstWhere('id', $line->getKey());

            if ($unavailable instanceof CartLine) {
                throw new CartRefused((string) $unavailable->unavailableReason);
            }

            return $priced;
        });
    }

    public function setQuantity(int $lineId, int $quantity): Cart
    {
        return DB::transaction(function () use ($lineId, $quantity): Cart {
            [$cart, $line] = $this->lockedLine($lineId);
            $variant = $line->purchasable;
            $reason = $this->unavailableReason($line);

            if ($reason !== null || ! $variant instanceof ProductVariant) {
                throw new CartRefused($reason ?? self::UNAVAILABLE);
            }

            $this->validate('update_cart_line', $cart, $variant, $quantity, $line->getKey());
            $line->forceFill(['quantity' => $quantity])->save();

            return $this->calculate($cart);
        });
    }

    public function remove(int $lineId): Cart
    {
        return DB::transaction(function () use ($lineId): Cart {
            [$cart, $line] = $this->lockedLine($lineId, forDelete: true);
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
            $membership = Membership::query()->whereKey($membership->getKey())->lockForWrite()->first();
        }

        Gate::forUser(Auth::guard(ClientAccess::GUARD)->user())->authorize('use', Cart::class);

        return $membership ?? throw new ModelNotFoundException;
    }

    private function find(Membership $membership, bool $lock = false): ?Cart
    {
        $cart = Cart::query()->where('membership_id', $membership->getKey())->whereNull('completed_at')
            ->when($lock, fn ($query) => $query->lockForWrite())->first();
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
    private function lockedLine(int $lineId, bool $forDelete = false): array
    {
        $cart = $this->find($this->member(lock: true), lock: true) ?? throw (new ModelNotFoundException)->setModel(CartLine::class, [$lineId]);
        $lines = $cart->lines()->whereKey($lineId);
        /** @var CartLine $line */
        $line = ($forDelete ? $lines->lockForDelete() : $lines->lockForWrite())->firstOrFail();

        return [$cart, $line];
    }

    /** Lunar's configured validators: quantity, stock and the contract catalogue. */
    private function validate(string $action, Cart $cart, ProductVariant $variant, int $quantity, ?int $lineId = null): void
    {
        foreach (config("lunar.cart.validators.{$action}", []) as $validator) {
            app($validator)->using(cart: $cart, purchasable: $variant, quantity: $quantity, cartLineId: $lineId)->validate();
        }
    }

    /**
     * Reloads the cart and every line, sets aside the lines the contract no longer sells or prices,
     * then prices the rest again on the server.
     */
    private function calculate(Cart $cart): Cart
    {
        $fresh = Cart::query()->with(config('lunar.cart.eager_load', []))->findOrFail($cart->getKey());
        $fresh->assertMemberOnly();
        self::assertAud($fresh);

        foreach ($fresh->lines as $line) {
            if (! $line instanceof CartLine) {
                throw new ContractMismatch;
            }

            $line->unavailableReason = $this->unavailableReason($line);
        }

        $fresh->unavailableLines = $fresh->lines->whereNotNull('unavailableReason')->values()->all();
        $fresh->setRelation('lines', $fresh->lines->whereNull('unavailableReason')->values());
        $fresh->recalculate();

        return $fresh;
    }

    /** Why a line cannot be priced for the contract now, or null if it can. */
    private function unavailableReason(CartLine $line): ?string
    {
        $variant = $line->purchasable;
        $product = $variant instanceof ProductVariant ? $variant->product : null;

        if (! $variant instanceof ProductVariant || ! $product instanceof Product || $product->status !== 'published') {
            return self::UNAVAILABLE;
        }

        if ($variant->isWithdrawn()) {
            return 'This size is no longer available.';
        }

        // Only a variant the portal tracks has a count to run out of; the warehouse holds the rest.
        if ($variant->tracksStock() && (int) $variant->stock < $line->quantity) {
            return (int) $variant->stock <= 0 ? 'This item is out of stock.' : "Only {$variant->stock} left. Lower the quantity to continue.";
        }

        try {
            $price = $this->catalogue->price($variant->getKey());
        } catch (ModelNotFoundException) {
            return 'Your contract no longer offers this item.';
        }

        $cart = $line->cart;
        $zone = $cart instanceof Cart && $cart->taxZone instanceof TaxZone ? $cart->taxZone : null;

        return match (true) {
            $price === null => 'This item has no price for your contract.',
            $variant->getUnitQuantity() !== 1 => GuardedUnitPrice::PACK_REFUSED,
            GstRate::percentage($variant, $zone) <= 0 && ! GstRate::isGstFree($variant) => GstRate::NOT_TAXED,
            default => null,
        };
    }
}
