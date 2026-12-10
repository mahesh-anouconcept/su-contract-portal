<?php

namespace App\Payments\Data;

final readonly class PaymentIntentDetails
{
    public function __construct(
        public string $id,
        public string $clientSecret,
        public int $amountCents,
        public string $status,
    ) {}
}
