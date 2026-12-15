<?php

use App\Enums\OrderState;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\VariantWrites;
use App\Lunar\Storefront;
use App\Orders\Checkout;
use App\Orders\OrderExits;
use App\Orders\OrderRefused;
use App\Orders\OrderStock;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lunar\Exceptions\Carts\CartException;

/*
 * G1: stock. The warehouse holds the stock by default (never counted, never refused). A variant set to
 * "portal tracks stock" is locked, re-checked and reduced at checkout, and given back by cancels and returns.
 */

beforeEach(function () {
    $this->w = shopWorld();
    $this->person = $this->w['eastUser'];
    $this->stockOf = fn (ProductVariant $variant): int => (int) DB::table('lunar_product_variants')->where('id', $variant->id)->value('stock');
    $this->setVariant = fn (ProductVariant $variant, array $values) => DB::table('lunar_product_variants')->where('id', $variant->id)->update($values);
    $this->movements = fn (ProductVariant $variant) => DB::table('stock_movements')->where('product_variant_id', $variant->id)->orderBy('id')->get();
    $this->staff = fn () => signedIn(staffWith(['Cancel:Order', 'Update:ProductVariant', 'Update:ProductStock']));
});

describe('a variant the portal tracks', function () {
    it('takes the units off the count, writes a movement and remembers what each line holds', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 3);

        $movement = ($this->movements)($this->w['tops'])->sole();

        expect(($this->stockOf)($this->w['tops']))->toBe(97)
            ->and([$movement->previous_quantity, $movement->new_quantity, $movement->staff_id, $movement->reason])->toBe([100, 97, null, "Order #{$order->order_id} placed"])
            ->and((int) OrderLine::query()->where('order_id', $order->order_id)->sum('stock_held'))->toBe(3)
            ->and(DB::table('audits')->where('auditable_type', 'product_variant')->where('auditable_id', $this->w['tops']->id)->where('event', 'updated')->exists())->toBeTrue();
    });

    it('refuses the second buyer of the last unit and leaves the count at 0, never below', function () {
        ($this->setVariant)($this->w['cap'], ['stock' => 1]);
        stockCart($this->w['westUser'], $this->w['cap'], 1);
        stockCart($this->person, $this->w['cap'], 1);

        actAs($this->person);
        app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid());
        actAs($this->w['westUser']);

        expect(fn () => app(Checkout::class)->place($this->w['westUser']->id, 'branch:'.$this->w['west']->id, [], (string) Str::uuid()))->toThrow(CartRefused::class)
            ->and(($this->stockOf)($this->w['cap']))->toBe(0)
            ->and(DB::table('order_details')->count())->toBe(1);
    });

    it('re-checks the count under the lock when the cart check was passed a moment before', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['cap'], 1);
        ($this->setVariant)($this->w['cap'], ['stock' => 0]);
        $second = DB::table('lunar_order_lines')->where('order_id', $order->order_id)->value('id');
        DB::table('lunar_order_lines')->where('id', $second)->update(['stock_held' => 0]);

        // A new order for the same unit reaches OrderStock::take with the count already gone.
        DB::beginTransaction();
        expect(fn () => app(OrderStock::class)->take($order->order_id))->toThrow(OrderRefused::class, 'out of stock');
        DB::rollBack();

        expect(($this->stockOf)($this->w['cap']))->toBe(0);
    });

    it('flags a cart line the count can no longer cover, and checkout refuses it', function () {
        stockCart($this->person, $this->w['tops'], 3);
        ($this->setVariant)($this->w['tops'], ['stock' => 2]);

        $cart = app(ContractCart::class)->view();

        expect($cart->unavailableLines)->toHaveCount(1)
            ->and($cart->unavailableLines[0]->unavailableReason)->toBe('Only 2 left. Lower the quantity to continue.')
            ->and(fn () => app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid()))->toThrow(CartRefused::class)
            ->and(($this->stockOf)($this->w['tops']))->toBe(2)
            ->and(DB::table('order_details')->count())->toBe(0);
    });

    it('refuses a count below 0 in the database', function () {
        expect(fn () => ($this->setVariant)($this->w['tops'], ['stock' => -1]))->toThrow(QueryException::class);
    });

    it('gives the units back when the order is cancelled, once', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 3);
        expect(($this->stockOf)($this->w['tops']))->toBe(97);

        $staff = ($this->staff)();
        expect(app(OrderExits::class)->cancel($order->order_id, $staff, 'Changed my mind'))->toBeTrue();

        expect(($this->stockOf)($this->w['tops']))->toBe(100)
            ->and(($this->movements)($this->w['tops'])->last()->reason)->toBe("Order #{$order->order_id} cancelled")
            ->and((int) OrderLine::query()->where('order_id', $order->order_id)->sum('stock_held'))->toBe(0);

        expect(app(OrderExits::class)->cancel($order->order_id, $staff, 'Again'))->toBeFalse()
            ->and(($this->stockOf)($this->w['tops']))->toBe(100);
    });

    it('gives units back to a size even if staff switched it to warehouse-held after the order, because the units physically return', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 3);
        ($this->setVariant)($this->w['tops'], ['purchasable' => 'always']);

        app(OrderExits::class)->cancel($order->order_id, ($this->staff)(), 'Changed my mind');

        expect(($this->stockOf)($this->w['tops']))->toBe(100);
    });

    it('gives back only the unshipped units when the rest of a partly shipped order is cancelled', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 3);
        forceState($order->order_id, 'partially_shipped');
        DB::table('lunar_order_lines')->where('order_id', $order->order_id)->where('payer', 'employer')->update(['shipped' => 1]);

        app(OrderExits::class)->cancelRest($order->order_id, ($this->staff)(), 'Rest not needed');

        // 3 taken, 3 on the order: 1 shipped (stays out), the other units go back.
        expect(($this->stockOf)($this->w['tops']))->toBe(100 - 3 + (3 - 1))
            ->and(app(OrderExits::class)->cancelRest($order->order_id, ($this->staff)(), 'Again'))->toBeFalse()
            ->and(($this->stockOf)($this->w['tops']))->toBe(99);
    });

    it('gives the units back when an unpaid order expires', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 3);
        expect($order->state)->toBe(OrderState::AwaitingPayment)->and(($this->stockOf)($this->w['tops']))->toBe(97);

        app(OrderExits::class)->expirePayment($order->order_id);

        expect(($this->stockOf)($this->w['tops']))->toBe(100);
    });

    it('does not give units back for an order the caller may not cancel', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 2);
        $without = signedIn(staffWith([]));

        expect(fn () => app(OrderExits::class)->cancel($order->order_id, $without, 'No permission'))->toThrow(AuthorizationException::class)
            ->and(($this->stockOf)($this->w['tops']))->toBe(98);
    });

    it('skips order lines that are not variants without touching stock', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['tops'], 1);
        DB::table('lunar_order_lines')->where('order_id', $order->order_id)->update(['purchasable_type' => null, 'purchasable_id' => null, 'line_type' => 'freight', 'stock_held' => 0]);
        $before = ($this->stockOf)($this->w['tops']);

        DB::transaction(function () use ($order) {
            app(OrderStock::class)->take($order->order_id);
            app(OrderStock::class)->restore($order->order_id, [], 'none');
        });

        expect(($this->stockOf)($this->w['tops']))->toBe($before);
    });
});

