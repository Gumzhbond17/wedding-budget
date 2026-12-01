<?php

namespace Database\Factories;

use App\Enums\WeddingSide;
use App\Models\GiftEnvelope;
use App\Models\GuestGroup;
use App\Models\Wedding;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftEnvelope>
 */
class GiftEnvelopeFactory extends Factory
{
    /**
     * Define the model's default state: a typical Vientiane envelope, 100,000 to 1,000,000 LAK.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wedding_id' => Wedding::factory(),
            'full_name' => fake()->randomElement(['Bounmy Sengdara', 'Noy Phommavong', 'Khamla Inthavong', 'Somphone Keola', 'Vilay Chanthavong']),
            'amount' => fake()->numberBetween(1, 10) * 100_000 .'.00',
            // A group of the same wedding, never one of another wedding.
            'guest_group_id' => fn (array $attributes) => GuestGroup::factory()->create(['wedding_id' => $attributes['wedding_id']]),
            'side' => fake()->randomElement(WeddingSide::cases()),
            'received_date' => fake()->dateTimeBetween('-1 month', 'now')->format('Y-m-d'),
            'notes' => null,
        ];
    }

    /**
     * Saved with only the guest's name, the rest to be filled in later.
     */
    public function draft(): static
    {
        return $this->state(['amount' => null, 'guest_group_id' => null, 'side' => null, 'received_date' => null]);
    }
}
