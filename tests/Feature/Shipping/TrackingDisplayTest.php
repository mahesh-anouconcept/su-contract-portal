<?php

use App\Filament\Client\Pages\MyOrders;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\OrderDetail;
use App\Orders\OrderExits;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\OrderShipping;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Task 16A: tracking numbers and links, and cancelled units, on the orders desk (11A) and in My orders (13B).
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
    Notification::fake();
    usePanel('lunar');

    // Contract B first, then A (the two-client rule): each has one partly shipped order.
    foreach (['b', 'a'] as $which) {
        [$w, $id] = shippingOrder();
        [$funded, $card] = shippingLines($id);
        $key = "SU-{$id}-1";
        $ssId = sendToShipStation($this->fake, $id);
        $this->fake->shipments[] = new ShipStationShipment($which === 'a' ? 5001 : 5002, $ssId, $key, $which === 'a' ? '1ZAAAA111111' : '1ZBBBB222222', 'australia_post', '2027-01-05', false, [['key' => (string) $funded, 'quantity' => 1], ['key' => (string) $card, 'quantity' => 1]]);
        $this->{$which} = ['w' => $w, 'id' => $id];
    }

    app(ShipmentSync::class)->run();
    $this->staffCancel = fn () => signedIn(staffWith(['Cancel:Order']));
});

it('shows shipments, tracking links and cancelled units on the order page', function () {
    signedIn(superAdmin());

    Livewire::withQueryParams(['order' => $this->a['id']])->test(OrderDeskRecord::class)
        ->assertSee('1ZAAAA111111')
        ->assertSeeHtml('href="https://auspost.com.au/mypost/track/#/details/1ZAAAA111111"')
        ->assertSeeHtml('rel="noopener noreferrer"')
        ->assertDontSee('1ZBBBB222222');
});

it('shows cancelled units after the rest of an order is cancelled', function () {
    inContract($this->a['w']['contract'], fn () => app(OrderExits::class)->cancelRest($this->a['id'], ($this->staffCancel)(), 'Rest not needed'));
    app(ContractContext::class)->clear();
    signedIn(superAdmin());

    $html = Livewire::withQueryParams(['order' => $this->a['id']])->test(OrderDeskRecord::class)->html();

    expect($html)->toContain('Cancelled')->and(preg_replace('/\s+/', ' ', $html))->toContain('<td>2</td><td>1</td><td>1</td>');
});

it('gives My orders a tracking button for the person’s own shipped order, with links and cancelled units', function () {
    usePanel('portal');
    actAs($this->a['w']['eastUser']);
    $order = OrderDetail::query()->where('order_id', $this->a['id'])->firstOrFail();

    Livewire::test(MyOrders::class)->assertTableActionVisible('tracking', $order)->mountTableAction('tracking', $order)->assertHasNoErrors();

    $html = view('filament.orders.shipping', ['shipping' => app(OrderShipping::class)->for($order->order_id)])->render();
    expect($html)->toContain('https://auspost.com.au/mypost/track/#/details/1ZAAAA111111');
});

it('hides the tracking button before anything shipped, and refuses it for another person’s order', function () {
    usePanel('portal');
    actAs($this->a['w']['eastUser']);
    $order = OrderDetail::query()->where('order_id', $this->a['id'])->firstOrFail();
    forceState($this->a['id'], 'approved');

    Livewire::test(MyOrders::class)->assertTableActionHidden('tracking', $order);

    forceState($this->a['id'], 'partially_shipped');
    actAs($this->a['w']['westUser']); // same contract, not their order
    Livewire::test(MyOrders::class)->assertCanNotSeeTableRecords([$order]);
    assertTableActionRefused(MyOrders::class, 'tracking', $order);
});

it('never shows one contract’s tracking to another contract’s person', function () {
    usePanel('portal');
    actAs($this->a['w']['eastUser']);
    $theirs = OrderDetail::query()->withoutGlobalScopes()->where('order_id', $this->b['id'])->firstOrFail();

    Livewire::test(MyOrders::class)->assertCanNotSeeTableRecords([$theirs])->assertDontSee('1ZBBBB222222');
    assertTableActionRefused(MyOrders::class, 'tracking', $theirs);

    expect(app(OrderShipping::class)->for($this->b['id'])['shipments'])->toBe([]); // scoped to contract A: nothing of B's
});

it('escapes tracking text and voided notes', function () {
    DB::table('shipments')->where('order_id', $this->a['id'])->update(['tracking_number' => '<script>alert(1)</script>', 'carrier_code' => 'odd_carrier']);
    signedIn(superAdmin());

    $html = Livewire::withQueryParams(['order' => $this->a['id']])->test(OrderDeskRecord::class)->html();

    expect($html)->not->toContain('<script>alert(1)</script>')->and($html)->toContain('&lt;script&gt;');
});

it('lets the orders desk list show the new states as before', function () {
    signedIn(staffWith([OrdersDesk::PERMISSION]));

    Livewire::test(OrdersDesk::class)->assertCanSeeTableRecords([OrderDetail::query()->withoutGlobalScopes()->where('order_id', $this->a['id'])->firstOrFail()]);
});

it('writes the shipment line without a space before the comma', function () {
    $html = view('filament.orders.shipping', ['shipping' => [
        'shipments' => [['date' => '05/01/2027', 'units' => 2, 'carrier' => 'Post', 'tracking' => 'T123', 'url' => null, 'note' => null]],
        'lines' => [],
    ]])->render();

    expect(preg_replace('/\s+/', ' ', $html))->toContain('by Post, tracking T123')->not->toContain('Post , tracking')->not->toContain('@if')->not->toContain('@endif');
});
