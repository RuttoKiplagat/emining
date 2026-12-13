<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\Document;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\FeeStructure;
use App\Models\GradingScheme;
use App\Models\Intake;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\User;
use App\Services\ClassService;
use App\Services\StudentLedgerService;
use App\Services\TeacherAssignmentService;
use App\Services\UnitRegistrationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\Phase12ReportsSeeder;
use Database\Seeders\Phase6PermissionsSeeder;
use Database\Seeders\Phase7PermissionsSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class Stage44StabilizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
        $this->seed(Phase6PermissionsSeeder::class);
        $this->seed(Phase7PermissionsSeeder::class);
        $this->seed(Phase12ReportsSeeder::class);
    }

    protected function createUserWithRole(string $roleSlug, array $attributes = []): User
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
    protected function buildFixtureSet(): array
    {
        Setting::updateOrCreate(['key' => 'currency'], ['value' => 'KES', 'type' => 'string', 'group' => 'general']);

        $superAdmin = $this->createUserWithRole('super_admin', ['username' => 's44_superadmin', 'name' => 'Super Admin']);
        $admin = $this->createUserWithRole('admin', ['username' => 's44_admin', 'name' => 'Admin User']);
        $registrar = $this->createUserWithRole('registrar', ['username' => 's44_registrar', 'name' => 'Registrar User']);
        $admissions = $this->createUserWithRole('admissions_officer', ['username' => 's44_admissions', 'name' => 'Admissions User']);
        $finance = $this->createUserWithRole('finance_officer', ['username' => 's44_finance', 'name' => 'Finance User']);

        $dept = Department::create(['code' => 'ICT44', 'name' => 'Computing & Informatics', 'is_active' => true]);
        $program = Program::create([
            'department_id' => $dept->id,
            'code' => 'DICT44',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $unit1 = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ICT441',
            'name' => 'Software Architecture',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unit2 = Unit::create([
            'department_id' => $dept->id,
            'code' => 'ICT442',
            'name' => 'Database Systems',
            'credit_hours' => 4,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $program->units()->attach([$unit1->id, $unit2->id]);

        $ay = AcademicYear::create([
            'code' => 'AY2026-S44',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem1 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S44-SEM1',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
            'is_current' => true,
        ]);
        $sem2 = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'S44-SEM2',
            'name' => 'Semester 2 2026',
            'start_date' => '2026-06-01',
            'end_date' => '2026-10-10',
            'is_active' => true,
            'is_current' => false,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'January 2026 S44',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);

        $classA = ClassGroup::create([
            'code' => 'DICT44-A',
            'name' => 'DICT 2026 Cohort A',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'academic_year_id' => $ay->id,
            'semester_id' => $sem1->id,
            'capacity' => 40,
            'status' => 'active',
            'is_active' => true,
        ]);

        $teacherUser = $this->createUserWithRole('teacher', [
            'username' => 'STF/44/001',
            'name' => 'Dr. Grace Njeri',
            'email' => 'grace.njeri@emining.test',
        ]);
        $teacher = TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/44/001',
            'first_name' => 'Grace',
            'last_name' => 'Njeri',
            'national_id' => 'TCH-NID-887766',
            'phone' => '+254711000111',
            'address' => 'Private Staff Residence 9',
            'hire_date' => '2024-02-01',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacher->departments()->attach($dept->id);

        $studentUserA = $this->createUserWithRole('student', [
            'username' => 'EMI/44/001',
            'name' => 'David Otieno',
            'email' => 'david.otieno@emining.test',
        ]);
        $studentA = StudentProfile::create([
            'user_id' => $studentUserA->id,
            'admission_number' => 'EMI/44/001',
            'first_name' => 'David',
            'last_name' => 'Otieno',
            'national_id' => 'STU-NID-112233',
            'date_of_birth' => '2003-04-12',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $studentUserB = $this->createUserWithRole('student', [
            'username' => 'EMI/44/002',
            'name' => 'Faith Mutua',
            'email' => 'faith.mutua@emining.test',
        ]);
        $studentB = StudentProfile::create([
            'user_id' => $studentUserB->id,
            'admission_number' => 'EMI/44/002',
            'first_name' => 'Faith',
            'last_name' => 'Mutua',
            'program_id' => $program->id,
            'intake_id' => $intake->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        return compact(
            'superAdmin',
            'admin',
            'registrar',
            'admissions',
            'finance',
            'dept',
            'program',
            'unit1',
            'unit2',
            'ay',
            'sem1',
            'sem2',
            'intake',
            'classA',
            'teacherUser',
            'teacher',
            'studentUserA',
            'studentA',
            'studentUserB',
            'studentB'
        );
    }

    public function test_complete_authentication_lifecycle_lockout_deactivation_and_token_revocation(): void
    {
        $fx = $this->buildFixtureSet();

        // 1. All 7 institutional roles authenticate via POST /api/auth/login
        foreach (['s44_superadmin', 's44_admin', 's44_registrar', 's44_admissions', 's44_finance', 'STF/44/001', 'EMI/44/001'] as $username) {
            $this->withoutMiddleware(ThrottleRequests::class)
                ->postJson('/api/auth/login', [
                    'username' => $username,
                    'password' => 'Password@123',
                ])
                ->assertStatus(200)
                ->assertJsonPath('success', true)
                ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'username']]]);
        }

        // 2. Invalid credentials return 401 and 5 consecutive failures trigger 423 lockout
        $lockUser = $this->createUserWithRole('student', [
            'username' => 'EMI/44/LOCK',
            'email' => 'lock.test@emining.test',
        ]);
        for ($i = 1; $i <= 5; $i++) {
            $this->withoutMiddleware(ThrottleRequests::class)
                ->postJson('/api/auth/login', [
                    'username' => 'EMI/44/LOCK',
                    'password' => 'WrongPassword!',
                ])
                ->assertStatus(401);
        }

        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/auth/login', [
                'username' => 'EMI/44/LOCK',
                'password' => 'Password@123',
            ])
            ->assertStatus(423);

        // 3. Password reset clears lockout, revokes ALL previous tokens, and allows login with new password
        $oldToken = $lockUser->createToken('pre-reset')->plainTextToken;
        $resetToken = Password::broker()->createToken($lockUser);

        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/auth/reset-password', [
                'email' => 'lock.test@emining.test',
                'token' => $resetToken,
                'password' => 'ResetPass@2026!',
                'password_confirmation' => 'ResetPass@2026!',
            ])
            ->assertStatus(200);

        $lockUser->refresh();
        $this->assertSame(0, (int) $lockUser->failed_login_attempts);
        $this->assertNull($lockUser->locked_until);
        $this->assertSame(0, $lockUser->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$oldToken)
            ->getJson('/api/auth/me')
            ->assertStatus(401);

        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/auth/login', [
                'username' => 'EMI/44/LOCK',
                'password' => 'ResetPass@2026!',
            ])
            ->assertStatus(200);

        // 4. changePassword keeps current token valid while revoking OTHER active tokens
        $sessionUser = $this->createUserWithRole('teacher', ['username' => 'STF/44/SESS']);
        $tokenPrimary = $sessionUser->createToken('primary')->plainTextToken;
        $tokenOther = $sessionUser->createToken('other-device')->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tokenPrimary)
            ->putJson('/api/auth/change-password', [
                'current_password' => 'Password@123',
                'password' => 'NewSecure@2026',
                'password_confirmation' => 'NewSecure@2026',
            ])
            ->assertStatus(200);

        $this->assertSame(1, $sessionUser->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tokenPrimary)
            ->getJson('/api/auth/me')
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tokenOther)
            ->getJson('/api/auth/me')
            ->assertStatus(401);

        // 5. Logout revokes current bearer token
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tokenPrimary)
            ->postJson('/api/auth/logout')
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$tokenPrimary)
            ->getJson('/api/auth/me')
            ->assertStatus(401);

        // 6. Deactivated user is immediately blocked on existing Sanctum tokens via EnsureUserIsActive middleware (403)
        $activeToken = $fx['studentUserB']->createToken('live-session')->plainTextToken;
        $fx['studentUserB']->update(['is_active' => false]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$activeToken)
            ->getJson('/api/auth/me')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$activeToken)
            ->getJson('/api/dashboard')
            ->assertStatus(403);

        // Login attempt for deactivated account also returns 403
        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/auth/login', [
                'username' => 'EMI/44/002',
                'password' => 'Password@123',
            ])
            ->assertStatus(403);
    }

    public function test_security_hardening_privilege_escalation_pii_protection_ledger_and_documents(): void
    {
        $fx = $this->buildFixtureSet();

        // 1. Non-super_admin with users.create/update/manage_roles CANNOT assign super_admin role (403)
        $limitedRole = Role::create([
            'name' => 'User Manager Limited',
            'slug' => 'user_mgr_limited',
            'description' => 'Can manage basic users only',
        ]);
        $permIds = Permission::whereIn('slug', ['users.view', 'users.create', 'users.update', 'users.manage_roles'])->pluck('id');
        $limitedRole->permissions()->sync($permIds);

        $limitedMgr = User::factory()->create(['username' => 's44_usermgr', 'is_active' => true]);
        $limitedMgr->roles()->attach($limitedRole->id);
        $superAdminRole = Role::where('slug', 'super_admin')->firstOrFail();

        $this->actingAs($limitedMgr)
            ->postJson('/api/users', [
                'name' => 'Escalated Account',
                'username' => 'escalate_new',
                'email' => 'escalate@emining.test',
                'password' => 'Password@123',
                'password_confirmation' => 'Password@123',
                'roles' => [$superAdminRole->id],
            ])
            ->assertStatus(403);

        $this->actingAs($limitedMgr)
            ->putJson("/api/users/{$fx['studentUserB']->id}", [
                'name' => $fx['studentUserB']->name,
                'username' => $fx['studentUserB']->username,
                'roles' => [$superAdminRole->id],
            ])
            ->assertStatus(403);

        // 2. Deactivating a user through UserController immediately revokes their Sanctum tokens
        $fx['studentUserB']->createToken('student-device');
        $this->assertSame(1, $fx['studentUserB']->tokens()->count());

        $this->actingAs($fx['superAdmin'])
            ->putJson("/api/users/{$fx['studentUserB']->id}", [
                'name' => $fx['studentUserB']->name,
                'username' => $fx['studentUserB']->username,
                'is_active' => false,
            ])
            ->assertStatus(200);
        $this->assertSame(0, $fx['studentUserB']->tokens()->count());

        // 3. Timetable endpoints do NOT leak sensitive teacher PII (national_id, phone, address, date_of_birth)
        app(ClassService::class)->addStudentToClass($fx['classA'], $fx['studentA']);
        $assignment = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacher']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);
        $room = Room::create(['name' => 'ICT Lab 1', 'capacity' => 45, 'type' => 'lab']);
        TimetableEntry::create([
            'teacher_assignment_id' => $assignment->id,
            'room_id' => $room->id,
            'day_of_week' => 'Monday',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'type' => 'lecture',
        ]);

        $studentTimetableRes = $this->actingAs($fx['studentUserA'])
            ->getJson('/api/student/my-timetable')
            ->assertStatus(200);
        $teacherPayload = $studentTimetableRes->json('data.0.teacher_assignment.teacher_profile');
        $this->assertSame('STF/44/001', $teacherPayload['employee_number']);
        $this->assertArrayNotHasKey('national_id', $teacherPayload);
        $this->assertArrayNotHasKey('phone', $teacherPayload);
        $this->assertArrayNotHasKey('address', $teacherPayload);

        $adminTimetableRes = $this->actingAs($fx['superAdmin'])
            ->getJson('/api/timetable/entries')
            ->assertStatus(200);
        $adminTeacherPayload = $adminTimetableRes->json('data.0.teacher_assignment.teacher_profile');
        $this->assertArrayNotHasKey('national_id', $adminTeacherPayload);
        $this->assertArrayNotHasKey('phone', $adminTeacherPayload);

        // 4. Finance ledger security: zero/negative payment blocked (422), cross-student invoice rejected (422), missing student returns 404
        $fee = FeeStructure::create([
            'program_id' => $fx['program']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'name' => 'Tuition S44',
            'amount' => 30000,
            'fee_type' => 'tuition',
            'is_mandatory' => true,
        ]);
        $invoiceA = app(StudentLedgerService::class)->createInvoice([
            'student_profile_id' => $fx['studentA']->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'invoice_number' => 'INV-S44-SEC-1',
            'description' => 'Tuition S44',
            'amount' => 30000,
            'due_date' => '2026-03-01',
        ]);

        $this->actingAs($fx['finance'])
            ->postJson('/api/finance/payments', [
                'student_profile_id' => $fx['studentA']->id,
                'invoice_id' => $invoiceA->id,
                'amount' => 0,
                'payment_method' => 'm-pesa',
                'reference_number' => 'ZERO-REF-44',
                'payment_date' => '2026-02-01',
            ])
            ->assertStatus(422);

        $this->actingAs($fx['finance'])
            ->postJson('/api/finance/payments', [
                'student_profile_id' => $fx['studentB']->id,
                'invoice_id' => $invoiceA->id,
                'amount' => 5000,
                'payment_method' => 'm-pesa',
                'reference_number' => 'CROSS-REF-44',
                'payment_date' => '2026-02-01',
            ])
            ->assertStatus(422);

        $this->actingAs($fx['finance'])
            ->getJson('/api/finance/student-account/999999')
            ->assertStatus(404);

        // 5. Document security: file_path hidden & owner cannot delete verified document without documents.delete
        $doc = Document::create([
            'user_id' => $fx['studentUserA']->id,
            'uploader_id' => $fx['studentUserA']->id,
            'document_type' => 'national_id',
            'file_name' => 'id_card.pdf',
            'file_path' => 'documents/secret_internal_path.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'is_verified' => true,
        ]);

        $docListRes = $this->actingAs($fx['studentUserA'])
            ->getJson('/api/documents')
            ->assertStatus(200);
        $this->assertArrayNotHasKey('file_path', $docListRes->json('data.0'));

        $this->actingAs($fx['studentUserA'])
            ->deleteJson("/api/documents/{$doc->id}")
            ->assertStatus(403);

        // 6. Student & Teacher self-updates cannot tamper with protected identity fields (national_id, date_of_birth, hire_date)
        $this->actingAs($fx['studentUserA'])
            ->putJson("/api/students/{$fx['studentA']->id}", [
                'phone' => '+254722111222',
                'national_id' => 'TAMPERED-STU-ID',
                'date_of_birth' => '1990-01-01',
            ])
            ->assertStatus(200);
        $fx['studentA']->refresh();
        $this->assertSame('+254722111222', $fx['studentA']->phone);
        $this->assertSame('STU-NID-112233', $fx['studentA']->national_id);
        $this->assertSame('2003-04-12', $fx['studentA']->date_of_birth?->format('Y-m-d'));

        $updateOwnTeacherPerm = Permission::firstOrCreate(
            ['slug' => 'teachers.update_own_profile'],
            ['name' => 'Update Own Teacher Profile', 'group' => 'teachers']
        );
        $fx['teacherUser']->directPermissions()->syncWithoutDetaching([$updateOwnTeacherPerm->id]);
        Cache::forget('user_'.$fx['teacherUser']->id.'_permissions');
        $fx['teacherUser']->unsetRelation('directPermissions');

        $this->actingAs($fx['teacherUser'])
            ->putJson("/api/teachers/{$fx['teacher']->id}", [
                'phone' => '+254733444555',
                'national_id' => 'TAMPERED-TCH-ID',
                'hire_date' => '2010-01-01',
            ])
            ->assertStatus(200);
        $fx['teacher']->refresh();
        $this->assertSame('+254733444555', $fx['teacher']->phone);
        $this->assertSame('TCH-NID-887766', $fx['teacher']->national_id);
        $this->assertSame('2024-02-01', $fx['teacher']->hire_date?->format('Y-m-d'));

        // 7. Teacher cannot unlock a locked assessment without assessment.override_lock
        $type = AssessmentType::create(['name' => 'CAT S44', 'code' => 'CAT44', 'default_weight' => 30]);
        $lockedAssessment = Assessment::create([
            'teacher_assignment_id' => $assignment->id,
            'assessment_type_id' => $type->id,
            'title' => 'Locked CAT 1',
            'max_score' => 30,
            'weight' => 30,
            'status' => AssessmentStatus::LOCKED,
        ]);

        $this->actingAs($fx['teacherUser'])
            ->putJson("/api/assessments/{$lockedAssessment->id}", [
                'status' => 'draft',
            ])
            ->assertStatus(403);
    }

    public function test_assessment_examination_and_reporting_services_operate_without_schema_errors(): void
    {
        $fx = $this->buildFixtureSet();

        app(ClassService::class)->addStudentToClass($fx['classA'], $fx['studentA']);
        $assignment = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacher']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);

        $regService = app(UnitRegistrationService::class);
        $reg = $regService->createRegistration($fx['studentA'], [
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id],
        ]);
        $regService->submitRegistration($reg);
        $regService->approveRegistration($reg->fresh(), $fx['registrar']->id);

        // 1. AssessmentTypePolicy authorizes teacher/staff
        $this->actingAs($fx['teacherUser'])
            ->getJson('/api/assessment-types')
            ->assertStatus(200);

        $typeRes = $this->actingAs($fx['superAdmin'])
            ->postJson('/api/assessment-types', [
                'name' => 'Continuous Assessment S44',
                'code' => 'CA44',
                'default_weight' => 30,
            ])
            ->assertStatus(201);
        $typeId = $typeRes->json('data.id');

        // 2. Assessment show() returns eligible students cleanly (fixed classes.id & unit_registration_items schema)
        $assessment = Assessment::create([
            'teacher_assignment_id' => $assignment->id,
            'assessment_type_id' => $typeId,
            'title' => 'Midterm Practical',
            'max_score' => 30,
            'weight' => 30,
            'status' => AssessmentStatus::DRAFT,
        ]);

        $this->actingAs($fx['teacherUser'])
            ->getJson("/api/assessments/{$assessment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.eligible_students.0.id', $fx['studentA']->id);

        // 3. Examination show() returns eligible students & submitMarks succeeds for scheduled paper
        $period = ExamPeriod::create([
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'name' => 'End of Semester S44',
            'start_date' => '2026-04-20',
            'end_date' => '2026-05-05',
            'status' => 'scheduled',
        ]);
        $paper = ExamPaper::create([
            'exam_period_id' => $period->id,
            'unit_id' => $fx['unit1']->id,
            'exam_date' => '2026-04-25',
            'duration_minutes' => 120,
            'max_score' => 70,
            'weight' => 70,
            'status' => ExamPaperStatus::SCHEDULED,
        ]);

        $this->actingAs($fx['superAdmin'])
            ->getJson("/api/exam-papers/{$paper->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.eligible_students.0.id', $fx['studentA']->id);

        $this->actingAs($fx['superAdmin'])
            ->putJson("/api/exam-papers/{$paper->id}/marks", [
                'marks' => [
                    [
                        'student_profile_id' => $fx['studentA']->id,
                        'score' => 56,
                        'is_absent' => false,
                    ],
                ],
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('exam_marks', [
            'exam_paper_id' => $paper->id,
            'student_profile_id' => $fx['studentA']->id,
            'score' => 56,
        ]);

        // 4. All 4 fixed ReportService methods execute cleanly without SQL crashes
        StudentUnitResult::create([
            'student_profile_id' => $fx['studentA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'coursework_score' => 24,
            'exam_score' => 56,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'status' => 'pass',
            'is_published' => true,
        ]);

        $session = AttendanceSession::create([
            'teacher_assignment_id' => $assignment->id,
            'session_date' => '2026-02-10',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'topic' => 'Unit Intro',
            'is_locked' => false,
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $session->id,
            'student_profile_id' => $fx['studentA']->id,
            'status' => 'absent',
        ]);

        $fee = FeeStructure::create([
            'program_id' => $fx['program']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'name' => 'Tuition Report S44',
            'amount' => 40000,
            'fee_type' => 'tuition',
            'is_mandatory' => true,
        ]);
        $ledger = app(StudentLedgerService::class);
        $invoice = $ledger->createInvoice([
            'student_profile_id' => $fx['studentA']->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'invoice_number' => 'INV-S44-RPT-1',
            'description' => 'Tuition Report S44',
            'amount' => 40000,
            'due_date' => '2026-03-01',
        ]);
        $ledger->recordPayment([
            'student_profile_id' => $fx['studentA']->id,
            'invoice_id' => $invoice->id,
            'amount' => 15000,
            'payment_method' => 'bank',
            'reference_number' => 'RPT-PAY-44',
            'payment_date' => '2026-02-12',
            'status' => 'completed',
            'processed_by' => $fx['finance']->id,
        ]);

        $this->actingAs($fx['superAdmin'])
            ->getJson("/api/reports/academic/performance/{$fx['unit1']->id}?semester_id={$fx['sem1']->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.stats.total_students', 1)
            ->assertJsonPath('data.pass_rate', 100);

        $this->actingAs($fx['superAdmin'])
            ->getJson("/api/reports/academic/attendance-deficit?threshold=75&semester_id={$fx['sem1']->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.0.student_id', $fx['studentA']->id);

        $feeColRes = $this->actingAs($fx['superAdmin'])
            ->getJson("/api/reports/finance/collection?semester_id={$fx['sem1']->id}")
            ->assertStatus(200);
        $this->assertEquals(15000.0, (float) $feeColRes->json('data.total_collected'));

        $this->actingAs($fx['superAdmin'])
            ->getJson("/api/reports/finance/defaulters?program_id={$fx['program']->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.0.student_profile_id', $fx['studentA']->id);
    }

    public function test_grading_rooms_timetable_admissions_settings_and_pagination_stability(): void
    {
        $fx = $this->buildFixtureSet();

        // 1. Grading scheme validation happens BEFORE resetting default scheme
        $existingDefault = GradingScheme::create(['name' => 'Existing Default S44', 'is_default' => true]);
        $this->actingAs($fx['superAdmin'])
            ->postJson('/api/grading-schemes', [
                'name' => 'Bad Overlapping Scheme',
                'is_default' => true,
                'rules' => [
                    ['min_score' => 50, 'max_score' => 80, 'grade' => 'B', 'grade_point' => 3.0, 'is_passing' => true],
                    ['min_score' => 70, 'max_score' => 100, 'grade' => 'A', 'grade_point' => 4.0, 'is_passing' => true],
                ],
            ])
            ->assertStatus(422);

        $existingDefault->refresh();
        $this->assertTrue((bool) $existingDefault->is_default);

        // 2. Unimplemented resource routes return 404/405 (not 500 BadMethodCallException)
        $this->actingAs($fx['superAdmin'])->getJson('/api/grading-schemes/1')->assertStatus(404);
        $this->actingAs($fx['superAdmin'])->deleteJson('/api/attendance-sessions/1')->assertStatus(405);

        // 3. UpdateRoomRequest updates room cleanly without unknown-column SQL error
        $room = Room::create(['name' => 'Hall 44', 'capacity' => 60, 'type' => 'lecture_hall']);
        $this->actingAs($fx['superAdmin'])
            ->putJson("/api/timetable/rooms/{$room->id}", [
                'name' => 'Hall 44',
                'capacity' => 80,
                'type' => 'lecture_hall',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.capacity', 80);

        // 4. Timetable conflict detection is scoped by academic_year_id + semester_id
        $assignSem1 = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacher']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);
        $assignSem2 = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacher']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit2']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem2']->id,
        ]);

        $this->actingAs($fx['superAdmin'])
            ->postJson('/api/timetable/entries', [
                'teacher_assignment_id' => $assignSem1->id,
                'room_id' => $room->id,
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '11:00',
                'type' => 'lecture',
            ])
            ->assertStatus(201);

        // Same room/teacher/class slot in a DIFFERENT semester succeeds (201)
        $this->actingAs($fx['superAdmin'])
            ->postJson('/api/timetable/entries', [
                'teacher_assignment_id' => $assignSem2->id,
                'room_id' => $room->id,
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '11:00',
                'type' => 'lecture',
            ])
            ->assertStatus(201);

        // Duplicate slot in the SAME semester fails (422)
        $this->actingAs($fx['superAdmin'])
            ->postJson('/api/timetable/entries', [
                'teacher_assignment_id' => $assignSem1->id,
                'room_id' => $room->id,
                'day_of_week' => 2,
                'start_time' => '10:00',
                'end_time' => '12:00',
                'type' => 'lecture',
            ])
            ->assertStatus(422);

        // 5. AdmissionsService: null email/national_id applicants don't collide; approval populates correct columns & random password
        $app1Res = $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/admissions/apply', [
                'first_name' => 'Samuel',
                'middle_name' => 'Kiptoo',
                'last_name' => 'Ruto',
                'phone' => '+254700100100',
                'dob' => '2004-07-15',
                'gender' => 'Male',
                'program_id' => $fx['program']->id,
                'intake_id' => $fx['intake']->id,
            ])
            ->assertStatus(201);

        $this->withoutMiddleware(ThrottleRequests::class)
            ->postJson('/api/admissions/apply', [
                'first_name' => 'Mercy',
                'last_name' => 'Chebet',
                'phone' => '+254700200200',
                'dob' => '2005-03-20',
                'gender' => 'Female',
                'program_id' => $fx['program']->id,
                'intake_id' => $fx['intake']->id,
            ])
            ->assertStatus(201);

        $app1Id = $app1Res->json('data.id');
        $approveRes = $this->actingAs($fx['admissions'])
            ->postJson("/api/admissions/applications/{$app1Id}/review", [
                'status' => 'approved',
                'remarks' => 'Qualified candidate',
            ])
            ->assertStatus(200);

        $admittedStudentId = $approveRes->json('data.created_student_id');
        $admittedStudent = StudentProfile::with('user')->findOrFail($admittedStudentId);
        $this->assertSame('Kiptoo', $admittedStudent->other_names);
        $this->assertSame('2004-07-15', $admittedStudent->date_of_birth?->format('Y-m-d'));
        $this->assertSame($fx['intake']->id, $admittedStudent->intake_id);
        $this->assertFalse(Hash::check('password123', $admittedStudent->user->password));

        $admitNotice = $admittedStudent->user->notifications()->first();
        $this->assertNotNull($admitNotice);
        $this->assertSame('/my-program', $admitNotice->data['action_url']);

        // 6. TeacherController & StudentController search grouping + per_page clamping
        $teacherRes = $this->actingAs($fx['superAdmin'])
            ->getJson('/api/teachers?search=Grace&status=suspended&per_page=9999')
            ->assertStatus(200);
        $this->assertCount(0, $teacherRes->json('data'));
        $this->assertSame(100, (int) $teacherRes->json('meta.per_page'));

        $studentRes = $this->actingAs($fx['superAdmin'])
            ->getJson('/api/students?per_page=9999')
            ->assertStatus(200);
        $this->assertSame(100, (int) $studentRes->json('meta.per_page'));

        // 7. SettingController rejects malformed integer '--5'
        Setting::create(['key' => 's44_max_load', 'value' => '6', 'type' => 'integer', 'group' => 'academic']);
        $this->actingAs($fx['superAdmin'])
            ->postJson('/api/settings/bulk-update', [
                'settings' => [
                    ['key' => 's44_max_load', 'value' => '--5'],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_portal_and_dashboard_endpoints_maintain_low_query_counts_without_n_plus_one(): void
    {
        $fx = $this->buildFixtureSet();

        // Populate realistic multi-record institutional data
        app(ClassService::class)->addStudentToClass($fx['classA'], $fx['studentA']);
        app(ClassService::class)->addStudentToClass($fx['classA'], $fx['studentB']);

        $assign1 = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacher']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);
        $assign2 = app(TeacherAssignmentService::class)->assignTeacher([
            'teacher_profile_id' => $fx['teacher']->id,
            'class_group_id' => $fx['classA']->id,
            'unit_id' => $fx['unit2']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
        ]);

        $regService = app(UnitRegistrationService::class);
        $reg = $regService->createRegistration($fx['studentA'], [
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'unit_ids' => [$fx['unit1']->id, $fx['unit2']->id],
        ]);
        $regService->submitRegistration($reg);
        $regService->approveRegistration($reg->fresh(), $fx['registrar']->id);

        foreach (['2026-02-01', '2026-02-03', '2026-02-05', '2026-02-07'] as $idx => $date) {
            $session = AttendanceSession::create([
                'teacher_assignment_id' => $idx % 2 === 0 ? $assign1->id : $assign2->id,
                'session_date' => $date,
                'start_time' => '08:00:00',
                'end_time' => '10:00:00',
                'topic' => 'Lecture '.($idx + 1),
                'is_locked' => false,
            ]);
            AttendanceRecord::create([
                'attendance_session_id' => $session->id,
                'student_profile_id' => $fx['studentA']->id,
                'status' => $idx === 3 ? 'absent' : 'present',
            ]);
            AttendanceRecord::create([
                'attendance_session_id' => $session->id,
                'student_profile_id' => $fx['studentB']->id,
                'status' => 'present',
            ]);
        }

        $type = AssessmentType::create(['name' => 'Quiz S44', 'code' => 'QZ44', 'default_weight' => 20]);
        $assess = Assessment::create([
            'teacher_assignment_id' => $assign1->id,
            'assessment_type_id' => $type->id,
            'title' => 'Quiz 1',
            'max_score' => 20,
            'weight' => 20,
            'status' => AssessmentStatus::PUBLISHED,
        ]);
        AssessmentScore::create(['assessment_id' => $assess->id, 'student_profile_id' => $fx['studentA']->id, 'score' => 17]);

        StudentUnitResult::create([
            'student_profile_id' => $fx['studentA']->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'coursework_score' => 25,
            'exam_score' => 55,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'status' => 'pass',
            'is_published' => true,
        ]);
        StudentSemesterSummary::create([
            'student_profile_id' => $fx['studentA']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'credits_attempted' => 3,
            'credits_earned' => 3,
            'semester_gpa' => 4.0,
            'cumulative_gpa' => 4.0,
            'academic_standing' => 'good_standing',
        ]);

        $fee = FeeStructure::create([
            'program_id' => $fx['program']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'name' => 'Tuition Perf S44',
            'amount' => 35000,
            'fee_type' => 'tuition',
            'is_mandatory' => true,
        ]);
        app(StudentLedgerService::class)->createInvoice([
            'student_profile_id' => $fx['studentA']->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['sem1']->id,
            'invoice_number' => 'INV-S44-PERF-1',
            'description' => 'Tuition Perf S44',
            'amount' => 35000,
            'due_date' => '2026-03-01',
        ]);

        $profileEndpoint = function (User $user, string $uri, int $maxQueries): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->getJson($uri)->assertStatus(200);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertLessThanOrEqual(
                $maxQueries,
                count($queries),
                "Endpoint {$uri} executed ".count($queries)." queries (ceiling {$maxQueries})."
            );

            return $queries;
        };

        // Student portal & dashboard query ceilings (constant O(1) aggregation across multiple modules)
        $profileEndpoint($fx['studentUserA'], '/api/dashboard', 32);
        $profileEndpoint($fx['studentUserA'], '/api/student/program', 15);
        $profileEndpoint($fx['studentUserA'], '/api/student/units', 15);
        $profileEndpoint($fx['studentUserA'], '/api/student/academic-records', 18);
        $profileEndpoint($fx['studentUserA'], '/api/student/fees', 15);
        $attendanceQueries = $profileEndpoint($fx['studentUserA'], '/api/student/attendance', 15);

        // Verify duplicate AttendanceRecord query elimination (at most 1 SELECT against attendance_records)
        $attendanceRecordSelects = array_filter(
            $attendanceQueries,
            fn (array $q) => str_contains(strtolower($q['query']), 'from `attendance_records`')
                || str_contains(strtolower($q['query']), 'from "attendance_records"')
        );
        $this->assertLessThanOrEqual(1, count($attendanceRecordSelects), 'Student attendance endpoint should query attendance_records at most once.');

        // Teacher portal & dashboard query ceilings
        $profileEndpoint($fx['teacherUser'], '/api/dashboard', 32);
        $profileEndpoint($fx['teacherUser'], '/api/teacher/classes', 15);
        $profileEndpoint($fx['teacherUser'], '/api/teacher/units', 15);
        $profileEndpoint($fx['teacherUser'], '/api/teacher/students', 18);
        $profileEndpoint($fx['teacherUser'], '/api/teacher/responsibilities', 18);
        $profileEndpoint($fx['teacherUser'], '/api/teacher/academic-records', 28);
    }
}
