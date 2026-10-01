<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_student', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_group_id')->constrained('classes')->cascadeOnDelete();
            $table->foreignId('student_profile_id')->constrained('student_profiles')->cascadeOnDelete();
            $table->enum('status', ['active', 'transferred', 'dropped'])->default('active');
            $table->timestamps();
            
            $table->unique(['class_group_id', 'student_profile_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_student');
    }
};