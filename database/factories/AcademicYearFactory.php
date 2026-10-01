<?php
namespace Database\Factories;
use App\Models\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;

class AcademicYearFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => '2026/2027',
            'code' => 'AY' . $this->faker->unique()->numberBetween(1000, 9999),
            'start_date' => now(),
            'end_date' => now()->addYear(),
        ];
    }
}