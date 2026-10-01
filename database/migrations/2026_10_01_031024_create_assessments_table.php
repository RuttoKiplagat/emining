<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_assignment_id')->constrained('teacher_assignments')->onDelete('restrict');
            $table->foreignId('assessment_type_id')->constrained('assessment_types')->onDelete('restrict');
            $table->string('title');
            $table->decimal('max_score', 8, 2);
            $table->decimal('weight', 5, 2);
            $table->date('due_date')->nullable();
            $table->string('status')->default('draft');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessments');
    }
};