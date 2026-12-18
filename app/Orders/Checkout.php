<?php

namespace App\Orders;

use App\Auth\ActingOnBehalf;
use App\Auth\ClientAccess;
use App\Auth\TermsAcceptance;
use App\ContractEngine\CheckoutFields;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\DeliveryChoice;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\ApprovalMode;
use App\Enums\OrderState;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Cart\GstRate;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\PersonAddress;
use App\Models\User;
use App\Payments\PaymentIntentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Models\Product;
use Lunar\Models\ProductVariant;
use Lunar\Models\TaxZone;
use Throwable;

/**
 * The checkout: the signed-in person turns their cart into an order for themselves or for someone
 * they may order for. Everything is decided here on the server, in this order:
 * the cart (re-priced by ContractCart, refused while it holds a stale line), the delivery choice
 * (DeliveryRules, only a key it offers), the contract's checkout fields (the pinned version), who
 * pays each line and what the allowance covers (PayerSplit), the order and its lines (OrderWriter),
 * then OrderSubmission reserves the allowance and moves the order on. It is one transaction: if
 * anything is refused, nothing is saved, no allowance is reserved and the cart is untouched.
 *
 * A wearer with no address gets one first, through DeliveryRules::saveAddress() (the checkout
 * page's "Add address" action); an address that was never saved is never a choice here.
 *
 * The browser only sends the wearer, a delivery key, the field values and an idempotency key.
 * Never a price, a payer, a quantity or an amount. A second submit with the same key gives back
 * the first order and creates nothing.
 */
final class Checkout
{
    public function __construct(
        private readonly ContractCart $carts,
        private readonly ClientAccess $access,
        private readonly ContractVersions $versions,
        private readonly DeliveryRules $delivery,
        private readonly PayerSplit $split,
        private readonly OrderWriter $writer,
        private readonly OrderSubmission $submission,
        private readonly TermsAcceptance $terms,
        private readonly PaymentIntentService $payments,
        private readonly WhoMayOrder $whoMayOrder,
        private readonly OrderStock $stock,
    ) {}

    /**
     * What the checkout page shows for the cart and this wearer. Reads only.
     *
     * @throws CartRefused when the cart is empty or holds an unavailable item
     * @throws OrderRefused when the contract's rules refuse the order, with the reason
     */
    public function preview(Membership $wearer): CheckoutPreview
    {
        $cart = $this->carts->assertCheckoutReady();
        $version = $this->liveVersion();
        $choices = $this->delivery->choicesFor($wearer, $version);
        $buyer = $this->buyer();
        $wearer = Membership::query()->findOrFail($wearer->getKey());
        $this->whoMayOrder->assertMayOrder($buyer, $wearer, $version);
        $plan = $this->split->plan($wearer, $this->items($cart), $version);
        $totals = PayerSplit::totals($plan);

        return new CheckoutPreview($plan, $totals, $choices, CheckoutFields::forOrderer($version), $this->approvalNote($version, $plan));
    }

    /**
     * How the cart would be paid if $wearer were the one it is for: the lines PayerSplit plans.
     * For the cart screen, which shows the split before checkout.
     *
     * @return list<PlannedLine>
     *
     * @throws OrderRefused when the contract's rules refuse the order, with the reason
     */
    public function planFor(Cart $cart, Membership $wearer): array
    {
        return $this->split->plan($wearer, $this->items($cart), $this->liveVersion());
    }

