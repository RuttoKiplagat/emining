<?php
namespace Database\Factories;
use App\Models\Semester;
use Illuminate\Database\Eloquent\Factories\Factory;

class SemesterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_year_id' => \App\Models\AcademicYear::factory(),
            'code' => 'SEM' . $this->faker->unique()->numberBetween(100, 999),
            'name' => 'Semester ' . $this->faker->unique()->numberBetween(1, 100),
            'start_date' => now(),
            'end_date' => now()->addMonths(4),
        ];
    }
}