<?php

namespace Database\Factories;

use App\Models\GuestGroup;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GuestGroup>
 */
class GuestGroupFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wedding_id' => Wedding::factory(),
            // Suffix keeps names unique per wedding (unique index). Six characters: with three, two
            // groups of one wedding collided often enough to fail a suite run now and then.
            'name' => fake()->randomElement(['Friends', 'Colleagues', 'ຍາດພີ່ນ້ອງ', 'ເພື່ອນບ້ານ']).' '.Str::upper(Str::random(6)),
        ];
    }
}
