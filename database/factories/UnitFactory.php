<?php

namespace Database\Factories;

use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'department_id' => \App\Models\Department::factory(),
            'name' => $this->faker->unique()->word() . ' Unit',
            'code' => 'U' . $this->faker->unique()->numberBetween(1000, 9999),
            //
        ];
    }
}
