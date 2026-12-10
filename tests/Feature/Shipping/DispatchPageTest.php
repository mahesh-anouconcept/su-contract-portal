<?php

use App\Filament\Staff\Pages\DispatchPage;
use App\Models\Shipment;
use App\Models\ShipStationDispatch;
use App\Orders\OrderRefused;
use App\Settings\Integrations;
use App\Shipping\ShipmentSync;
use App\Shipping\ShipStationOrders;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Task 16A: the dispatch page (ViewAny:Shipment) and the Resend:Shipment action, in both directions,
 * with two clients.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
    Notification::fake();
    usePanel('lunar');

    [$this->wb, $this->orderB] = shippingOrder();
    app(ShipStationOrders::class)->push($this->orderB);
    [$this->wa, $this->orderA] = shippingOrder();
    app(ShipStationOrders::class)->push($this->orderA);
    app(ContractContext::class)->clear();

    $this->dispatchOf = fn (int $orderId): ShipStationDispatch => ShipStationDispatch::query()->withoutGlobalScopes()->where('order_id', $orderId)->firstOrFail();
});

describe('who may open the page (both directions)', function () {
    it('opens for a holder of ViewAny:Shipment and for a super admin', function () {
        signedIn(staffWith([DispatchPage::PERMISSION]));
        $this->get('/admin/dispatch')->assertOk()->assertSee('Dispatch');

        $this->flushSession();
        signedIn(superAdmin());
        $this->get('/admin/dispatch')->assertOk();
    });

    it('is refused to every other role, to the permission without an authenticator app, and to a client user', function () {
        foreach ([
            staffMember(mfa: false, roles: [roleWith([DispatchPage::PERMISSION])->name]),
            staffWith(['Resend:Shipment', 'ViewAny:OrderDetail', 'Approve:Order', 'Cancel:Order']),
            staffMember(),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get('/admin/dispatch')->status())->not->toBe(200);
        }

        $this->flushSession();
        actAs($this->wa['eastUser']);
        expect($this->get('/admin/dispatch')->status())->not->toBe(200);
    });

    it('asks again on every Livewire request, so a permission taken away ends the page', function () {
        $staff = signedIn(staffWith([DispatchPage::PERMISSION]));
        $page = Livewire::test(DispatchPage::class)->assertOk();

        $staff->forceFill(['deactivated_at' => now()])->save();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertForbidden();
    });
});

describe('what the table shows', function () {
    it('lists only the dispatches of the contracts the person may see', function () {
        signedIn(limitedStaff([DispatchPage::PERMISSION], [$this->wa['contract']]));

        Livewire::test(DispatchPage::class)
            ->assertCanSeeTableRecords([($this->dispatchOf)($this->orderA)])
            ->assertCanNotSeeTableRecords([($this->dispatchOf)($this->orderB)]);
    });

    it('lists nothing for a limited person with no contracts, and everything for a super admin', function () {
        signedIn(limitedStaff([DispatchPage::PERMISSION]));
        Livewire::test(DispatchPage::class)->assertCountTableRecords(0);

        signedIn(superAdmin());
        Livewire::test(DispatchPage::class)->assertCountTableRecords(2);
    });

    it('shows a notice when ShipStation is not set up, and the orders waiting', function () {
        DB::table('integration_settings')->delete();
        app(Integrations::class)->flush();
        inContract($this->wa['contract'], fn () => forceState($this->orderA, 'approved'));
        signedIn(superAdmin());

        Livewire::test(DispatchPage::class)->assertSee('not set up yet')->assertSee('Approved orders waiting to be sent: 1');
    });

    it('shows shipments that need a person, only for the contracts the person may see', function () {
        $keyA = "SU-{$this->orderA}-1";
        $this->fake->shipments = [shipStationShipment($keyA, $this->fake->idOf($keyA), ['nope' => 1], 6001)];
        app(ShipmentSync::class)->run();
        app(ContractContext::class)->clear();

        signedIn(limitedStaff([DispatchPage::PERMISSION], [$this->wa['contract']]));
        Livewire::test(DispatchPage::class)->assertSee("Order #{$this->orderA}")->assertSee('not one of the order');

        signedIn(limitedStaff([DispatchPage::PERMISSION], [$this->wb['contract']]));
        Livewire::test(DispatchPage::class)->assertDontSee("Order #{$this->orderA}");
    });
});

