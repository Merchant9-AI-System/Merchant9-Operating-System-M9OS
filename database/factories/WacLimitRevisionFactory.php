<?php

namespace Database\Factories;

use App\Models\WacLimitRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WacLimitRevision>
 */
class WacLimitRevisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'old_max_total' => 57000000,
            'new_max_total' => fake()->numberBetween(40, 80) * 1000000,
            'remark' => fake()->sentence(),
            'changed_by_id' => null,
            'changed_by_name' => fake()->name(),
        ];
    }
}
