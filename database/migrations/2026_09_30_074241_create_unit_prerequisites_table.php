<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('unit_prerequisites', function (Blueprint $table) {
            $table->foreignId('unit_id')->constrained('units')->cascadeOnDelete();
            $table->foreignId('prerequisite_unit_id')->constrained('units')->cascadeOnDelete();
            $table->primary(['unit_id', 'prerequisite_unit_id']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('unit_prerequisites');
    }
};