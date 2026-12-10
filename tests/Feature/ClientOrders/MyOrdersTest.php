<?php

use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\MyOrders;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Lunar\Models\Cart;
use App\Lunar\Models\Price;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Support\ContractContext;
use Livewire\Livewire;

beforeEach(function () {
    $this->w = shopWorld();
    giveAddress($this->w['west']);
    usePanel('portal');
    grantClientPermissions($this->w['branchAdminRole'], [P::ORDER_FOR_OTHERS]);
    $this->mine = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 1);
    $this->forMe = placeShopOrder($this->w['eastAdmin'], $this->w['eastUser'], $this->w['cap'], 1);
    $this->peer = placeShopOrder($this->w['westUser'], $this->w['westUser'], $this->w['tops'], 1);
    $this->theirs = shopWorld();
    $this->theirOrder = placeShopOrder($this->theirs['eastUser'], $this->theirs['eastUser'], $this->theirs['tops'], 1);
    app(ContractContext::class)->set($this->w['contract']);
});

describe('my orders', function () {
    it('lists the orders I placed or that are for me, and no one else’s', function () {
        actAs($this->w['eastUser']);
        Livewire::test(MyOrders::class)
            ->assertCanSeeTableRecords([$this->mine, $this->forMe])
            ->assertCanNotSeeTableRecords([$this->peer, $this->theirOrder]);

        actAs($this->w['eastAdmin']); // placed the second order for the user
        Livewire::test(MyOrders::class)->assertCanSeeTableRecords([$this->forMe])->assertCanNotSeeTableRecords([$this->mine, $this->peer, $this->theirOrder]);

        actAs($this->w['owner']); // sees nobody's through this screen, even above everyone
        Livewire::test(MyOrders::class)->assertCanNotSeeTableRecords([$this->mine, $this->forMe, $this->peer, $this->theirOrder]);
    });

    it('shows the order lines, who pays and the approval trail in the view', function () {
        actAs($this->w['eastUser']);
        Livewire::test(MyOrders::class)->mountTableAction('view', $this->mine)->assertHasNoErrors();

        $html = view('filament.orders.summary', ['summary' => app(OrderSummary::class)->for($this->mine->order_id)])->render();
        expect($html)->toContain('Polo shirt')->toContain('Employer');
    });

    it('refuses a crafted view or reorder of someone else’s order', function () {
        actAs($this->w['eastUser']);

        foreach ([$this->peer, $this->theirOrder] as $other) {
            assertTableActionRefused(MyOrders::class, 'view', $other);
            assertTableActionRefused(MyOrders::class, 'reorder', $other);
        }

        expect(Cart::query()->whereNull('completed_at')->count())->toBe(0);
    });

    it('reorders into the cart at today’s prices without ordering anything', function () {
        actAs($this->w['eastUser']);
        Livewire::test(MyOrders::class)->callTableAction('reorder', $this->mine)->assertNotified('Items added to your cart');

        $cart = Cart::query()->whereNull('completed_at')->sole();
        expect($cart->lines->map(fn ($line) => [$line->purchasable_id, $line->quantity])->all())->toBe([[$this->w['tops']->id, 1]])
            ->and(OrderDetail::query()->count())->toBe(3);
    });

    it('skips an item that is no longer on offer and names it', function () {
        Price::query()->where('priceable_id', $this->w['cap']->id)->get()->each->delete();
        actAs($this->w['eastUser']);

        Livewire::test(MyOrders::class)->callTableAction('reorder', $this->forMe)->assertNotified('Some items are no longer available');

        expect(Cart::query()->whereNull('completed_at')->first()?->lines->count() ?? 0)->toBe(0);
    });

    it('is closed to a deactivated person', function () {
        $this->w['eastUser']->forceFill(['deactivated_at' => now()])->save();
        actAs($this->w['eastUser']);
        Livewire::test(MyOrders::class)->assertForbidden();
    });
});

it('titles the order page with the order number, not "Order placed"', function () {
    $order = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops']);
    actAs($this->w['eastUser']);

    Livewire::test(OrderConfirmationPage::class, ['orderId' => $order->order_id])
        ->assertSee("Order #{$order->order_id}")->assertDontSee('Order placed');
});
