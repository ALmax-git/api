<?php

namespace Database\Factories;

use App\Models\Client;
use App\Models\XApp;
use App\Models\XClientInstallation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<XClientInstallation>
 */
class XClientInstallationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => fn (): int => Client::query()->value('id')
                ?? throw new \LogicException('Create a client before creating its workspace app grant.'),
            'x_app_id' => fn (): int => XApp::query()
                ->where('account_scope', 'client')
                ->value('id')
                ?? throw new \LogicException('Register a client-scoped app before creating its workspace grant.'),
            'is_enabled' => false,
            'enabled_by_user_id' => null,
            'enabled_at' => null,
            'disabled_at' => null,
        ];
    }
}
