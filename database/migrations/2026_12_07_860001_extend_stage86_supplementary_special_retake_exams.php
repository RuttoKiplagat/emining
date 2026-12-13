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
                if (! Schema::hasColumn('grading_schemes', 'supplementary_max_grade')) {
                    $table->string('supplementary_max_grade', 5)->nullable()->default('C')->after('rounding_decimals');
                }
                if (! Schema::hasColumn('grading_schemes', 'retake_max_grade')) {
                    $table->string('retake_max_grade', 5)->nullable()->default(null)->after('supplementary_max_grade');
                }
            });

            DB::table('grading_schemes')
                ->whereNull('supplementary_max_grade')
                ->update(['supplementary_max_grade' => 'C']);
        }

        if (Schema::hasTable('supplementary_special_exams')) {
            Schema::table('supplementary_special_exams', function (Blueprint $table) {
                $table->unsignedBigInteger('exam_period_id')->nullable()->change();
                $table->string('capped_grade', 5)->nullable()->default(null)->change();
            });

            Schema::table('supplementary_special_exams', function (Blueprint $table) {
                if (! Schema::hasColumn('supplementary_special_exams', 'semester_id')) {
                    $table->foreignId('semester_id')->nullable()->after('unit_id')->constrained('semesters')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'exam_paper_id')) {
                    $table->foreignId('exam_paper_id')->nullable()->after('exam_period_id')->constrained('exam_papers')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'attempt_number')) {
                    $table->unsignedSmallInteger('attempt_number')->default(1)->after('exam_type');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'previous_coursework_score')) {
                    $table->decimal('previous_coursework_score', 5, 2)->nullable()->after('previous_score');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'previous_exam_score')) {
                    $table->decimal('previous_exam_score', 5, 2)->nullable()->after('previous_coursework_score');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'previous_grade')) {
                    $table->string('previous_grade', 5)->nullable()->after('previous_exam_score');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'previous_grade_point')) {
                    $table->decimal('previous_grade_point', 4, 2)->nullable()->after('previous_grade');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'previous_result_status')) {
                    $table->string('previous_result_status', 30)->nullable()->after('previous_grade_point');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'new_exam_score')) {
                    $table->decimal('new_exam_score', 5, 2)->nullable()->after('new_score');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'new_exam_percentage')) {
                    $table->decimal('new_exam_percentage', 5, 2)->nullable()->after('new_exam_score');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'raw_total_score')) {
                    $table->decimal('raw_total_score', 5, 2)->nullable()->after('new_exam_percentage');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'new_grade')) {
                    $table->string('new_grade', 5)->nullable()->after('raw_total_score');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'new_grade_point')) {
                    $table->decimal('new_grade_point', 4, 2)->nullable()->after('new_grade');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'new_result_status')) {
                    $table->string('new_result_status', 30)->nullable()->after('new_grade_point');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'revision_status')) {
                    $table->string('revision_status', 30)->default('pending_sitting')->after('approval_status');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'request_reason')) {
                    $table->string('request_reason', 1000)->nullable()->after('revision_status');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'requested_by')) {
                    $table->foreignId('requested_by')->nullable()->after('request_reason')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'requested_at')) {
                    $table->timestamp('requested_at')->nullable()->after('requested_by');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'reviewed_by')) {
                    $table->foreignId('reviewed_by')->nullable()->after('requested_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'reviewed_at')) {
                    $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'review_notes')) {
                    $table->string('review_notes', 500)->nullable()->after('reviewed_at');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'rejection_reason')) {
                    $table->string('rejection_reason', 500)->nullable()->after('review_notes');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'invoice_id')) {
                    $table->foreignId('invoice_id')->nullable()->after('rejection_reason')->constrained('invoices')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'calculated_by')) {
                    $table->foreignId('calculated_by')->nullable()->after('invoice_id')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'calculated_at')) {
                    $table->timestamp('calculated_at')->nullable()->after('calculated_by');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'revision_approved_by')) {
                    $table->foreignId('revision_approved_by')->nullable()->after('calculated_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'revision_approved_at')) {
                    $table->timestamp('revision_approved_at')->nullable()->after('revision_approved_by');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'revision_approval_notes')) {
                    $table->string('revision_approval_notes', 500)->nullable()->after('revision_approved_at');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'revision_published_by')) {
                    $table->foreignId('revision_published_by')->nullable()->after('revision_approval_notes')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'revision_published_at')) {
                    $table->timestamp('revision_published_at')->nullable()->after('revision_published_by');
                }
                if (! Schema::hasColumn('supplementary_special_exams', 'calculation_metadata')) {
                    $table->json('calculation_metadata')->nullable()->after('revision_published_at');
                }

                $table->index(['student_profile_id', 'unit_id', 'approval_status'], 'idx_s86_supp_student_unit');
                $table->index(['exam_paper_id', 'approval_status'], 'idx_s86_supp_paper_status');
                $table->index(['exam_period_id', 'exam_type', 'approval_status'], 'idx_s86_supp_period_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('supplementary_special_exams')) {
            Schema::table('supplementary_special_exams', function (Blueprint $table) {
                $table->dropIndex('idx_s86_supp_student_unit');
                $table->dropIndex('idx_s86_supp_paper_status');
                $table->dropIndex('idx_s86_supp_period_type');

                $fks = [
                    'semester_id',
                    'exam_paper_id',
                    'requested_by',
                    'reviewed_by',
                    'invoice_id',
                    'calculated_by',
                    'revision_approved_by',
                    'revision_published_by',
                ];
                foreach ($fks as $fkCol) {
                    if (Schema::hasColumn('supplementary_special_exams', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }

                $cols = [
                    'attempt_number',
                    'previous_coursework_score',
                    'previous_exam_score',
                    'previous_grade',
                    'previous_grade_point',
                    'previous_result_status',
                    'new_exam_score',
                    'new_exam_percentage',
                    'raw_total_score',
                    'new_grade',
                    'new_grade_point',
                    'new_result_status',
                    'revision_status',
                    'request_reason',
                    'requested_at',
                    'reviewed_at',
                    'review_notes',
                    'rejection_reason',
                    'calculated_at',
                    'revision_approved_at',
                    'revision_approval_notes',
                    'revision_published_at',
                    'calculation_metadata',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('supplementary_special_exams', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('grading_schemes')) {
            Schema::table('grading_schemes', function (Blueprint $table) {
                foreach (['supplementary_max_grade', 'retake_max_grade'] as $col) {
                    if (Schema::hasColumn('grading_schemes', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
