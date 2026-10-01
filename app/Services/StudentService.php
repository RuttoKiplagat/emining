<?php
namespace App\Services;

use App\Models\User;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\StudentGuardian;
use App\Models\StudentStatusHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Enums\StudentStatus;
use Carbon\Carbon;

class StudentService
{
    /**
     * Generate the next Admission Number (EMI/{Year}/{Sequence})
     */
    public function generateAdmissionNumber(string $year = null): string
    {
        $year = $year ?? Carbon::now()->format('Y');

        return DB::transaction(function () use ($year) {
            // Lock the latest student profile for the given year to safely increment
            $latestStudent = StudentProfile::where('admission_number', 'like', "EMI/{$year}/%")
                ->lockForUpdate()
                ->orderBy('id', 'desc')
                ->first();

            $sequence = 1;

            if ($latestStudent) {
                // Extract sequence from EMI/2026/001
                $parts = explode('/', $latestStudent->admission_number);
                if (count($parts) === 3) {
                    $sequence = (int) $parts[2] + 1;
                }
            }

            return sprintf("EMI/%s/%03d", $year, $sequence);
        });
    }

    /**
     * Create a new student (transactional)
     */
    public function createStudent(array $data, User $createdBy = null): StudentProfile
    {
        return DB::transaction(function () use ($data, $createdBy) {
            // 1. Generate Admission Number
            $admissionYear = isset($data['intake_id']) ? Carbon::now()->format('Y') : Carbon::now()->format('Y'); // Extend logic based on Intake if needed
            $admissionNumber = $this->generateAdmissionNumber($admissionYear);

            // 2. Create User Account
            $user = User::create([
                'name' => $data['first_name'] . ' ' . $data['last_name'],
                'email' => $data['email'] ?? null,
                'username' => $admissionNumber,
                // Generate a temporary secure password
                'password' => Hash::make(Str::random(12)),
                'must_change_password' => true,
                'is_active' => true,
            ]);

            // Assign Student Role
            $role = Role::where('slug', 'student')->first();
            if ($role) {
                $user->roles()->attach($role->id);
            }

            // 3. Create Student Profile
            $profile = StudentProfile::create([
                'user_id' => $user->id,
                'admission_number' => $admissionNumber,
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'other_names' => $data['other_names'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'national_id' => $data['national_id'] ?? null,
                'phone' => $data['phone'] ?? null,
                'alternative_phone' => $data['alternative_phone'] ?? null,
                'address' => $data['address'] ?? null,
                'program_id' => $data['program_id'],
                'intake_id' => $data['intake_id'],
                'status' => StudentStatus::ACTIVE,
            ]);

            // 4. Create Guardians if provided
            if (!empty($data['guardians']) && is_array($data['guardians'])) {
                foreach ($data['guardians'] as $guardian) {
                    $profile->guardians()->create($guardian);
                }
            }

            // 5. Initial Status History
            $profile->statusHistories()->create([
                'new_status' => StudentStatus::ACTIVE->value,
                'reason' => 'Initial admission',
                'changed_by' => $createdBy?->id,
            ]);

            return $profile->load('user', 'guardians', 'program', 'intake');
        });
    }

    /**
     * Update existing student
     */
    public function updateStudent(StudentProfile $student, array $data, User $updatedBy = null): StudentProfile
    {
        return DB::transaction(function () use ($student, $data, $updatedBy) {
            // Defense in Depth: Restrict administrative fields for non-admins
            if ($updatedBy && !$updatedBy->hasPermission('students.update')) {
                unset($data['program_id'], $data['intake_id'], $data['status'], $data['status_reason'], $data['admission_number'], $data['user_id']);
            }

            // Check status change
            if (isset($data['status']) && $data['status'] !== $student->status->value) {
                $student->statusHistories()->create([
                    'old_status' => $student->status->value,
                    'new_status' => $data['status'],
                    'reason' => $data['status_reason'] ?? 'Status updated',
                    'changed_by' => $updatedBy?->id,
                ]);
            }

            $student->update($data);
            
            // Sync guardians if provided
            if (isset($data['guardians']) && is_array($data['guardians'])) {
                $student->guardians()->delete(); // Wipe old and recreate for simplicity, or sync carefully
                foreach ($data['guardians'] as $guardian) {
                    $student->guardians()->create($guardian);
                }
            }

            return $student->fresh(['guardians', 'program', 'intake']);
        });
    }
}
