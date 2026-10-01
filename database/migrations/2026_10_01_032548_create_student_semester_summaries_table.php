<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_semester_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_profile_id')->constrained('student_profiles')->onDelete('restrict');
            $table->foreignId('semester_id')->constrained('semesters')->onDelete('restrict');
            
            $table->decimal('credits_attempted', 5, 2)->default(0);
            $table->decimal('credits_earned', 5, 2)->default(0);
            $table->decimal('quality_points', 8, 2)->default(0);
            $table->decimal('semester_gpa', 4, 2)->default(0);
            
            $table->decimal('cumulative_credits_attempted', 6, 2)->default(0);
            $table->decimal('cumulative_credits_earned', 6, 2)->default(0);
            $table->decimal('cumulative_quality_points', 9, 2)->default(0);
            $table->decimal('cumulative_gpa', 4, 2)->default(0);
            
            $table->string('academic_standing')->default('good_standing');
            $table->boolean('is_frozen_transcript')->default(false);
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->unique(['student_profile_id', 'semester_id'], 'student_sem_summary_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_semester_summaries');
    }
};