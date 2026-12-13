<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_profiles', function (Blueprint $table) {
            $table->index('status', 'idx_s44_students_status');
        });

        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->index('status', 'idx_s44_teachers_status');
        });

        Schema::table('student_unit_results', function (Blueprint $table) {
            $table->index(['student_profile_id', 'is_published'], 'idx_s44_results_stu_pub');
        });

        Schema::table('assessments', function (Blueprint $table) {
            $table->index(['teacher_assignment_id', 'status'], 'idx_s44_assessments_ta_status');
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->index(['student_profile_id', 'status'], 'idx_s44_att_rec_stu_status');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['student_profile_id', 'status'], 'idx_s44_invoices_stu_status');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->index(['student_profile_id', 'status'], 'idx_s44_payments_stu_status');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'idx_s44_notifs_notifiable_read');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('idx_s44_notifs_notifiable_read');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('idx_s44_payments_stu_status');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex('idx_s44_invoices_stu_status');
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex('idx_s44_att_rec_stu_status');
        });

        Schema::table('assessments', function (Blueprint $table) {
            $table->dropIndex('idx_s44_assessments_ta_status');
        });

        Schema::table('student_unit_results', function (Blueprint $table) {
            $table->dropIndex('idx_s44_results_stu_pub');
        });

        Schema::table('teacher_profiles', function (Blueprint $table) {
            $table->dropIndex('idx_s44_teachers_status');
        });

        Schema::table('student_profiles', function (Blueprint $table) {
            $table->dropIndex('idx_s44_students_status');
        });
    }
};
