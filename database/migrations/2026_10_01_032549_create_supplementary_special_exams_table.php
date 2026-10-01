<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplementary_special_exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_unit_result_id')->constrained('student_unit_results')->onDelete('restrict');
            $table->foreignId('student_profile_id')->constrained('student_profiles')->onDelete('restrict');
            $table->foreignId('unit_id')->constrained('units')->onDelete('restrict');
            $table->foreignId('exam_period_id')->constrained('exam_periods')->onDelete('restrict');
            
            $table->string('exam_type'); // supplementary, special, retake
            $table->decimal('previous_score', 5, 2);
            $table->decimal('new_score', 5, 2)->nullable();
            $table->string('capped_grade', 5)->default('C');
            $table->string('approval_status')->default('pending'); // pending, approved, rejected
            
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplementary_special_exams');
    }
};