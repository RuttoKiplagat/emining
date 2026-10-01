<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_unit_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_profile_id')->constrained('student_profiles')->onDelete('restrict');
            $table->foreignId('unit_id')->constrained('units')->onDelete('restrict');
            $table->foreignId('semester_id')->constrained('semesters')->onDelete('restrict');
            
            $table->decimal('coursework_score', 5, 2)->default(0);
            $table->decimal('exam_score', 5, 2)->default(0);
            $table->decimal('total_score', 5, 2)->default(0);
            
            $table->string('grade', 5)->nullable();
            $table->decimal('grade_point', 4, 2)->default(0);
            $table->decimal('credit_hours', 4, 2)->default(0);
            $table->decimal('credit_points', 6, 2)->default(0);
            
            // draft, processed, approved, published, frozen
            $table->string('result_status')->default('draft');
            $table->boolean('is_published')->default(false);
            
            $table->foreignId('approved_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('approved_at')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->unique(['student_profile_id', 'unit_id', 'semester_id'], 'student_unit_sem_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_unit_results');
    }
};