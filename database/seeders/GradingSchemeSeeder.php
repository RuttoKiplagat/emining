<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\GradingScheme;
use Illuminate\Database\Seeder;

class GradingSchemeSeeder extends Seeder
{
    public function run(): void
    {
        $scheme = GradingScheme::withTrashed()
            ->where('name', 'Emining Standard 4.0 GPA Scheme')
            ->first();

        if (! $scheme) {
            $hasDefault = GradingScheme::where('is_default', true)->whereNull('program_id')->exists();

            $scheme = GradingScheme::create([
                'name' => 'Emining Standard 4.0 GPA Scheme',
                'program_id' => null,
                'is_default' => ! $hasDefault,
                'min_exam_pass_percentage' => 40.00,
                'rounding_decimals' => 2,
                'supplementary_max_grade' => 'C',
                'retake_max_grade' => null,
                'description' => 'Default Emining Training Institute 4-band 4.0 GPA grading scale with 40% minimum examination component pass threshold.',
                'is_active' => true,
            ]);
        } elseif ($scheme->trashed()) {
            $scheme->restore();
        }

        $bands = [
            ['min_score' => 70.00, 'max_score' => 100.00, 'grade' => 'A', 'grade_point' => 4.00, 'classification' => 'Distinction', 'is_passing' => true],
            ['min_score' => 60.00, 'max_score' => 69.99, 'grade' => 'B', 'grade_point' => 3.00, 'classification' => 'Credit', 'is_passing' => true],
            ['min_score' => 40.00, 'max_score' => 59.99, 'grade' => 'C', 'grade_point' => 2.00, 'classification' => 'Pass', 'is_passing' => true],
            ['min_score' => 0.00, 'max_score' => 39.99, 'grade' => 'F', 'grade_point' => 0.00, 'classification' => 'Fail', 'is_passing' => false],
        ];

        foreach ($bands as $band) {
            $scheme->rules()->updateOrCreate(
                ['grade' => $band['grade']],
                $band
            );
        }
    }
}