describe('a variant the warehouse holds', function () {
    beforeEach(function () {
        ($this->setVariant)($this->w['cap'], ['purchasable' => 'always', 'stock' => 0]);
    });

    it('is never refused for its count, and its count is never touched', function () {
        $order = placeShopOrder($this->person, $this->person, $this->w['cap'], 5);

        expect($order->order_id)->toBeInt()
            ->and(($this->stockOf)($this->w['cap']))->toBe(0)
            ->and(($this->movements)($this->w['cap']))->toHaveCount(0)
            ->and((int) OrderLine::query()->where('order_id', $order->order_id)->sum('stock_held'))->toBe(0);

        app(OrderExits::class)->cancel($order->order_id, ($this->staff)(), 'Changed my mind');

        expect(($this->stockOf)($this->w['cap']))->toBe(0)->and(($this->movements)($this->w['cap']))->toHaveCount(0);
    });

    it('shows clients no count, no low-stock label and lets them add it', function () {
        ($this->setVariant)($this->w['cap'], ['stock' => 3]);
        $shown = app(Storefront::class)->product($this->w['capProduct'])['variants'][0];
        $card = collect(app(Storefront::class)->page('', null, 1)->items())->firstWhere('id', $this->w['capProduct']);

        expect($shown['stock'])->toBe('')
            ->and($shown['left'])->toBe(0)
            ->and($shown['can_add'])->toBeTrue()
            ->and($card['low_stock'])->toBeFalse();
    });

    it('still shows a count and a low-stock badge for a tracked size', function () {
        ($this->setVariant)($this->w['cap'], ['purchasable' => 'in_stock', 'stock' => 3]);
        $shown = app(Storefront::class)->product($this->w['capProduct'])['variants'][0];
        $card = collect(app(Storefront::class)->page('', null, 1)->items())->firstWhere('id', $this->w['capProduct']);

        expect($shown['stock'])->toBe('In stock')->and($shown['left'])->toBe(3)->and($card['low_stock'])->toBeTrue();
    });
});

