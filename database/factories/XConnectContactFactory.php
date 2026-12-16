<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\XConnectContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<XConnectContact>
 */
class XConnectContactFactory extends Factory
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
            'contact_user_id' => User::factory(),
        ];
    }
}
