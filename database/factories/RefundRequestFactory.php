<?php

namespace Database\Factories;

use App\Enums\RefundStatus;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Created inside the current contract (set ContractContext first).
 *
 * @extends Factory<RefundRequest>
 */
class RefundRequestFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'order_id' => fake()->numberBetween(1, 100000),
            'order_line_id' => fake()->unique()->numberBetween(1, 1000000),
            'cause' => 'cancelled_line',
            'amount_cents' => 1500,
            'payment_intent_id' => 'pi_'.fake()->unique()->regexify('[A-Za-z0-9]{14}'),
        ];
    }

    public function sent(string $stripeRefundId = 're_test'): static
    {
        return $this->afterMaking(fn (RefundRequest $r) => $r->forceFill(['status' => RefundStatus::Sent, 'stripe_refund_id' => $stripeRefundId]));
    }
}