describe('a size staff withdraw', function () {
    it('is flagged in the cart and refused at checkout, tracked or not', function (string $mode) {
        ($this->setVariant)($this->w['cap'], ['purchasable' => $mode]);
        stockCart($this->person, $this->w['cap'], 1);
        ($this->setVariant)($this->w['cap'], ['unavailable_at' => now()]);

        $cart = app(ContractCart::class)->view();

        expect($cart->unavailableLines[0]->unavailableReason)->toBe('This size is no longer available.')
            ->and(fn () => app(Checkout::class)->place($this->person->id, 'branch:'.$this->w['east']->id, [], (string) Str::uuid()))->toThrow(CartRefused::class)
            ->and(DB::table('order_details')->count())->toBe(0);
    })->with(['warehouse' => ['always'], 'tracked' => ['in_stock']]);

    it('cannot be added to a cart, and can be sold again when staff restore it', function () {
        ($this->setVariant)($this->w['cap'], ['unavailable_at' => now()]);
        actAs($this->person);

        expect(fn () => app(ContractCart::class)->add($this->w['cap']->id, 1))->toThrow(CartException::class)
            ->and(app(Storefront::class)->product($this->w['capProduct'])['variants'][0]['can_add'])->toBeFalse();

        ($this->setVariant)($this->w['cap'], ['unavailable_at' => null]);
        app(ContractCart::class)->add($this->w['cap']->id, 1);

        expect(app(ContractCart::class)->view()->lines)->toHaveCount(1);
    });
});

describe('staff settings', function () {
    it('lets staff with the permission change tracking and availability, audited', function () {
        ($this->staff)();
        $variant = ProductVariant::query()->findOrFail($this->w['cap']->id);

        app(VariantWrites::class)->update($variant, ['sku' => $variant->sku, 'tracks_stock' => false, 'unavailable' => true]);
        $fresh = ProductVariant::query()->findOrFail($variant->id);

        expect($fresh->purchasable)->toBe('always')->and($fresh->tracksStock())->toBeFalse()->and($fresh->isWithdrawn())->toBeTrue()
            ->and(DB::table('audits')->where('auditable_type', 'product_variant')->where('auditable_id', $variant->id)->where('event', 'updated')->exists())->toBeTrue();

        app(VariantWrites::class)->update($fresh, ['sku' => $variant->sku, 'tracks_stock' => true, 'unavailable' => false]);

        expect(ProductVariant::query()->findOrFail($variant->id)->only(['purchasable', 'unavailable_at']))->toBe(['purchasable' => 'in_stock', 'unavailable_at' => null]);
    });

    it('leaves both settings alone when the edit does not mention them', function () {
        ($this->staff)();
        ($this->setVariant)($this->w['cap'], ['unavailable_at' => now(), 'purchasable' => 'always']);
        $variant = ProductVariant::query()->findOrFail($this->w['cap']->id);

        app(VariantWrites::class)->update($variant, ['sku' => $variant->sku]);

        expect(ProductVariant::query()->findOrFail($variant->id))->isWithdrawn()->toBeTrue()->purchasable->toBe('always');
    });

    it('refuses staff without the permission', function () {
        signedIn(staffWith(['Cancel:Order']));
        $variant = ProductVariant::query()->findOrFail($this->w['cap']->id);

        expect(fn () => app(VariantWrites::class)->update($variant, ['sku' => $variant->sku, 'unavailable' => true]))->toThrow(AuthorizationException::class)
            ->and(DB::table('lunar_product_variants')->where('id', $variant->id)->value('unavailable_at'))->toBeNull();
    });
});

describe('staff low-stock warnings', function () {
    it('count tracked sizes only (the dashboard tile)', function () {
        ($this->setVariant)($this->w['cap'], ['purchasable' => 'always', 'stock' => 0]);
        ($this->setVariant)($this->w['tops'], ['purchasable' => 'in_stock', 'stock' => 2]);
        ($this->setVariant)($this->w['topsM'], ['purchasable' => 'always', 'stock' => 1]);
        $period = DashboardPeriod::from('30d');

        expect(app(StaffDashboardFigures::class)->attention($period)['low_stock']['count'])->toBe(1);

        ($this->setVariant)($this->w['tops'], ['purchasable' => 'always']);
        Cache::flush(); // the tile is cached for a minute

        expect(app(StaffDashboardFigures::class)->attention($period)['low_stock']['count'])->toBe(0);
    });
});
