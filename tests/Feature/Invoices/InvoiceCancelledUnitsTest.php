<?php

use App\Orders\OrderExits;
use App\Shipping\DeliveredSweep;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeSessions;

/*
 * Task 15 with Task 16A's real path: part-ship an order through ShipStation, cancel the rest with
 * OrderExits::cancelRest, let the delivered sweep run, then bill. Cancelled units are never billed.
 */

it('bills only the units that shipped when the rest of an order was cancelled', function () {
    $fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
    Notification::fake();
    FakeSessions::use();

    $world = orderWorld(approvals: ['mode' => 'none']);
    $parts = orderRuleParts(approvals: ['mode' => 'none']);
    $parts['invoices'] = [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]];
    publishContractVersion($parts);
    [$w, $id] = shippingOrder($world);
    [$funded, $card] = shippingLines($id);
    $ssId = sendToShipStation($fake, $id);
    $key = "SU-{$id}-1";

    // 2 funded tops (employer, $11.00 each) and 3 card items: 1 of each ships.
    $fake->shipments = [shipStationShipment($key, $ssId, [$funded => 1, $card => 1], 5001)];
    app(ShipmentSync::class)->run();
    expect(stateOf($id))->toBe('partially_shipped');

    $staff = signedIn(staffWith(['Cancel:Order']));
    expect(app(OrderExits::class)->cancelRest($id, $staff, 'Client does not want the rest'))->toBeTrue()
        ->and(stateOf($id))->toBe('shipped');

    $this->travelTo(CarbonImmutable::parse('2027-01-16 04:30:00', 'Australia/Sydney'));
    app(ContractContext::class)->clear();
    expect(app(DeliveredSweep::class)->run())->toBe(1)->and(stateOf($id))->toBe('delivered');
    $this->travelBack();

    $line = DB::table('lunar_order_lines')->where('id', $funded)->first();
    expect($line->quantity)->toBe(2)->and($line->shipped)->toBe(1)->and($line->cancelled)->toBe(1);

    inContract($w['contract'], function () use ($funded) {
        expect(runBilling('2027-02-02 04:00:00')['billed_units'])->toBe(1);

        $invoice = invoicesNow()->sole();

        // One shipped employer unit at $11.00 including $1.00 GST: not the cancelled unit, not the card items.
        expect($invoice->total_cents)->toBe(1100)->and($invoice->gst_cents)->toBe(100)
            ->and($invoice->lines)->toHaveCount(1)->and($invoice->lines->first()->order_line_id)->toBe($funded)->and($invoice->lines->first()->units)->toBe(1);

        expect(runBilling('2027-02-03 04:00:00')['billed_units'])->toBe(0)->and(invoicesNow())->toHaveCount(1);
    });
});
