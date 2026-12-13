<?php
namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Models\AssessmentScore;
use App\Models\AttendanceRecord;
use App\Models\ExamMark;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Role;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\StudentStatusHistory;
use App\Models\StudentUnitResult;
use App\Models\UnitRegistration;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudentService
{
    /**
     * Generate the next Admission Number (EMI/{Year}/{Sequence})
     */
    public function generateAdmissionNumber(string $year = null): string
    {
        $year = $year ?? Carbon::now()->format('Y');

        return DB::transaction(function () use ($year) {
            $prefix = "EMI/{$year}/";
            $existingAdmissions = StudentProfile::withTrashed()
                ->where('admission_number', 'like', "{$prefix}%")
                ->lockForUpdate()
                ->pluck('admission_number');

            $sequence = 0;
            foreach ($existingAdmissions as $adm) {
                $parts = explode('/', (string) $adm);
                if (count($parts) === 3 && ctype_digit($parts[2])) {
                    $sequence = max($sequence, (int) $parts[2]);
                }
            }

            do {
                $sequence++;
                $candidate = sprintf('EMI/%s/%03d', $year, $sequence);
            } while (
                StudentProfile::withTrashed()->where('admission_number', $candidate)->exists()
                || User::withTrashed()->where('username', $candidate)->exists()
            );

            return $candidate;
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

            // 6. Auto-provision authoritative financial account
            app(StudentAccountService::class)->ensureAccountForStudent($profile->id, $createdBy);

            return $profile->load('user', 'guardians', 'program', 'intake');
        });
    }

    /**
     * Update existing student
     */
    public function updateStudent(StudentProfile $student, array $data, User $updatedBy = null): StudentProfile
    {
        return DB::transaction(function () use ($student, $data, $updatedBy) {
            $locked = StudentProfile::where('id', $student->id)->lockForUpdate()->firstOrFail();

            // Defense in Depth: Positive allowlist for self-service student updates
            if ($updatedBy && ! $updatedBy->hasPermission('students.update')) {
                $data = \Illuminate\Support\Arr::only($data, [
                    'first_name',
                    'last_name',
                    'other_names',
                    'phone',
                    'alternative_phone',
                    'address',
                ]);
            }

            // Prevent silently diverging StudentProfile.program_id from active StudentEnrollment
            if (isset($data['program_id']) && (int) $data['program_id'] !== (int) $locked->program_id) {
                $conflictingEnrollment = StudentEnrollment::where('student_profile_id', $locked->id)
                    ->whereIn('status', [EnrollmentStatus::ACTIVE->value, EnrollmentStatus::PENDING->value])
                    ->where('program_id', '!=', (int) $data['program_id'])
                    ->exists();

                if ($conflictingEnrollment) {
                    throw ValidationException::withMessages([
                        'program_id' => 'Cannot change student program while an active or pending enrollment exists for another program. Update the enrollment record instead.',
                    ]);
                }

                // Clear active class pivots that belong to a different program
                $mismatchedClassIds = $locked->classes()
                    ->where('classes.program_id', '!=', (int) $data['program_id'])
                    ->wherePivot('status', 'active')
                    ->pluck('classes.id')
                    ->all();
                foreach ($mismatchedClassIds as $oldClassId) {
                    $locked->classes()->updateExistingPivot($oldClassId, ['status' => 'dropped']);
                }
            }

            $oldStatusValue = $locked->status instanceof StudentStatus
                ? $locked->status->value
                : (string) $locked->status;

            // Check status change & synchronize active cohorts/enrollments cleanly
            if (isset($data['status']) && $data['status'] !== $oldStatusValue) {
                $locked->statusHistories()->create([
                    'old_status' => $oldStatusValue,
                    'new_status' => $data['status'],
                    'reason' => $data['status_reason'] ?? 'Status updated',
                    'changed_by' => $updatedBy?->id,
                ]);

                if (in_array($data['status'], [
                    StudentStatus::DEFERRED->value,
                    StudentStatus::SUSPENDED->value,
                    StudentStatus::WITHDRAWN->value,
                    StudentStatus::GRADUATED->value,
                ], true)) {
                    $activePivotClassIds = $locked->classes()
                        ->wherePivot('status', 'active')
                        ->pluck('classes.id')
                        ->all();
                    foreach ($activePivotClassIds as $cid) {
                        $locked->classes()->updateExistingPivot($cid, ['status' => 'dropped']);
                    }

                    $targetEnrollmentStatus = match ($data['status']) {
                        StudentStatus::DEFERRED->value => EnrollmentStatus::DEFERRED->value,
                        StudentStatus::SUSPENDED->value => EnrollmentStatus::SUSPENDED->value,
                        StudentStatus::WITHDRAWN->value => EnrollmentStatus::WITHDRAWN->value,
                        StudentStatus::GRADUATED->value => EnrollmentStatus::COMPLETED->value,
                        default => null,
                    };

                    if ($targetEnrollmentStatus) {
                        $activeEnrollments = StudentEnrollment::where('student_profile_id', $locked->id)
                            ->whereIn('status', [EnrollmentStatus::ACTIVE->value, EnrollmentStatus::PENDING->value])
                            ->lockForUpdate()
                            ->get();

                        foreach ($activeEnrollments as $enr) {
                            $enrStatus = $enr->status instanceof EnrollmentStatus ? $enr->status : EnrollmentStatus::tryFrom((string) $enr->status);
                            // Pending enrollments cannot jump directly to completed -> withdraw instead
                            $resolvedTarget = ($enrStatus === EnrollmentStatus::PENDING && $targetEnrollmentStatus === EnrollmentStatus::COMPLETED->value)
                                ? EnrollmentStatus::WITHDRAWN->value
                                : $targetEnrollmentStatus;

                            $enr->update([
                                'status' => $resolvedTarget,
                                'remarks' => $data['status_reason'] ?? "Synced from student status ({$data['status']})",
                                'updated_by' => $updatedBy?->id,
                            ]);
                        }
                    }
                }
            }

            $locked->update($data);

            // Sync guardians if provided
            if (isset($data['guardians']) && is_array($data['guardians'])) {
                $locked->guardians()->delete();
                foreach ($data['guardians'] as $guardian) {
                    $locked->guardians()->create($guardian);
                }
            }

            return $locked->fresh(['guardians', 'program', 'intake']);
        });
    }

    /**
     * Safely soft-delete an isolated student profile while protecting enrollment and academic history.
     */
    public function deleteStudent(StudentProfile $student): void
    {
        DB::transaction(function () use ($student) {
            $locked = StudentProfile::where('id', $student->id)->lockForUpdate()->firstOrFail();

            $hasNonZeroFinancialAccount = StudentAccount::withTrashed()
                ->where('student_profile_id', $locked->id)
                ->where(function ($q) {
                    $q->where('total_billed', '>', 0)
                        ->orWhere('total_paid', '>', 0)
                        ->orWhere('balance', '!=', 0)
                        ->orWhere('credit_balance', '>', 0);
                })
                ->exists();

            $hasAcademicOrFinancialLinks = StudentEnrollment::where('student_profile_id', $locked->id)->exists()
                || UnitRegistration::where('student_profile_id', $locked->id)->exists()
                || AttendanceRecord::where('student_profile_id', $locked->id)->exists()
                || AssessmentScore::where('student_profile_id', $locked->id)->exists()
                || StudentUnitResult::where('student_profile_id', $locked->id)->exists()
                || ExamMark::where('student_profile_id', $locked->id)->exists()
                || Invoice::where('student_profile_id', $locked->id)->exists()
                || Payment::where('student_profile_id', $locked->id)->exists()
                || $hasNonZeroFinancialAccount;

            if ($hasAcademicOrFinancialLinks) {
                throw ValidationException::withMessages([
                    'student' => 'Cannot delete student with enrollment, registration, academic, or financial records. Update student status to withdrawn instead.',
                ]);
            }

            // Close any isolated class cohort memberships cleanly before soft-deleting
            DB::table('class_student')
                ->where('student_profile_id', $locked->id)
                ->where('status', 'active')
                ->update(['status' => 'dropped', 'updated_at' => now()]);

            StudentAccount::where('student_profile_id', $locked->id)->delete();

            if ($locked->user_id) {
                $linkedUser = User::whereKey($locked->user_id)->lockForUpdate()->first();
                if ($linkedUser) {
                    $linkedUser->update(['is_active' => false]);
                    $linkedUser->tokens()->delete();
                }
            }

            $locked->delete();
        });
    }
}
