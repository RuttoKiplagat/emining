<?php
namespace Database\Factories;
use App\Models\StudentProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

class StudentProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => \App\Models\User::factory(),
            'program_id' => \App\Models\Program::factory(),
            'intake_id' => null,
            'admission_number' => 'EMI/2026/' . $this->faker->unique()->numberBetween(100, 999),
            'first_name' => $this->faker->firstName(),
            'last_name' => $this->faker->lastName(),
            'date_of_birth' => '2000-01-01',
            'gender' => 'male',
            'national_id' => $this->faker->unique()->numerify('########'),
            'status' => 'active',
        ];
    }
}