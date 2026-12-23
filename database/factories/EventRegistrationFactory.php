<?php

namespace Database\Factories;

use App\Models\EventRegistration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EventRegistration>
 */
class EventRegistrationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_key' => 'talenton-2026-final',
            'full_name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+34'.fake()->numerify('#########'),
            'email_identity_hash' => hash('sha256', fake()->unique()->uuid()),
            'photo_video_consent' => fake()->boolean(),
            'newsletter_opt_in' => fake()->boolean(),
        ];
    }
}