describe('send again (Resend:Shipment)', function () {
    it('sends the order again with the same key for a holder of Resend:Shipment', function () {
        $staff = signedIn(limitedStaff([DispatchPage::PERMISSION, 'Resend:Shipment'], [$this->wa['contract']]));
        $before = count($this->fake->saved);

        Livewire::test(DispatchPage::class)->callTableAction('resend', ($this->dispatchOf)($this->orderA))->assertNotified('Sent to ShipStation');

        expect($this->fake->saved)->toHaveCount($before + 1)
            ->and(end($this->fake->saved)['orderKey'])->toBe("SU-{$this->orderA}-1")
            ->and(app(ContractContext::class)->has())->toBeFalse();
    });

    it('hides the button from a person with ViewAny:Shipment only, and refuses a crafted call', function () {
        signedIn(staffWith([DispatchPage::PERMISSION]));
        $before = count($this->fake->saved);

        Livewire::test(DispatchPage::class)->assertTableActionHidden('resend', ($this->dispatchOf)($this->orderA));
        assertTableActionRefused(DispatchPage::class, 'resend', ($this->dispatchOf)($this->orderA));
        expect($this->fake->saved)->toHaveCount($before);
    });

    it('refuses the service to a person without the permission, and to one who may not see the contract', function () {
        $noPermission = signedIn(limitedStaff([DispatchPage::PERMISSION], [$this->wa['contract']]));
        expect(fn () => app(ShipStationOrders::class)->resend(($this->dispatchOf)($this->orderA)->id, $noPermission))->toThrow(AuthorizationException::class);

        $otherContract = signedIn(limitedStaff([DispatchPage::PERMISSION, 'Resend:Shipment'], [$this->wb['contract']]));
        $before = count($this->fake->saved);

        expect(fn () => app(ShipStationOrders::class)->resend(($this->dispatchOf)($this->orderA)->id, $otherContract))->toThrow(OrderRefused::class, 'not found')
            ->and(fn () => app(ShipStationOrders::class)->resend(999999, $otherContract))->toThrow(OrderRefused::class)
            ->and($this->fake->saved)->toHaveCount($before);
    });

    it('sends a failed order on request, and says why when it cannot', function () {
        $staff = signedIn(limitedStaff([DispatchPage::PERMISSION, 'Resend:Shipment'], [$this->wa['contract']]));
        inContract($this->wa['contract'], function () {
            forceState($this->orderA, 'approved');
            ShipStationDispatch::query()->where('order_id', $this->orderA)->firstOrFail()->forceFill(['status' => 'failed', 'last_error' => 'old'])->save();
        });
        $this->fake->failSaves = 1;

        expect(fn () => app(ShipStationOrders::class)->resend(($this->dispatchOf)($this->orderA)->id, $staff))->toThrow(OrderRefused::class, 'Not sent')
            ->and(stateOf($this->orderA))->toBe('approved');

        app(ShipStationOrders::class)->resend(($this->dispatchOf)($this->orderA)->id, $staff);
        expect(stateOf($this->orderA))->toBe('sent_to_shipstation');
    });

    it('says so when ShipStation is not set up', function () {
        $staff = signedIn(superAdmin());
        DB::table('integration_settings')->delete();
        app(Integrations::class)->flush();

        expect(fn () => app(ShipStationOrders::class)->resend(($this->dispatchOf)($this->orderA)->id, $staff))->toThrow(OrderRefused::class, 'not set up');
    });
});
