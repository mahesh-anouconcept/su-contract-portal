<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Created inside the current contract (set ContractContext first).
 *
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'account_id' => Account::factory(),
            'client_role_id' => ClientRole::factory(),
        ];
    }

    public function mainAdmin(): static
    {
        return $this->state(['is_main_admin' => true, 'client_role_id' => null]);
    }
}
