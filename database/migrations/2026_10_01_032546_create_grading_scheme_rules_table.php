<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grading_scheme_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grading_scheme_id')->constrained('grading_schemes')->onDelete('cascade');
            $table->decimal('min_score', 5, 2);
            $table->decimal('max_score', 5, 2);
            $table->string('grade', 5);
            $table->decimal('grade_point', 4, 2);
            $table->string('classification')->nullable();
            $table->boolean('is_passing')->default(true);
            $table->timestamps();
            $table->softDeletes();
            
            $table->unique(['grading_scheme_id', 'grade']);
            $table->index(['grading_scheme_id', 'min_score', 'max_score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grading_scheme_rules');
    }
};