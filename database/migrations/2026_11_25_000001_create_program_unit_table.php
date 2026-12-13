<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('program_unit')) {
            return;
        }

        Schema::create('program_unit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_id')->constrained('programs')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->unsignedTinyInteger('academic_year_level')->nullable();
            $table->unsignedTinyInteger('semester_number')->nullable();
            $table->boolean('is_core')->default(true);
            $table->timestamps();

            $table->unique(['program_id', 'unit_id'], 'program_unit_unique');
            $table->index('unit_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('program_unit');
    }
};
