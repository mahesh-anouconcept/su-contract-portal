<?php

namespace Database\Factories;

use App\Enums\ContractStatus;
use App\Models\Contract;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Contract> */
class ContractFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company(),
            // Clients see the legal name (ClientIdentity), which a new contract takes from its label until Client details are published.
            'client_name' => fn (array $attributes): string => $attributes['name'],
            'status' => ContractStatus::Live,
        ];
    }

    public function archived(): static
    {
        return $this->state(['status' => ContractStatus::Archived]);
    }
}
