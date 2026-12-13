<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EnrollmentStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Document;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\GradingScheme;
use App\Models\Intake;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Semester;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentGuardian;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use App\Services\AssessmentService;
use App\Services\ExaminationService;
use App\Services\ResultConsolidationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase10TimetableSeeder;
use Database\Seeders\Phase11DocumentsSeeder;
use Database\Seeders\Phase12ReportsSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\Phase8FinanceSeeder;
use Database\Seeders\Phase9AdmissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Stage56SecurityAndStabilizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(Phase6PermissionsSeeder::class);
        $this->seed(Phase7PermissionsSeeder::class);
        $this->seed(Phase8FinanceSeeder::class);
        $this->seed(Phase9AdmissionsSeeder::class);
        $this->seed(Phase10TimetableSeeder::class);
        $this->seed(Phase11DocumentsSeeder::class);
        $this->seed(Phase12ReportsSeeder::class);
    }

    private function createUserWithRole(string $roleSlug, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'is_active' => true,
            'password' => Hash::make('Password@123'),
        ], $attributes));

        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function createCoreFixture(): array
    {
        $dept = Department::factory()->create(['code' => 'S56-ICT', 'name' => 'Computing & Informatics', 'is_active' => true]);
        $programA = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S56-PA', 'name' => 'Diploma in IT', 'is_active' => true]);
        $programB = Program::factory()->create(['department_id' => $dept->id, 'code' => 'S56-PB', 'name' => 'Certificate in IT', 'is_active' => true]);

        $ay1 = AcademicYear::factory()->create([
            'code' => 'S56-AY26',
            'name' => 'Academic Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem1 = Semester::factory()->create([
            'academic_year_id' => $ay1->id,
            'code' => 'SEM1',
            'name' => 'Semester 1',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-05',
            'is_active' => true,
            'is_current' => true,
        ]);
        $intake = Intake::factory()->create([
            'academic_year_id' => $ay1->id,
            'name' => 'Jan 2026 S56',
            'start_date' => '2026-01-05',
            'end_date' => '2026-05-05',
            'is_active' => true,
        ]);

        $unit1 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S56-U1', 'name' => 'Systems Security', 'credit_hours' => 3, 'is_active' => true]);
        $unit2 = Unit::factory()->create(['department_id' => $dept->id, 'code' => 'S56-U2', 'name' => 'Database Systems', 'credit_hours' => 3, 'is_active' => true]);
        $programA->units()->attach([$unit1->id => ['is_core' => true, 'academic_year_level' => 1, 'semester_number' => 1], $unit2->id => ['is_core' => true, 'academic_year_level' => 1, 'semester_number' => 1]]);

        $classA = ClassGroup::create([
            'code' => 'S56-CA',
            'name' => 'IT 2026 Cohort A',
            'program_id' => $programA->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);
        $classB = ClassGroup::create([
            'code' => 'S56-CB',
            'name' => 'IT 2026 Cohort B',
            'program_id' => $programB->id,
            'academic_year_id' => $ay1->id,
            'semester_id' => $sem1->id,
            'intake_id' => $intake->id,
            'capacity' => 30,
            'is_active' => true,
        ]);

        $superAdmin = $this->createUserWithRole('super_admin');
        $admin = $this->createUserWithRole('admin');
        $registrar = $this->createUserWithRole('registrar');
        $admissions = $this->createUserWithRole('admissions_officer');
        $finance = $this->createUserWithRole('finance_officer');

        $teacherUserA = $this->createUserWithRole('teacher');
        $teacherA = TeacherProfile::factory()->create(['user_id' => $teacherUserA->id, 'employee_number' => 'STF/S56/01', 'status' => TeacherStatus::ACTIVE->value]);
        $teacherA->departments()->attach([$dept->id]);

        $teacherUserB = $this->createUserWithRole('teacher');
        $teacherB = TeacherProfile::factory()->create(['user_id' => $teacherUserB->id, 'employee_number' => 'STF/S56/02', 'status' => TeacherStatus::ACTIVE->value]);
        $teacherB->departments()->attach([$dept->id]);

        $studentUserA = $this->createUserWithRole('student');
        $studentA = StudentProfile::factory()->create([
            'user_id' => $studentUserA->id,
            'program_id' => $programA->id,
            'intake_id' => $intake->id,
            'national_id' => 'NAT-SECRET-A',
            'date_of_birth' => '2002-05-14',
            'phone' => '0711000111',
            'alternative_phone' => '0711000112',
            'address' => '14 Private Road A',
            'status' => StudentStatus::ACTIVE->value,
        ]);
        StudentGuardian::create([
            'student_profile_id' => $studentA->id,
            'full_name' => 'Guardian Secret A',
            'relationship' => 'Mother',
            'phone' => '0700999888',
            'is_primary' => true,
        ]);

        $studentUserB = $this->createUserWithRole('student');
        $studentB = StudentProfile::factory()->create([
            'user_id' => $studentUserB->id,
            'program_id' => $programB->id,
            'intake_id' => $intake->id,
            'national_id' => 'NAT-SECRET-B',
            'date_of_birth' => '2003-08-20',
            'phone' => '0722000111',
            'address' => '22 Private Road B',
            'status' => StudentStatus::ACTIVE->value,
        ]);

        return compact(
            'dept', 'programA', 'programB', 'ay1', 'sem1', 'intake',
            'unit1', 'unit2', 'classA', 'classB',
            'superAdmin', 'admin', 'registrar', 'admissions', 'finance',
            'teacherUserA', 'teacherA', 'teacherUserB', 'teacherB',
            'studentUserA', 'studentA', 'studentUserB', 'studentB'
        );
    }

    /**
     * Part 8 (#1, #16, #17, #18): Authentication, token expiry, password change/reset revocation, logout, inactive block, and 7-role RBAC checks.
     */
    public function test_authentication_token_lifecycle_brute_force_and_seven_role_rbac(): void
    {
        $fx = $this->createCoreFixture();

        // 1. Unauthenticated requests return 401 across Stage 5 and core endpoints
        foreach ([
            '/api/auth/me',
            '/api/dashboard',
            '/api/enrollments',
            '/api/unit-registrations',
            '/api/teacher-assignments',
            '/api/classes',
            '/api/students',
            '/api/teachers',
            '/api/exam-papers',
            '/api/reports/finance/defaulters',
            '/api/student/program',
            '/api/teacher/classes',
        ] as $protectedUrl) {
            $this->getJson($protectedUrl)->assertStatus(401);
        }

        // 2. Sanctum default expiration configured (non-null) and login sets expires_at + logs out cleanly
        $this->assertNotNull(config('sanctum.expiration'));
        $loginRes = $this->postJson('/api/auth/login', [
            'username' => $fx['registrar']->username,
            'password' => 'Password@123',
        ])->assertOk();
        $token = $loginRes->json('data.token');
        $this->assertNotEmpty($token);
        $this->assertNotEmpty($loginRes->json('data.expires_at'));

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.username', $fx['registrar']->username);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertOk();
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/dashboard')
            ->assertStatus(401);

        // 3. Password change revokes other tokens while preserving active session; password reset revokes all tokens
        $tokenKeep = $fx['teacherUserA']->createToken('active-tab')->plainTextToken;
        $tokenOther = $fx['teacherUserA']->createToken('other-device')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$tokenKeep}")
            ->putJson('/api/auth/change-password', [
                'current_password' => 'Password@123',
                'password' => 'NewPass@2026!',
                'password_confirmation' => 'NewPass@2026!',
            ])->assertOk();
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$tokenKeep}")->getJson('/api/auth/me')->assertOk();
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$tokenOther}")->getJson('/api/auth/me')->assertStatus(401);

        $resetToken = Password::broker()->createToken($fx['teacherUserA']);
        $this->postJson('/api/auth/reset-password', [
            'email' => $fx['teacherUserA']->email,
            'token' => $resetToken,
            'password' => 'ResetPass@2026!',
            'password_confirmation' => 'ResetPass@2026!',
        ])->assertOk();
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$tokenKeep}")->getJson('/api/auth/me')->assertStatus(401);

        // 4. Brute force lockout triggers HTTP 423 after 5 failed attempts & disabled account returns 403
        $target = $this->createUserWithRole('student');
        for ($i = 0; $i < 5; $i++) {
            $this->withoutMiddleware(ThrottleRequests::class)->postJson('/api/auth/login', [
                'username' => $target->username,
                'password' => 'WrongPassword1',
            ])->assertStatus(401);
        }
        $this->withoutMiddleware(ThrottleRequests::class)->postJson('/api/auth/login', [
            'username' => $target->username,
            'password' => 'Password@123',
        ])->assertStatus(423);

        $disabled = $this->createUserWithRole('student', ['is_active' => false]);
        $disabledToken = $disabled->createToken('stale')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$disabledToken}")
            ->getJson('/api/dashboard')
            ->assertStatus(403);

        // 5. All 7 roles authenticate with expected dashboard type & RBAC boundaries
        $roleExpectations = [
            ['user' => $fx['superAdmin'], 'dash' => 'super_admin'],
            ['user' => $fx['admin'], 'dash' => 'admin'],
            ['user' => $fx['registrar'], 'dash' => 'registrar'],
            ['user' => $fx['admissions'], 'dash' => 'admissions_officer'],
            ['user' => $fx['finance'], 'dash' => 'finance_officer'],
            ['user' => $fx['teacherUserB'], 'dash' => 'teacher'],
            ['user' => $fx['studentUserA'], 'dash' => 'student'],
        ];
        foreach ($roleExpectations as $item) {
            $this->actingAs($item['user'])->getJson('/api/dashboard')
                ->assertOk()
                ->assertJsonPath('data.dashboard_type', $item['dash']);
        }
    }

    /**
     * Part 8 (#2, #3, #4, #5, #6, #11): Cross-student/teacher IDORs, unassigned exam/class/student blocks,
     * assignment deactivation revocation, and complete sensitive PII redaction verification.
     */
    public function test_idor_isolation_exam_teacher_scoping_and_pii_redaction(): void
    {
        Storage::fake('local');
        $fx = $this->createCoreFixture();

        // Enroll Student A into Class A, Student B into Class B
        $enrollA = StudentEnrollment::create([
            'student_profile_id' => $fx['studentA']->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $fx['classA']->students()->attach($fx['studentA']->id, ['status' => 'active']);

        $enrollB = StudentEnrollment::create([
            'student_profile_id' => $fx['studentB']->id,
            'program_id' => $fx['programB']->id,
            'class_group_id' => $fx['classB']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $fx['classB']->students()->attach($fx['studentB']->id, ['status' => 'active']);

        $regA = UnitRegistration::create([
            'student_profile_id' => $fx['studentA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        $taA = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);

        // Cross-student IDOR blocks (Student B -> Student A)
        $docA = Document::create([
            'user_id' => $fx['studentUserA']->id,
            'uploader_id' => $fx['studentUserA']->id,
            'document_type' => 'national_id',
            'file_path' => 'documents/test.pdf',
            'file_name' => 'test.pdf',
            'mime_type' => 'application/pdf',
            'size' => 123,
        ]);
        Storage::disk('local')->put('documents/test.pdf', 'dummy');
        StudentAccount::create(['student_profile_id' => $fx['studentA']->id, 'total_billed' => 15000, 'total_paid' => 5000, 'balance' => 10000, 'currency' => 'KES']);

        $this->actingAs($fx['studentUserB'])->getJson("/api/students/{$fx['studentA']->id}")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/enrollments/{$enrollA->id}")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/students/{$fx['studentA']->id}/enrollments")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/unit-registrations/{$regA->id}")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/unit-registrations/eligible-units?student_profile_id={$fx['studentA']->id}&academic_year_id={$fx['ay1']->id}&semester_id={$fx['sem1']->id}")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/reports/academic/students/{$fx['studentA']->id}/transcript")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/finance/student-account/{$fx['studentA']->id}")->assertStatus(403);
        $this->actingAs($fx['studentUserB'])->getJson("/api/documents/{$docA->id}/download")->assertStatus(403);

        // StudentEnrollmentController::studentHistory redacts status_history for student viewer while registrar sees it
        $stuHist = $this->actingAs($fx['studentUserA'])->getJson("/api/students/{$fx['studentA']->id}/enrollments")->assertOk();
        $this->assertSame([], $stuHist->json('data.status_history'));

        // StudentResource redacts national_id, date_of_birth, phone, alternative_phone, address, guardians for assigned Teacher A
        $teacherStuList = $this->actingAs($fx['teacherUserA'])->getJson('/api/students')->assertOk();
        $this->assertCount(1, $teacherStuList->json('data'));
        $stuPayload = $this->actingAs($fx['teacherUserA'])->getJson("/api/students/{$fx['studentA']->id}")->assertOk()->json('data');
        foreach (['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address'] as $piiField) {
            $this->assertNull($stuPayload[$piiField]);
        }
        $this->assertArrayNotHasKey('guardians', $stuPayload);

        // AttendanceSessionController::show also redacts StudentResource PII from teachers
        $sessRes = $this->actingAs($fx['teacherUserA'])->postJson('/api/attendance-sessions', [
            'teacher_assignment_id' => $taA->id,
            'session_date' => '2026-02-10',
            'start_time' => '08:00',
            'end_time' => '10:00',
        ])->assertStatus(201);
        $sessId = (int) $sessRes->json('data.id');
        $sessStu = $this->actingAs($fx['teacherUserA'])->getJson("/api/attendance-sessions/{$sessId}")->assertOk()->json('data.records.0.student');
        foreach (['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address'] as $piiField) {
            $this->assertNull($sessStu[$piiField]);
        }
        // Unassigned Teacher B blocked from Teacher A's attendance session & unassigned Student A
        $this->actingAs($fx['teacherUserB'])->getJson("/api/attendance-sessions/{$sessId}")->assertStatus(403);
        $this->actingAs($fx['teacherUserB'])->getJson("/api/students/{$fx['studentA']->id}")->assertStatus(403);
        $this->actingAs($fx['teacherUserB'])->getJson("/api/teacher/students/{$fx['studentA']->id}")->assertStatus(403);
        $unassignedClassShow = $this->actingAs($fx['teacherUserB'])->getJson("/api/classes/{$fx['classA']->id}")->assertOk();
        $this->assertArrayNotHasKey('students', $unassignedClassShow->json('data'));

        // Grant exams.view & exams.enter_marks to teachers -> Teacher A assigned to unit1 can view/score; Teacher B unassigned gets 403!
        $examView = Permission::where('slug', 'exams.view')->firstOrFail();
        $examEnter = Permission::where('slug', 'exams.enter_marks')->firstOrFail();
        Role::where('slug', 'teacher')->firstOrFail()->permissions()->syncWithoutDetaching([$examView->id, $examEnter->id]);
        Cache::flush();
        $fx['teacherUserA']->unsetRelation('roles');
        $fx['teacherUserB']->unsetRelation('roles');

        $period = ExamPeriod::create([
            'name' => 'S56 Exams',
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'start_date' => '2026-04-15',
            'end_date' => '2026-04-30',
        ]);
        $paper = ExamPaper::create([
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::MARKS_ENTRY->value,
        ]);

        // Teacher B (not assigned to unit1/sem1) blocked 403
        $this->actingAs($fx['teacherUserB'])->getJson("/api/exam-papers/{$paper->id}")->assertStatus(403);
        $this->actingAs($fx['teacherUserB'])->putJson("/api/exam-papers/{$paper->id}/marks", [
            'marks' => [['student_profile_id' => $fx['studentA']->id, 'score' => 55]],
        ])->assertStatus(403);

        // Assigned Teacher A sees exam paper with sensitive PII & user security metadata redacted
        $paperShow = $this->actingAs($fx['teacherUserA'])->getJson("/api/exam-papers/{$paper->id}")->assertOk();
        $elig = $paperShow->json('data.eligible_students.0');
        foreach (['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address'] as $piiField) {
            $this->assertArrayNotHasKey($piiField, $elig);
        }
        $this->assertArrayNotHasKey('last_login_ip', $elig['user']);
        $this->assertArrayNotHasKey('must_change_password', $elig['user']);

        // Deactivate Teacher A -> immediately loses access to Teacher Portal, student detail, and exam paper ownership
        $this->actingAs($fx['registrar'])->patchJson("/api/teacher-assignments/{$taA->id}/status", [
            'status' => TeacherAssignmentStatus::INACTIVE->value,
            'notes' => 'Assignment ended',
        ])->assertOk();
        $this->actingAs($fx['teacherUserA'])->getJson("/api/teacher/students/{$fx['studentA']->id}")->assertStatus(403);
        $this->actingAs($fx['teacherUserA'])->getJson("/api/exam-papers/{$paper->id}")->assertStatus(403);

        // ReportService defaulters redacts PII for finance_officer without students.view_all (remove students.view_all briefly to verify)
        $financeRole = Role::where('slug', 'finance_officer')->firstOrFail();
        $viewAllStu = Permission::where('slug', 'students.view_all')->first();
        if ($viewAllStu) {
            $financeRole->permissions()->detach($viewAllStu->id);
            Cache::flush();
            $fx['finance']->unsetRelation('roles');
        }
        $defRes = $this->actingAs($fx['finance'])->getJson('/api/reports/finance/defaulters')->assertOk();
        $defStu = $defRes->json('data.0.student');
        foreach (['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address'] as $piiField) {
            $this->assertArrayNotHasKey($piiField, $defStu);
        }

        // ReportController::transcript strictly checks results.view_own for student role
        $studentRole = Role::where('slug', 'student')->firstOrFail();
        $resultsOwn = Permission::where('slug', 'results.view_own')->firstOrFail();
        $studentRole->permissions()->detach($resultsOwn->id);
        Cache::flush();
        $fx['studentUserA']->unsetRelation('roles');
        $this->actingAs($fx['studentUserA'])->getJson("/api/reports/academic/students/{$fx['studentA']->id}/transcript")->assertStatus(403);
    }

    /**
     * Part 8 (#7, #8, #9, #10, #12, #13, #14, #15):
     * Unauthorized mutations across Enrollment/Registration/Class/TeacherAssignment, lock bypass protections,
     * SoftDeletes+Unique collision recovery, admin user-escalation blocking + token invalidation, Teacher destroy guard.
     */
    public function test_security_lock_guards_softdelete_unique_safety_user_parity_and_history_preservation(): void
    {
        $fx = $this->createCoreFixture();

        // 1. Admin cannot edit Super Admin OR reset password / delete accounts holding higher permissions,
        // and changing a user's password via PUT /api/users/{id} revokes active bearer tokens.
        $this->actingAs($fx['admin'])->putJson("/api/users/{$fx['superAdmin']->id}", [
            'name' => 'Tamper SA',
            'username' => $fx['superAdmin']->username,
        ])->assertStatus(403);

        // Grant Registrar a subset check: Registrar with synthetic users.update cannot modify Admin who holds audit.view
        $updateUsersPerm = Permission::where('slug', 'users.update')->firstOrFail();
        $fx['registrar']->roles()->firstOrFail()->permissions()->syncWithoutDetaching([$updateUsersPerm->id]);
        Cache::flush();
        $fx['registrar']->unsetRelation('roles');
        $fx['admin']->unsetRelation('roles');
        $this->actingAs($fx['registrar'])->putJson("/api/users/{$fx['admin']->id}", [
            'name' => 'Hijack Admin',
            'username' => $fx['admin']->username,
            'password' => 'Pwned@1234',
        ])->assertStatus(403);

        // Legitimate admin password update on Teacher A immediately revokes Teacher A's live Sanctum tokens
        $liveToken = $fx['teacherUserA']->createToken('session-1')->plainTextToken;
        $this->actingAs($fx['admin'])->putJson("/api/users/{$fx['teacherUserA']->id}", [
            'name' => $fx['teacherUserA']->name,
            'username' => $fx['teacherUserA']->username,
            'password' => 'AdminReset@2026',
        ])->assertOk();
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$liveToken}")->getJson('/api/auth/me')->assertStatus(401);

        // 2. Semester code uniqueness scoped by academic_year_id (allows SEM1 in second year, blocks duplicate SEM1 in same year -> 422)
        $ay2 = AcademicYear::factory()->create(['code' => 'S56-AY27', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
        $this->actingAs($fx['registrar'])->postJson('/api/semesters', [
            'academic_year_id' => $ay2->id,
            'code' => 'SEM1',
            'name' => 'Semester 1 2027',
            'start_date' => '2027-01-10',
            'end_date' => '2027-05-10',
        ])->assertStatus(201);
        $this->actingAs($fx['registrar'])->postJson('/api/semesters', [
            'academic_year_id' => $ay2->id,
            'code' => 'SEM1',
            'name' => 'Duplicate Sem 1',
            'start_date' => '2027-01-10',
            'end_date' => '2027-05-10',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        // Soft-deleted AcademicYear code returns 422 instead of 500
        $ayTemp = AcademicYear::factory()->create(['code' => 'S56-DEL', 'start_date' => '2028-01-01', 'end_date' => '2028-12-31']);
        $ayTemp->delete();
        $this->actingAs($fx['registrar'])->postJson('/api/academic-years', [
            'code' => 'S56-DEL',
            'name' => 'Reused Code',
            'start_date' => '2028-02-01',
            'end_date' => '2028-11-01',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        // 3. SoftDeletes + Unique recovery across AssessmentScore, ExamMark, StudentUnitResult, and StudentSemesterSummary
        $ta = TeacherAssignment::create([
            'teacher_profile_id' => $fx['teacherA']->id,
            'unit_id' => $fx['unit1']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => TeacherAssignmentStatus::ACTIVE->value,
        ]);
        StudentEnrollment::create([
            'student_profile_id' => $fx['studentA']->id,
            'program_id' => $fx['programA']->id,
            'class_group_id' => $fx['classA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => EnrollmentStatus::ACTIVE->value,
            'enrollment_date' => '2026-01-10',
        ]);
        $fx['classA']->students()->attach($fx['studentA']->id, ['status' => 'active']);
        $reg = UnitRegistration::create([
            'student_profile_id' => $fx['studentA']->id,
            'academic_year_id' => $fx['ay1']->id,
            'semester_id' => $fx['sem1']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $reg->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        $catType = AssessmentType::create(['name' => 'CAT S56', 'code' => 'S56-CAT', 'default_weight' => 30, 'is_active' => true]);
        $assessment = Assessment::create([
            'teacher_assignment_id' => $ta->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Security CAT',
            'max_score' => 30,
            'weight' => 30,
            'status' => 'published',
        ]);
        $softScore = AssessmentScore::create(['assessment_id' => $assessment->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 15]);
        $softScore->delete();
        app(AssessmentService::class)->submitScores($assessment, [['student_profile_id' => $fx['studentA']->id, 'score' => 27]]);
        $this->assertDatabaseHas('assessment_scores', ['assessment_id' => $assessment->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 27, 'deleted_at' => null]);

        $examPeriod = ExamPeriod::create(['name' => 'S56 Term', 'academic_year_id' => $fx['ay1']->id, 'semester_id' => $fx['sem1']->id, 'start_date' => '2026-04-15', 'end_date' => '2026-04-30']);
        $paper = ExamPaper::create(['exam_period_id' => $examPeriod->id, 'unit_id' => $fx['unit1']->id, 'max_score' => 70, 'weight' => 70, 'status' => ExamPaperStatus::MARKS_ENTRY->value]);
        $softMark = ExamMark::create(['exam_paper_id' => $paper->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 30]);
        $softMark->delete();
        app(ExaminationService::class)->submitMarks($paper, [['student_profile_id' => $fx['studentA']->id, 'score' => 58]]);
        $this->assertDatabaseHas('exam_marks', ['exam_paper_id' => $paper->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 58, 'deleted_at' => null]);

        // ExamPaper update guards: cannot lower max_score below highest recorded mark (58), cannot modify locked paper without override_lock
        $this->actingAs($fx['admin'])->putJson("/api/exam-papers/{$paper->id}", ['max_score' => 50])
            ->assertStatus(422)->assertJsonValidationErrors('max_score');
        $this->actingAs($fx['admin'])->putJson("/api/exam-papers/{$paper->id}", ['status' => 'locked'])->assertOk();
        // Admin without examination.override_lock cannot downgrade locked exam paper
        $overridePerm = Permission::where('slug', 'examination.override_lock')->firstOrFail();
        $fx['admin']->roles()->firstOrFail()->permissions()->detach($overridePerm->id);
        Cache::flush();
        $fx['admin']->unsetRelation('roles');
        $this->actingAs($fx['admin'])->putJson("/api/exam-papers/{$paper->id}", ['status' => 'marks_entry'])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        $scheme = GradingScheme::create(['name' => 'S56 Default', 'is_default' => true]);
        $scheme->rules()->createMany([
            ['min_score' => 70, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4.0, 'is_passing' => true],
            ['min_score' => 0, 'max_score' => 69.99, 'grade' => 'F', 'grade_point' => 0.0, 'is_passing' => false],
        ]);
        Assessment::whereKey($assessment->id)->update(['status' => 'locked']);
        $softUnitRes = StudentUnitResult::create(['student_profile_id' => $fx['studentA']->id, 'unit_id' => $fx['unit1']->id, 'semester_id' => $fx['sem1']->id, 'total_score' => 10]);
        $softUnitRes->delete();
        $softSummary = StudentSemesterSummary::create(['student_profile_id' => $fx['studentA']->id, 'semester_id' => $fx['sem1']->id, 'semester_gpa' => 0]);
        $softSummary->delete();

        $processed = app(ResultConsolidationService::class)->processUnitResult($fx['studentA']->id, $fx['unit1']->id, $fx['sem1']->id, $scheme);
        $summary = app(ResultConsolidationService::class)->calculateSemesterSummary($fx['studentA']->id, $fx['sem1']->id);
        $this->assertEquals(85.0, (float) $processed->total_score);
        $this->assertEquals(4.0, (float) $summary->semester_gpa);

        // 4. TeacherController::destroy blocks deleting teacher with assignment/assessment history (422)
        $this->actingAs($fx['admin'])->deleteJson("/api/teachers/{$fx['teacherA']->id}")
            ->assertStatus(422)->assertJsonValidationErrors('teacher');

        // Standalone teacher without assignments can be safely soft-deleted
        $loneTeacherUser = $this->createUserWithRole('teacher');
        $loneTeacher = TeacherProfile::factory()->create(['user_id' => $loneTeacherUser->id, 'employee_number' => 'STF/S56/99']);
        $this->actingAs($fx['admin'])->deleteJson("/api/teachers/{$loneTeacher->id}")->assertOk();

        // 5. Attendance, Assessments, Class, Registration, Enrollment & TeacherAssignment unauthorized mutation matrix
        foreach ([$fx['admissions'], $fx['finance'], $fx['teacherUserB'], $fx['studentUserB']] as $roleUser) {
            $this->actingAs($roleUser)->postJson('/api/enrollments', [
                'student_profile_id' => $fx['studentB']->id,
                'program_id' => $fx['programB']->id,
                'academic_year_id' => $fx['ay1']->id,
            ])->assertStatus(403);
            $this->actingAs($roleUser)->postJson("/api/classes/{$fx['classB']->id}/add-student", [
                'student_profile_id' => $fx['studentA']->id,
            ])->assertStatus(403);
            $this->actingAs($roleUser)->postJson('/api/teacher-assignments', [
                'teacher_profile_id' => $fx['teacherB']->id,
                'unit_id' => $fx['unit2']->id,
                'class_group_id' => $fx['classB']->id,
                'academic_year_id' => $fx['ay1']->id,
                'semester_id' => $fx['sem1']->id,
            ])->assertStatus(403);
        }
    }
}
