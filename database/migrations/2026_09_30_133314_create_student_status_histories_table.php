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
        Schema::create('student_status_histories', function (Blueprint $table) {

            $table->id();
            $table->foreignId("student_profile_id")->constrained("student_profiles")->onDelete("cascade");
            $table->string("old_status", 30)->nullable();
            $table->string("new_status", 30);
            $table->text("reason")->nullable();
            $table->foreignId("changed_by")->nullable()->constrained("users")->onDelete("set null");
            $table->timestamps();
    
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_status_histories');
    }
};
