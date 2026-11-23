<?php

namespace Database\Factories;

use App\Models\Payer;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payer>
 */
class PayerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wedding_id' => Wedding::factory(),
            // Suffix keeps names unique per wedding (unique index).
            'name' => fake()->randomElement(['ເຈົ້າບ່າວ', 'ເຈົ້າສາວ', 'ແມ່ເຈົ້າບ່າວ', 'ພໍ່ເຈົ້າສາວ']).' '.Str::upper(Str::random(3)),
        ];
    }
}
