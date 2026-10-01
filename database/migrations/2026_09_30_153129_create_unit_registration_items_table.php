<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_registration_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_registration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained()->cascadeOnDelete();
            $table->enum('status', ['enrolled', 'dropped'])->default('enrolled');
            $table->timestamps();
            
            $table->unique(['unit_registration_id', 'unit_id'], 'unit_registration_items_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_registration_items');
    }
};