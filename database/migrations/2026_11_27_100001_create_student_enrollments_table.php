<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_enrollments')) {
            return;
        }

        Schema::create('student_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_profile_id')->constrained('student_profiles')->cascadeOnDelete();
            $table->foreignId('program_id')->constrained('programs')->cascadeOnDelete();
            $table->foreignId('class_group_id')->nullable()->constrained('classes')->nullOnDelete();
            $table->foreignId('academic_year_id')->constrained('academic_years')->cascadeOnDelete();
            $table->foreignId('semester_id')->nullable()->constrained('semesters')->nullOnDelete();
            $table->foreignId('intake_id')->nullable()->constrained('intakes')->nullOnDelete();
            $table->string('status', 30)->default('active');
            $table->date('enrollment_date')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('enrolled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            // Enforces one active/pending enrollment per student + program + academic year across MySQL, MariaDB & SQLite
            $table->string('active_enrollment_key', 120)->nullable()->unique('uq_student_enrollments_active_key');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['student_profile_id', 'status'], 'idx_s5_enrollments_student_status');
            $table->index(['program_id', 'academic_year_id', 'status'], 'idx_s5_enrollments_prog_ay_status');
            $table->index(['class_group_id', 'status'], 'idx_s5_enrollments_class_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_enrollments');
    }
};
