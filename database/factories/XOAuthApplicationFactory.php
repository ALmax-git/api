<?php

namespace Database\Factories;

use App\Models\XApp;
use App\Models\XOAuthApplication;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<XOAuthApplication>
 */
class XOAuthApplicationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'x_app_id' => 1,
            'passport_client_id' => (string) Str::uuid(),
            'subject_key' => Str::random(64),
            'allowed_scopes' => ['profile', 'email'],
            'webhook_url' => null,
            'webhook_secret' => Str::random(64),
            'webhook_events' => ['user.authorized'],
            'is_active' => true,
        ];
    }

    public function forApp(XApp $app): static
    {
        return $this->state(fn (): array => ['x_app_id' => $app->id]);
    }
}