    /**
     * Places the order. $fields are the contract's checkout field values as typed.
     *
     * $previewFingerprint is the hash of the preview the person saw (CheckoutPreview::fingerprint()). When it is given
     * and the totals or who pays each line now differ, nothing is placed and the person is told to check again. The
     * bulk order has no preview to compare, so it passes none. The browser never sends an amount.
     *
     * @param  array<mixed>  $fields
     *
     * @throws AuthorizationException when this person may not order for the wearer, or hasn't accepted the terms
     * @throws OrderRefused|CartRefused|ContractRulesRefused with a reason the person can read
     */
    public function place(int $wearerId, string $deliveryKey, array $fields, string $checkoutKey, ?string $previewFingerprint = null): OrderDetail
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $checkoutKey) !== 1) {
            throw new OrderRefused('This checkout is no longer valid. Reload the page and try again.');
        }

        $orderId = DB::transaction(function () use ($wearerId, $deliveryKey, $fields, $checkoutKey, $previewFingerprint): int {
            // First lock of all: the contract row, shared, and the ordering window checked on that fresh row (G2). Then people, and so on.
            app(OrderingWindow::class)->lockAndAssertOpen();
            // One checkout at a time per person: a double click waits here, then finds the first order.
            // For someone else's order the wearer is locked in the same statement, so a leaver being
            // marked at this moment is either seen as inactive or finished first (see lockPeople).
            [$buyer, $lockedWearer] = $this->lockPeople($wearerId);
            $existing = OrderDetail::query()->where('checkout_key', $checkoutKey)->first();

            if ($existing !== null) {
                return $existing->buyer_membership_id === $buyer->getKey() ? $existing->order_id : throw new ModelNotFoundException;
            }

            $cart = $this->carts->assertCheckoutReady();
            $version = $this->liveVersion();
            $wearer = $lockedWearer ?? throw new ModelNotFoundException;
            $this->whoMayOrder->assertMayOrder($buyer, $wearer, $version);
            $choice = $this->delivery->resolve($wearer, $deliveryKey, $version);
            $plan = $this->split->plan($wearer, $this->items($cart), $version);

            if ($previewFingerprint !== null && ! hash_equals(CheckoutPreview::fingerprintOf($plan, PayerSplit::totals($plan)), $previewFingerprint)) {
                throw new OrderRefused('Prices or who pays changed. Check your order again.');
            }

            if (PayerSplit::totals($plan)['card_cents'] > 0 && ActingOnBehalf::active()) {
                throw new OrderRefused('Card payments are turned off while you act for this person. Remove the items over their allowance, or ask them to order.');
            }

            $order = $this->writer->write($wearer, $plan, $version, $choice, $this->billingAddress($buyer, $choice, PayerSplit::totals($plan)['card_cents'] > 0));
            $this->versions->pinOrder($order->getKey(), $fields, $checkoutKey, $version);
            $this->submission->submit($order->getKey(), $wearer);
            // Last of the locks (after the allowance accounts, which submit() took): see OrderStock.
            $this->stock->take($order->getKey());
            $this->complete($cart);

            return $order->getKey();
        });

        $placed = OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
        DB::afterCommit(fn () => $this->openPayment($placed));

        return $placed->refresh();
    }

    /**
     * Creates (or reuses) Stripe's payment intent for the card total once the order is saved.
     * It runs after the commit (DB::afterCommit: at once with no transaction, after the outer one in a bulk order, outside its locks) on purpose: a Stripe outage must not lose the order,
     * and the confirmation page opens the intent again when the person pays.
     */
    private function openPayment(OrderDetail $placed): void
    {
        if ($placed->state !== OrderState::AwaitingPayment) {
            return;
        }

        try {
            $this->payments->forOrder($placed->order_id);
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /** The signed-in buyer: active, with the terms accepted. */
    private function buyer(): Membership
    {
        $buyer = $this->access->current();
        $user = Auth::guard(ClientAccess::GUARD)->user();

        if ($buyer === null || ! $buyer->isActive() || ! $user instanceof User) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        if (! $this->terms->hasAccepted($user)) {
            throw new AuthorizationException('Accept the terms of use and privacy notice before you order.');
        }

        return $buyer;
    }

    /**
     * Locks the buyer and, when the order is for someone else, the wearer, in one statement in ascending
     * id. That is the order Leavers (ClientAccess::lockActorAndTarget) uses, so the two cannot deadlock, and a
     * wearer marked as a leaver a moment ago is read here as inactive, so assertMayOrder refuses. The wearer is
     * null when no such person exists in this contract (the caller refuses).
     *
     * @return array{Membership, Membership|null}
     */
    private function lockPeople(int $wearerId): array
    {
        $buyer = $this->buyer();
        $ids = array_values(array_unique([$buyer->getKey(), $wearerId]));
        $locked = Membership::query()->whereKey($ids)->orderBy('id')->lockForWrite()->get()->keyBy('id');
        $lockedBuyer = $locked->get($buyer->getKey());

        if (! $lockedBuyer instanceof Membership || ! $lockedBuyer->isActive()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $wearer = $locked->get($wearerId);

        return [$lockedBuyer, $wearer instanceof Membership ? $wearer : null];
    }

    private function liveVersion(): ContractVersion
    {
        return $this->versions->live() ?? throw new ContractRulesRefused('Your contract isn’t ready for orders yet.');
    }

    /**
     * The card payer's address when there are card lines: the buyer's default address and name,
     * because only the buyer can pay by card. A wearer's home address is never put on someone else's
     * order. With no card lines, or no address for the buyer, it is the delivery address.
     *
     * @return array<string, string|null>
     */
    private function billingAddress(Membership $buyer, DeliveryChoice $delivery, bool $hasCardLines): array
    {
        $home = $hasCardLines
            ? PersonAddress::query()->where('membership_id', $buyer->getKey())->orderByDesc('is_default')->orderBy('id')->first()
            : null;

        return ($home === null ? $delivery : DeliveryChoice::forPerson($home, (string) $buyer->user?->name))->toOrderAddress();
    }

    /**
     * The cart's lines as priced items. The price is the one ContractCart worked out on the
     * server from the contract's own price list.
     *
     * @return list<PricedItem>
     */
    private function items(Cart $cart): array
    {
        $items = [];

        foreach ($cart->lines as $line) {
            $variant = $line instanceof CartLine ? $line->purchasable : null;

            if (! $line instanceof CartLine || ! $variant instanceof ProductVariant || $line->unitPriceInclTax === null || $line->unitPrice === null) {
                throw new CartRefused('Remove the unavailable items from your cart to continue.');
            }

            $product = $variant->product;
            $name = $product instanceof Product ? (string) ($product->translateAttribute('name') ?? 'Item') : 'Item';
            $option = $variant->getOption();
            $incl = (int) $line->unitPriceInclTax->value;
            $items[] = new PricedItem(
                (int) $variant->product_id, $option === '' ? $name : "{$name} ({$option})", (int) $line->quantity,
                $incl, $incl - (int) $line->unitPrice->value, (int) $variant->getKey(),
                GstRate::require($variant, $cart->taxZone instanceof TaxZone ? $cart->taxZone : null),
            );
        }

        return $items;
    }

    /** The cart is finished: it is kept as history and the person's next cart starts empty. */
    private function complete(Cart $priced): void
    {
        $cart = Cart::query()->whereKey($priced->getKey())->lockForWrite()->firstOrFail();
        $cart->forceFill(['completed_at' => now()])->save();
    }

    /** @param  list<PlannedLine>  $plan */
    private function approvalNote(ContractVersion $version, array $plan): ?string
    {
        return match (OrderRules::approvalMode($version)) {
            ApprovalMode::None => null,
            ApprovalMode::Su => 'This order needs approval from '.SetupChoices::approverIn('su').' before it is sent.',
            ApprovalMode::ClientAdmin => 'This order needs approval from '.SetupChoices::approverIn('client_admin').' before it is sent.',
            ApprovalMode::Both => 'This order needs approval from '.SetupChoices::approverIn('client_admin').' and from '.SetupChoices::approverIn('su').' before it is sent.',
            ApprovalMode::OverAllocationOnly => OrderRules::pastAllowance($version, array_map(fn (PlannedLine $line): ?int => $line->allowanceGroupId, array_filter($plan, fn (PlannedLine $line): bool => $line->type === 'product'))) ? 'This order goes over the limit, so it needs approval before it is sent.' : null,
        };
    }
}
