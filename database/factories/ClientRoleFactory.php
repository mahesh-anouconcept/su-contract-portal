<?php

namespace Database\Factories;

use App\Auth\ClientPermissions;
use App\Models\ClientRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Created inside the current contract (set ContractContext first).
 *
 * @extends Factory<ClientRole>
 */
class ClientRoleFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->jobTitle(),
            'level' => 10,
            'permissions' => [ClientPermissions::ORDER_OWN],
        ];
    }
}
