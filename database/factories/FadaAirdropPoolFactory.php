<?php

namespace Database\Factories;

use App\Models\FadaAirdropPool;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FadaAirdropPool>
 */
class FadaAirdropPoolFactory extends Factory
{
    protected $model = FadaAirdropPool::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pool_code' => 'factory-'.Str::lower((string) Str::ulid()),
            'cap_units' => 300_000_000_000,
            'distributed_units' => 0,
            'is_active' => true,
        ];
    }
}
