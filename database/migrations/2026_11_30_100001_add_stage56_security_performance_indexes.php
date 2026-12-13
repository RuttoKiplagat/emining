<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('student_enrollments', 'idx_s56_enrollments_status')) {
            Schema::table('student_enrollments', function (Blueprint $table) {
                $table->index('status', 'idx_s56_enrollments_status');
            });
        }

        if (! Schema::hasIndex('class_student', 'idx_s56_class_student_stu_status')) {
            Schema::table('class_student', function (Blueprint $table) {
                $table->index(['student_profile_id', 'status'], 'idx_s56_class_student_stu_status');
            });
        }

        if (! Schema::hasIndex('unit_registrations', 'idx_s56_unit_regs_period_status')) {
            Schema::table('unit_registrations', function (Blueprint $table) {
                $table->index(['academic_year_id', 'semester_id', 'status'], 'idx_s56_unit_regs_period_status');
            });
        }

        if (! Schema::hasIndex('unit_registration_items', 'idx_s56_unit_reg_items_unit_status')) {
            Schema::table('unit_registration_items', function (Blueprint $table) {
                $table->index(['unit_id', 'status'], 'idx_s56_unit_reg_items_unit_status');
            });
        }

        if (! Schema::hasIndex('teacher_assignments', 'idx_s56_ta_class_status')) {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->index(['class_group_id', 'status'], 'idx_s56_ta_class_status');
            });
        }

        if (! Schema::hasIndex('assessment_scores', 'idx_s56_assess_scores_student')) {
            Schema::table('assessment_scores', function (Blueprint $table) {
                $table->index('student_profile_id', 'idx_s56_assess_scores_student');
            });
        }

        if (! Schema::hasIndex('exam_marks', 'idx_s56_exam_marks_student')) {
            Schema::table('exam_marks', function (Blueprint $table) {
                $table->index('student_profile_id', 'idx_s56_exam_marks_student');
            });
        }

        if (! Schema::hasIndex('student_unit_results', 'idx_s56_results_unit_pub')) {
            Schema::table('student_unit_results', function (Blueprint $table) {
                $table->index(['unit_id', 'is_published'], 'idx_s56_results_unit_pub');
            });
        }

        if (! Schema::hasIndex('notifications', 'idx_s56_notifs_notifiable_read_created')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->index(['notifiable_type', 'notifiable_id', 'read_at', 'created_at'], 'idx_s56_notifs_notifiable_read_created');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('notifications', 'idx_s56_notifs_notifiable_read_created')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex('idx_s56_notifs_notifiable_read_created');
            });
        }

        if (Schema::hasIndex('student_unit_results', 'idx_s56_results_unit_pub')) {
            Schema::table('student_unit_results', function (Blueprint $table) {
                $table->dropIndex('idx_s56_results_unit_pub');
            });
        }

        if (Schema::hasIndex('exam_marks', 'idx_s56_exam_marks_student')) {
            Schema::table('exam_marks', function (Blueprint $table) {
                $table->dropIndex('idx_s56_exam_marks_student');
            });
        }

        if (Schema::hasIndex('assessment_scores', 'idx_s56_assess_scores_student')) {
            Schema::table('assessment_scores', function (Blueprint $table) {
                $table->dropIndex('idx_s56_assess_scores_student');
            });
        }

        if (Schema::hasIndex('teacher_assignments', 'idx_s56_ta_class_status')) {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->dropIndex('idx_s56_ta_class_status');
            });
        }

        if (Schema::hasIndex('unit_registration_items', 'idx_s56_unit_reg_items_unit_status')) {
            Schema::table('unit_registration_items', function (Blueprint $table) {
                $table->dropIndex('idx_s56_unit_reg_items_unit_status');
            });
        }

        if (Schema::hasIndex('unit_registrations', 'idx_s56_unit_regs_period_status')) {
            Schema::table('unit_registrations', function (Blueprint $table) {
                $table->dropIndex('idx_s56_unit_regs_period_status');
            });
        }

        if (Schema::hasIndex('class_student', 'idx_s56_class_student_stu_status')) {
            Schema::table('class_student', function (Blueprint $table) {
                $table->dropIndex('idx_s56_class_student_stu_status');
            });
        }

        if (Schema::hasIndex('student_enrollments', 'idx_s56_enrollments_status')) {
            Schema::table('student_enrollments', function (Blueprint $table) {
                $table->dropIndex('idx_s56_enrollments_status');
            });
        }
    }
};
