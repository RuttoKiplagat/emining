<?php

namespace App\Services;

use App\Models\ClassGroup;
use App\Models\StudentProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClassService
{
    public function createClass(array $data): ClassGroup
    {
        return DB::transaction(function () use ($data) {
            $program = \App\Models\Program::findOrFail($data['program_id']);
            if (!$program->is_active) {
                throw ValidationException::withMessages(['program_id' => 'Cannot create a class for an inactive program.']);
            }
            return ClassGroup::create($data);
        });
    }

    public function updateClass(ClassGroup $class, array $data): ClassGroup
    {
        return DB::transaction(function () use ($class, $data) {
            if (isset($data['program_id'])) {
                $program = \App\Models\Program::findOrFail($data['program_id']);
                if (!$program->is_active) {
                    throw ValidationException::withMessages(['program_id' => 'Cannot change class to an inactive program.']);
                }
            }
            $class->update($data);
            return $class;
        });
    }

    public function addStudentToClass(ClassGroup $class, StudentProfile $student)
    {
        return DB::transaction(function () use ($class, $student) {
            // Lock class for update to prevent concurrent capacity breaches
            $lockedClass = ClassGroup::where('id', $class->id)->lockForUpdate()->first();
            
            // Check capacity
            $currentMembers = $lockedClass->students()->wherePivot('status', 'active')->count();
            if ($lockedClass->capacity > 0 && $currentMembers >= $lockedClass->capacity) {
                throw ValidationException::withMessages(['student_id' => 'Class capacity exceeded.']);
            }

            // Check if student program is compatible with class program
            if ($student->program_id !== $class->program_id) {
                throw ValidationException::withMessages(['student_id' => 'Student program does not match the class program.']);
            }

            // Check if already in class
            $existing = $class->students()->where('student_profile_id', $student->id)->first();
            if ($existing) {
                if ($existing->pivot->status === 'active') {
                    throw ValidationException::withMessages(['student_id' => 'Student is already active in this class.']);
                }
                // Update status to active
                $class->students()->updateExistingPivot($student->id, ['status' => 'active']);
            } else {
                $class->students()->attach($student->id, ['status' => 'active']);
            }

            return $class->fresh('students');
        });
    }

    public function removeStudentFromClass(ClassGroup $class, StudentProfile $student, string $status = 'dropped')
    {
        return DB::transaction(function () use ($class, $student, $status) {
            $existing = $class->students()->where('student_profile_id', $student->id)->first();
            if (!$existing) {
                throw ValidationException::withMessages(['student_id' => 'Student is not in this class.']);
            }

            $class->students()->updateExistingPivot($student->id, ['status' => $status]);
            return $class->fresh('students');
        });
    }
}