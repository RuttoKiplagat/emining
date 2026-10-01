<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_papers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_period_id')->constrained('exam_periods')->onDelete('restrict');
            $table->foreignId('unit_id')->constrained('units')->onDelete('restrict');
            $table->date('exam_date')->nullable();
            $table->integer('duration_minutes')->nullable();
            $table->decimal('max_score', 8, 2);
            $table->decimal('weight', 5, 2);
            $table->string('status')->default('draft');
            $table->timestamps();
            $table->softDeletes();
            
            $table->unique(['exam_period_id', 'unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_papers');
    }
};