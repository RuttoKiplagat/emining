<?php

namespace App\Services;

use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\StudentProfile;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitRegistrationService
{
    public function createRegistration(StudentProfile $student, array $data): UnitRegistration
    {
        return DB::transaction(function () use ($student, $data) {
            if ($student->status->value !== 'active') {
                throw ValidationException::withMessages(['student_profile_id' => 'Student is not active.']);
            }

            $registration = UnitRegistration::firstOrCreate(
                [
                    'student_profile_id' => $student->id,
                    'academic_year_id' => $data['academic_year_id'],
                    'semester_id' => $data['semester_id'],
                ],
                ['status' => 'draft']
            );

            if (in_array($registration->status, ['submitted', 'approved'])) {
                throw ValidationException::withMessages(['status' => 'Cannot modify a submitted or approved registration.']);
            }

            // Sync units
            if (isset($data['unit_ids']) && is_array($data['unit_ids'])) {
                // Delete existing items not in the list
                $registration->items()->whereNotIn('unit_id', $data['unit_ids'])->delete();
                
                foreach ($data['unit_ids'] as $unitId) {
                    // Prerequisite check could go here if unit prerequisites exist
                    $unit = Unit::findOrFail($unitId);
                    
                    // Simple prerequisite check logic
                    if ($unit->prerequisites()->exists()) {
                        $prereqs = $unit->prerequisites->pluck('id')->toArray();
                        // TODO (Phase 7): Replace this with actual academic results lookup
                        // $passedUnits = $student->getPassedUnitIds();
                        $passedUnits = UnitRegistrationItem::whereHas('registration', function($q) use ($student) {
                            $q->where('student_profile_id', $student->id)->whereIn('status', ['submitted', 'approved']);
                        })->where('status', 'enrolled')->pluck('unit_id')->toArray();
                        
                        $missing = array_diff($prereqs, $passedUnits);
                        if (!empty($missing)) {
                            throw ValidationException::withMessages(['unit_ids' => "Prerequisites not met for unit {$unit->code}."]);
                        }
                    }

                    UnitRegistrationItem::firstOrCreate([
                        'unit_registration_id' => $registration->id,
                        'unit_id' => $unitId
                    ], ['status' => 'enrolled']);
                }
            }

            return $registration->fresh('items.unit');
        });
    }

    public function submitRegistration(UnitRegistration $registration): UnitRegistration
    {
        return DB::transaction(function () use ($registration) {
            if ($registration->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only draft registrations can be submitted.']);
            }
            if ($registration->items()->count() === 0) {
                throw ValidationException::withMessages(['unit_ids' => 'Cannot submit an empty registration.']);
            }

            $registration->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            return $registration;
        });
    }

    public function approveRegistration(UnitRegistration $registration, $userId): UnitRegistration
    {
        return DB::transaction(function () use ($registration, $userId) {
            if ($registration->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only submitted registrations can be approved.']);
            }

            $registration->update([
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $userId,
            ]);

            return $registration;
        });
    }

    public function rejectRegistration(UnitRegistration $registration, string $remarks): UnitRegistration
    {
        return DB::transaction(function () use ($registration, $remarks) {
            if ($registration->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only submitted registrations can be rejected.']);
            }

            $registration->update([
                'status' => 'rejected',
                'remarks' => $remarks,
            ]);

            return $registration;
        });
    }
}