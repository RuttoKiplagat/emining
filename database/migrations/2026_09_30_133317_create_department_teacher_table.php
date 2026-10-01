<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('department_teacher', function (Blueprint $table) {

            $table->foreignId("department_id")->constrained("departments")->onDelete("cascade");
            $table->foreignId("teacher_id")->constrained("teacher_profiles")->onDelete("cascade");
            $table->primary(["department_id", "teacher_id"]);
            $table->timestamps();
    
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('department_teacher');
    }
};
