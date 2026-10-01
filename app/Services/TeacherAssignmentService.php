<?php

namespace App\Services;

use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\ClassGroup;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeacherAssignmentService
{
    public function assignTeacher(array $data): TeacherAssignment
    {
        return DB::transaction(function () use ($data) {
            $teacher = TeacherProfile::findOrFail($data['teacher_profile_id']);
            $class = ClassGroup::findOrFail($data['class_group_id']);
            $unit = Unit::findOrFail($data['unit_id']);

            if (!$teacher->user->is_active) {
                throw ValidationException::withMessages(['teacher_profile_id' => 'Teacher is not active.']);
            }

            if (!$unit->is_active) {
                throw ValidationException::withMessages(['unit_id' => 'Unit is not active.']);
            }

            // Check if assignment already exists
            $exists = TeacherAssignment::where('unit_id', $unit->id)
                ->where('class_group_id', $class->id)
                ->where('academic_year_id', $data['academic_year_id'])
                ->where('semester_id', $data['semester_id'])
                ->first();

            if ($exists) {
                throw ValidationException::withMessages(['unit_id' => 'A teacher is already assigned to this unit for this class and period.']);
            }

            return TeacherAssignment::create($data);
        });
    }

    public function removeAssignment(TeacherAssignment $assignment)
    {
        return DB::transaction(function () use ($assignment) {
            $assignment->delete();
        });
    }
}