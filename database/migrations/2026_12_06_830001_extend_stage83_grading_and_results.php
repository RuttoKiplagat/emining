<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('grading_schemes')) {
            Schema::table('grading_schemes', function (Blueprint $table) {
                if (! Schema::hasColumn('grading_schemes', 'program_id')) {
                    $table->foreignId('program_id')->nullable()->after('name')->constrained('programs')->nullOnDelete();
                }
                if (! Schema::hasColumn('grading_schemes', 'min_exam_pass_percentage')) {
                    $table->decimal('min_exam_pass_percentage', 5, 2)->nullable()->default(40.00)->after('is_default');
                }
                if (! Schema::hasColumn('grading_schemes', 'rounding_decimals')) {
                    $table->unsignedTinyInteger('rounding_decimals')->default(2)->after('min_exam_pass_percentage');
                }
            });
        }

        if (Schema::hasTable('student_unit_results')) {
            Schema::table('student_unit_results', function (Blueprint $table) {
                if (! Schema::hasColumn('student_unit_results', 'grading_scheme_id')) {
                    $table->foreignId('grading_scheme_id')->nullable()->after('semester_id')->constrained('grading_schemes')->nullOnDelete();
                }
                if (! Schema::hasColumn('student_unit_results', 'exam_percentage')) {
                    $table->decimal('exam_percentage', 5, 2)->nullable()->after('exam_score');
                }
                if (! Schema::hasColumn('student_unit_results', 'remarks')) {
                    $table->string('remarks', 500)->nullable()->after('result_status');
                }
                if (! Schema::hasColumn('student_unit_results', 'calculated_by')) {
                    $table->foreignId('calculated_by')->nullable()->after('remarks')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('student_unit_results', 'calculated_at')) {
                    $table->timestamp('calculated_at')->nullable()->after('calculated_by');
                }
                if (! Schema::hasColumn('student_unit_results', 'calculation_metadata')) {
                    $table->json('calculation_metadata')->nullable()->after('calculated_at');
                }
            });

            try {
                Schema::table('student_unit_results', function (Blueprint $table) {
                    $table->index(['semester_id', 'unit_id', 'result_status'], 'idx_s83_results_sem_unit_status');
                });
            } catch (Throwable) {
                // Index already exists on re-run
            }
        }

        // Seed institutional default 4-band 4.0 GPA scheme idempotently when empty
        if (Schema::hasTable('grading_schemes') && Schema::hasTable('grading_scheme_rules')) {
            if (DB::table('grading_schemes')->count() === 0) {
                $now = now();
                $schemeId = DB::table('grading_schemes')->insertGetId([
                    'name' => 'Emining Standard 4.0 GPA Scheme',
                    'program_id' => null,
                    'is_default' => true,
                    'min_exam_pass_percentage' => 40.00,
                    'rounding_decimals' => 2,
                    'description' => 'Default Emining Training Institute 4-band 4.0 GPA grading scale with 40% minimum examination component pass threshold.',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('grading_scheme_rules')->insert([
                    [
                        'grading_scheme_id' => $schemeId,
                        'min_score' => 70.00,
                        'max_score' => 100.00,
                        'grade' => 'A',
                        'grade_point' => 4.00,
                        'classification' => 'Distinction',
                        'is_passing' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'grading_scheme_id' => $schemeId,
                        'min_score' => 60.00,
                        'max_score' => 69.99,
                        'grade' => 'B',
                        'grade_point' => 3.00,
                        'classification' => 'Credit',
                        'is_passing' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'grading_scheme_id' => $schemeId,
                        'min_score' => 40.00,
                        'max_score' => 59.99,
                        'grade' => 'C',
                        'grade_point' => 2.00,
                        'classification' => 'Pass',
                        'is_passing' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    [
                        'grading_scheme_id' => $schemeId,
                        'min_score' => 0.00,
                        'max_score' => 39.99,
                        'grade' => 'F',
                        'grade_point' => 0.00,
                        'classification' => 'Fail',
                        'is_passing' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('student_unit_results')) {
            try {
                Schema::table('student_unit_results', function (Blueprint $table) {
                    $table->dropIndex('idx_s83_results_sem_unit_status');
                });
            } catch (Throwable) {
                // Ignore if already dropped
            }

            Schema::table('student_unit_results', function (Blueprint $table) {
                foreach (['calculated_by', 'grading_scheme_id'] as $fkCol) {
                    if (Schema::hasColumn('student_unit_results', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                foreach (['calculation_metadata', 'calculated_at', 'remarks', 'exam_percentage'] as $col) {
                    if (Schema::hasColumn('student_unit_results', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('grading_schemes')) {
            Schema::table('grading_schemes', function (Blueprint $table) {
                if (Schema::hasColumn('grading_schemes', 'program_id')) {
                    $table->dropConstrainedForeignId('program_id');
                }
                foreach (['rounding_decimals', 'min_exam_pass_percentage'] as $col) {
                    if (Schema::hasColumn('grading_schemes', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
