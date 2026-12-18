<?php

namespace Database\Factories;

use App\Models\LibraryBlock;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LibraryBlock> */
class LibraryBlockFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['name' => fake()->words(2, true), 'icon' => 'tag'];
    }

    public function retired(): static
    {
        return $this->state(['retired_at' => now()]);
    }
}
