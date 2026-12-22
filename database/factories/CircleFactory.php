<?php

namespace Database\Factories;

use App\Models\Circle;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Circle>
 */
class CircleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'created_by_id' => User::factory(),
            'name' => fake()->words(2, true),
            'slug' => fake()->unique()->slug(2),
            'focus' => fake()->words(2, true),
            'summary' => fake()->sentence(),
            'status' => 'active',
            'visibility' => 'private',
            'join_policy' => 'invite_only',
        ];
    }
}
