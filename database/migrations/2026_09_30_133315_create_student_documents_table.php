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
        Schema::create('student_documents', function (Blueprint $table) {

            $table->id();
            $table->foreignId("student_profile_id")->constrained("student_profiles")->onDelete("cascade");
            $table->string("document_type", 100);
            $table->string("file_path", 500);
            $table->string("original_name", 255);
            $table->foreignId("uploaded_by")->nullable()->constrained("users")->onDelete("set null");
            $table->timestamps();
    
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_documents');
    }
};
