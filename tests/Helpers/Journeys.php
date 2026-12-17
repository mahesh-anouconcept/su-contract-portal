<?php

use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Models\OrderDetail;
use App\Orders\Checkout;
use App\Orders\OrderPayments;
use App\Shipping\DeliveredSweep;
use App\Shipping\ShipmentSync;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Whole journeys (Task B1). A test that moves an order after checkout starts from realOrder(), which
 * uses services only: a real cart, Checkout::place (which runs OrderWriter and OrderSubmission), and
 * the card payment. No helper writes order rows by hand.
 */

/**
 * A shop contract on a 14 day billing cycle with staff approval, and one order placed through the
 * real checkout by the East user: $tops Polo shirts ($11.00 each, GST included, the first two covered
 * by the allowance) and $caps Caps ($5.50 each, always paid by card). The card total is paid, so the
 * order waits for staff approval. The East user is signed in, and the contract is the current contract.
 *
 * @return array{0: array<string, mixed>, 1: int} the shopWorld() and the order id
 */
function realOrder(int $tops = 2, int $caps = 1, int $cycle = 14): array
{
    app(ReferenceData::class)->provision(); // the AUD currency, language and GST come from the real seeder
    $w = shopWorld(approvals: ['mode' => 'su'], legacy: true);
    $parts = orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'su']);
    $parts['delivery'] = contractParts(['branch'])['delivery'];
    $parts['invoices'] = [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => $cycle, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]];
    $parts['returns'] = [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Changed my mind']]]];
    $w['version'] = publishContractVersion($parts, legacy: true);

    foreach ([[$w['tops'], $tops], [$w['cap'], $caps]] as [$variant, $quantity]) {
        /** @var ProductVariant $variant */
        if ($quantity > 0) {
            stockCart($w['eastUser'], $variant, $quantity);
        }
    }

    $placed = app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], (string) Str::uuid());

    if ($caps > 0 || $tops > 2) {
        app(OrderPayments::class)->received($placed->order_id);
    }

    return [$w, $placed->order_id];
}

/*
 * The three demo contracts (Task B4b), as database/seeders/DemoSeeder.php on the demo branch sets them
 * up: who pays, who approves, the billing cycle. Everything goes through the real services: the contract
 * is published by ContractPublisher, the order is placed by the real cart and Checkout::place, the card
 * is paid by the signed Stripe webhook, shipping and delivery come from ShipStation's shipments through
 * ShipmentSync and DeliveredSweep, and invoices from InvoiceGenerator.
 * Prices are the shop world's: a Polo shirt $11.00 and a Cap $5.50, GST included, the first two Polos
 * covered by the allowance (a group of 2).
 */

/** The demo contracts' settings: who pays, how an order is approved, the billing cycle in days. */
const DEMO_CONTRACTS = [
    'employer' => ['whoPays' => ['payer_model' => 'employer', 'card_extras_allowed' => false], 'approvals' => ['mode' => 'client_admin'], 'cycle' => 14],
    'allowance' => ['whoPays' => ['payer_model' => 'allowance', 'card_extras_allowed' => true], 'approvals' => ['mode' => 'none'], 'cycle' => 30],
    'employee' => ['whoPays' => ['payer_model' => 'person', 'card_extras_allowed' => true], 'approvals' => ['mode' => 'none'], 'cycle' => 30],
];

/**
 * A shop contract set up like the named demo contract, published with a delivery, invoice and returns block.
 *
 * @return array<string, mixed> the shopWorld()
 */
function demoWorld(string $kind): array
{
    ['whoPays' => $whoPays, 'approvals' => $approvals, 'cycle' => $cycle] = DEMO_CONTRACTS[$kind];
    app(ReferenceData::class)->provision();
    $w = shopWorld($whoPays, $approvals);
    $parts = orderRuleParts($whoPays, $approvals);
    $parts['delivery'] = contractParts(['branch'])['delivery'];
    $parts['invoices'] = [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => $cycle, 'recipient_name' => 'Accounts', 'recipient_email' => 'accounts@example.test', 'payment_terms_days' => 14]]];
    $parts['returns'] = [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Changed my mind']]]];
    $w['version'] = publishContractVersion($parts, $kind === 'allowance' ? ['cover_days' => 60] : []);

    return $w;
}

/** The East user fills a cart with Polos and Caps and places the order through the real checkout. */
function demoCheckout(array $w, int $tops, int $caps = 0): OrderDetail
{
    foreach ([[$w['tops'], $tops], [$w['cap'], $caps]] as [$variant, $quantity]) {
        /** @var ProductVariant $variant */
        if ($quantity > 0) {
            stockCart($w['eastUser'], $variant, $quantity);
        }
    }

    actAs($w['eastUser']);

    return app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], (string) Str::uuid());
}

/** The card payment arrives from Stripe, through the signed webhook. */
function demoCardPaid(OrderDetail $order, string $eventId = 'evt_demo_paid'): void
{
    $amount = $order->card_total_cents;
    [$body, $headers] = signedStripeEvent('payment_intent.succeeded', [
        'id' => $order->payment_intent_id, 'object' => 'payment_intent', 'amount' => $amount, 'amount_received' => $amount, 'currency' => 'aud', 'status' => 'succeeded',
        'metadata' => ['order_id' => (string) $order->order_id, 'contract_id' => (string) $order->contract_id],
    ], $eventId);
    test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
}

/** The product line ids of an order, oldest first, with their quantities: line id => quantity. @return array<int, int> */
function demoLines(int $orderId): array
{
    return DB::table('lunar_order_lines')->where('order_id', $orderId)->where('line_type', 'product')->orderBy('id')->pluck('quantity', 'id')->map(fn ($q): int => (int) $q)->all();
}

/**
 * Sends the approved order to ShipStation, which ships every unit on 1 March 2027 (the shipment comes back
 * through ShipmentSync), and the portal records delivery on 11 March 2027, Sydney time (DeliveredSweep).
 * Leaves the clock on 11 March 2027 and the world's contract as the current contract.
 */
function demoShipAndDeliver(array $w, FakeShipStationApi $fake, int $orderId, int $shipmentId = 5001): void
{
    $ssId = sendToShipStation($fake, $orderId);
    $fake->shipments = [shipStationShipment("SU-{$orderId}-1", $ssId, demoLines($orderId), $shipmentId, shipDate: '2027-03-01')];
    app(ShipmentSync::class)->run();
    expect(stateOf($orderId))->toBe('shipped');

    test()->travelTo(CarbonImmutable::parse('2027-03-11 04:30:00', 'Australia/Sydney'));
    app(ContractContext::class)->clear();
    expect(app(DeliveredSweep::class)->run())->toBe(1)->and(stateOf($orderId))->toBe('delivered');
    app(ContractContext::class)->set($w['contract']);
}
