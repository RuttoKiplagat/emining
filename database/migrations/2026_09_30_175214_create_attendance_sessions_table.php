<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_assignment_id')->constrained('teacher_assignments')->cascadeOnDelete();
            $table->date('session_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('topic')->nullable();
            $table->timestamps();
            
            // Optionally prevent exact duplicate sessions for the same assignment and time
            $table->unique(['teacher_assignment_id', 'session_date', 'start_time'], 'unique_session_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_sessions');
    }
};