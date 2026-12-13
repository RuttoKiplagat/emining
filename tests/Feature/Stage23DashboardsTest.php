<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\StudentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\AdmissionApplication;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AssessmentType;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Program;
use App\Models\Role;
use App\Models\Room;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use App\Notifications\AmsDatabaseNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Stage23DashboardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(PermissionSeeder::class);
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

    protected function seedAcademicFixtures(): array
    {
        $deptIct = Department::create(['code' => 'ICT', 'name' => 'Computing & ICT', 'is_active' => true]);
        $deptBus = Department::create(['code' => 'BUS', 'name' => 'Business Studies', 'is_active' => true]);

        $progDict = Program::create([
            'department_id' => $deptIct->id,
            'code' => 'DICT',
            'name' => 'Diploma in ICT',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);
        $progDba = Program::create([
            'department_id' => $deptBus->id,
            'code' => 'DBA',
            'name' => 'Diploma in Business',
            'level' => 'Diploma',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $unit1 = Unit::create([
            'department_id' => $deptIct->id,
            'code' => 'ICT101',
            'name' => 'Programming Fundamentals',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unit2 = Unit::create([
            'department_id' => $deptIct->id,
            'code' => 'ICT102',
            'name' => 'Database Systems',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);
        $unit3 = Unit::create([
            'department_id' => $deptBus->id,
            'code' => 'BUS101',
            'name' => 'Principles of Accounting',
            'credit_hours' => 3,
            'type' => 'Core',
            'is_active' => true,
        ]);

        $ay = AcademicYear::create([
            'code' => 'AY2026',
            'name' => '2026/2027',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        $semester = Semester::create([
            'academic_year_id' => $ay->id,
            'code' => 'SEM1-2026',
            'name' => 'Semester 1 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);
        $intake = Intake::create([
            'academic_year_id' => $ay->id,
            'name' => 'January 2026',
            'start_date' => '2026-01-10',
            'end_date' => '2026-05-10',
            'is_active' => true,
        ]);

        Setting::updateOrCreate(['key' => 'currency'], ['value' => 'KES', 'group' => 'general']);

        return compact('deptIct', 'deptBus', 'progDict', 'progDba', 'unit1', 'unit2', 'unit3', 'ay', 'semester', 'intake');
    }

    public function test_unauthenticated_dashboard_request_returns_401(): void
    {
        $this->getJson('/api/dashboard')->assertStatus(401);
    }

    public function test_super_admin_dashboard_returns_accurate_system_wide_metrics_and_sanitized_lists(): void
    {
        $fx = $this->seedAcademicFixtures();

        $superAdmin = $this->createUserWithRole('super_admin', ['name' => 'Root Super Admin']);
        $admin = $this->createUserWithRole('admin', ['name' => 'Inst Admin']);
        $inactiveUser = $this->createUserWithRole('registrar', ['is_active' => false]);
        $lockedUser = $this->createUserWithRole('finance_officer', ['locked_until' => now()->addHour()]);

        $studentUser = $this->createUserWithRole('student');
        StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/2026/1001',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $teacherUser = $this->createUserWithRole('teacher');
        TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/2026/1001',
            'first_name' => 'John',
            'last_name' => 'Lecturer',
            'status' => TeacherStatus::ACTIVE,
        ]);

        AuditLog::create([
            'user_id' => $superAdmin->id,
            'action' => 'dashboard_audit_probe',
            'description' => 'Audit event for Super Admin dashboard',
        ]);

        $response = $this->actingAs($superAdmin)->getJson('/api/dashboard');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.dashboard_type', 'super_admin')
            ->assertJsonPath('data.role.slug', 'super_admin')
            ->assertJsonPath('data.context.active_academic_year.code', 'AY2026')
            ->assertJsonPath('data.context.active_semester.code', 'SEM1-2026')
            ->assertJsonPath('data.context.currency', 'KES')
            ->assertJsonPath('data.summary.total_users', 6)
            ->assertJsonPath('data.summary.active_users', 5)
            ->assertJsonPath('data.summary.inactive_users', 1)
            ->assertJsonPath('data.summary.locked_users', 1)
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonPath('data.summary.total_teachers', 1)
            ->assertJsonPath('data.summary.total_admin_staff', 4)
            ->assertJsonPath('data.summary.total_departments', 2)
            ->assertJsonPath('data.summary.total_programs', 2)
            ->assertJsonPath('data.summary.total_units', 3);

        // Verify sensitive secrets are never returned anywhere in recent users or audit logs
        $recentUsers = $response->json('data.lists.recent_users');
        $this->assertNotEmpty($recentUsers);
        foreach ($recentUsers as $u) {
            $this->assertArrayNotHasKey('password', $u);
            $this->assertArrayNotHasKey('remember_token', $u);
        }

        $auditActions = collect($response->json('data.lists.recent_audit_logs'))->pluck('action')->all();
        $this->assertContains('dashboard_audit_probe', $auditActions);
    }

    public function test_admin_dashboard_returns_institutional_stats_and_respects_audit_permission(): void
    {
        $fx = $this->seedAcademicFixtures();
        $admin = $this->createUserWithRole('admin', ['name' => 'Institute Admin']);
        $studentUser = $this->createUserWithRole('student');
        StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/2026/2001',
            'first_name' => 'Alice',
            'last_name' => 'Student',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        AuditLog::create([
            'user_id' => $admin->id,
            'action' => 'admin_activity_event',
            'description' => 'Sample admin audit log',
        ]);

        // Without audit.view permission (ensure admin role has no audit.view)
        $adminRole = Role::where('slug', 'admin')->firstOrFail();
        $auditPerm = Permission::where('slug', 'audit.view')->first();
        if ($auditPerm) {
            $adminRole->permissions()->detach($auditPerm->id);
        }

        $resWithoutAudit = $this->actingAs($admin)->getJson('/api/dashboard');
        $resWithoutAudit->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'admin')
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonPath('data.summary.total_departments', 2)
            ->assertJsonPath('data.summary.total_programs', 2)
            ->assertJsonPath('data.summary.total_units', 3)
            ->assertJsonPath('data.lists.recent_admin_activities', []);

        // Grant audit.view to admin role and re-check
        if ($auditPerm) {
            $adminRole->permissions()->attach($auditPerm->id);
            Cache::forget('user_' . $admin->id . '_permissions');
            $admin->unsetRelation('roles');

            $resWithAudit = $this->actingAs($admin)->getJson('/api/dashboard');
            $resWithAudit->assertStatus(200);
            $this->assertNotEmpty($resWithAudit->json('data.lists.recent_admin_activities'));
        }
    }

    public function test_registrar_dashboard_returns_enrollment_and_unit_registration_metrics(): void
    {
        $fx = $this->seedAcademicFixtures();
        $registrar = $this->createUserWithRole('registrar');

        $u1 = $this->createUserWithRole('student');
        $s1 = StudentProfile::create([
            'user_id' => $u1->id,
            'admission_number' => 'EMI/2026/3001',
            'first_name' => 'Brian',
            'last_name' => 'Active',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $u2 = $this->createUserWithRole('student');
        $s2 = StudentProfile::create([
            'user_id' => $u2->id,
            'admission_number' => 'EMI/2026/3002',
            'first_name' => 'Grace',
            'last_name' => 'Suspended',
            'program_id' => $fx['progDba']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::SUSPENDED,
        ]);

        $pendingReg = UnitRegistration::create([
            'student_profile_id' => $s1->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $pendingReg->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);
        UnitRegistrationItem::create(['unit_registration_id' => $pendingReg->id, 'unit_id' => $fx['unit2']->id, 'status' => 'enrolled']);

        $approvedReg = UnitRegistration::create([
            'student_profile_id' => $s2->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'status' => 'approved',
            'submitted_at' => now()->subDay(),
            'approved_at' => now(),
            'approved_by' => $registrar->id,
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $approvedReg->id, 'unit_id' => $fx['unit3']->id, 'status' => 'enrolled']);

        $response = $this->actingAs($registrar)->getJson('/api/dashboard');

        $response->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'registrar')
            ->assertJsonPath('data.summary.total_registered_students', 2)
            ->assertJsonPath('data.summary.active_students', 1)
            ->assertJsonPath('data.summary.total_registrations', 2)
            ->assertJsonPath('data.summary.pending_registrations', 1)
            ->assertJsonPath('data.summary.approved_registrations', 1)
            ->assertJsonCount(1, 'data.lists.pending_registrations')
            ->assertJsonPath('data.lists.pending_registrations.0.admission_number', 'EMI/2026/3001')
            ->assertJsonPath('data.lists.pending_registrations.0.units_count', 2)
            ->assertJsonCount(2, 'data.lists.recent_registrations');
    }

    public function test_admissions_officer_dashboard_returns_accurate_application_funnel_and_permission_gate(): void
    {
        $fx = $this->seedAcademicFixtures();
        $admissions = $this->createUserWithRole('admissions_officer');

        $baseApp = [
            'phone' => '+254700000111',
            'dob' => '2004-03-10',
            'gender' => 'Female',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'application_date' => now()->toDateString(),
        ];

        AdmissionApplication::create(array_merge($baseApp, ['first_name' => 'App', 'last_name' => 'One', 'email' => 'a1@test.ke', 'status' => 'pending']));
        AdmissionApplication::create(array_merge($baseApp, ['first_name' => 'App', 'last_name' => 'Two', 'email' => 'a2@test.ke', 'status' => 'under_review']));
        AdmissionApplication::create(array_merge($baseApp, ['first_name' => 'App', 'last_name' => 'Three', 'email' => 'a3@test.ke', 'status' => 'approved']));
        AdmissionApplication::create(array_merge($baseApp, ['first_name' => 'App', 'last_name' => 'Four', 'email' => 'a4@test.ke', 'status' => 'approved']));
        AdmissionApplication::create(array_merge($baseApp, ['first_name' => 'App', 'last_name' => 'Five', 'email' => 'a5@test.ke', 'status' => 'rejected', 'program_id' => $fx['progDba']->id]));

        $response = $this->actingAs($admissions)->getJson('/api/dashboard');

        $response->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'admissions_officer')
            ->assertJsonPath('data.summary.total_applications', 5)
            ->assertJsonPath('data.summary.pending_applications', 2)
            ->assertJsonPath('data.summary.new_applications', 1)
            ->assertJsonPath('data.summary.under_review_applications', 1)
            ->assertJsonPath('data.summary.approved_applications', 2)
            ->assertJsonPath('data.summary.rejected_applications', 1)
            ->assertJsonPath('data.summary.approval_rate', 66.7)
            ->assertJsonCount(5, 'data.lists.recent_applications');

        // Revoking admissions.view must safely fall back to general dashboard without leaking applications
        $role = Role::where('slug', 'admissions_officer')->firstOrFail();
        $role->permissions()->detach(Permission::where('slug', 'admissions.view')->pluck('id'));
        Cache::forget('user_' . $admissions->id . '_permissions');
        $admissions->unsetRelation('roles');

        $revokedRes = $this->actingAs($admissions)->getJson('/api/dashboard');
        $revokedRes->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'general');
        $this->assertArrayNotHasKey('recent_applications', $revokedRes->json('data.lists') ?? []);
    }

    public function test_finance_officer_dashboard_returns_accurate_ledger_totals_and_permission_gate(): void
    {
        $fx = $this->seedAcademicFixtures();
        $finance = $this->createUserWithRole('finance_officer');
        $studentUser = $this->createUserWithRole('student');

        $student = StudentProfile::create([
            'user_id' => $studentUser->id,
            'admission_number' => 'EMI/2026/4001',
            'first_name' => 'Faith',
            'last_name' => 'Payer',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        $fee = FeeStructure::create([
            'program_id' => $fx['progDict']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'name' => 'Tuition Fee',
            'amount' => 40000,
            'is_active' => true,
        ]);

        $inv1 = Invoice::create([
            'student_profile_id' => $student->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'description' => 'Tuition Sem 1',
            'amount' => 40000,
            'amount_paid' => 25000,
            'due_date' => now()->addDays(15)->toDateString(),
            'status' => 'partial',
        ]);
        Invoice::create([
            'student_profile_id' => $student->id,
            'fee_structure_id' => $fee->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'description' => 'Cancelled Duplicate',
            'amount' => 99999,
            'amount_paid' => 0,
            'due_date' => now()->addDays(15)->toDateString(),
            'status' => 'cancelled',
        ]);

        Payment::create([
            'student_profile_id' => $student->id,
            'invoice_id' => $inv1->id,
            'amount' => 15000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA-FIN-01',
            'payment_date' => now(),
            'status' => 'completed',
            'processed_by' => $finance->id,
        ]);
        Payment::create([
            'student_profile_id' => $student->id,
            'invoice_id' => $inv1->id,
            'amount' => 10000,
            'payment_method' => 'bank',
            'reference_number' => 'BANK-FIN-02',
            'payment_date' => now()->subDays(2),
            'status' => 'completed',
            'processed_by' => $finance->id,
        ]);

        StudentAccount::create([
            'student_profile_id' => $student->id,
            'total_billed' => 40000,
            'total_paid' => 25000,
            'balance' => 15000,
        ]);

        $response = $this->actingAs($finance)->getJson('/api/dashboard');

        $response->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'finance_officer')
            ->assertJsonPath('data.summary.total_billed', 40000)
            ->assertJsonPath('data.summary.total_collected', 25000)
            ->assertJsonPath('data.summary.outstanding_balance', 15000)
            ->assertJsonPath('data.summary.collection_rate', 62.5)
            ->assertJsonPath('data.summary.total_invoices', 1)
            ->assertJsonPath('data.summary.partial_invoices', 1)
            ->assertJsonPath('data.summary.total_payments', 2)
            ->assertJsonPath('data.summary.students_with_balance', 1)
            ->assertJsonCount(2, 'data.lists.recent_transactions')
            ->assertJsonCount(1, 'data.lists.recent_invoices');

        // Revoking finance.view_all must safely fall back to general dashboard without leaking ledger totals
        $role = Role::where('slug', 'finance_officer')->firstOrFail();
        $role->permissions()->detach(Permission::where('slug', 'finance.view_all')->pluck('id'));
        Cache::forget('user_' . $finance->id . '_permissions');
        $finance->unsetRelation('roles');

        $revokedRes = $this->actingAs($finance)->getJson('/api/dashboard');
        $revokedRes->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'general');
        $this->assertArrayNotHasKey('total_collected', $revokedRes->json('data.summary'));
    }

    public function test_teacher_dashboard_is_strictly_scoped_to_own_assignments_and_handles_unlinked_profile(): void
    {
        $fx = $this->seedAcademicFixtures();

        // Teacher A (linked)
        $teacherUserA = $this->createUserWithRole('teacher', ['username' => 'STF/2026/A']);
        $teacherProfileA = TeacherProfile::create([
            'user_id' => $teacherUserA->id,
            'employee_number' => 'STF/2026/A',
            'first_name' => 'David',
            'last_name' => 'Alpha',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $teacherProfileA->departments()->attach($fx['deptIct']->id);

        // Teacher B (other teacher whose data MUST NOT leak to Teacher A)
        $teacherUserB = $this->createUserWithRole('teacher', ['username' => 'STF/2026/B']);
        $teacherProfileB = TeacherProfile::create([
            'user_id' => $teacherUserB->id,
            'employee_number' => 'STF/2026/B',
            'first_name' => 'Sarah',
            'last_name' => 'Beta',
            'status' => TeacherStatus::ACTIVE,
        ]);

        // Unlinked Teacher C (no TeacherProfile row)
        $teacherUserC = $this->createUserWithRole('teacher', ['username' => 'STF/2026/UNLINKED']);

        $classA = ClassGroup::create([
            'name' => 'DICT-2026A',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'capacity' => 30,
            'status' => 'active',
        ]);
        $classB = ClassGroup::create([
            'name' => 'DBA-2026B',
            'program_id' => $fx['progDba']->id,
            'intake_id' => $fx['intake']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'capacity' => 30,
            'status' => 'active',
        ]);

        $studentUser1 = $this->createUserWithRole('student');
        $student1 = StudentProfile::create([
            'user_id' => $studentUser1->id,
            'admission_number' => 'EMI/2026/5001',
            'first_name' => 'ClassA',
            'last_name' => 'Learner',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $studentUser2 = $this->createUserWithRole('student');
        $student2 = StudentProfile::create([
            'user_id' => $studentUser2->id,
            'admission_number' => 'EMI/2026/5002',
            'first_name' => 'ClassB',
            'last_name' => 'Learner',
            'program_id' => $fx['progDba']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);
        $classA->students()->attach($student1->id);
        $classB->students()->attach($student2->id);

        $assignA = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfileA->id,
            'class_group_id' => $classA->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
        ]);
        $assignB = TeacherAssignment::create([
            'teacher_profile_id' => $teacherProfileB->id,
            'class_group_id' => $classB->id,
            'unit_id' => $fx['unit3']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
        ]);

        $catType = AssessmentType::create(['name' => 'CAT', 'code' => 'CAT', 'default_weight' => 30, 'is_active' => true]);
        Assessment::create([
            'teacher_assignment_id' => $assignA->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Teacher A CAT 1',
            'max_score' => 30,
            'weight' => 30,
            'due_date' => now()->addDays(5)->toDateString(),
            'status' => 'published',
        ]);
        Assessment::create([
            'teacher_assignment_id' => $assignB->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Teacher B Secret CAT',
            'max_score' => 30,
            'weight' => 30,
            'due_date' => now()->addDays(5)->toDateString(),
            'status' => 'draft',
        ]);

        $sessionA = AttendanceSession::create([
            'teacher_assignment_id' => $assignA->id,
            'session_date' => now()->toDateString(),
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'topic' => 'Variables & Loops',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $sessionA->id,
            'student_profile_id' => $student1->id,
            'status' => 'present',
        ]);

        $sessionB = AttendanceSession::create([
            'teacher_assignment_id' => $assignB->id,
            'session_date' => now()->toDateString(),
            'start_time' => '11:00:00',
            'end_time' => '13:00:00',
            'topic' => 'Teacher B Topic',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $sessionB->id,
            'student_profile_id' => $student2->id,
            'status' => 'absent',
        ]);

        $room = Room::create(['name' => 'Lab 1', 'capacity' => 40, 'type' => 'Lab', 'is_active' => true]);
        TimetableEntry::create([
            'teacher_assignment_id' => $assignA->id,
            'room_id' => $room->id,
            'day_of_week' => 'Monday',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'type' => 'Lecture',
        ]);
        TimetableEntry::create([
            'teacher_assignment_id' => $assignB->id,
            'room_id' => $room->id,
            'day_of_week' => 'Tuesday',
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'type' => 'Lecture',
        ]);

        $examPeriod = ExamPeriod::create([
            'name' => 'End of Sem 1 Exams',
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(20)->toDateString(),
            'status' => 'scheduled',
        ]);
        ExamPaper::create([
            'exam_period_id' => $examPeriod->id,
            'unit_id' => $fx['unit1']->id,
            'exam_date' => now()->addDays(12)->toDateString(),
            'duration_minutes' => 120,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ]);
        ExamPaper::create([
            'exam_period_id' => $examPeriod->id,
            'unit_id' => $fx['unit3']->id,
            'exam_date' => now()->addDays(14)->toDateString(),
            'duration_minutes' => 120,
            'max_score' => 70,
            'weight' => 70,
            'status' => 'scheduled',
        ]);

        // Assert Teacher A ONLY sees Teacher A's data
        $resA = $this->actingAs($teacherUserA)->getJson('/api/dashboard');
        $resA->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'teacher')
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonPath('data.profile.employee_number', 'STF/2026/A')
            ->assertJsonPath('data.summary.assigned_classes_count', 1)
            ->assertJsonPath('data.summary.assigned_units_count', 1)
            ->assertJsonPath('data.summary.total_students', 1)
            ->assertJsonPath('data.summary.attendance_sessions_count', 1)
            ->assertJsonPath('data.summary.average_attendance_rate', 100)
            ->assertJsonPath('data.summary.pending_assessments_count', 1)
            ->assertJsonPath('data.summary.upcoming_exams_count', 1)
            ->assertJsonCount(1, 'data.lists.assigned_classes')
            ->assertJsonPath('data.lists.assigned_classes.0.class_name', 'DICT-2026A')
            ->assertJsonCount(1, 'data.lists.pending_assessments')
            ->assertJsonPath('data.lists.pending_assessments.0.title', 'Teacher A CAT 1')
            ->assertJsonCount(1, 'data.lists.upcoming_schedule')
            ->assertJsonPath('data.lists.upcoming_schedule.0.unit_code', 'ICT101')
            ->assertJsonCount(1, 'data.lists.upcoming_exams')
            ->assertJsonPath('data.lists.upcoming_exams.0.unit_code', 'ICT101');

        $serializedA = json_encode($resA->json('data'));
        $this->assertStringNotContainsString('DBA-2026B', $serializedA);
        $this->assertStringNotContainsString('Teacher B Secret CAT', $serializedA);
        $this->assertStringNotContainsString('BUS101', $serializedA);

        // Assert Unlinked Teacher C gets clean empty dashboard with has_profile=false
        $resC = $this->actingAs($teacherUserC)->getJson('/api/dashboard');
        $resC->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'teacher')
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.summary.assigned_classes_count', 0)
            ->assertJsonPath('data.summary.total_students', 0);
    }

    public function test_student_dashboard_enforces_isolation_hides_unpublished_results_and_draft_coursework(): void
    {
        $fx = $this->seedAcademicFixtures();

        // Student A
        $studentUserA = $this->createUserWithRole('student', ['username' => 'EMI/2026/7001']);
        $studentA = StudentProfile::create([
            'user_id' => $studentUserA->id,
            'admission_number' => 'EMI/2026/7001',
            'first_name' => 'Mary',
            'last_name' => 'StudentA',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // Student B (another student whose data MUST NEVER leak to Student A)
        $studentUserB = $this->createUserWithRole('student', ['username' => 'EMI/2026/7002']);
        $studentB = StudentProfile::create([
            'user_id' => $studentUserB->id,
            'admission_number' => 'EMI/2026/7002',
            'first_name' => 'Peter',
            'last_name' => 'StudentB',
            'program_id' => $fx['progDba']->id,
            'intake_id' => $fx['intake']->id,
            'status' => StudentStatus::ACTIVE,
        ]);

        // Unlinked Student C
        $studentUserC = $this->createUserWithRole('student', ['username' => 'EMI/2026/UNLINKED']);
        $studentUserC->notify(new AmsDatabaseNotification('Welcome Unlinked Student', 'Complete profile setup.', 'system', '/profile'));

        // Student A registration
        $regA = UnitRegistration::create([
            'student_profile_id' => $studentA->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'status' => 'approved',
        ]);
        UnitRegistrationItem::create(['unit_registration_id' => $regA->id, 'unit_id' => $fx['unit1']->id, 'status' => 'enrolled']);

        // Student A results: 1 published, 1 UNPUBLISHED (must be hidden!)
        StudentUnitResult::create([
            'student_profile_id' => $studentA->id,
            'unit_id' => $fx['unit1']->id,
            'semester_id' => $fx['semester']->id,
            'coursework_score' => 26,
            'exam_score' => 54,
            'total_score' => 80,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'pass',
            'is_published' => true,
        ]);
        StudentUnitResult::create([
            'student_profile_id' => $studentA->id,
            'unit_id' => $fx['unit2']->id,
            'semester_id' => $fx['semester']->id,
            'coursework_score' => 10,
            'exam_score' => 20,
            'total_score' => 30,
            'grade' => 'F',
            'grade_point' => 0.0,
            'credit_hours' => 3,
            'credit_points' => 0,
            'result_status' => 'fail',
            'is_published' => false,
        ]);
        // Student B published result (must not leak to A)
        StudentUnitResult::create([
            'student_profile_id' => $studentB->id,
            'unit_id' => $fx['unit3']->id,
            'semester_id' => $fx['semester']->id,
            'coursework_score' => 25,
            'exam_score' => 50,
            'total_score' => 75,
            'grade' => 'A',
            'grade_point' => 4.0,
            'credit_hours' => 3,
            'credit_points' => 12,
            'result_status' => 'pass',
            'is_published' => true,
        ]);

        StudentSemesterSummary::create([
            'student_profile_id' => $studentA->id,
            'semester_id' => $fx['semester']->id,
            'credits_attempted' => 3,
            'credits_earned' => 3,
            'quality_points' => 12,
            'semester_gpa' => 4.00,
            'cumulative_credits_attempted' => 3,
            'cumulative_credits_earned' => 3,
            'cumulative_quality_points' => 12,
            'cumulative_gpa' => 4.00,
            'academic_standing' => 'Good Standing',
        ]);

        // Coursework: 1 published, 1 draft (draft MUST NOT leak to student!)
        $teacherUser = $this->createUserWithRole('teacher');
        $teacher = TeacherProfile::create([
            'user_id' => $teacherUser->id,
            'employee_number' => 'STF/2026/CW',
            'first_name' => 'CW',
            'last_name' => 'Lecturer',
            'status' => TeacherStatus::ACTIVE,
        ]);
        $classGroup = ClassGroup::create([
            'name' => 'DICT-CW',
            'program_id' => $fx['progDict']->id,
            'intake_id' => $fx['intake']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
            'capacity' => 30,
            'status' => 'active',
        ]);
        $assign = TeacherAssignment::create([
            'teacher_profile_id' => $teacher->id,
            'class_group_id' => $classGroup->id,
            'unit_id' => $fx['unit1']->id,
            'academic_year_id' => $fx['ay']->id,
            'semester_id' => $fx['semester']->id,
        ]);
        $catType = AssessmentType::create(['name' => 'Assignment', 'code' => 'ASG', 'default_weight' => 20, 'is_active' => true]);
        $pubAss = Assessment::create([
            'teacher_assignment_id' => $assign->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Published Lab 1',
            'max_score' => 20,
            'weight' => 20,
            'status' => 'published',
        ]);
        $draftAss = Assessment::create([
            'teacher_assignment_id' => $assign->id,
            'assessment_type_id' => $catType->id,
            'title' => 'Secret Draft Quiz',
            'max_score' => 20,
            'weight' => 20,
            'status' => 'draft',
        ]);
        AssessmentScore::create(['assessment_id' => $pubAss->id, 'student_profile_id' => $studentA->id, 'score' => 18]);
        AssessmentScore::create(['assessment_id' => $draftAss->id, 'student_profile_id' => $studentA->id, 'score' => 5]);
        AssessmentScore::create(['assessment_id' => $pubAss->id, 'student_profile_id' => $studentB->id, 'score' => 19]);

        // Attendance for Student A across 4 sessions (2 present, 1 late, 1 absent = 75%)
        foreach ([
            ['day' => 0, 'status' => 'present'],
            ['day' => 1, 'status' => 'present'],
            ['day' => 2, 'status' => 'late'],
            ['day' => 3, 'status' => 'absent'],
        ] as $idx => $att) {
            $session = AttendanceSession::create([
                'teacher_assignment_id' => $assign->id,
                'session_date' => now()->subDays($att['day'])->toDateString(),
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
                'topic' => 'OOP Lesson ' . ($idx + 1),
            ]);
            AttendanceRecord::create([
                'attendance_session_id' => $session->id,
                'student_profile_id' => $studentA->id,
                'status' => $att['status'],
            ]);
        }

        // Fees & Payments for A and B
        StudentAccount::create(['student_profile_id' => $studentA->id, 'total_billed' => 30000, 'total_paid' => 18000, 'balance' => 12000]);
        StudentAccount::create(['student_profile_id' => $studentB->id, 'total_billed' => 50000, 'total_paid' => 50000, 'balance' => 0]);

        Payment::create([
            'student_profile_id' => $studentA->id,
            'amount' => 18000,
            'payment_method' => 'm-pesa',
            'reference_number' => 'MPESA-STDA-01',
            'payment_date' => now(),
            'status' => 'completed',
        ]);
        Payment::create([
            'student_profile_id' => $studentB->id,
            'amount' => 50000,
            'payment_method' => 'bank',
            'reference_number' => 'BANK-STDB-SECRET',
            'payment_date' => now(),
            'status' => 'completed',
        ]);

        $studentUserA->notify(new AmsDatabaseNotification('Fee Payment Confirmed', 'KES 18,000 received.', 'finance', '/my-fees'));
        $studentUserB->notify(new AmsDatabaseNotification('Student B Secret Notice', 'Do not leak.', 'system', '/dashboard'));

        $resA = $this->actingAs($studentUserA)->getJson('/api/dashboard');
        $resA->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'student')
            ->assertJsonPath('data.has_profile', true)
            ->assertJsonPath('data.profile.admission_number', 'EMI/2026/7001')
            ->assertJsonPath('data.summary.registered_units_count', 1)
            ->assertJsonPath('data.summary.cumulative_gpa', 4)
            ->assertJsonPath('data.summary.credits_earned', 3)
            ->assertJsonPath('data.summary.published_results_count', 1)
            ->assertJsonPath('data.summary.coursework_count', 1)
            ->assertJsonPath('data.summary.attendance_rate', 75)
            ->assertJsonPath('data.summary.fee_billed', 30000)
            ->assertJsonPath('data.summary.fee_paid', 18000)
            ->assertJsonPath('data.summary.fee_balance', 12000)
            ->assertJsonCount(1, 'data.lists.recent_results')
            ->assertJsonPath('data.lists.recent_results.0.unit_code', 'ICT101')
            ->assertJsonCount(1, 'data.lists.recent_coursework')
            ->assertJsonPath('data.lists.recent_coursework.0.title', 'Published Lab 1')
            ->assertJsonCount(1, 'data.lists.recent_payments')
            ->assertJsonPath('data.lists.recent_payments.0.reference_number', 'MPESA-STDA-01')
            ->assertJsonPath('data.notifications.unread_count', 1);

        $serializedA = json_encode($resA->json('data'));
        $this->assertStringNotContainsString('ICT102', $serializedA); // unpublished result hidden
        $this->assertStringNotContainsString('Secret Draft Quiz', $serializedA); // draft assessment hidden
        $this->assertStringNotContainsString('BUS101', $serializedA); // Student B result hidden
        $this->assertStringNotContainsString('BANK-STDB-SECRET', $serializedA); // Student B payment hidden
        $this->assertStringNotContainsString('Student B Secret Notice', $serializedA); // Student B notification hidden

        // Unlinked Student C receives clean empty state + own notification
        $resC = $this->actingAs($studentUserC)->getJson('/api/dashboard');
        $resC->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'student')
            ->assertJsonPath('data.has_profile', false)
            ->assertJsonPath('data.notifications.unread_count', 1)
            ->assertJsonPath('data.summary.fee_balance', 0);
    }

    public function test_dashboard_ignores_client_role_override_and_custom_role_gets_safe_general_dashboard(): void
    {
        $studentUser = $this->createUserWithRole('student');

        // Attempt to tamper with query params (?role=super_admin&dashboard_type=finance_officer&user_id=1)
        $res = $this->actingAs($studentUser)->getJson('/api/dashboard?role=super_admin&dashboard_type=finance_officer&user_id=1');
        $res->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'student');
        $this->assertArrayNotHasKey('recent_audit_logs', $res->json('data.lists'));
        $this->assertArrayNotHasKey('total_collected', $res->json('data.summary'));

        // Custom role or role-less user gets minimal general dashboard with zero institutional stats
        $customRole = Role::create(['name' => 'Library Clerk', 'slug' => 'library_clerk', 'description' => 'Custom']);
        $customUser = User::factory()->create(['is_active' => true]);
        $customUser->roles()->attach($customRole->id);

        $customRes = $this->actingAs($customUser)->getJson('/api/dashboard?role=super_admin');
        $customRes->assertStatus(200)
            ->assertJsonPath('data.dashboard_type', 'general')
            ->assertJsonPath('data.role.slug', 'library_clerk')
            ->assertJsonPath('data.summary.is_active', true)
            ->assertJsonPath('data.summary.roles_count', 1);
        $this->assertArrayNotHasKey('total_users', $customRes->json('data.summary'));
        $this->assertArrayNotHasKey('total_collected', $customRes->json('data.summary'));
    }
}
