<?php

namespace Database\Factories;

use App\Enums\WhoOrders;
use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The contract comes from the current contract context, like every client-owned record.
 *
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->city(),
            'who_orders' => WhoOrders::People,
        ];
    }
}
