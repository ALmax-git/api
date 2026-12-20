<?php

namespace Database\Factories;

use App\Models\KycApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KycApplication>
 */
class KycApplicationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'legal_name' => fake()->name(),
            'date_of_birth' => fake()->dateTimeBetween('-75 years', '-18 years')->format('Y-m-d'),
            'address' => fake()->address(),
            'document_type' => fake()->randomElement(['national_id', 'nin_slip', 'passport', 'drivers_license', 'voters_card']),
            'document_number' => fake()->bothify('##########'),
            'document_front_path' => 'kyc/factory/front.pdf',
            'document_back_path' => null,
            'status' => KycApplication::Pending,
            'review_note' => null,
            'reviewed_by_id' => null,
            'reviewed_at' => null,
        ];
    }
}
