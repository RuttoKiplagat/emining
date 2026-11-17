<?php

namespace App\Services;

use App\Models\AdmissionApplication;
use App\Models\User;
use App\Models\Role;
use App\Models\StudentProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Exception;

class AdmissionsService
{
    public function submitApplication(array $data): AdmissionApplication
    {
        return DB::transaction(function () use ($data) {
            // Check if application already exists for this email/national_id for the given intake
            $existing = AdmissionApplication::where('intake_id', $data['intake_id'])
                ->where(function($q) use ($data) {
                    if (!empty($data['email'])) {
                        $q->where('email', $data['email']);
                    }
                    if (!empty($data['national_id'])) {
                        $q->orWhere('national_id', $data['national_id']);
                    }
                })->first();

            if ($existing) {
                throw new Exception("You have already submitted an application for this intake.");
            }

            return AdmissionApplication::create($data);
        });
    }

    public function reviewApplication(int $applicationId, string $status, int $reviewerId, ?string $remarks = null): AdmissionApplication
    {
        return DB::transaction(function () use ($applicationId, $status, $reviewerId, $remarks) {
            $application = AdmissionApplication::findOrFail($applicationId);

            if ($application->status === 'approved') {
                throw new Exception("Application is already approved.");
            }

            $application->status = $status;
            $application->reviewed_by = $reviewerId;
            $application->review_date = now();
            if ($remarks !== null) {
                $application->remarks = $remarks;
            }

            if ($status === 'approved') {
                $this->createStudentFromApplication($application);
            }

            $application->save();
            return $application;
        });
    }

    protected function createStudentFromApplication(AdmissionApplication $application): void
    {
        // 1. Generate unique admission number
        $admissionNo = 'ADM-' . date('Y') . '-' . str_pad($application->id, 4, '0', STR_PAD_LEFT);

        // 2. Create User account
        $user = User::create([
            'username' => $admissionNo,
            'name' => trim($application->first_name . ' ' . $application->last_name),
            'email' => $application->email,
            'password' => Hash::make('password123'), // Default password
            'must_change_password' => true,
        ]);

        $studentRole = Role::where('slug', 'student')->first();
        if ($studentRole) {
            $user->roles()->attach($studentRole);
        }

        // 3. Create Student Profile
        $profile = StudentProfile::create([
            'user_id' => $user->id,
            'admission_number' => $admissionNo,
            'first_name' => $application->first_name,
            'last_name' => $application->last_name,
            'middle_name' => $application->middle_name,
            'email' => $application->email,
            'phone' => $application->phone,
            'dob' => $application->dob,
            'gender' => $application->gender,
            'national_id' => $application->national_id,
            'address' => $application->address,
            'program_id' => $application->program_id,
            'current_semester' => 1,
            'status' => 'active',
            'enrollment_date' => now()->toDateString(),
        ]);

        $application->created_student_id = $profile->id;
    }
}
