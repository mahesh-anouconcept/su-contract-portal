<?php

use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Orders\Checkout;
use App\Orders\OrderPayments;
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
    $w = shopWorld(approvals: ['mode' => 'su']);
    $parts = orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'su']);
    $parts['delivery'] = contractParts(['branch'])['delivery'];
    $parts['invoices'] = [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => $cycle, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]];
    $parts['returns'] = [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Changed my mind']]]];
    $w['version'] = publishContractVersion($parts);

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
