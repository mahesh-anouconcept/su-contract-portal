<?php

use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\AllowanceEntry;
use App\Models\RefundRequest;
use App\Notifications\SystemAlert;
use App\Orders\OrderExits;
use App\Orders\OrderRefused;
use App\Orders\SpendReport;
use App\Reports\ContractFigures;
use App\Reports\StaffReportReader;
use App\Shipping\DeliveredSweep;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\FakeSessions;

/*
 * Task 16A: cancelling the rest of a partly shipped order (the billing dead end). The order ends in
 * shipped (never cancelled), so it is still delivered and billed for what shipped.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
    Notification::fake();
    FakeSessions::use();
    [$this->w, $this->id] = shippingOrder();
    [$this->funded, $this->card] = shippingLines($this->id);
    $this->ssId = sendToShipStation($this->fake, $this->id);
    $this->key = "SU-{$this->id}-1";
    $this->partlyShip = function () {
        $this->fake->shipments = [shipStationShipment($this->key, $this->ssId, [$this->funded => 1, $this->card => 1], 5001)];
        app(ShipmentSync::class)->run();
        expect(stateOf($this->id))->toBe('partially_shipped');
    };
    $this->staff = fn () => signedIn(staffWith(['Cancel:Order']));
    $this->line = fn (int $id): object => DB::table('lunar_order_lines')->where('id', $id)->first();
});

it('cancels the unshipped units, refunds the card for them, tells ShipStation and ends in shipped', function () {
    ($this->partlyShip)();

    expect(app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Client does not want the rest'))->toBeTrue();

    expect(stateOf($this->id))->toBe('shipped')
        ->and(($this->line)($this->funded)->cancelled)->toBe(1)->and(($this->line)($this->funded)->shipped)->toBe(1)
        ->and(($this->line)($this->card)->cancelled)->toBe(2)->and(($this->line)($this->card)->shipped)->toBe(1)
        // 3 x $11.00 card line, 1 shipped: $22.00 comes back. Nothing is lost or invented.
        ->and(RefundRequest::query()->sole()->only(['cause', 'amount_cents']))->toBe(['cause' => 'cancel_rest', 'amount_cents' => 2200])
        ->and(AllowanceEntry::query()->where('type', 'release')->count())->toBe(1)
        ->and(end($this->fake->saved)['orderStatus'])->toBe('cancelled')
        ->and(end($this->fake->saved)['orderKey'])->toBe($this->key)
        ->and(DB::table('order_state_changes')->where('order_id', $this->id)->where('to_state', 'shipped')->latest('id')->value('reason'))->toContain('Rest of the order cancelled');
});

it('lets the buyer cancel the rest, and refuses another person', function () {
    ($this->partlyShip)();
    actAs($this->w['westUser']);

    expect(fn () => app(OrderExits::class)->cancelRest($this->id, $this->w['westUser'], 'Not mine'))->toThrow(AuthorizationException::class)
        ->and(stateOf($this->id))->toBe('partially_shipped');

    actAs($this->w['eastUser']);
    expect(app(OrderExits::class)->cancelRest($this->id, $this->w['eastUser'], 'I changed my mind'))->toBeTrue()
        ->and(stateOf($this->id))->toBe('shipped')
        ->and(DB::table('order_state_changes')->where('order_id', $this->id)->where('to_state', 'shipped')->latest('id')->value('actor_type'))->toBe('client');
});

it('skips a shipment that arrives later for units that were cancelled, with an alert', function () {
    ($this->partlyShip)();
    app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');

    $this->fake->shipments[] = shipStationShipment($this->key, $this->ssId, [$this->card => 2], 5002);
    app(ShipmentSync::class)->run();

    expect(($this->line)($this->card)->shipped)->toBe(1)->and(stateOf($this->id))->toBe('shipped')
        ->and(DB::table('shipments')->where('shipstation_shipment_id', 5002)->value('status'))->toBe('skipped');
    Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
});

it('leaves what shipped billable: the order goes on to delivered', function () {
    ($this->partlyShip)();
    app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');
    $this->travelTo(CarbonImmutable::parse('2027-01-16 04:30:00', 'Australia/Sydney')); // the shipment's date is 5 January 2027
    app(ContractContext::class)->clear();

    expect(app(DeliveredSweep::class)->run())->toBe(1)->and(stateOf($this->id))->toBe('delivered');
});

it('leaves cancelled units out of the employer’s spend', function () {
    ($this->partlyShip)();
    $before = collect(app(SpendReport::class)->rows($this->w['owner']))->sum('employer_cents');
    app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');
    $after = collect(app(SpendReport::class)->rows($this->w['owner']))->sum('employer_cents');

    // Two funded tops at $11.00; one shipped, one cancelled.
    expect($before)->toBe(2200)->and($after)->toBe(1100);
});

it('is refused for an order that is not partly shipped, a repeat changes nothing, and the cancel button of the rest is not a full cancel', function () {
    $staff = ($this->staff)();

    expect(fn () => app(OrderExits::class)->cancelRest($this->id, $staff, 'Too early'))->toThrow(OrderRefused::class)
        ->and(stateOf($this->id))->toBe('sent_to_shipstation');

    ($this->partlyShip)();
    expect(fn () => app(OrderExits::class)->cancel($this->id, $staff, 'Whole order'))->toThrow(OrderRefused::class);
    app(OrderExits::class)->cancelRest($this->id, $staff, 'Rest not needed');
    expect(app(OrderExits::class)->cancelRest($this->id, $staff, 'Again'))->toBeFalse()->and(RefundRequest::query()->count())->toBe(1);
});

it('is held by the database: shipped plus cancelled never go above the units ordered, and a partly shipped order cannot be cancelled', function () {
    ($this->partlyShip)();

    expect(dbRefuses(fn () => DB::table('lunar_order_lines')->where('id', $this->card)->update(['cancelled' => 3])))->toBeTrue()
        ->and(dbRefuses(fn () => DB::table('lunar_order_lines')->where('id', $this->card)->update(['cancelled' => 2])))->toBeFalse()
        ->and(dbRefuses(fn () => DB::table('order_details')->where('order_id', $this->id)->update(['state' => 'cancelled'])))->toBeTrue()
        ->and(dbRefuses(fn () => DB::table('order_details')->where('order_id', $this->id)->update(['state' => 'shipped'])))->toBeFalse();
});

describe('the button on the order page', function () {
    beforeEach(function () {
        usePanel('lunar');
        ($this->partlyShip)();
        app(ContractContext::class)->clear();
    });

    it('shows “Cancel the rest” to a holder of Cancel:Order and runs cancelRest', function () {
        signedIn(staffWith([OrdersDesk::PERMISSION, 'Cancel:Order']));

        Livewire::withQueryParams(['order' => $this->id])->test(OrderDeskRecord::class)
            ->assertActionVisible('cancel')->assertSee('Shipping')
            ->callAction('cancel', ['reason' => 'Rest not needed'])->assertNotified('The rest of the order is cancelled');

        expect(stateOf($this->id))->toBe('shipped');
    });

    it('hides it from someone without Cancel:Order', function () {
        signedIn(staffWith([OrdersDesk::PERMISSION]));

        Livewire::withQueryParams(['order' => $this->id])->test(OrderDeskRecord::class)->assertActionHidden('cancel');
        assertHeaderActionRefused(OrderDeskRecord::class, 'cancel', ['reason' => 'Sneaky']);
    });
});

it('leaves cancelled units out of the staff and client spend reports and the top items, in two contracts, to the cent', function () {
    ($this->partlyShip)();
    app(OrderExits::class)->cancelRest($this->id, ($this->staff)(), 'Rest not needed');
    [$other, $otherId] = shippingOrder();   // contract B: 2 funded tops ($22.00), nothing cancelled

    $client = inContract($this->w['contract'], fn () => collect(app(SpendReport::class)->rows($this->w['owner']))->sum('employer_cents'));
    $staffRows = collect(app(StaffReportReader::class)->spend(signedIn(superAdmin()), null))->groupBy('contract_id')->map(fn ($rows) => $rows->sum('employer_cents'));
    $items = inContract($this->w['contract'], fn () => (new ReflectionMethod(ContractFigures::class, 'topItems'))->invoke(app(ContractFigures::class), now()->subYear()));

    // Contract A: two funded tops at $11.00 and 3 card items; one top shipped, one cancelled.
    expect($client)->toBe(1100)
        ->and($staffRows[$this->w['contract']->id])->toBe(1100)
        ->and($staffRows[$other['contract']->id])->toBe(2200)
        ->and(collect($items)->firstWhere(0, 'Polo shirt'))->toBe(['Polo shirt', '2']);   // 5 ordered, 3 cancelled, 2 shipped
});
