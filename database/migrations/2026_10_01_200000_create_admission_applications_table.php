<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_applications', function (Blueprint $table) {
            $table->id();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('phone', 50);
            $table->date('dob');
            $table->enum('gender', ['Male', 'Female', 'Other']);
            $table->string('national_id', 50)->nullable();
            $table->text('address')->nullable();
            $table->foreignId('program_id')->constrained('programs')->onDelete('cascade');
            $table->foreignId('intake_id')->constrained('intakes')->onDelete('cascade');
            $table->enum('status', ['pending', 'under_review', 'approved', 'rejected'])->default('pending');
            $table->timestamp('application_date')->useCurrent();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('review_date')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('created_student_id')->nullable()->constrained('student_profiles')->onDelete('set null');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_applications');
    }
};
