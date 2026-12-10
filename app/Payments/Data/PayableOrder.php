<?php

namespace App\Payments\Data;

use App\Enums\OrderPaymentPosition;
use Carbon\CarbonImmutable;

/** What the payment code needs to know about a locked order. Built by the order module (13A/12B). */
final readonly class PayableOrder
{
    public function __construct(
        public int $id,
        public int $contractId,
        public OrderPaymentPosition $position,
        /** The card total in AUD cents, GST included, computed on the server. */
        public int $cardTotalCents,
        public ?string $paymentIntentId,
        public ?CarbonImmutable $awaitingPaymentSince,
    ) {}
}
