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
        Schema::create('student_guardians', function (Blueprint $table) {

            $table->id();
            $table->foreignId("student_profile_id")->constrained("student_profiles")->onDelete("cascade");
            $table->string("full_name", 150);
            $table->string("relationship", 50);
            $table->string("phone", 50);
            $table->string("alternative_phone", 50)->nullable();
            $table->string("email", 150)->nullable();
            $table->text("address")->nullable();
            $table->boolean("is_primary")->default(false);
            $table->boolean("is_emergency_contact")->default(false);
            $table->timestamps();
    
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_guardians');
    }
};
