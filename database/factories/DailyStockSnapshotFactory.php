<?php

namespace Database\Factories;

use App\Models\DailyStockSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DailyStockSnapshot>
 */
class DailyStockSnapshotFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'snapshot_date' => now()->subDay()->toDateString(),
            'store_code' => 'WM',
            'weight_g' => fake()->randomFloat(2, 1000, 20000),
            'pieces' => fake()->numberBetween(100, 3000),
            'is_estimate' => false,
        ];
    }

    public function estimate(): static
    {
        return $this->state(fn () => ['store_code' => DailyStockSnapshot::COMPANY, 'is_estimate' => true]);
    }
}
