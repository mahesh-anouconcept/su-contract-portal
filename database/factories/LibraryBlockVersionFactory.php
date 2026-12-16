<?php

namespace Database\Factories;

use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Lunar\Admin\Models\Staff;

/** @extends Factory<LibraryBlockVersion> */
class LibraryBlockVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'library_block_id' => LibraryBlock::factory(),
            'number' => 1,
            'fields' => [['label' => 'Cost centre', 'type' => 'text', 'required' => true, 'filled_by' => 'orderer', 'shows_on' => ['checkout'], 'choices' => []]],
            'created_by' => Staff::query()->value('id'),
        ];
    }
}
