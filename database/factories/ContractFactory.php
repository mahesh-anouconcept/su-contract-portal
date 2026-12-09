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
            'name' => fake()->company(),
            'status' => ContractStatus::Live,
            'ends_on' => null,
        ];
    }

    public function archived(): static
    {
        return $this->state(['status' => ContractStatus::Archived]);
    }
}
