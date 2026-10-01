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
        Schema::create('teacher_profiles', function (Blueprint $table) {

            $table->id();
            $table->foreignId("user_id")->constrained()->onDelete("cascade");
            $table->string("employee_number", 50)->unique();
            $table->string("first_name", 100);
            $table->string("last_name", 100);
            $table->string("other_names", 100)->nullable();
            $table->date("date_of_birth")->nullable();
            $table->string("gender", 20)->nullable();
            $table->string("national_id", 50)->nullable();
            $table->string("phone", 50)->nullable();
            $table->text("address")->nullable();
            $table->json("qualifications")->nullable();
            $table->date("hire_date")->nullable();
            $table->string("status", 30)->default("active");
            $table->timestamps();
            $table->softDeletes();
    
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teacher_profiles');
    }
};
